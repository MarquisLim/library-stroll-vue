import { read, digest, save, root, git } from './bridge.mjs'
import { existsSync, appendFileSync, readFileSync } from 'node:fs'

export const norm = s => String(s??'').normalize('NFKC').toLowerCase().replaceAll('ё','е').replace(/[^\p{L}\p{N}]+/gu,' ').trim()
export const tokens = text => norm(text).split(' ').filter(Boolean)
const join = parts => parts.flat().filter(Boolean).join('\n')
const source = w => [w.base.title,w.base.artist,w.base.date,w.base.medium,...w.base.tags].filter(Boolean)
const cmp = (a,b) => a<b?-1:a>b?1:0
export function documents(works, limit) {
    const counts = new Map()
    const terms = works.map(work=>{
        const map = new Map()
        for (const t of tokens(join(source(work)))) if (t.length>=3) map.set(t,(map.get(t)||0)+1)
        for (const word of map.keys()) counts.set(word,(counts.get(word)||0)+1)
        return map
    })
    return works.map((w,i)=>{
        const base = source(w)
        const key = [...terms[i]].map(([t,n])=>[t,n*(1+Math.log((works.length+1)/(counts.get(t)+1)))])
            .sort(([a,x],[b,y])=>y-x || cmp(a,b)).slice(0,5).map(([k])=>k)
        const m1 = base.map(norm)
        const m2 = [...m1,...key]
        const vision = [w.vision.summary,w.vision.objects,w.vision.themes,w.vision.colors,w.vision.styles].flat().map(norm)
        return [base,m1,m2,[...m2,...vision]].map(fields=>Array.from(join(fields)).slice(0,limit).join(''))
    })
}
export const vectorKey=(run,text)=>digest([run.modelDigest,text])
export function cache(run) {
    const path=root+'/vectors.ndjson'
    const data = new Map()
    if(existsSync(path)) for (const line of readFileSync(path,'utf8').trim().split('\n').filter(Boolean)){
        const {key,vector,sha} = JSON.parse(line)
        const bytes=Buffer.from(vector,'base64')
        if(sha!==digest([key,vector]) || bytes.length!==run.dimension*4) throw Error('Corrupt vector')
        data.set(key,new Float32Array(bytes.buffer,bytes.byteOffset,run.dimension))
    }
    return data
}
export async function embed() {
    const run=read(root+'/run.json'), works=read(root+'/works.json')
    if(digest(works)!==run.checksum)throw Error('Snapshot mismatch')
    const url='http://127.0.0.1:11434/api/'
    const tag=(await (await fetch(url+'tags')).json()).models.find(m=>m.name===run.model)
    if(tag?.digest!==run.modelDigest)throw Error('Embedding model changed')
    const existing=cache(run)
    const texts=[...new Set([...documents(works,run.cutoff).flat(),
        ...run.questions.filter(q=>!['dialogue','collection'].includes(q.type)).flatMap(q=>[q.ru,q.en])])]
        .filter(text=>!existing.has(vectorKey(run,text)))
    const code=digest(readFileSync(new URL(import.meta.url),'utf8'))
    const dirty=!!git('status','--porcelain')
    console.log('New isolated embeddings',texts.length)
    for (let i=0; i<texts.length; i+=24) {
        const input=texts.slice(i,i+24)
        const start=performance.now()
        const resp=await fetch(url+'embed',{method:'POST',headers:{'Content-Type':'application/json'},
            body:JSON.stringify({model:run.model,input,truncate:false}),signal:AbortSignal.timeout(120000)})
        if(!resp.ok)throw Error('Embedding service status '+resp.status)
        const {embeddings}=await resp.json()
        if(embeddings?.length!==input.length)throw Error('Batch length mismatch')
        const rows=embeddings.map((v,j)=>{
            const len=Math.hypot(...v)
            if(v.length!==run.dimension || !len || !Number.isFinite(len))throw Error('Unexpected vector')
            const key=vectorKey(run,input[j])
            const vector=Buffer.from(Float32Array.from(v,n=>n/len).buffer).toString('base64')
            return JSON.stringify({key,vector,sha:digest([key,vector])})
        })
        appendFileSync(root+'/vectors.ndjson',rows.join('\n')+'\n')
        appendFileSync(root+'/batches.ndjson',JSON.stringify({code,dirty,n:input.length,start:i,at:new Date().toISOString(),
            ms:performance.now()-start,first:i===0})+'\n')
        if(i%480===0)console.log('Encoded',i+input.length,'/',texts.length)
    }
}
if(process.argv[2]==='embed')await embed()
