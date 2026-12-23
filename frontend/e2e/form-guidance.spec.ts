import type { Page } from '@playwright/test'
import { apiAs, expect, signIn, test } from './fixtures.ts'

/** A field not filled in turns red and gets the cursor, without a popup; a form left halfway comes back as a draft. */
const shot = async (page: Page, name: string) => { if (process.env.SHOT_DIR) await page.screenshot({ path: `${process.env.SHOT_DIR}/${name}.png`, fullPage: true }) }
const noPopup = (page: Page) => expect(page.locator('[data-sonner-toast]')).toHaveCount(0)

test('red fields instead of popups', async ({ page }) => {
  await signIn(page, 'superadmin')
  await page.goto('/sales-quotations/new')
  await page.getByRole('button', { name: 'Simpan Draft' }).click()
  const customer = page.getByLabel('Customer', { exact: true })
  await expect(customer).toBeFocused()
  await expect(customer).toHaveAttribute('aria-invalid', 'true')
  await noPopup(page)
  await shot(page, 'g-sq')
  await customer.fill('PT')
  await expect(customer).not.toHaveAttribute('aria-invalid', 'true')
  await page.getByRole('button', { name: 'Add to list' }).click()
  await expect(page.getByLabel('Nama Barang')).toBeFocused()

  await page.goto('/sales-orders/new')
  await page.getByRole('button', { name: 'Save draft', exact: true }).click()
  await expect(page.getByLabel('Customer', { exact: true })).toBeFocused()
  await noPopup(page)
  await shot(page, 'g-so')

  await page.goto('/stock-transfers/new')
  await page.getByRole('button', { name: /Move|Save|Transfer/ }).last().click()
  await expect(page.locator('#trf-from')).toBeFocused()
  await expect(page.locator('#trf-to')).toHaveAttribute('aria-invalid', 'true')
  await noPopup(page)
  await shot(page, 'g-transfer')
})

test('a form left halfway is a draft', async ({ page, request }) => {
  await signIn(page, 'superadmin')
  const api = await apiAs(request, 'superadmin')
  const get = async (url: string) => (await (await api.get(url)).json()).data
  const name = `PT TUTUP ${Date.now().toString(36).toUpperCase()}`
  await api.post('/customers', { name, country: 'Indonesia', province: 'Jawa Timur', city: 'Gresik', street: 'Jl. Tutup 1', is_active: true })
  const [a] = await get('/items?per_page=1') as { code: string }[]
  const pick = async () => { await page.getByLabel('Customer', { exact: true }).fill(name); await page.getByRole('button', { name, exact: true }).click() }
  const item = page.getByRole('button', { name: new RegExp(a.code.replace(/[.]/g, '\\.')) }).first()

  // not complete: kept here, also when the browser is closed, and offered in the list
  await page.goto('/sales-orders/new')
  await pick()
  await page.locator('#so-po').fill('PO-77')
  await page.waitForTimeout(600)
  await page.goto('/sales-orders')
  await expect(page.getByText('Unfinished draft')).toBeVisible()
  await shot(page, 'g-list')
  await page.getByRole('button', { name: 'Continue' }).click()
  await expect(page.locator('#so-po')).toHaveValue('PO-77')
  await expect(page.getByText(name).first()).toBeVisible()

  // complete: a real draft as soon as the form is left
  await page.locator('[data-name]').first().fill(a.code)
  await item.click()
  await page.getByLabel('Quantity 1').fill('4')
  await page.getByRole('radio').filter({ hasText: /pick/i }).first().click()
  const saved = page.waitForResponse((r) => r.url().endsWith('/api/sales-orders') && r.request().method() === 'POST')
  await page.getByRole('link', { name: 'Sales Orders' }).first().click()
  expect((await saved).status()).toBe(201)
  await expect(page.getByText(name).first()).toBeVisible()
  await expect(page.getByText('Unfinished draft')).toHaveCount(0)
  const orders = (await get(`/sales-orders?search=${encodeURIComponent(name)}`)) as { status: string }[]
  expect(orders.map((o) => o.status)).toEqual(['DRAFT'])

  // the same for a quotation
  await page.goto('/sales-quotations/new')
  await pick()
  await page.getByLabel('Nama Barang').fill(a.code)
  await item.click()
  await page.getByLabel('Jumlah').first().fill('3')
  await page.getByLabel('Harga', { exact: true }).first().fill('5000')
  await page.getByRole('button', { name: 'Add to list' }).click()
  await shot(page, 'g-sq-filled')
  await page.setViewportSize({ width: 390, height: 844 })
  expect(await page.evaluate(() => document.documentElement.scrollWidth <= window.innerWidth)).toBe(true)
  await page.setViewportSize({ width: 1440, height: 900 })
  await page.getByRole('link', { name: 'Quotations', exact: true }).first().click()
  await expect(page.getByText(/disimpan sebagai draft/)).toBeVisible()
  expect(((await get(`/sales-quotations?search=${encodeURIComponent(name)}`)) as unknown[]).length).toBe(1)

  // PO: the page closed and opened again
  await page.goto('/purchase-orders')
  await page.getByRole('button', { name: /Create PO|New PO/ }).first().click()
  await page.getByLabel('Remarks').fill('belum selesai')
  await page.locator('#po-supplier').click()
  await page.getByRole('listbox', { name: 'Supplier' }).getByRole('option').first().click()
  await page.getByRole('dialog').getByRole('button', { name: 'Cancel' }).click()
  await expect(page.getByText('Unfinished draft')).toBeVisible()
  await page.getByRole('button', { name: 'Continue' }).click()
  await expect(page.getByLabel('Remarks')).toHaveValue('belum selesai')
  await shot(page, 'g-po')
  await page.getByRole('button', { name: 'Start over' }).click()
  await expect(page.getByLabel('Remarks')).toHaveValue('')
})
