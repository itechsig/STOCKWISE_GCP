import { API_URL } from './env.ts'
import { apiAs, expect, signIn, test } from './fixtures.ts'

/** ERP → DMS → ERP: the DMS reads an order delivered by us, reports its steps, and the open order follows by itself. */
test('the DMS reports a delivery and the open Sales Order follows', async ({ page, playwright, request }) => {
  const errors: string[] = []
  page.on('pageerror', (e) => errors.push(e.message))
  const shot = (n: string) => (process.env.SHOT_DIR ? page.screenshot({ path: `${process.env.SHOT_DIR}/${n}.png` }) : null)
  const api = await apiAs(request, 'superadmin')
  const ok = async (r: { ok(): boolean; json(): Promise<{ data: never }>; text(): Promise<string> }) => { expect(r.ok(), r.ok() ? '' : await r.text()).toBeTruthy(); return (await r.json()) as { data: never; plain_key: string } }
  const item = ((await ok(await api.get('/items?per_page=1'))).data as { id: number; code: string }[])[0]
  const customer = (await ok(await api.post('/customers', { name: `PT DMS ${Date.now()}`, address: 'Jl. Kirim 1' }))).data as { id: number }
  await ok(await api.post('/sales-information', { kind: 'PRICE', customer_id: customer.id, item_id: item.id, title: 'Harga', price: 10000, unit: 'PCS', is_active: true }))
  const today = new Date().toLocaleDateString('en-CA')
  const so = (await ok(await api.post('/sales-orders', { customer_id: customer.id, order_date: today, delivery_method: 'DELIVERY', delivery_address: 'Jl. Kirim 1', billing_address: 'Jl. Kirim 1', contact_person: 'Budi', terms_conditions: 'x', ppn_rate: 11, lines: [{ item_id: item.id, qty: '1' }] }))).data as { id: number; number: string }
  await ok(await api.post(`/sales-orders/${so.id}/submit`, {}))
  await ok(await api.post(`/sales-orders/${so.id}/decide`, { action: 'APPROVE' }))

  const key = (await ok(await api.post('/integrations/quick', { name: `DMS ${Date.now()}`, scopes: ['sales_orders.read', 'deliveries.update'] }))).plain_key
  const dms = await playwright.request.newContext({ extraHTTPHeaders: { Authorization: `Bearer ${key}`, Accept: 'application/json' } })
  const seen = (await (await dms.get(`${API_URL}/api/v1/sales-orders?status=CONFIRMED,DONE`)).json()).data.find((o: { number: string }) => o.number === so.number)
  expect(seen).toMatchObject({ delivery_method: 'DELIVERY', status: 'CONFIRMED' })
  const tell = async (n: number, body: object) => {
    const r = await dms.post(`${API_URL}/api/v1/delivery-updates`, { headers: { 'Idempotency-Key': `${so.number}-${n}` }, data: { order_number: so.number, delivery_number: 'DMS-0001', ...body } })
    expect(r.status(), await r.text()).toBe(201)
  }

  await signIn(page, 'superadmin')
  await page.goto(`/sales-orders/${so.id}`)
  await expect(page.getByText(so.number).first()).toBeVisible()
  await expect(page.getByText('No report from the DMS yet.')).toBeVisible()
  await tell(1, { status: 'ASSIGNED', driver: 'Joko', vehicle: 'L 1234 AB' })
  await expect(page.getByText('L 1234 AB')).toBeVisible({ timeout: 20_000 }) // no reload
  await tell(2, { status: 'ON_THE_WAY' })
  await expect(page.getByText('On the way · Joko', { exact: true })).toBeVisible({ timeout: 20_000 })
  await shot('dt-way')
  await tell(3, { status: 'DELIVERED', received_by: 'Ibu Sinta', note: 'lengkap' })
  await expect(page.getByText('Delivered · lengkap')).toBeVisible({ timeout: 20_000 })
  await expect(page.getByText('Ibu Sinta')).toBeVisible()
  // the DMS's own word is shown instead of ours; with a connection to it, when it was last read
  let dmsState: object = { ok: true, checked_at: new Date().toISOString() }
  await page.route(`**/api/sales-orders/${so.id}`, async (r) => { const res = await r.fetch(); const json = await res.json(); json.data.dms = dmsState; await r.fulfill({ response: res, json }) })
  await tell(4, { status: 'DELIVERED', status_label: 'Selesai - POD diterima' })
  await expect(page.getByText('Selesai - POD diterima').first()).toBeVisible({ timeout: 20_000 })
  await expect(page.getByText(/^DMS · /)).toBeVisible()
  await page.getByText('Delivery tracking').scrollIntoViewIfNeeded()
  await shot('dt-desktop')
  dmsState = { ok: false, checked_at: null }
  await expect(page.getByText('DMS cannot be reached')).toBeVisible({ timeout: 20_000 })
  await page.setViewportSize({ width: 390, height: 844 })
  expect(await page.evaluate(() => document.documentElement.scrollWidth <= window.innerWidth)).toBe(true)
  await page.getByText('Delivery tracking').scrollIntoViewIfNeeded()
  await shot('dt-phone')
  await dms.dispose()
  expect(errors).toEqual([])
})
