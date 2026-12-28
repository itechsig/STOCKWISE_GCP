import { apiAs, expect, signIn, test } from './fixtures.ts'

/** As in Odoo: the button at the right end of a table header ticks the columns to show; kept after a reload. */
test('the columns of the sales tables can be picked', async ({ page, request }) => {
  const errors: string[] = []
  page.on('pageerror', (e) => errors.push(e.message))
  const shot = (n: string) => (process.env.SHOT_DIR ? page.screenshot({ path: `${process.env.SHOT_DIR}/${n}.png` }) : null)
  const api = await apiAs(request, 'superadmin')
  const name = `PT Kolom ${Date.now()}`
  const customer = (await (await api.post('/customers', { name, address: 'Jl. Tagih 1', locations: [{ name: 'KCP1', address: 'Jl. Tagih 1' }] })).json()).data as { id: number }
  const item = (await (await api.get('/items?per_page=1')).json()).data[0] as { id: number }
  await api.post('/sales-information', { kind: 'PRICE', customer_id: customer.id, item_id: item.id, title: 'Harga', price: 10000, unit: 'PCS', is_active: true })
  const made = await api.post('/sales-orders', { customer_id: customer.id, order_date: new Date().toLocaleDateString('en-CA'), delivery_method: 'DELIVERY', delivery_address: 'Jl. Tagih 1', billing_address: 'Jl. Tagih 1', contact_person: 'Budi', terms_conditions: 'x', ppn_rate: 11, lines: [{ line_type: 'SECT', description: 'Pekerjaan A' }, { item_id: item.id, qty: '2', note: 'Catatan 1' }, { item_id: item.id, qty: '1' }] })
  expect(made.ok(), await made.text()).toBeTruthy()
  const so = (await made.json()).data as { id: number }
  await signIn(page, 'superadmin')
  const box = page.getByRole('group', { name: 'Columns' })
  const open = () => page.getByRole('button', { name: 'Columns' }).click()

  await page.goto('/sales-orders')
  await expect(page.getByRole('columnheader', { name: 'Order date' })).toBeVisible()
  await open()
  await box.getByLabel('Order date').uncheck()
  await shot('cp-list')
  await page.reload()
  await expect(page.getByRole('columnheader', { name: 'Total' })).toBeVisible()
  await expect(page.getByRole('columnheader', { name: 'Order date' })).toHaveCount(0)

  await page.goto(`/sales-orders/${so.id}`)
  await open()
  await shot('cp-so')
  await box.getByLabel('Price').uncheck()
  await box.getByLabel('In stock').uncheck()
  await box.getByLabel('Qty').uncheck()
  await page.keyboard.press('Escape')
  await expect(page.getByRole('columnheader', { name: 'Price' })).toHaveCount(0)
  await expect(page.getByRole('columnheader', { name: 'Subtotal' })).toBeVisible()
  await expect(page.getByRole('columnheader', { name: 'Qty' })).toHaveCount(0)
  await open()
  await box.getByLabel('Subtotal').uncheck()
  await page.keyboard.press('Escape')
  await expect(page.getByRole('columnheader', { name: 'Subtotal' })).toHaveCount(0)
  await shot('cp-so-less')

  await page.goto(`/sales-orders/${so.id}/edit`)
  // an address that serves both is named after the field
  await expect(page.locator('#so-addr option:checked')).toHaveText('Delivery (KCP1): Jl. Tagih 1')
  await expect(page.locator('#so-bill option:checked')).toHaveText('Invoicing: Jl. Tagih 1')
  await open()
  await shot('cp-form')
  await expect(page.getByLabel('Notes 1', { exact: true })).toHaveValue('Catatan 1')
  await box.getByLabel('Note').uncheck()
  await box.getByLabel('Price').uncheck()
  await box.getByLabel('Unit').uncheck()
  await box.getByLabel('Subtotal').uncheck()
  await box.getByLabel('Quantity').uncheck()
  await expect(box.getByLabel('Item')).toBeDisabled()
  await page.keyboard.press('Escape')
  await expect(page.getByLabel('Quantity 1', { exact: true })).toHaveCount(0)
  await expect(page.getByLabel('Notes 1', { exact: true })).toHaveCount(0)
  // hidden is not lost: saved as it was
  await page.getByRole('button', { name: 'Save draft' }).click()
  await page.waitForURL(/sales-orders\/\d+$/)
  expect(((await (await api.get(`/sales-orders/${so.id}`)).json()).data.lines as { note: string | null; unit: string | null }[])[1]).toMatchObject({ note: 'Catatan 1', unit: expect.any(String) })
  await page.goto(`/sales-orders/${so.id}/edit`)
  await shot('cp-form-less')
  // an item without a quantity brings the column back, and it stays while typing
  await page.getByRole('button', { name: 'Add item' }).click()
  await page.locator('input[data-name]').last().fill('Barang baru')
  await page.getByLabel('Quantity 3', { exact: true }).pressSequentially('12')
  await expect(page.getByLabel('Quantity 3', { exact: true })).toHaveValue('12')
  // a new quotation: the choice is there before the first item
  await page.goto('/sales-quotations/new')
  await page.getByRole('button', { name: 'Kolom' }).click()
  const kolom = page.getByRole('group', { name: 'Kolom' })
  for (const c of ['Item', 'Catatan', 'Qty', 'Satuan', 'Harga', 'Disc %', 'Subtotal']) await expect(kolom.getByLabel(c)).toBeChecked()
  await shot('cp-sq-form')
  await page.setViewportSize({ width: 390, height: 844 })
  await page.goto(`/sales-orders/${so.id}`)
  await page.getByRole('button', { name: 'Columns' }).scrollIntoViewIfNeeded()
  await open()
  await shot('cp-phone')
  expect(errors).toEqual([])
})
