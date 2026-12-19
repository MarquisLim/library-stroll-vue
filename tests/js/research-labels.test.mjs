import test from 'node:test'
import assert from 'node:assert/strict'
import {pool,shuffle,merge,pack,assigned,resolveLabels} from '../../scripts/research/stage5/labels.mjs'
const run={seed:15,id:'test',checksum:'test',depth:20,questions:[{group:'one',ru:'Мост',required:'Виден мост'}]}
const works=[{id:1,revision:'r',media:'m'}]
const row={group:'one',lang:'ru',hits:works}
const tasks=pool(run,works,[row,row],[])
const answer={...tasks[0],alias:'rt',condition:'yes',grade:2,reason:''}
const load=(answers,old=[],props={})=>merge(run,tasks,'A',old,{...pack(run,'A',answers),...props})
test('blind pool is unique, seeded and stable across reimports',()=>{
    assert.equal(tasks.length,1)
    assert.deepEqual(shuffle([1,2,3,4],555),shuffle([1,2,3,4],555))
    const saved=load([answer])
    assert.deepEqual(load([answer],saved),saved)
    assert.equal(assigned(tasks,'B').length,1)
    assert.equal(resolveLabels(saved,[{...answer,grade:1}],[]).length,0)
})
test('rejects incorrect identity, impossible grades, changed versions and duplicates',()=>{
    for(const patch of [{id:12},{media:'bad'},{revision:'x'},{grade:3},{condition:'no'},{grade:'unsure'},{group:'other'}])
        assert.throws(()=>load([{...answer,...patch}]))
    assert.throws(()=>load([answer,answer]))
    assert.throws(()=>load([answer],[],{version:42}))
    assert.throws(()=>pool(run,works,[{...row,hits:[{...works[0],revision:'x'}]}],[]))
})
