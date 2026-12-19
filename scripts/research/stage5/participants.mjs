import { existsSync } from 'node:fs'
import { read, root } from './bridge.mjs'
import { mean } from './metrics.mjs'

// Participant sessions are observations, not generated scores. Keep free text out of public output.
export function participants(run, extra, rows) {
    const path=root+'/observations.json'
    if(!existsSync(path))return null
    const file=read(path)
    if(file.version!==1 || file.run!==run.id || !Array.isArray(file.sessions))throw Error('Wrong session file')
    const seen=new Set()
    const result=[]
    for(const s of file.sessions){
        const key=[s.alias,s.series,s.task,s.size,s.method].join('/')
        if(seen.has(key)||!/^[A-Za-z0-9_-]{2,24}$/.test(s.alias)|| !Number.isFinite(s.ms)||s.ms<0)
            throw Error('Duplicate or invalid observation')
        seen.add(key)
        const flag=x=>typeof x==='boolean', count=x=>Number.isInteger(x)&&x>=0
        if(s.series==='U' && ['gallery','refine','compare'].includes(s.task) && flag(s.success)&&count(s.errors)&&flag(s.understood)){
            result.push({series:'U',task:s.task,ms:s.ms,success:s.success,errors:s.errors,understood:s.understood})
        } else if (s.series==='C' && ['mmr','first','manual'].includes(s.method) && flag(s.accepted) && count(s.replacements)
            && extra.collections.some(c=>c.target===s.size && c.group===s.task && (s.method==='manual'||c.first.length>0))) {
            result.push({series:'C',task:s.task,size:s.size,method:s.method,ms:s.ms,accepted:s.accepted,replacements:s.replacements})
        } else if(s.series==='R' && flag(s.truthful) && rows.some(r=>r.series==='R'&&r.group===s.task&&r.method===s.method&&r.hits.some(h=>h.id===s.id))){
            result.push({series:'R',task:s.task,method:s.method,ms:s.ms,truthful:s.truthful})
        } else throw Error('Invalid observation')
    }
    return {sessions:result.length,participants:new Set(file.sessions.map(s=>s.alias)).size,
        metrics:Object.fromEntries(['success','errors','understood','accepted','replacements','truthful','ms'].map(k=>{
            const values=result.filter(r=>k in r).map(r=>Number(r[k]))
            return [k,{n:values.length,average:mean(values)}]
        }))}
}
