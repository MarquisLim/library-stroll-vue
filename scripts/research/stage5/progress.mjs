// Only aggregate counts leave the blinded review workspace. This command never writes.
import {assigned, disagreements, resolveLabels, session} from './labels.mjs'
import {digest, read, root} from './bridge.mjs'
import {existsSync} from 'node:fs'

const {all, run, records}=session('A')
const pilot=new Set(run.questions.filter(q=>q.sample==='pilot').map(q=>q.group))
const conflicts=new Set(disagreements(records.A,records.B))
const resolved=resolveLabels(records.A,records.B,records.J)
function progress(onlyPilot) {
    const included=new Set(all.filter(task=>!onlyPilot || task.kind==='lake' || pilot.has(task.group)).map(t=>t.key))
    const count=rows=>rows.filter(row=>included.has(row.key)).length
    const queues={}
    for(const role of ['A','B','J']) {
        const total=count(assigned(all,role,records.A,records.B))
        const done=count(records[role])
        queues[role]={total,done,remaining:total-done}
    }
    const graded=resolved.filter(row=>row.grade!=='unsure')
    return {queues,graded:count(graded),unsure:count(resolved)-count(graded),
        disagreements:[...conflicts].filter(key=>included.has(key)).length,
        pendingAdjudication:queues.J.remaining}
}
const aggregate=existsSync(root+'/aggregate.json')?read(root+'/aggregate.json'):null
console.log(JSON.stringify({run:run.id,pilot:progress(true),full:progress(false),
    aggregateMatchesLabels:aggregate?.id===run.id && aggregate.labelsHash===digest(records)},null,2))
