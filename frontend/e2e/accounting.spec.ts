import { apiAs, expect, signIn, test } from './fixtures.ts'

// Accounting step 1 on the seeded stock: opening prices pasted from Excel, the opening journal,
// a valued stock movement and a balanced trial balance. Runs in order on one fresh database.
test.describe.configure({ mode: 'serial' })

const NO_ACCESS = 'You have no access to this page'

test('the warehouse cannot open Accounting', async ({ page }) => {
  await signIn(page, 'gudang')
  await page.goto('/accounting/valuation')
  await expect(page.getByText(NO_ACCESS)).toBeVisible()
})

test('Keuangan pastes opening prices and starts the valuation', async ({ page }) => {
  await signIn(page, 'keuangan')
  await page.goto('/accounting/valuation')
  await expect(page.getByRole('heading', { name: 'Inventory Valuation' })).toBeVisible()

  // four seeded items have stock, none has a purchase price yet
  const stat = (label: string) => page.getByText(label, { exact: true }).locator('..')
  await expect(stat('Items in stock')).toContainText('4')
  await expect(stat('Without a price')).toContainText('4')

  await page.getByRole('button', { name: 'Paste prices' }).click()
  await page.getByLabel('Pasted rows').fill(
    ['Kode\tHarga', 'E2E.0001\t1.500', 'E2E.0002\t200', 'E2E.0003\t12.000', 'E2E.0004\t65.000'].join('\n'),
  )
  await page.getByRole('button', { name: 'Use 4 prices' }).click()

  // 120×1.500 + 300×200 + 50×12.000 + 24×65.000
  await expect(stat('Opening value')).toContainText('2.400.000')
  await expect(stat('Without a price')).toContainText('0')

  await page.getByRole('button', { name: 'Start valuation' }).click()
  await page.getByRole('button', { name: 'Start valuation' }).last().click()
  await expect(page.getByRole('button', { name: 'Copy items without cost' })).toBeVisible()
})

test('the opening journal is posted and the trial balance balances', async ({ page }) => {
  await signIn(page, 'keuangan')
  await page.goto('/accounting/journals')
  await expect(page.getByText(/^JO\//).first()).toBeVisible()

  await page.goto('/accounting/trial-balance')
  await expect(page.getByText('Debit = credit')).toBeVisible()
})

test('revaluing an item posts a revaluation journal and keeps the balance', async ({ page, request }) => {
  const api = await apiAs(request, 'keuangan')
  const valued = await (await api.get('/accounting/inventory?search=E2E.0001')).json()
  expect(valued.data.find((r: { code: string }) => r.code === 'E2E.0001')?.avg_cost).toBe(1500)

  await signIn(page, 'keuangan')
  await page.goto('/accounting/valuation')
  await page.getByPlaceholder('Search item…').fill('E2E.0001')
  await page.getByRole('row', { name: /E2E\.0001/ }).getByRole('button', { name: 'Revalue' }).click()
  await page.getByLabel(/New average cost/).fill('1600')
  await page.getByLabel('Reason *').fill('E2E harga beli baru')
  await page.getByRole('button', { name: 'Save' }).click()
  await expect(page.getByRole('row', { name: /E2E\.0001/ })).toContainText('192.000') // 120 × 1.600

  await page.goto('/accounting/journals')
  await expect(page.getByText(/^JR\//).first()).toBeVisible()
  await page.goto('/accounting/trial-balance')
  await expect(page.getByText('Debit = credit')).toBeVisible()
})
