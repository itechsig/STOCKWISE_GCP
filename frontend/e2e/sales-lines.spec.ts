import { apiAs, expect, signIn, test } from './fixtures.ts'

/** The rows of an SQ and an SO: a bin on an item and a note, the ⋮ menu on a section: every action, the totals, what is saved, and the lock after the approval. */
test('order line actions on a quotation and an order', async ({ page, request }) => {
  test.setTimeout(150_000)
  const errors: string[] = []
  page.on('pageerror', (e) => errors.push(e.message))
  const shot = async (name: string) => { if (process.env.SHOT_DIR) await page.screenshot({ path: `${process.env.SHOT_DIR}/${name}.png`, fullPage: true }) }
  await signIn(page, 'superadmin')
  const api = await apiAs(request, 'superadmin')
  const get = async (url: string) => (await (await api.get(url)).json()).data
  const name = `PT BARIS ${Date.now().toString(36).toUpperCase()}`
  expect((await api.post('/customers', { name, country: 'Indonesia', province: 'Jawa Timur', city: 'Gresik', street: 'Jl. Baris 1', is_active: true })).ok()).toBeTruthy()
  const [a, b] = await get('/items?per_page=2') as { code: string; description: string }[]
  const exact = (code: string) => new RegExp(code.replace(/[.]/g, '\\.'))
  const pick = async () => { await page.getByLabel('Customer', { exact: true }).fill(name); await page.getByRole('button', { name, exact: true }).click() }
  const total = page.locator('dl dd').last()

  await page.goto('/sales-quotations/new')
  await expect(page.getByText(/^SQ\/[IVX]+\/\d\d\/\d{3}$/)).toBeVisible()
  const number = await page.getByText(/^SQ\/[IVX]+\/\d\d\/\d{3}$/).textContent()
  await pick()
  await page.getByLabel('Nama Produk').fill(a.code)
  await page.getByRole('button', { name: exact(a.code) }).first().click()
  await page.getByLabel('Jumlah').first().fill('10')
  await page.getByLabel('Harga', { exact: true }).first().fill('5000')
  await page.getByRole('button', { name: 'Add to list' }).click()
  const menuOf = (title: string) => page.locator('ul > [data-row]').filter({ has: page.getByLabel(title, { exact: true }) }).getByRole('button', { name: /^(Aksi baris|Row actions)$/ })
  const act = async (title: string, action: string) => { await menuOf(title).click(); await page.getByRole('menuitem', { name: action, exact: true }).click() }
  const drag = async (from: number, to: number) => {
    const at = async (i: number) => (await page.getByRole('button', { name: 'Geser baris' }).nth(i).boundingBox())!
    const [f, t] = [await at(from), await at(to)]
    await page.mouse.move(f.x + 10, f.y + 12)
    await page.mouse.down()
    await page.mouse.move(f.x + 12, f.y + 4, { steps: 3 })
    await page.mouse.move(t.x + 12, t.y + t.height / 2, { steps: 8 })
    await expect(page.locator('[data-drop-line]')).toHaveCount(1)
    // not the full page: that resizes the window, which ends a drag
    if (process.env.SHOT_DIR) await page.screenshot({ path: `${process.env.SHOT_DIR}/l-drag-${from}.png` })
    await page.mouse.up()
  }

  // an item has its bin, as in Odoo; the menu is on a section
  await expect(page.getByRole('button', { name: 'Hapus baris 1', exact: true })).toBeVisible()
  await expect(page.getByRole('button', { name: /^Aksi baris/ })).toHaveCount(0)
  await page.getByRole('button', { name: 'Add a section', exact: true }).click()
  await page.getByLabel('Judul section').fill('Gudang')
  await menuOf('Judul section').click()
  await expect(page.getByRole('menuitem')).toHaveText(['Add a Line', 'Add a Section', 'Add a Subsection', 'Hide Prices', 'Hide Composition', 'Set Optional', 'Add a Note', 'Move Up', 'Duplicate', 'Delete'])
  await shot('l-menu')
  await page.keyboard.press('Escape')
  await act('Judul section', 'Add a Subsection')
  await page.getByLabel('Judul subsection').fill('Tambahan')
  await act('Judul subsection', 'Add a Note')
  await page.getByLabel('Isi catatan').fill('Warna biru')
  await drag(1, 3) // the heading alone, to the end

  // a new line in the section, picked from the master there
  await act('Judul section', 'Add a Line')
  await page.getByLabel('Nama Produk').last().fill(b.code)
  await page.getByRole('button', { name: exact(b.code) }).first().click()
  await page.getByLabel('Jumlah').last().fill('2')
  await page.getByLabel('Harga', { exact: true }).last().fill('20000')
  await expect(total).toHaveText('Rp 99.900,00') // 90.000 + PPN 11%
  await act('Judul section', 'Set Optional')
  await expect(total).toHaveText('Rp 55.500,00')
  // taken back at the item itself, and set again
  await page.getByRole('button', { name: 'Batalkan: Opsional' }).click()
  await expect(total).toHaveText('Rp 99.900,00')
  await act('Judul section', 'Set Optional')
  await act('Judul section', 'Hide Prices')
  await act('Judul section', 'Hide Composition')
  // the bin: an empty row goes at once, a filled one after a question
  await act('Judul section', 'Add a Line')
  await page.getByRole('button', { name: 'Hapus baris 2', exact: true }).click()
  await expect(page.getByLabel('Nama Produk')).toHaveCount(1) // only the box to add with
  await page.getByRole('button', { name: 'Hapus baris 1', exact: true }).click()
  await page.getByRole('dialog').getByRole('button', { name: 'Batal' }).click()
  await expect(total).toHaveText('Rp 55.500,00')
  await expect(page.locator('[data-row]').last()).toContainText(b.code)
  // dragged by the handle: the section goes up with the item in it, and back
  const section = page.locator('ul > [data-row]').filter({ has: page.getByLabel('Judul section') })
  await drag(3, 0)
  await expect(page.locator('ul > [data-row]').first()).toHaveAttribute('data-row', (await section.getAttribute('data-row'))!)
  await expect(page.locator('ul > [data-row]').nth(1)).toContainText(b.code)
  // now every row is in it: dropped between them the heading moves alone; the item is dragged to the end
  await drag(0, 4)
  await expect(page.locator('ul > [data-row]').last()).toHaveAttribute('data-row', (await section.getAttribute('data-row'))!)
  await drag(0, 4)
  await expect(page.locator('ul > [data-row]').last()).toContainText(b.code)
  await expect(page.locator('ul > [data-row]').first()).toContainText(a.code)
  await shot('l-sq')
  await page.setViewportSize({ width: 390, height: 844 })
  expect(await page.evaluate(() => document.documentElement.scrollWidth <= window.innerWidth)).toBe(true)
  await shot('l-sq-phone')
  await page.setViewportSize({ width: 1440, height: 900 })
  await page.getByRole('button', { name: 'Simpan Draft' }).click()
  await page.waitForURL(/sales-quotations\/\d+$/)
  const id = page.url().split('/').pop()
  let sq = await get(`/sales-quotations/${id}`)
  expect(sq.lines.map((l: { line_type: string }) => l.line_type)).toEqual(['ITEM', 'GROUP', 'NOTE', 'SECT', 'ITEM'])
  expect(sq).toMatchObject({ number, subtotal: 50000, total: 55500 })
  expect(sq.lines[0]).toMatchObject({ price: 5000 })
  expect(sq.lines[3]).toMatchObject({ hide_prices: true, hide_composition: true })
  expect(sq.lines[4]).toMatchObject({ optional: true, selected: false })

  // opened again and saved: the same rows
  await page.goto(`/sales-quotations/${id}/edit`)
  await expect(page.getByLabel('Judul subsection')).toHaveValue('Tambahan')
  await page.getByRole('button', { name: 'Simpan Draft' }).click()
  await page.waitForURL(/sales-quotations\/\d+$/)
  const again = await get(`/sales-quotations/${id}`)
  const plain = (d: { lines: { id: number }[] }) => d.lines.map((l) => ({ ...l, id: 0 }))
  expect(plain(again)).toEqual(plain(sq))
  await shot('l-sq-detail')

  // locked once approved; the customer's answer takes the option in
  expect((await api.post(`/sales-quotations/${id}/submit`, {})).ok()).toBeTruthy()
  await page.goto('/approvals')
  await page.getByText(name).first().click()
  await expect(page.getByText('Prices not printed')).toBeVisible()
  await shot('l-approval')
  expect((await api.post(`/sales-quotations/${id}/decide`, { action: 'APPROVE' })).ok()).toBeTruthy()
  await page.goto(`/sales-quotations/${id}/edit`)
  await expect(page.getByText(/tidak bisa diubah lagi/)).toBeVisible()
  await page.goto(`/sales-quotations/${id}`)
  await page.getByRole('button', { name: /answer/i }).first().click()
  await page.getByPlaceholder('Name at the customer').fill('Budi')
  await page.getByRole('dialog').getByRole('checkbox').check()
  await shot('l-answer')
  await page.getByRole('dialog').getByRole('button', { name: 'Save' }).click()
  await expect(page.getByText('Rp 99.900,00').first()).toBeVisible()
  sq = await get(`/sales-quotations/${id}`)
  expect(sq).toMatchObject({ total: 99900, accepted: true })

  await page.goto('/sales-orders/new')
  await expect(page.getByText(/^SO\/[IVX]+\/\d\d\/\d{3}$/)).toBeVisible()
  await pick()
  await page.getByPlaceholder(/Search the Product Master/).fill(a.code)
  await page.getByRole('button', { name: exact(a.code) }).first().click()
  await page.getByLabel('Quantity 1').fill('3')
  await page.getByRole('button', { name: 'Add a section', exact: true }).click()
  await page.getByLabel('Section title', { exact: true }).fill('Lain-lain')
  await act('Section title', 'Add a Subsection')
  await page.getByLabel('Subsection title').fill('Extra')
  await page.getByRole('button', { name: 'Add a note', exact: true }).click()
  await page.getByLabel('Note', { exact: true }).fill('Kirim pagi')
  await page.getByRole('button', { name: 'Add item' }).click()
  await page.getByPlaceholder(/Search the Product Master/).last().fill(a.code)
  await page.getByRole('button', { name: exact(a.code) }).first().click()
  await page.getByLabel('Quantity 2').fill('3')
  await act('Subsection title', 'Set Optional')
  await page.locator('#delivery-method').selectOption('PICKUP')
  await page.evaluate(() => window.scrollTo(0, document.body.scrollHeight))
  await shot('l-so')
  await page.getByRole('button', { name: 'Save draft' }).click()
  await page.waitForURL(/sales-orders\/\d+$/)
  const so = await get(`/sales-orders/${page.url().split('/').pop()}`)
  expect(so.lines.map((l: { line_type: string }) => l.line_type)).toEqual(['ITEM', 'SECT', 'GROUP', 'NOTE', 'ITEM'])
  expect(so.subtotal).toBe(15000)
  await expect(page.getByText('Not selected')).toBeVisible()
  await shot('l-so-detail')
  expect(errors).toEqual([])
})
