import { read, save, root, git, digest } from './bridge.mjs'
import { cache, documents, tokens, vectorKey } from './dense.mjs'
import { existsSync, readFileSync } from 'node:fs'

const run=read(root+'/run.json'), works=read(root+'/works.json'), extra=read(root+'/extra.json')
if (existsSync(root+'/seal.json') || digest(works)!==run.checksum) throw Error('Already measured or incompatible input')
const vectors=cache(run), docs=documents(works,run.cutoff)
function vector(text) {
    const v=vectors.get(vectorKey(run,text))
    if(!v) throw Error('Missing embedding')
    return v
}
const index=docs.map(row=>row.map(vector))
const ids=works.map(w=>w.id)
const work=new Map(works.map(w=>[w.id,w]))
const rows=[]
function hit(id,score) {
    const {revision,media}=work.get(id)
    return {id,score,revision,media}
}
function rank(pairs) {
    return pairs.sort(([a,x],[b,y])=>y-x||a-b).slice(0,50).map(([id,s])=>hit(id,s))
}
function dense(q,m,exclude){
    return rank(index.flatMap((v,i)=>{
        if(ids[i]===exclude)return []
        let score=0
        for(let j=0;j<q.length;j++)score+=q[j]*v[m][j]
        return [[ids[i],score]]
    }))
}
function bm25(corpus) {
    const df=new Map()
    let avg=0
    const matrix=corpus.map(s=>{
        const words=tokens(s), tf=new Map()
        for(const t of words) tf.set(t,(tf.get(t)||0)+1)
        for(const t of tf.keys())df.set(t,(df.get(t)||0)+1)
        avg+=words.length/corpus.length
        return {tf,len:words.length}
    })
    return q=>{
        const query=new Set(tokens(q))
        return rank(matrix.map(({tf,len},i)=>{
            let score=0
            for(const t of query) {
                const f=tf.get(t)||0,n=df.get(t)||0
                if(f)score+=Math.log(1+(corpus.length-n+0.5)/(n+0.5))*2.2*f/(f+1.2*(0.25+0.75*len/avg))
            }
            return [ids[i],score]
        }).filter(([,s])=>s>0))
    }
}
const title=bm25(works.map(w=>[w.base.title,...w.base.tags].join(' ')))
const lexical=bm25(docs.map(d=>d[3]))
function record(q,lang,method,fn,params={}) {
    const start=performance.now()
    const hits=fn()
    const ms=performance.now()-start
    rows.push({group:q.group,sample:q.sample,lang,method,actual:method,first:!rows.length,ms,at:new Date().toISOString(),
        checksum:run.checksum,hits:hits.slice(0,run.depth),...params})
    return hits
}
for(const q of run.questions.filter(q=>!['dialogue','collection'].includes(q.type))) {
    for(const lang of ['ru','en']) {
        const text=q[lang], v=vector(text)
        let d
        for(let i=0;i<4;i++)d=record(q,lang,'M'+i,()=>dense(v,i))
        record(q,lang,'title_tags',()=>title(text))
        const l=record(q,lang,'lexical',()=>lexical(text))
        const h=record(q,lang,'hybrid',()=>{
            const scores=new Map()
            for(const list of [l,d])list.forEach(({id},i)=>scores.set(id,(scores.get(id)||0)+1/(61+i)))
            return rank([...scores])
        })
        const a=extra.attributes[q.group+'-'+lang]
        const protectedIds=h.slice(0,10).map(r=>r.id)
        const added=a.ids.filter(id=>!protectedIds.includes(id)).slice(0,4)
        record(q,lang,'reserve',()=>[...h.slice(0,6),...added.map(id=>hit(id,null)),...h.slice(6).filter(x=>!added.includes(x.id))],
            {actual:a.reason?'hybrid':'reserve',fallback:a.reason,attributeMs:a.ms,added})
    }
}
for (const c of extra.collections) {
    const q=run.questions.find(q=>q.group===c.group)
    for (const method of ['first','mmr'])record(q,'ru',method,()=>c[method].map(id=>hit(id,null)),
        {series:'C',size:c.target,hits:c[method].map(id=>hit(id,null)),ms:c.ms})
}
const tags=works.map(w=>new Set(w.base.tags.flatMap(tokens)))
const anchors=works.map((w,i)=>[digest([run.seed,w.sha]),i]).sort(([a],[b])=>a.localeCompare(b)).slice(0,3)
for(const [,i] of anchors){
    const q={group:'similar-'+i,sample:'development'}
    const params={series:'R',anchor:ids[i]}
    record(q,'ru','tags',()=>rank(tags.map((set,j)=>[ids[j],[...set].filter(t=>tags[i].has(t)).length])
        .filter(([id,n])=>id!==ids[i]&&n>0)),params)
    record(q,'ru','vector',()=>dense(index[i][3],3,ids[i]),params)
}
save(root+'/rows.json',rows)
const scripts=Object.fromEntries(['dense','rank','extra','labels','bridge'].map(s=>[s,digest(readFileSync('scripts/research/stage5/'+s+'.mjs','utf8'))]))
const seal={run:digest(run),rows:digest(rows),extra:digest(extra),batches:digest(readFileSync(root+'/batches.ndjson','utf8')),
    timestamp:new Date().toISOString(),sha:git('rev-parse','HEAD'),scripts,dirty:!!git('status','--porcelain')}
save(root+'/seal.json',seal)
console.log('Sealed',rows.length,'rankings')
