// Read-only audit. No Docker, model service, live index or annotation writes.
import {readFileSync} from 'node:fs'
import {digest, read, root} from './bridge.mjs'
import {session} from './labels.mjs'
import {cache, documents, vectorKey} from './dense.mjs'

const {run, works, rows}=session('A')
const seal=read(root+'/seal.json')
const batches=readFileSync(root+'/batches.ndjson','utf8')
if (digest(batches)!==seal.batches) throw Error('Embedding log differs from seal')
const changes=Object.entries(seal.scripts).filter(([name,expected])=>{
    const source=readFileSync(new URL('./'+name+'.mjs',import.meta.url),'utf8')
    return ![source,source.replaceAll('\r\n','\n')].some(text=>digest(text)===expected)
}).map(([name])=>name)
console.log('Script differences since extraction:',changes.join(', ')||'none')
if (changes.some(name=>name!=='labels')) throw Error('Extraction code differs from seal')
const vectors=cache(run)
function vector(text) {
    const value=vectors.get(vectorKey(run,text))
    if (!value || !value.every(Number.isFinite)) throw Error('Missing or invalid vector')
    return value
}
const docs=documents(works,run.cutoff).map(fields=>fields.map(vector))
const matrix=run.questions.filter(q=>!['collection','dialogue'].includes(q.type))
let checked=0
for (const query of matrix) {
    for (const lang of ['ru','en']) {
        const q=vector(query[lang])
        for (let m=0;m<4;m++) {
            const candidates=rows.filter(r=>r.group===query.group && r.lang===lang && r.method==='M'+m)
            if (candidates.length!==1 || candidates[0].checksum!==run.checksum) throw Error('Invalid pair')
            const ranking=docs.map((doc,i)=>{
                let score=0
                for (let j=0;j<q.length;j++) score+=doc[m][j]*q[j]
                return {id:works[i].id,score}
            }).sort((a,b)=>b.score-a.score || a.id-b.id).slice(0,run.depth)
            const hits=candidates[0].hits
            if (ranking.length!==hits.length || ranking.some((r,i)=>r.id!==hits[i].id || r.score!==hits[i].score))
                throw Error('Dense replay differs from sealed ranking')
            checked++
        }
    }
}
console.log('Verified dense rankings:',checked,'depth:',run.depth,'corpus:',works.length)
