export const mean = xs => xs.length ? xs.reduce((a,b)=>a+b,0)/xs.length : null
export function quantile(values,p) {
    const a=values.filter(Number.isFinite).sort((x,y)=>x-y)
    return a.length ? a[Math.max(0,Math.ceil(p*a.length)-1)] : null
}
export function dcg(grades,k=10) {
    if(grades.some(g=>![0,1,2].includes(g)))throw Error('Missing grade')
    return grades.slice(0,k).reduce((sum,g,i)=>sum+(2**g-1)/Math.log2(i+2),0)
}
export function score(ids,pool,k=10) {
    if (new Set(ids).size!==ids.length) throw Error('Duplicate result')
    if (ids.some(id=>!pool.has(id)) || [...pool.values()].some(g=>![0,1,2].includes(g))) return {excluded:'incomplete'}
    const ideal=[...pool.values()].sort((a,b)=>b-a)
    const grades=ids.map(id=>pool.get(id)), total=ideal.filter(g=>g===2).length
    const count=n=>grades.slice(0,n).filter(g=>g===2).length
    const idcg=dcg(ideal,k), actual=dcg(grades,k)
    const rank=grades.indexOf(2)+1
    return {dcg:actual,idcg,ndcg:idcg?actual/idcg:null,excluded:idcg?null:'zero_idcg',
        hit:Number(count(k)>0),mrr:rank?1/rank:0,recall10:total?count(10)/total:null,
        recall20:total?count(20)/total:null,precision5:grades.length?count(5)/Math.min(grades.length,5):null}
}
export function paired(results,langs,seed=5122026,repeats=10000,min=10) {
    const groups=[...new Set(results.map(r=>r.group))]
    const pairs=[], excluded=[], means=[]
    for(const group of groups) {
        const diffs=[]
        for (const lang of langs) {
            const values=results.filter(r=>r.group===group&&r.lang===lang)
            const [a,b]=['M0','M3'].map(m=>values.find(r=>r.method===m))
            const problem=(!a||!b)?'missing':a.checksum!==b.checksum?'incompatible':
                a.excluded || b.excluded || (!Number.isFinite(a.ndcg)||!Number.isFinite(b.ndcg)?'incomplete':null)
            if(problem){excluded.push({group,lang,reason:problem});continue}
            const delta=b.ndcg-a.ndcg
            pairs.push({group,lang,delta});diffs.push(delta)
        }
        if(diffs.length===langs.length)means.push(mean(diffs))
    }
    let interval=null
    if(means.length>=min) {
        const random=()=>((seed=(Math.imul(seed,1664525)+1013904223)>>>0)/2**32)
        const samples=Array.from({length:repeats},()=>mean(means.map(()=>means[Math.floor(random()*means.length)])))
        interval=[quantile(samples,.025),quantile(samples,.975)]
    }
    return {pairs,excluded,groups:means.length,omittedGroups:groups.length-means.length,delta:mean(means),interval,
        better:means.filter(x=>x>0).length,worse:means.filter(x=>x<0).length,equal:means.filter(x=>x===0).length}
}
export function verification(rows) {
    const known=rows.filter(r=>[0,1,2].includes(r.grade))
    const checked=known.filter(r=>r.state==='supported')
    const falsePositive=checked.filter(r=>r.grade!==2).length
    return {n:rows.length,reviewed:known.length,coverage:rows.length?known.length/rows.length:null,
        unknown:rows.filter(r=>!['supported','contradicted','irrelevant'].includes(r.state)).length,
        confirmed:rows.filter(r=>r.state==='supported').length,reviewedConfirmed:checked.length,
        correct:checked.length?checked.length-falsePositive:null,falsePositive:checked.length?falsePositive:null,
        falseRate:checked.length?falsePositive/checked.length:null,
        missed:known.length?known.filter(r=>r.grade===2&&r.state!=='supported').length:null}
}
export function tagScores(rows) {
    const set=xs=>new Set(xs.map(s=>s.normalize('NFKC').trim().toLowerCase().replaceAll('ё','е').replace(/\s+/g,' ')).filter(Boolean))
    let n=0,d=0
    const values=[]
    for(const {predicted,reference} of rows) {
        if(!Array.isArray(reference)) continue
        const a=set(predicted), b=set(reference), size=a.size+b.size
        if(!size)continue
        const tp=[...a].filter(x=>b.has(x)).length
        values.push(2*tp/size);n+=2*tp;d+=size
    }
    return {micro:d?n/d:null,macro:mean(values),count:values.length}
}
