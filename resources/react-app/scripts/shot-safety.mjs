import { chromium } from 'playwright'
const BASE = 'http://127.0.0.1:8127'
const browser = await chromium.launch({ executablePath: '/usr/bin/google-chrome', args: ['--no-sandbox'] })
for (const [name, w, h] of [['desktop', 1440, 1000], ['phone', 390, 900]]) {
  const ctx = await browser.newContext({ viewport: { width: w, height: h }, isMobile: w < 500, hasTouch: w < 900 })
  const page = await ctx.newPage()
  page.setDefaultTimeout(25000)
  await page.goto(`${BASE}/login`, { waitUntil: 'load' })
  await page.fill('input[type=email]', 'admin@test.com')
  await page.fill('input[type=password]', 'password123')
  await page.click('button[type=submit]')
  await page.waitForURL('**/admin**').catch(() => {})
  await page.goto(`${BASE}/admin/safety`, { waitUntil: 'load' })
  await page.waitForTimeout(1500)
  const imgs = await page.$$eval('img', (n) => n.map((i) => ({ src: i.src.slice(0, 60), w: i.naturalWidth })))
  console.log(name, 'images:', JSON.stringify(imgs))
  await page.screenshot({ path: `/downloads/shots/safety-${name}.png`, fullPage: name === 'desktop' })
  await ctx.close()
}
await browser.close()
