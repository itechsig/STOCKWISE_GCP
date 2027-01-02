import { API_URL } from './env.ts'
import { apiAs, expect, signIn, test } from './fixtures.ts'

const PNG = Buffer.from('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mNkYAAAAAYAAjCB0C8AAAAASUVORK5CYII=', 'base64')

/** The field warehouse: Ready Order (photo optional) before the approvals, then Pickup; the Sales Order and the DMS see both. */
test('goods of a sales order are checked before the approvals and picked up after them', async ({ page, playwright, request }) => {
  test.setTimeout(150_000)
  const errors: string[] = []
  page.on('pageerror', (e) => errors.push(e.message))
  const shot = (n: string) => (process.env.SHOT_DIR ? page.screenshot({ path: `${process.env.SHOT_DIR}/${n}.png` }) : null)
  const api = await apiAs(request, 'superadmin')
  const ok = async (r: { ok(): boolean; json(): Promise<{ data: never }>; text(): Promise<string> }) => { expect(r.ok(), r.ok() ? '' : await r.text()).toBeTruthy(); return (await r.json()) as { data: never; plain_key: string } }
  const item = ((await ok(await api.get('/items?per_page=1'))).data as { id: number }[])[0]
  const customer = (await ok(await api.post('/customers', { name: `PT SIAP ${Date.now()}`, address: 'Jl. Kirim 1' }))).data as { id: number }
  await ok(await api.post('/sales-information', { kind: 'PRICE', customer_id: customer.id, item_id: item.id, title: 'Harga', price: 10000, unit: 'PCS', is_active: true }))
  const so = (await ok(await api.post('/sales-orders', { customer_id: customer.id, order_date: new Date().toLocaleDateString('en-CA'), delivery_method: 'DELIVERY', delivery_address: 'Jl. Kirim 1', billing_address: 'Jl. Kirim 1', contact_person: 'Budi', terms_conditions: 'x', ppn_rate: 11, lines: [{ item_id: item.id, qty: '1' }] }))).data as { id: number; number: string }
  await ok(await api.post(`/sales-orders/${so.id}/submit`, {}))
  await ok(await api.post(`/sales-orders/${so.id}/decide`, { action: 'APPROVE' }))
  const ir = ((await ok(await api.get(`/sales-orders/${so.id}`))).data as { requests: { id: number }[] }).requests[0].id
  const lines = ((await ok(await api.get(`/item-requests/${ir}`))).data as { lines: { id: number; item_id: number }[] }).lines
  await ok(await api.post(`/item-requests/${ir}/process`, { lines: { [lines[0].id]: { item_id: item.id } } }))
  const key = (await ok(await api.post('/integrations/quick', { name: `DMS ${Date.now()}`, scopes: ['sales_orders.read'] }))).plain_key
  const dms = await playwright.request.newContext({ extraHTTPHeaders: { Authorization: `Bearer ${key}`, Accept: 'application/json' } })
  const pickup = async () => (await (await dms.get(`${API_URL}/api/v1/sales-orders?number=${encodeURIComponent(so.number)}`)).json()).data[0].pickups?.[0]

  await signIn(page, 'superadmin')
  await page.goto(`/item-requests/${ir}`)
  await page.getByRole('button', { name: 'Ready Order' }).click()
  await expect(page.getByText(/^Check .* first\.$/)).toBeVisible() // nothing ticked yet
  await page.getByRole('checkbox').first().check()
  await page.locator('input[type=file]').first().setInputFiles({ name: 'siap.png', mimeType: 'image/png', buffer: PNG })
  await expect(page.getByRole('img', { name: 'Goods of the order' })).toBeVisible()
  await shot('rs-dialog')
  await page.getByRole('button', { name: 'Ready Order' }).click()
  await expect(page.getByText(/Ready Order · /).first()).toBeVisible({ timeout: 20_000 })
  await shot('rs-approval')
  expect(await pickup()).toBeUndefined()
  for (let i = 0; i < 2; i++) await ok(await api.post(`/item-requests/${ir}/approval`, { action: 'APPROVE' }))
  await page.reload()
  const dialog = page.getByRole('dialog')
  await expect(page.getByRole('button', { name: 'Pickup' })).toBeVisible({ timeout: 20_000 })
  await expect(page.getByRole('img', { name: 'Ready Order #1' })).toBeVisible({ timeout: 20_000 })
  await shot('rs-request')
  expect(await pickup()).toMatchObject({ status: 'READY', taken_by: null, ready_at: expect.any(String), pickup_photo_url: null })
  // the other system reads the status of the order and fetches the photo with its key; without a key it gets nothing
  const order = async () => (await (await dms.get(`${API_URL}/api/v1/sales-orders?number=${encodeURIComponent(so.number)}`)).json()).data[0]
  const photo = async (k: 'ready_photo_url' | 'pickup_photo_url') => {
    const url = `${API_URL}${new URL((await pickup())[k]).pathname}`
    const r = await dms.get(url)
    expect(r.status()).toBe(200)
    expect(r.headers()['content-type']).toMatch(/^image\//)
    expect((await request.get(url)).status()).toBe(401)
  }
  expect((await order()).progress).toBe('READY_FOR_PICKUP')
  await photo('ready_photo_url')

  await page.goto(`/sales-orders/${so.id}`)
  await expect(page.getByText('Ready Order (Inventory, done)').first()).toBeAttached({ timeout: 20_000 })
  await expect(page.getByRole('button', { name: 'Photo', exact: true })).toBeVisible()
  await expect(page.getByRole('button', { name: /^Connections:/ })).toContainText('onnected')
  await shot('rs-order')

  await page.setViewportSize({ width: 390, height: 844 })
  await page.goto(`/item-requests/${ir}`)
  await page.getByRole('button', { name: 'Pickup' }).click()
  await dialog.locator('input[type=file]').setInputFiles({ name: 'ambil.png', mimeType: 'image/png', buffer: PNG })
  await dialog.getByLabel('Taken by').fill('Joko (driver)')
  const pad = dialog.locator('canvas')
  await pad.scrollIntoViewIfNeeded()
  const b = (await pad.boundingBox())!
  await page.mouse.move(b.x + 30, b.y + 30)
  await page.mouse.down()
  await page.mouse.move(b.x + 120, b.y + 60, { steps: 6 })
  await page.mouse.up()
  await shot('rs-pickup')
  await dialog.getByRole('button', { name: 'Picked up' }).click()
  await expect(page.getByText('Picked up', { exact: true })).toBeVisible({ timeout: 20_000 })
  expect(await pickup()).toMatchObject({ status: 'HANDED_OVER', taken_by: 'Joko (driver)' })
  expect((await order()).progress).toBe('PICKED_UP')
  await photo('pickup_photo_url')
  await page.goto(`/sales-orders/${so.id}`)
  await expect(page.getByText(/taken by Joko/)).toBeVisible({ timeout: 20_000 })
  expect(await page.evaluate(() => document.documentElement.scrollWidth <= window.innerWidth)).toBe(true)
  await page.getByText(/taken by Joko/).scrollIntoViewIfNeeded()
  await shot('rs-order-phone')

  // the SD of this shipment: made by itself, no prices, printed from its icons
  await page.setViewportSize({ width: 1440, height: 900 })
  await page.goto((await page.getByRole('link', { name: /^SD\// }).first().getAttribute('href'))!)
  await expect(page.getByRole('heading', { name: /^SD\// })).toBeVisible({ timeout: 20_000 })
  await expect(page.getByText('Joko (driver)').first()).toBeVisible({ timeout: 20_000 })
  await expect(page.getByText(/Rp|10\.000/)).toHaveCount(0)
  await shot('sd-page')
  await page.getByRole('button', { name: /preview/i }).first().click()
  await expect(page.getByRole('dialog')).toBeVisible({ timeout: 20_000 })
  await page.waitForTimeout(1500)
  await shot('sd-print')
  await page.keyboard.press('Escape')
  await page.setViewportSize({ width: 390, height: 844 })
  await shot('sd-page-phone')
  expect(await page.evaluate(() => document.documentElement.scrollWidth <= window.innerWidth)).toBe(true)
  await page.goto('/sales-deliveries')
  await expect(page.getByText(/^SD\//).first()).toBeVisible({ timeout: 20_000 })
  await shot('sd-list-phone')
  await page.setViewportSize({ width: 1440, height: 900 })
  await shot('sd-list')
  await dms.dispose()
  expect(errors).toEqual([])
})
