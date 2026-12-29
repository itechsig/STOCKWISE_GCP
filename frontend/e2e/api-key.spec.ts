import { API_URL } from './env.ts'
import { expect, signIn, test } from './fixtures.ts'

/** One step to an API key, and another system (a client outside the browser) reads with it. */
test('an API key in one step, used by another system', async ({ page, playwright }) => {
  await signIn(page, 'superadmin')
  await page.goto('/integrations')
  await page.getByRole('button', { name: 'Create API key' }).click()
  await page.getByLabel('For which system *').fill(`POS ${Date.now()}`)
  await expect(page.getByRole('button', { name: 'Create', exact: true })).toBeDisabled()
  await page.getByLabel('All of Master data').check()
  await page.getByRole('button', { name: /^Master data/ }).click()
  await page.getByRole('button', { name: 'Fields of Customers' }).click()
  await page.getByRole('group', { name: 'Customers fields' }).getByLabel('Phone').uncheck()
  await page.getByRole('button', { name: /^Purchasing/ }).click()
  await page.getByLabel('Purchase orders', { exact: true }).check()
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
  // the field that was unticked is not sent, and the order has no prices
  const docs = (await (await other.get(`${API_URL}/api/v1/openapi.json`)).json()).components.schemas
  expect(docs.customers.properties.phone).toBeUndefined()
  expect(docs.customers.properties.name).toBeDefined()
  expect(docs.purchase_orders.properties.total).toBeUndefined()
  await other.dispose()

  // the same choices under Access & keys; what was chosen is still there
  await page.getByRole('button', { name: 'Settings', exact: true }).click()
  await page.goto(`${page.url().split('?')[0]}?tab=access`)
  await page.getByRole('button', { name: /^Master data/ }).click()
  await page.getByRole('button', { name: 'Fields of Customers' }).click()
  await expect(page.getByRole('group', { name: 'Customers fields' }).getByLabel('Phone')).not.toBeChecked()
  await expect(page.getByRole('button', { name: 'Save access' })).toBeDisabled()
  if (process.env.SHOT_DIR) await page.screenshot({ path: `${process.env.SHOT_DIR}/q3.png`, fullPage: true })
  await page.setViewportSize({ width: 1366, height: 900 })
  await page.getByLabel('With prices').check()
  await page.getByLabel('Search data or field').fill('price')
  if (process.env.SHOT_DIR) await page.screenshot({ path: `${process.env.SHOT_DIR}/q4.png`, fullPage: true })
  await page.getByRole('button', { name: 'Save access' }).click()
  await expect(page.getByRole('button', { name: 'Save access' })).toBeDisabled()
})
