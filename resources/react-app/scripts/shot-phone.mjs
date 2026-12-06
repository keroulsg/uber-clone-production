import { chromium } from 'playwright'
const BASE = 'http://127.0.0.1:8131'
const pages = [['dashboard','/admin'],['rides','/admin/rides'],['drivers','/admin/drivers'],['riders','/admin/riders'],['safety','/admin/safety'],['women-children','/admin/women-mode'],['intercity','/admin/intercity'],['settings','/admin/settings'],['reports','/admin/reports']]
const browser = await chromium.launch({ executablePath: '/usr/bin/google-chrome', args: ['--no-sandbox'] })
const mk = () => browser.newContext({ viewport: { width: 390, height: 844 }, isMobile: true, hasTouch: true, deviceScaleFactor: 2 })
let ctx = await mk(); let page = await ctx.newPage(); page.setDefaultTimeout(25000)
await page.goto(BASE + '/', { waitUntil: 'load' }); await page.waitForTimeout(2000)
console.log('public-home', page.url(), await page.evaluate(() => [document.documentElement.scrollWidth, innerWidth]))
await page.screenshot({ path: '/downloads/shots/phone-public-home.png', fullPage: true })
await ctx.close()
ctx = await mk(); page = await ctx.newPage(); page.setDefaultTimeout(25000)
await page.goto(BASE + '/login', { waitUntil: 'load' })
await page.fill('input[type=email]', 'admin@test.com'); await page.fill('input[type=password]', 'password123')
await page.click('button[type=submit]'); await page.waitForURL('**/admin**').catch(() => {})
for (const [n, p] of pages) {
  await page.goto(BASE + p, { waitUntil: 'load' }); await page.waitForTimeout(2000)
  console.log(n, await page.evaluate(() => [document.documentElement.scrollWidth, innerWidth]))
  await page.screenshot({ path: `/downloads/shots/phone-${n}.png`, fullPage: true })
}
await browser.close()
