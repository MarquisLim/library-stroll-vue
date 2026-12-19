// Optional browser regression. Use only a local fixture with at least 45 public works.
const { chromium } = require('playwright-core')
const assert = require('node:assert/strict')

async function run(browser, url, action) {
    const page = await browser.newPage({ viewport: { width: 1440, height: 900 } })
    try {
        if (action === 'fonts' || action === 'focus') {
            await page.addInitScript(() => {
                Object.defineProperty(document.fonts, 'ready', {
                    value: new Promise(resolve => { window.finishFonts = resolve }),
                })
            })
        }
        await page.goto(url.href)
        const cards = page.locator('[data-work]')
        for (const count of [20, 40]) {
            await cards.nth(count - 1).waitFor()
            await page.evaluate(() => scrollTo(0, document.body.scrollHeight))
            await cards.nth(count).waitFor()
        }
        const link = cards.nth(44)
        await link.evaluate(el => el.scrollIntoView({ block: 'center', behavior: 'instant' }))
        const id = await link.getAttribute('data-work')
        const offset = (await link.boundingBox()).y
        await link.click()
        await page.waitForURL('**/artworks/*')

        let release, held
        const hold = new Promise(resolve => { release = resolve })
        const third = new Promise(resolve => { held = resolve })
        let failed = false
        await page.route('**/gallery/load-more**', async route => {
            if (new URL(route.request().url()).searchParams.get('page') === '3') {
                if (action === 'retry' && !failed) {
                    failed = true
                    await route.abort()
                    return
                }
                held()
                await hold
            }
            await route.continue().catch(() => {}) // An explicit scroll can abort the request.
        })
        await page.goBack({ waitUntil: 'domcontentloaded' })
        if (action === 'retry') await page.locator('[data-gallery-retry]').click()
        await Promise.race([third, page.waitForTimeout(8000).then(() => { throw Error('Third page was not requested') })])
        if (action === 'wheel') await page.mouse.wheel(0, -300)
        else release()
        if (action === 'fonts' || action === 'focus') {
            await link.waitFor()
            if (action === 'fonts') await page.keyboard.press('PageDown')
            else await page.locator('main input:visible').first().focus()
        }
        if (action === 'retry' || action === 'back') {
            await page.waitForFunction(id => document.activeElement.dataset.work === id, id)
            assert(Math.abs((await link.boundingBox()).y - offset) < 6)
        } else {
            await page.waitForTimeout(450)
            const position = await page.evaluate(() => scrollY)
            release()
            await page.evaluate(() => window.finishFonts?.())
            await page.waitForTimeout(750)
            assert(Math.abs(position - await page.evaluate(() => scrollY)) < 5)
            assert.equal(await page.evaluate(() => document.activeElement.dataset.work), undefined)
            if (action === 'focus') assert(await page.evaluate(() => document.activeElement.matches('input')))
        }
        console.log('OK', action)
    } finally {
        await page.close()
    }
}

async function main() {
    const url = new URL(process.argv[2])
    assert(['localhost', '127.0.0.1'].includes(url.hostname) && url.pathname === '/gallery')
    const browser = await chromium.launch({ channel: process.env.BROWSER_CHANNEL || 'msedge' })
    try {
        for (const action of ['back', 'wheel', 'fonts', 'focus', 'retry']) await run(browser, url, action)
    } finally {
        await browser.close()
    }
}

main().catch(error => { console.error(error); process.exitCode = 1 })
