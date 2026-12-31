import { apiAs, expect, signIn, test } from './fixtures.ts'

/** Customer → quotation → Direktur → customer accepts → order, through the forms: addresses, terms, quantities and prices arrive. */
test('a customer from the master to a sales order', async ({ page, request }) => {
  test.setTimeout(150_000)
  const errors: string[] = []
  page.on('pageerror', (e) => errors.push(e.message))
  const shot = async (name: string) => { if (process.env.SHOT_DIR) await page.screenshot({ path: `${process.env.SHOT_DIR}/${name}.png`, fullPage: true }) }
  const name = `PT SALES ${Date.now().toString(36).toUpperCase()}`
  await signIn(page, 'superadmin')
  const api = await apiAs(request, 'superadmin')

  // Master Payment Terms: the ten of the start, one added
  await page.goto('/payment-terms')
  await expect(page.getByRole('cell', { name: '30% Now, Balance 60 Days' })).toBeVisible()
  await page.getByRole('button', { name: 'New Payment Term' }).click()
  await page.locator('#pt-name').fill('60 Days')
  await page.getByRole('button', { name: 'Save', exact: true }).click()
  await expect(page.getByRole('cell', { name: '60 Days', exact: true })).toBeVisible()
  await shot('pt-master')

  await page.goto('/customers')
  await page.getByRole('button', { name: 'New Customer' }).click()
  await page.getByLabel('Name *').fill(name)
  await page.locator('#cu-province').fill('Jawa Timur')
  await page.locator('#cu-city').fill('Sidoarjo')
  await page.locator('#cu-street').fill('Jl. Tagih 1')
  await page.locator('#cu-contact_person').fill('Budi')
  for (const [n, city] of [[1, 'Gresik'], [2, 'Malang']] as const) {
    await page.getByRole('button', { name: 'Add delivery address' }).click()
    await page.getByLabel(`Delivery ${n} province`).fill('Jawa Timur')
    await page.getByLabel(`Delivery ${n} city`).fill(city)
    await page.getByLabel(`Delivery ${n} address`).fill(`Jl. Kirim ${n}`)
  }
  await page.getByRole('switch', { name: 'Delivery 2 active' }).click()
  await page.locator('#cu-terms').fill('Franco gudang')
  await page.locator('#cu-payment').selectOption('60 Days')
  await shot('t-customer')
  await page.getByRole('button', { name: 'Save', exact: true }).click()
  await expect(page.getByRole('cell', { name })).toBeVisible()

  const pick = async () => { await page.getByLabel('Customer', { exact: true }).fill(name); await page.getByRole('button', { name, exact: true }).click() }
  await page.goto('/sales-quotations/new')
  await pick()
  await expect(page.locator('#sq-contact')).toHaveValue('Budi')
  await expect(page.locator('#sq-payment')).toHaveValue('60 Days')
  await page.locator('#sq-payment').selectOption('2/7 Net 30')
  await expect(page.getByLabel('Terms & Condition')).toHaveValue('Franco gudang')
  await expect(page.locator('#sq-ship')).toContainText('Jl. Kirim 1')
  await expect(page.locator('#sq-ship')).not.toContainText('Jl. Kirim 2') // switched off
  const item = (await (await api.get('/items?per_page=1')).json()).data[0] as { code: string }
  await page.getByLabel('Nama Produk').fill(item.code)
  await page.getByRole('button', { name: new RegExp(item.code.replace(/[.]/g, '\\.')) }).first().click()
  await page.getByLabel('Jumlah').first().fill('2,5')
  await page.getByLabel('Harga', { exact: true }).first().fill('12500,5')
  await page.getByRole('button', { name: 'Add to list' }).click()
  await shot('t-sq')
  await page.getByRole('button', { name: 'Simpan Draft' }).click()
  await page.waitForURL(/sales-quotations\/\d+$/)
  const sq = Number(page.url().split('/').pop())
  const get = async (url: string) => (await (await api.get(url)).json()).data
  let saved = await get(`/sales-quotations/${sq}`)
  expect(saved.lines[0]).toMatchObject({ qty: 2.5, price: 12500.5 })
  expect(saved.delivery_address).toContain('Jl. Kirim 1')
  expect(saved.payment_terms).toBe('2/7 Net 30')

  // opened again and saved without a change: nothing moves
  await page.goto(`/sales-quotations/${sq}/edit`)
  await expect(page.getByLabel('Jumlah').last()).toHaveValue('2,5')
  await page.getByRole('button', { name: 'Simpan Draft' }).click()
  await page.waitForURL(/sales-quotations\/\d+$/)
  saved = await get(`/sales-quotations/${sq}`)
  expect(saved.lines[0]).toMatchObject({ qty: 2.5, price: 12500.5 })
  expect(saved).toMatchObject({ terms_conditions: 'Franco gudang', payment_terms: '2/7 Net 30' })

  expect((await api.post(`/sales-quotations/${sq}/submit`, {})).ok()).toBeTruthy()
  await page.goto('/approvals')
  await expect(page.getByText(name).first()).toBeVisible()
  await shot('t-approval')
  expect((await api.post(`/sales-quotations/${sq}/decide`, { action: 'APPROVE' })).ok()).toBeTruthy()
  // what was decided stays in the History, only to read
  await page.goto(`/approvals?tab=done&sel=SQ-${sq}`)
  await expect(page.getByText(name).first()).toBeVisible()
  await expect(page.getByText('Approved', { exact: true }).first()).toBeVisible()
  await expect(page.getByText(item.code).first()).toBeVisible()
  await expect(page.getByRole('button', { name: /^(Approve|Reject)/ })).toHaveCount(0)
  await shot('t-approval-history')
  expect((await api.post(`/sales-quotations/${sq}/respond`, { response: 'ACCEPTED', name: 'Budi' })).ok()).toBeTruthy()

  // approved: no revision any more; preview and print are icons
  await page.goto(`/sales-quotations/${sq}`)
  await expect(page.getByRole('button', { name: 'Print', exact: true })).toBeVisible()
  await expect(page.getByRole('button', { name: 'Revise' })).toHaveCount(0)
  await page.getByRole('button', { name: 'Preview', exact: true }).click()
  await expect(page.locator('iframe[title="Printed document"]')).toBeVisible({ timeout: 20_000 })
  await shot('t-sq-preview')
  await page.getByRole('dialog').getByRole('button', { name: 'Close' }).last().click()
  // the next quotation to the same address starts with that price, quantity 1; another address does not
  await page.goto('/sales-quotations/new')
  await pick()
  await expect(page.getByRole('tab')).toHaveCount(0)
  await expect(page.getByLabel('Jumlah').first()).toHaveValue('1')
  await page.getByLabel('Nama Produk').fill(item.code)
  await page.getByRole('button', { name: new RegExp(item.code.replace(/[.]/g, '\\.')) }).first().click()
  await expect(page.getByLabel('Harga', { exact: true }).first()).toHaveValue('12.500,50')
  await expect(page.getByText(/Harga terakhir · SQ/)).toBeVisible()
  await shot('t-sq-last-price')
  await page.locator('#sq-ship').selectOption({ label: 'Alamat lain (ketik)…' })
  await page.locator('#sq-ship').fill('Jl. Lain 9')
  await expect(page.getByLabel('Harga', { exact: true }).first()).toHaveValue('')
  await page.getByRole('button', { name: 'Reset' }).click()

  await page.goto('/sales-orders/new')
  await pick()
  await expect(page.locator('#so-pic')).toHaveValue('Budi')
  await expect(page.getByLabel('Terms & Condition')).toHaveValue('Franco gudang')
  await page.getByPlaceholder(/Search the Product Master/).fill(item.code)
  await page.getByRole('button', { name: new RegExp(item.code.replace(/[.]/g, '\\.')) }).first().click()
  // picked up from the item's warehouse in the Product Master, filled in by itself
  await expect(page.getByLabel('Warehouse 1')).toHaveCount(0)
  await page.getByLabel('Quantity 1').fill('2,5')
  await expect(page.getByText('Rp 31.251,25').first()).toBeVisible()
  await page.locator('#delivery-method').selectOption('PICKUP')
  await shot('t-so')
  if (process.env.SHOT_DIR) { await page.setViewportSize({ width: 390, height: 844 }); await page.getByLabel('Quantity 1').scrollIntoViewIfNeeded(); await shot('t-so-phone'); await page.setViewportSize({ width: 1440, height: 900 }) }
  await page.getByRole('button', { name: 'Save draft' }).click()
  await page.waitForURL(/sales-orders\/\d+$/)
  const so = await get(`/sales-orders/${page.url().split('/').pop()}`)
  expect(so).toMatchObject({ subtotal: 31251.25, contact_person: 'Budi', terms_conditions: 'Franco gudang', payment_terms: '60 Days' })
  expect(so.billing_address).toContain('Jl. Tagih 1')
  expect(so.delivery_address).toContain('Jl. Kirim 1')
  expect(so.lines[0].warehouse).toBe('E2E-GU')
  await expect(page.getByRole('columnheader', { name: 'Remaining' }).or(page.getByRole('columnheader', { name: 'Subtotal' })).first()).toBeVisible()
  await expect(page.getByRole('columnheader', { name: 'Warehouse' })).toHaveCount(0)
  await shot('t-so-detail')
  // sent to approval straight from the form
  await page.goto(`/sales-orders/${so.id}/edit`)
  await page.getByRole('button', { name: 'Save & send to approval' }).click()
  await page.waitForURL(/sales-orders\/\d+$/)
  await expect(page.getByRole('button', { name: 'Send to approval' })).toHaveCount(0)
  expect((await get(`/sales-orders/${so.id}`)).status).toBe('WAITING')
  // the Direktur, then the Item Request: admin verifies, Manager and Direktur approve, the warehouse
  const step = async (name: string) => { await page.reload(); await expect(page.getByText(name, { exact: true }).filter({ visible: true }).first()).toBeVisible({ timeout: 20_000 }) }
  expect((await api.post(`/sales-orders/${so.id}/decide`, { action: 'APPROVE' })).ok()).toBeTruthy()
  await step('waiting for admin')
  await shot('t-so-verify')
  const ir = (await get(`/sales-orders/${so.id}`)).requests[0].id
  const asked = (await get(`/item-requests/${ir}`)).lines as { id: number; item_id: number }[]
  expect((await api.post(`/item-requests/${ir}/process`, { lines: Object.fromEntries(asked.map((l) => [l.id, { item_id: l.item_id }])) })).ok()).toBeTruthy()
  await step('ready order check')
  const goods = (await get(`/item-requests/${ir}`)).to_check as { line_id: number }[]
  if (goods.length) expect((await api.post(`/item-requests/${ir}/approval`, { action: 'APPROVE', checked: goods.map((g) => g.line_id) })).ok()).toBeTruthy()
  await step('manager approval')
  await page.goto(`/approvals?focus=${ir}`)
  await expect(page.getByText(name).first()).toBeVisible()
  await shot('t-so-ir-approval')
  await page.goto(`/sales-orders/${so.id}`)
  expect((await api.post(`/item-requests/${ir}/approval`, { action: 'APPROVE' })).ok()).toBeTruthy()
  await step('director approval')
  expect((await api.post(`/item-requests/${ir}/approval`, { action: 'APPROVE' })).ok()).toBeTruthy()
  await step('ready order')
  await shot('t-so-warehouse')
  expect(errors).toEqual([])
})
