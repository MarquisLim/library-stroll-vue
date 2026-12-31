import assert from 'node:assert/strict'
import test from 'node:test'
import {score,paired,tagScores,verification,quantile} from '../../scripts/research/stage5/metrics.mjs'
import {documents} from '../../scripts/research/stage5/dense.mjs'
import {summarizeSessions} from '../../scripts/research/stage5/participants.mjs'
test('DCG uses pooled grades and binary measures use grade two',()=>{
    const p=new Map([[1,1],[2,0],[3,2]])
    const r=score([1,2,3],p,3)
    assert.equal(r.dcg,1/Math.log2(2)+3/Math.log2(4))
    assert.ok(Math.abs(r.idcg-3.63093)<1e-6)
    assert.ok(Math.abs(r.ndcg-0.688529)<1e-6)
    assert.equal(r.hit,1);assert.equal(r.mrr,1/3);assert.equal(r.precision5,1/3)
    assert.equal(score([1,2,3],p,2).hit,0)
    assert.equal(score([],p).precision5,null)
    assert.equal(score([],p).ndcg,0)
    assert.throws(()=>score([1,1],p))
    assert.equal(score([1],new Map([[1,0]])).excluded,'zero_idcg')
    assert.equal(score([1],new Map([[1,null]])).excluded,'incomplete')
    assert.equal(score([1],new Map([[1,'unsure']])).excluded,'incomplete')
})
test('pair by query before combining languages, reject changed revisions and bootstrap by group',()=>{
    const rows=Array.from({length:10},(_,group)=>['ru','en'].flatMap(lang=>['M0','M3'].map(method=>
        ({group,lang,method,checksum:'abc',ndcg:method==='M0'?0:group/10})))).flat()
    const result=paired(rows,['ru','en'])
    assert.equal(result.groups,10);assert.equal(result.pairs.length,20)
    assert.equal(result.delta,.45)
    assert.deepEqual(result.interval,paired(rows,['ru','en']).interval)
    rows[0].checksum='changed'
    const second=paired(rows,['ru','en'])
    assert.equal(second.groups,9);assert.equal(second.interval,null);assert.equal(second.excluded[0].reason,'incompatible')
})
test('evidence coverage, nearest rank and empty reference sets',()=>{
    assert.equal(quantile([2,3,4,1],.5),2)
    assert.equal(quantile([],.95),null)
    assert.equal(verification([{state:'supported',grade:null}]).falseRate,null)
    assert.equal(verification([{state:'supported',grade:1},{state:'unknown',grade:2}]).falseRate,1)
    assert.deepEqual(tagScores([{predicted:[],reference:[]}]),{micro:null,macro:null,count:0})
    assert.equal(tagScores([{predicted:['Ёж','еж'],reference:['Еж']}]).micro,1)
})
test('only M3 reads the Vision fields, tied text features are deterministic',()=>{
    const make=summary=>documents([{base:{title:'Beta Alpha',tags:[]},vision:{summary}}],1200)[0]
    assert.deepEqual(make('secret').slice(0,3),make('other').slice(0,3))
    assert.ok(make('secret')[2].endsWith('alpha\nbeta'))
    assert.ok(make('secret')[3].includes('secret'))
})
test('participant timings stay separate and aliases do not reach aggregates',()=>{
    const session={alias:'reviewerA',series:'U',task:'gallery',ms:100,success:true,errors:0,understood:true}
    const summary=sessions=>summarizeSessions({version:1,run:'fixture',sessions},{id:'fixture'}, {}, [])
    const result=summary([session,{...session,alias:'reviewerB',ms:300,success:false},{...session,task:'compare',ms:900}])
    assert.equal(result.participants,2)
    assert.equal(result.scenarios[0].metrics.success.average,.5)
    assert.equal(result.scenarios[0].p95,300)
    assert.equal(result.scenarios[1].p50,900)
    assert.ok(!JSON.stringify(result).includes('reviewer'))
    assert.throws(()=>summary([session,{...session,method:'extra'}]))
    assert.throws(()=>summary([{...session,alias:undefined}]))
})
