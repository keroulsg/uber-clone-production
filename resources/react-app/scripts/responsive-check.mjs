/**
 * Layout check for the admin panel across laptop, tablet and phone widths.
 *
 * Run it against a local build:
 *   npm run build && php artisan serve --port=8000   (from the repo root)
 *   ADMIN_EMAIL=admin@test.com ADMIN_PASSWORD=password123 node scripts/responsive-check.mjs
 *
 * It fails when a page is wider than the screen, which is what makes an admin panel
 * unusable on a phone: the whole page scrolls sideways instead of a single table.
 * Tables are allowed to scroll inside their card; that is the intended behaviour.
 */
import { chromium } from 'playwright'

const BASE = process.env.BASE_URL || 'http://127.0.0.1:8000'
const EMAIL = process.env.ADMIN_EMAIL || 'admin@test.com'
const PASSWORD = process.env.ADMIN_PASSWORD || 'password123'

const widths = [
  ['laptop', 1440, 900],
  ['tablet-landscape', 1024, 768],
  ['tablet-portrait', 820, 1180],
  ['phone', 390, 844],
]

const pages = [
  '/admin',
  '/admin/drivers',
  '/admin/drivers/2',
  '/admin/rides',
  '/admin/vehicles',
  '/admin/intercity',
  '/admin/support',
  '/admin/settings',
  '/admin/women-mode',
  '/admin/safety',
]

const browser = await chromium.launch(process.env.CHROME_PATH ? { executablePath: process.env.CHROME_PATH, args: ['--no-sandbox'] } : {})
let failures = 0

for (const [name, width, height] of widths) {
  const ctx = await browser.newContext({
    viewport: { width, height },
    isMobile: width < 500,
    hasTouch: width < 900,
  })
  const page = await ctx.newPage()
  page.setDefaultTimeout(20000)

  await page.goto(`${BASE}/login`, { waitUntil: 'load' })
  await page.fill('input[type=email]', EMAIL)
  await page.fill('input[type=password]', PASSWORD)
  await page.click('button[type=submit]')
  await page.waitForURL('**/admin**').catch(() => {})

  for (const path of pages) {
    await page.goto(BASE + path, { waitUntil: 'load' })
    await page.waitForTimeout(700)
    const { innerW, scrollW } = await page.evaluate(() => ({
      innerW: window.innerWidth,
      scrollW: document.documentElement.scrollWidth,
    }))
    const ok = scrollW <= innerW + 1
    if (!ok) failures++
    console.log(`${ok ? 'ok  ' : 'FAIL'} ${name.padEnd(17)} ${path.padEnd(22)} viewport ${innerW} page ${scrollW}`)
  }

  await ctx.close()
}

await browser.close()
console.log(failures === 0 ? '\nAll pages fit their screen.' : `\n${failures} page(s) wider than the screen.`)
process.exit(failures === 0 ? 0 : 1)
