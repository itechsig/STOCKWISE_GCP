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
  await page.getByLabel('Nama Barang').fill(item.code)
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
  expect((await api.post(`/sales-quotations/${sq}/respond`, { response: 'ACCEPTED', name: 'Budi' })).ok()).toBeTruthy()

  await page.goto('/sales-orders/new')
  await pick()
  await expect(page.locator('#so-pic')).toHaveValue('Budi')
  await expect(page.getByLabel('Terms & Condition')).toHaveValue('Franco gudang')
  await page.getByPlaceholder(/Search the Product Master/).fill(item.code)
  await page.getByRole('button', { name: new RegExp(item.code.replace(/[.]/g, '\\.')) }).first().click()
  await page.getByLabel('Quantity 1').fill('2,5')
  await expect(page.getByText('Rp 31.251,25').first()).toBeVisible()
  await page.getByRole('radio', { name: /Picked up by the customer/ }).click()
  await shot('t-so')
  await page.getByRole('button', { name: 'Save draft' }).click()
  await page.waitForURL(/sales-orders\/\d+$/)
  const so = await get(`/sales-orders/${page.url().split('/').pop()}`)
  expect(so).toMatchObject({ subtotal: 31251.25, contact_person: 'Budi', terms_conditions: 'Franco gudang', payment_terms: '60 Days' })
  expect(so.billing_address).toContain('Jl. Tagih 1')
  expect(so.delivery_address).toContain('Jl. Kirim 1')
  await shot('t-so-detail')
  expect(errors).toEqual([])
})
