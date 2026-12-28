import { apiAs, expect, signIn, test } from './fixtures.ts'

/** The transaction date is on every form: today by default, an earlier day may be typed, never a later one. */
test('transactions carry the date that is typed', async ({ page, request }) => {
  test.setTimeout(150_000)
  const shot = async (n: string) => { if (process.env.SHOT_DIR) { await page.waitForTimeout(900); await page.screenshot({ path: `${process.env.SHOT_DIR}/td-${n}.png` }) } }
  const day = (ago: number) => { const d = new Date(); d.setDate(d.getDate() - ago); return d.toLocaleDateString('en-CA') }
  const text = (ago: number) => { const d = new Date(); d.setDate(d.getDate() - ago); return d.toLocaleDateString('en-GB', { day: 'numeric', month: 'short', year: 'numeric' }) }
  const api = await apiAs(request, 'superadmin')
  await signIn(page, 'superadmin')

  await page.goto('/item-requests')
  await page.getByRole('button', { name: 'Create Request' }).click()
  const date = page.locator('#new-request-date')
  await expect(date).toHaveValue(day(0))
  await shot('request')
  await page.getByLabel('Item name 1').fill('baut e2e')
  await page.getByLabel('Quantity 1').fill('2')
  await page.getByLabel('Unit 1', { exact: true }).fill('PCS')
  await page.locator('#new-date').fill('2099-12-31')
  await date.fill(day(-1))
  await page.getByRole('button', { name: 'Send request' }).click()
  await expect(date).toBeFocused()
  await date.fill(day(2))
  await page.getByRole('button', { name: 'Send request' }).click()
  await page.waitForURL(/item-requests\/\d+/)
  await expect(page.getByText(text(2)).first()).toBeVisible()
  await shot('request-detail')

  // handed over: the day it really happened
  const id = Number(page.url().match(/(\d+)$/)![1])
  const items = (await (await api.get('/items?per_page=1')).json()).data as { id: number }[]
  const lines = (await (await api.get(`/item-requests/${id}`)).json()).data.lines as { id: number }[]
  await api.post(`/item-requests/${id}/process`, { lines: { [lines[0].id]: { item_id: items[0].id } }, npbg: { pelanggan: 'Uji' } })
  for (let i = 0; i < 2; i++) await api.post(`/item-requests/${id}/approval`, { action: 'APPROVE' })
  await page.goto(`/item-requests/${id}`)
  await page.getByRole('button', { name: 'Handover' }).click()
  await expect(page.locator('#handover-date')).toHaveValue(day(0))
  await shot('handover')

  await page.goto('/mrp/orders')
  await page.getByRole('button', { name: 'New MO' }).click()
  await expect(page.locator('#mo-date')).toHaveValue(day(0))
  await shot('mo')
  await page.goto('/disassembly/orders')
  await page.getByRole('button', { name: 'New Disassembly' }).click()
  await expect(page.locator('#dsa-date')).toHaveValue(day(0))
  await shot('dsa')
  await page.setViewportSize({ width: 390, height: 844 })
  await page.goto('/item-requests')
  await page.getByRole('button', { name: 'Create Request' }).click()
  await expect(date).toBeVisible()
  await shot('request-phone')
})
