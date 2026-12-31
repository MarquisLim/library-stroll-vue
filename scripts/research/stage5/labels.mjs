import { digest, read, save, root } from './bridge.mjs'
import { closeSync, existsSync, openSync, unlinkSync } from 'node:fs'

export function shuffle(rows, seed) {
    const copy = [...rows]
    for (let i = copy.length - 1; i > 0; i--) {
        seed = (Math.imul(1664525, seed) + 1013904223) >>> 0
        const j = Math.floor((seed / 2**32) * (i + 1))
        ;[copy[i],copy[j]] = [copy[j],copy[i]]
    }
    return copy
}
export function pool(run, works, rows, pilot) {
    const byId = new Map(works.map(w=>[w.id,w]))
    const unique = new Map()
    function add(kind, q, id, revision, media, context = {}) {
        const w = byId.get(id)
        if (!w || revision !== w.revision || media !== w.media) throw Error('Incompatible revision')
        const key = digest([run.id,kind,q.group,q.lang,id,revision,media,context]).slice(0,24)
        unique.set(key, {key,kind,group:q.group, lang:q.lang, query:q.query, required:q.required,
            id,revision,media,sha:w.sha,...context})
    }
    for (const r of rows) {
        if (r.error) continue
        const q = r.series==='V' ? {group:r.group,ru:r.query,required:'Проверьте каждое указанное условие по оригиналу.'} : r.series==='R' ? {group:r.group,ru:'Насколько похожи работы?',required:'Оцените визуальное сходство сюжета и композиции.'} : run.questions.find(q=>q.group===r.group)
        if (!q || !['ru','en'].includes(r.lang)) throw Error('Unknown group')
        const query = {...q,query:q[r.lang],lang:r.lang}
        for (const hit of r.hits.slice(0, r.series==='C'?r.size:run.depth)) {
            const context = ['author','title'].includes(q.type) ? {credit:byId.get(hit.id)?.base[q.type==='title'?'title':'artist'] ?? 'Нет сведений'} : {}
            if (r.anchor) {
                const a=byId.get(r.anchor)
                context.anchor={id:a.id,revision:a.revision,media:a.media,sha:a.sha}
            }
            add(r.series || 'rank',query,hit.id,hit.revision,hit.media,context)
        }
    }
    for (const w of pilot) add('lake',{group:'originals',lang:'ru',query:'Видны ли люди на изображении?',
        required:'Осмотрите весь кадр, включая дальний берег. При сомнении выберите «Невозможно определить».'},w.id,w.revision,w.media)
    return ['lake','rank','C','R','V'].flatMap(kind=>shuffle([...unique.values()].filter(t=>t.kind===kind),run.seed))
}
export function assigned(tasks, role, a=[], b=[]) {
    if (role==='A') return tasks
    if (role==='B') return tasks.filter((t,i)=>i%5===0 || t.kind==='lake')
    if (role!=='J') throw Error('Unknown role')
    const conflicts = new Set(disagreements(a,b))
    return tasks.filter(t=>conflicts.has(t.key))
}
export function disagreements(a,b) {
    const index = new Map(a.map(r=>[r.key,r]))
    return b.filter(r=>{
        const x = index.get(r.key)
        return x && (x.grade!==r.grade || x.condition!==r.condition)
    }).map(r=>r.key)
}
export function resolveLabels(a,b,judgments) {
    const conflicts = new Set(disagreements(a,b))
    return [...a.filter(r=>!conflicts.has(r.key)), ...judgments.filter(r=>conflicts.has(r.key))]
}
export function merge(run, tasks, role, old, file) {
    if (file.version!==1 || file.run!==run.id || file.checksum!==run.checksum || file.role!==role
        || !Array.isArray(file.answers)) throw Error('Неверный запуск, роль, контрольная сумма или версия файла')
    const keys = new Set()
    const byKey = new Map(tasks.map(t=>[t.key,t]))
    const saved = new Map(old.map(r=>[r.key,r]))
    for (const item of file.answers) {
        const {key,id,revision,media,group,grade,condition,alias,reason} = item
        const task = byKey.get(key)
        if (!task || keys.has(key) || task.id!==id || task.group!==group || task.revision!==revision || task.media!==media || (item.lang!==undefined && item.lang!==task.lang) || (item.required!==undefined && item.required!==task.required))
            throw Error('Дубль, неизвестная работа или изменённая ревизия')
        keys.add(key)
        if (!/^[a-zA-Z0-9_-]{2,24}$/.test(alias) || typeof alias!=='string' || typeof reason!=='string' || reason.length>400
            || !(task.kind==='lake' ? ['visible','absent','unsure'] : [0,1,2,'unsure']).includes(grade)
            || !['yes','no','unknown'].includes(condition) || (grade===2 && condition!=='yes')
            || (grade==='unsure' && !reason.trim()) || (role==='J' && !reason.trim())
            || (task.kind==='lake' && condition!==({visible:'no',absent:'yes',unsure:'unknown'})[grade]))
            throw Error('Проверьте оценку, обязательные условия, псевдоним и причину')
        const row = {key,id,revision,media,group,grade,condition,alias,reason,required:task.required,lang:task.lang,role}
        if (saved.has(key) && digest(saved.get(key))!==digest(row)) throw Error('Ответ уже сохранён. Для разбора используйте отдельную роль J.')
        saved.set(key,row)
    }
    if (new Set([...saved.values()].map(r=>r.alias)).size>1) throw Error('Псевдоним изменился')
    return [...saved.values()]
}
export function pack(run, role, answers) {
    return {version:1,run:run.id,checksum:run.checksum,role,answers}
}
export function session(role) {
    const run = read(root+'/run.json')
    const works = read(root+'/works.json')
    const rows = read(root+'/rows.json')
    if (read(root+'/seal.json').extra!==digest(read(root+'/extra.json')) || digest(works)!==run.checksum || read(root+'/seal.json').rows!==digest(rows)
        || read(root+'/seal.json').run!==digest(run) || digest(read(root+'/lakes.json'))!==run.pilot) throw Error('Snapshot changed')
    const dev = read(root+'/development.json')
    if(dev.run!==run.id || digest(dev.rows)!==dev.digest)throw Error('Development mismatch')
    const all = pool(run,works,[...rows,...dev.rows],read(root+'/lakes.json').pool.filter(r=>r.repeat))
    function loadRecords() {
        const records = {}
        for (const slot of ['A','B','J']) {
            const path = root+'/labels-'+slot+'.json'
            const subset = assigned(all,slot,records.A,records.B)
            records[slot] = existsSync(path) ? merge(run,subset,slot,[],read(path)) : []
        }
        if (records.A.length && records.A[0].alias===records.B[0]?.alias) throw Error('Нужен другой оценщик')
        return records
    }
    const records = loadRecords()
    const tasks = assigned(all,role,records.A,records.B)
    function accept(file) {
        const lock=root+'/labels.lock'
        let fd
        try {
            fd=openSync(lock,'wx',0o600)
            // The web form may have stayed open while another assessor imported a backup.
            const current=loadRecords()
            const answers=merge(run,tasks,role,current[role],file)
            if (['A','B'].includes(role) && answers.length && current[role==='A'?'B':'A'][0]?.alias===answers[0].alias)
                throw Error('Нужен другой оценщик')
            save(root+'/labels-'+role+'.json',pack(run,role,answers))
            Object.assign(records,current,{[role]:answers})
        } catch(error) {
            if (error.code==='EEXIST') throw Error('Разметка уже сохраняется. Повторите попытку.')
            throw error
        } finally {
            if (fd!==undefined) {
                closeSync(fd)
                unlinkSync(lock)
            }
        }
    }
    return {run,works,rows,tasks,all,records,accept}
}
