import { API_URL } from './env.ts'
import { expect, signIn, test } from './fixtures.ts'

/** One step to an API key, and another system (a client outside the browser) reads with it. */
test('an API key in one step, used by another system', async ({ page, playwright }) => {
  await signIn(page, 'superadmin')
  await page.goto('/integrations')
  await page.getByRole('button', { name: 'Create API key' }).click()
  await page.getByLabel('For which system *').fill(`POS ${Date.now()}`)
  if (process.env.SHOT_DIR) await page.screenshot({ path: `${process.env.SHOT_DIR}/q1.png` })
  await page.getByRole('button', { name: 'Create', exact: true }).click()
  const key = (await page.getByText(/^swk_/).textContent())!
  await page.getByRole('button', { name: 'Test', exact: true }).click()
  await expect(page.getByRole('status').filter({ hasText: 'It works' })).toBeVisible()
  if (process.env.SHOT_DIR) await page.screenshot({ path: `${process.env.SHOT_DIR}/q2.png` })
  await page.setViewportSize({ width: 390, height: 844 })
  expect(await page.evaluate(() => document.documentElement.scrollWidth <= window.innerWidth)).toBe(true)

  const other = await playwright.request.newContext({ extraHTTPHeaders: { Authorization: `Bearer ${key}` } })
  const items = await other.get(`${API_URL}/api/v1/items`)
  expect(items.status()).toBe(200)
  expect((await items.json()).data.length).toBeGreaterThan(0)
  expect((await other.get(`${API_URL}/api/v1/sales-orders`)).status()).toBe(403)
  await other.dispose()
})
