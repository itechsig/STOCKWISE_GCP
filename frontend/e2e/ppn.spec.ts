import { expect, signIn, test } from './fixtures.ts'

/** Master PPN: a new rate is offered in the quotation, whose total follows it. */
test('a PPN rate from the master is chosen in a quotation', async ({ page }) => {
  const shot = async (n: string) => { if (process.env.SHOT_DIR) await page.screenshot({ path: `${process.env.SHOT_DIR}/ppn-${n}.png`, fullPage: true }) }
  await signIn(page, 'superadmin')
  await page.goto('/ppn')
  await expect(page.getByRole('row', { name: /PPN 11%.*Default/ })).toBeVisible()
  await page.getByRole('button', { name: 'New PPN' }).click()
  await page.getByRole('button', { name: 'Save' }).click()
  await expect(page.locator('#ppn-name')).toHaveAttribute('aria-invalid', 'true')
  await page.locator('#ppn-name').fill('PPN 1,1%')
  await page.locator('#ppn-rate').fill('1,1')
  await shot('form')
  await page.getByRole('button', { name: 'Save' }).click()
  await expect(page.getByRole('row', { name: /PPN 1,1%/ })).toBeVisible()
  await shot('list')
  await page.setViewportSize({ width: 390, height: 800 })
  await shot('list-m')
  await page.setViewportSize({ width: 1280, height: 800 })

  await page.goto('/sales-quotations/new')
  const ppn = page.getByLabel('PPN', { exact: true })
  await expect(ppn.locator('option')).toHaveText(['Tanpa PPN', 'PPN 1,1%', 'PPN 11%', 'PPN 12%'])
  await expect(ppn).toHaveValue('11')
  await ppn.selectOption('PPN 1,1%')
  await expect(ppn).toHaveValue('1.1')
})
