// Run against a downloaded, standalone HTML publication. No server or user session required.
import {createRequire} from 'node:module'
import {pathToFileURL} from 'node:url'
import {mkdirSync, readFileSync} from 'node:fs'
import {join} from 'node:path'
import assert from 'node:assert/strict'

const {chromium}=createRequire(import.meta.url)('playwright-core')
const [, , file, output]=process.argv
const url=pathToFileURL(file).href
const browser=await chromium.launch({executablePath:process.env.RESEARCH_BROWSER})
try {
    mkdirSync(output,{recursive:true})
    const context=await browser.newContext({offline:true})
    const page=await context.newPage()
    const errors=[]
    page.on('pageerror',e=>errors.push(e.message))
    page.on('request',r=>{if (r.url()!==url) errors.push(r.url())})
    page.setDefaultTimeout(4000)
    await page.goto(url)
    const tab=key=>page.click('[data-tab="'+key+'"]')
    const check=async()=>{
        const problems=await page.evaluate(()=>{
            const bad=[]
            if(document.documentElement.scrollWidth>innerWidth) bad.push('overflow')
            for (const group of document.querySelectorAll('.actions,nav,.heading,#filters,.bar,.intro,.columns,.choices')) {
                const boxes=[...group.children].map(n=>n.getBoundingClientRect()).filter(r=>r.width)
                boxes.forEach((a,i)=>{
                    if(a.left<0||a.right>innerWidth+1) bad.push(group.className+' bounds')
                    if(boxes.slice(i+1).some(b=>Math.min(a.right,b.right)-Math.max(a.left,b.left)>1&&Math.min(a.bottom,b.bottom)-Math.max(a.top,b.top)>1))
                        bad.push(group.className+' overlap')
                })
            }
            return bad
        })
        assert.deepEqual([...problems,...errors],[])
    }
    await page.keyboard.press('Tab')
    assert.equal(await page.evaluate(()=>document.activeElement.id),'theme')
    await page.keyboard.press('Enter')
    assert(await page.locator('html.dark').count())
    await page.keyboard.press('Enter')
    for(const [width,height] of [[1366,768],[1920,1080],[390,844],[320,640]]) {
        await page.setViewportSize({width,height})
        for (const theme of ['light','dark']) {
            for (const key of ['search','time','meta','collections']) {
                await tab(key)
                await check()
                if(key==='time'||key==='search') await page.selectOption('#run','stage4')
                if(key==='time') assert.match(await page.innerText('#panel'),/311,04/)
                if(key==='search') assert.match(await page.innerText('#panel'),/29 из 120 → 120 из 120/)
                if (key==='meta') await page.selectOption('#sample','pilot')
                await page.click('#present')
                assert.equal(await page.isVisible('#filters'),false)
                await check()
                if (theme==='light'&&width===1366) {
                    await page.evaluate(()=>scrollTo(0,0))
                    await page.screenshot({path:join(output,key+'.png'),fullPage:true})
                }
                await page.keyboard.press('Escape')
                assert(await page.isVisible('#filters'))
                if(key==='time'||key==='search') await page.selectOption('#run','ls5')
                if(key!=='collections'){
                    await page.selectOption('#lang','en')
                    await page.selectOption('#sample','extension')
                    await page.selectOption('#method','M3')
                    if (key!=='time') {
                        await page.selectOption('.choices label:last-child select','M3')
                        assert.equal(await page.locator('.column').count(),2)
                    }
                } else await page.selectOption('#method','mmr')
                await check()
            }
            await page.click('#theme')
        }
        console.log(width,height,'OK')
    }
    await page.emulateMedia({media:'print'})
    assert.equal(await page.isVisible('nav'),false)
    await page.emulateMedia({media:'screen'})
    const source=readFileSync(file,'utf8')
    const mismatch=source.replace(/"checksum":"[a-f0-9]{64}"/,'"checksum":"incompatible"')
    await page.reload()
    await page.setContent(mismatch)
    await tab('meta')
    await page.selectOption('#sample','pilot')
    assert.match(await page.innerText('#panel'),/Разность отключена/)
    assert.deepEqual(errors,[])
    console.log('Offline, keyboard, print and incompatible snapshot checks passed')
} finally {
    await browser.close()
}
