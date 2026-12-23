import { expect, signIn, test } from './fixtures.ts'

// The app boots, reaches its backend, and signing in and out works.

test('health page shows the backend connected', async ({ page }) => {
  await page.goto('/health')
  await expect(page.getByText('STOCKWISE — Health Check')).toBeVisible()
  await expect(page.getByText('connected')).toBeVisible()
})

test('a protected page sends a visitor to the login', async ({ page }) => {
  await page.goto('/')
  await expect(page).toHaveURL(/\/login$/)
})

test('wrong password is refused', async ({ page }) => {
  await page.goto('/login')
  await page.getByRole('textbox', { name: 'Username' }).fill('superadmin')
  await page.getByRole('textbox', { name: 'Password' }).fill('wrong-password')
  await page.getByRole('button', { name: 'Sign in' }).click()

  await expect(page.getByRole('alert')).toBeVisible()
  await expect(page).toHaveURL(/\/login$/)
})

test('signs in through the form and out again', async ({ page }) => {
  await page.goto('/login')
  await page.getByRole('textbox', { name: 'Username' }).fill('superadmin')
  await page.getByRole('textbox', { name: 'Password' }).fill('Password@26')
  await page.getByRole('button', { name: 'Sign in' }).click()

  await expect(page.getByRole('heading', { level: 1 })).toContainText('Super Admin')
  await page.getByRole('button', { name: 'Logout' }).first().click()
  await expect(page).toHaveURL(/\/login$/)
})

test('warehouse admin finds the seeded items', async ({ page }) => {
  await signIn(page, 'gudang')
  await page.goto('/items')
  // the page asks ~15 things at once and php -S answers one by one: wait for the search itself
  const searched = page.waitForResponse((r) => r.url().includes('/api/items?') && r.url().includes('search=E2E'), { timeout: 45_000 })
  await page.getByPlaceholder('Search code / description…').fill('E2E')
  expect((await searched).ok()).toBeTruthy()
  await expect(page.getByText('E2E.0001').first()).toBeVisible()
  await expect(page.getByText('BAUT E2E M10 X 30').first()).toBeVisible()
})
