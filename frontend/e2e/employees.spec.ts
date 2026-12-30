import { apiAs, expect, signIn, test } from './fixtures.ts'

/** The employee list goes to Excel and comes back: looked at first, then saved. */
test('employees are exported to Excel and imported again', async ({ page, request }) => {
  const errors: string[] = []
  page.on('pageerror', (e) => errors.push(e.message))
  const api = await apiAs(request, 'superadmin')
  const name = `PEKERJA ${Date.now()}`
  const made = (await (await api.post('/employees', { name, education: 'S1 MANAJEMEN', phone_wa: '0812-0000-1111' })).json()).data as { id: number }

  await signIn(page, 'superadmin')
  await page.goto('/employees')
  await page.getByPlaceholder(/Search name/).fill(name)
  await expect(page.getByRole('cell', { name: 'S1 MANAJEMEN' })).toBeVisible({ timeout: 20_000 })
  await expect(page.getByText('1 employees')).toBeVisible()
  const [file] = await Promise.all([page.waitForEvent('download'), page.getByRole('button', { name: 'Export' }).click()])
  expect(file.suggestedFilename()).toMatch(/^data-karyawan-.*\.xlsx$/)

  await api.put(`/employees/${made.id}`, { education: 'SMA' })
  await page.getByRole('button', { name: 'Import' }).click()
  const dialog = page.getByRole('dialog')
  await dialog.locator('input[type=file]').setInputFiles({ name: 'karyawan.xlsx', mimeType: 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet', buffer: await (await import('node:fs/promises')).readFile(await file.path()) })
  await expect(dialog.getByText('Education: SMA → S1 MANAJEMEN')).toBeVisible({ timeout: 20_000 })
  await dialog.getByRole('button', { name: 'Save 1 employees' }).click()
  await expect(dialog).toBeHidden({ timeout: 20_000 })
  await expect(page.getByRole('cell', { name: 'S1 MANAJEMEN' })).toBeVisible()

  await page.setViewportSize({ width: 390, height: 844 })
  await expect(page.getByText('0812-0000-1111').first()).toBeVisible()
  expect(await page.evaluate(() => document.documentElement.scrollWidth <= window.innerWidth)).toBe(true)
  expect(errors).toEqual([])
})
