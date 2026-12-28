import { apiAs, expect, signIn, test } from './fixtures.ts'

/** Admin gudang verifies an employee's request in the item list itself, then it is approved and prepared. */
test('verify a request inside its item list', async ({ page, request }) => {
  test.setTimeout(90_000)
  const api = await apiAs(request, 'superadmin')
  const made = await api.post('/item-requests', { needed_date: '2099-12-31', form_type: 'UMUM', note: 'mesin 2', lines: [
    { deskripsi_barang: 'baut e2e', qty: 4, satuan: 'PCS', note: 'yang panjang' }, { deskripsi_barang: 'mur e2e', qty: 2, satuan: 'PCS' },
  ] })
  expect(made.ok()).toBeTruthy()
  const { id } = (await made.json()).data as { id: number }
  const shot = async (n: string) => { if (process.env.SHOT_DIR) await page.screenshot({ path: `${process.env.SHOT_DIR}/ir-c-${n}.png`, fullPage: true }) }

  await signIn(page, 'superadmin')
  await page.goto(`/item-requests/${id}`)
  const rows = page.locator('#verifikasi > li')
  await expect(rows).toHaveCount(2)
  await rows.nth(0).getByRole('checkbox').first().check()

  // the second item is not matched yet: its row unfolds by itself
  await page.getByRole('button', { name: 'Verify mur e2e' }).click()
  await page.getByRole('button', { name: 'Verify baut e2e' }).click()
  await expect(rows.nth(1).getByRole('checkbox')).toHaveCount(0)
  await page.getByRole('button', { name: 'Send to approval' }).click()
  await rows.nth(1).getByRole('checkbox').first().check()
  await expect(page.getByText('2 / 2 matched')).toBeVisible()

  // less than asked needs a reason
  await rows.nth(1).locator('input:not([type=checkbox])').first().fill('1')
  await page.getByRole('button', { name: 'Send to approval' }).click()
  const reason = rows.nth(1).locator('[id^="reason-"]')
  await expect(reason).toBeFocused()
  await shot('verify')
  await reason.fill('sisanya masih ada')
  await page.getByRole('button', { name: 'Send to approval' }).click()

  await expect(page.getByRole('heading', { name: /Your approval/ })).toBeVisible({ timeout: 30_000 }) // the test server answers one request at a time
  await shot('approval')
  await page.getByLabel('Approval notes').fill('segera ya')
  await page.getByRole('button', { name: /^Approve/ }).click()
  await expect(page.getByText('segera ya').first()).toBeVisible()
  await page.waitForTimeout(1200)
  await shot('approved')
})
