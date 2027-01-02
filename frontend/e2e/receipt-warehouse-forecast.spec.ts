import { apiAs, expect, signIn, test } from './fixtures.ts'

const PNG = Buffer.from('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mNkYAAAAAYAAjCB0C8AAAAASUVORK5CYII=', 'base64')
const proof = { name: 'bukti.png', mimeType: 'image/png', buffer: PNG }

/** A Receipt into another warehouse than the item's own asks where to store it, by hand and from a PO. */
test('the receipt decides the warehouse and asks when the item is kept elsewhere', async ({ page, request }) => {
  const shot = (n: string) => (process.env.SHOT_DIR ? page.screenshot({ path: `${process.env.SHOT_DIR}/${n}.png` }) : null)
  const api = await apiAs(request, 'superadmin')
  const whs = (await (await api.get('/ri/warehouses')).json()).data as { id: number; code: string }[]
  const [home, other] = ['E2E-GU', 'E2E-G2'].map((c) => whs.find((w) => w.code === c)!.id)
  const sent: { url: string; body: Record<string, unknown> }[] = []
  page.on('request', (r) => { if (r.method() === 'POST' && /\/api\/ri(\/from-po)?$/.test(r.url())) sent.push({ url: r.url(), body: r.postDataJSON() }) })

  await signIn(page, 'superadmin')
  await page.goto('/ri')
  await page.getByRole('button', { name: /receipt/i }).first().click()
  const where = page.getByLabel('Into warehouse')
  await page.getByRole('tab', { name: /manual/i }).click()
  await page.getByPlaceholder('e.g. PUI.0019').fill('E2E.0002')
  await page.getByText('MUR E2E M10').first().click()
  await expect(where).toHaveValue(String(home)) // the item's own, filled in
  await where.selectOption(String(other))
  await page.getByLabel('Quantity').or(page.locator('input[type=number]')).first().fill('3')
  await page.locator('input[type=file]').last().setInputFiles(proof)
  await expect(page.getByAltText('Proof photo 1')).toBeVisible()
  await page.getByRole('button', { name: /^save/i }).last().click()
  const ask = page.getByRole('dialog').filter({ hasText: 'Store in which warehouse?' }).last()
  await expect(ask.getByRole('button', { name: 'Save Receipt' })).toBeDisabled() // nothing chosen for the user
  await shot('ri-ask')
  expect(sent).toHaveLength(0)
  await ask.getByRole('radio', { name: /E2E-G2/ }).click()
  await ask.getByRole('button', { name: 'Save Receipt' }).click()
  await expect(page.getByRole('heading', { name: 'Receipt Saved' })).toBeVisible({ timeout: 20_000 })
  expect(sent[0].body).toMatchObject({ warehouse_id: other, warehouse_checked: true })
  await page.getByRole('button', { name: 'Done' }).click()

  // from a PO (the PO itself is made up here; the server side is in RiSourceTest): only the item kept elsewhere is asked about
  const line = (id: number, deskripsi: string, warehouse_id: number | null) => ({ id, kode_barang: `X.${id}`, deskripsi, satuan: 'PCS', no_ppb: null, qty: 5, received: 0, remaining: 5, unit_price: null, item_id: id, warehouse_id, manage_sn: false, mode: 'FIXED', unit_ratio: 1, base_unit: 'PCS', stock_unit: 'PCS' })
  await page.route('**/api/ri/po-orders*', (r) => r.fulfill({ json: { data: [{ id: 1, number: 'PO/UJI/1', date: '2027-01-02', vendor: 'PT E2E', status: 'SENT', lines: [line(901, 'BARANG GUDANG SATU', home), line(902, 'BARANG TANPA GUDANG', null)] }] } }))
  await page.route('**/api/ri/from-po', (r) => r.fulfill({ status: 422, json: { message: 'uji', errors: { lines: ['uji'] } } }))
  await page.reload()
  await page.getByRole('button', { name: /receipt/i }).first().click()
  await page.getByText('PO/UJI/1').first().click()
  for (const n of ['BARANG GUDANG SATU', 'BARANG TANPA GUDANG']) {
    await page.getByLabel(`Received ${n}`).first().fill('5')
    const chooser = page.waitForEvent('filechooser')
    await page.getByRole('button', { name: `Proof photo ${n}` }).first().click()
    await (await chooser).setFiles(proof)
  }
  await page.waitForTimeout(800)
  const save = page.getByRole('button', { name: /^save/i }).last()
  await save.click()
  await expect(where).toHaveAttribute('aria-invalid', 'true') // one item has no warehouse yet
  await shot('ri-must-choose')
  await where.selectOption(String(other))
  await page.setViewportSize({ width: 390, height: 844 })
  await save.click()
  await expect(ask.getByRole('radio')).toHaveCount(2)
  await shot('ri-ask-phone')
  await ask.getByRole('radio', { name: /E2E-GU/ }).click()
  await ask.getByRole('button', { name: 'Save Receipt' }).click()
  await expect.poll(() => sent.length).toBe(2)
  expect(sent[1].body).toMatchObject({ warehouse_id: other, lines: [{ purchase_order_item_id: 901, warehouse_id: home }, { purchase_order_item_id: 902 }] })
  expect((sent[1].body.lines as object[])[1]).not.toHaveProperty('warehouse_id')
})

/** Draft PR: the forecast of each item, where it comes from, and the quantity filled up to what is short. */
test('a draft purchase request shows the forecast and covers what is short', async ({ page, request }) => {
  const shot = (n: string) => (process.env.SHOT_DIR ? page.screenshot({ path: `${process.env.SHOT_DIR}/${n}.png` }) : null)
  const api = await apiAs(request, 'superadmin')
  const item = (await (await api.get('/items/lookup?search=E2E.0005')).json()).data[0] as { id: number }
  const made = await api.post('/item-requests', { needed_date: '2027-12-31', divisi: 'HRD', lines: [{ item_id: item.id, deskripsi_barang: 'SARUNG TANGAN E2E', qty: 10, satuan: 'PCS' }] })
  expect(made.ok(), await made.text()).toBeTruthy()
  const ir = (await made.json()).data as { id: number; number: string; lines: { id: number; item_id: number | null }[] }
  if (!ir.lines[0].item_id) await api.post(`/item-requests/${ir.id}/process`, { lines: { [ir.lines[0].id]: { item_id: item.id } }, npbg: { pelanggan: 'HRD' } })
  const draft = await api.post('/ppb-drafts', { items: [{ item_id: item.id, qty: 4 }] })
  expect(draft.ok(), await draft.text()).toBeTruthy()

  await signIn(page, 'superadmin')
  await page.goto('/ppb/drafts')
  const qty = page.getByRole('textbox', { name: 'Qty SARUNG TANGAN E2E' }).first()
  await expect(qty).toBeVisible({ timeout: 20_000 })
  await shot('pr-draft')
  const forecast = page.getByRole('button', { name: /^Forecast -/ }).first()
  const short = Math.abs(Number((await forecast.textContent())!.replace('.', '')))
  expect(short).toBeGreaterThanOrEqual(10)
  expect(Number(await qty.inputValue())).toBe(short)
  await forecast.click()
  await expect(page.getByRole('dialog').getByText(ir.number)).toBeVisible({ timeout: 20_000 })
  await shot('pr-forecast')
  await page.keyboard.press('Escape')
  await page.setViewportSize({ width: 390, height: 844 })
  await page.waitForTimeout(500)
  await shot('pr-draft-phone')
  expect(await page.evaluate(() => document.documentElement.scrollWidth <= window.innerWidth)).toBe(true)
})
