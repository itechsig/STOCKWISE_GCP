import http from 'node:http'
import type { AddressInfo } from 'node:net'
import os from 'node:os'
import { expect, test, type Page } from '@playwright/test'
import { API_URL, PASSWORD, USERS } from './env.ts'

/** API & Integration from the first step of the wizard to data in both directions, against another system played here. */

const HOST = Object.values(os.networkInterfaces()).flat().find((n) => n && n.family === 'IPv4' && !n.internal && /^(10|192\.168|172\.(1[6-9]|2\d|3[01]))\./.test(n.address))?.address
const TAG = Date.now().toString(36).toUpperCase()
const received: { url: string; headers: http.IncomingHttpHeaders; body: string }[] = []
let other: http.Server
let base = ''

test.skip(!HOST, 'needs an office network address')
test.beforeAll(async () => {
  other = http.createServer((req, res) => {
    let body = ''
    req.on('data', (c) => { body += c })
    req.on('end', () => {
      received.push({ url: req.url ?? '', headers: req.headers, body })
      res.setHeader('Content-Type', 'application/json')
      if (req.url?.startsWith('/hook')) return res.end('{}')
      if (req.headers['x-api-key'] !== 'their-secret-key-9876') { res.statusCode = 401; return res.end('{"message":"no"}') }
      res.end(JSON.stringify({ data: { items: [1, 2, 3].map((n) => ({ id: n, product_code: `E2E.${TAG}.${n}`, product_name: `bolt ${n}`, uom: 'PCS', stock: { qty: n * 5 } })) } }))
    })
  })
  await new Promise<void>((ok) => other.listen(0, HOST, ok))
  base = `http://${HOST}:${(other.address() as AddressInfo).port}`
})
test.afterAll(() => { other?.close() })

async function shot(page: Page, name: string) {
  if (process.env.SHOT_DIR) await page.screenshot({ path: `${process.env.SHOT_DIR}/${name}.png` })
}

test('wizard, mapping, synchronization, webhook, key and logs', async ({ page, request }) => {
  test.setTimeout(150_000)
  const errors: string[] = []
  page.on('pageerror', (e) => errors.push(e.message))
  page.on('response', (r) => { if (r.status() >= 500) errors.push(`${r.status()} ${r.url()}`) })
  const token = (await (await request.post(`${API_URL}/api/login`, { data: { username: USERS.superadmin, password: PASSWORD } })).json()).token as string
  await page.addInitScript((t) => localStorage.setItem('stockwise_token', t), token)
  const name = `ERP ${TAG}`

  await page.goto('/integrations/new')
  await page.getByLabel('Integration name *').fill(name)
  await page.getByLabel('System', { exact: true }).fill('Test ERP')
  await shot(page, 'w1')
  await page.getByRole('button', { name: 'Continue' }).click()
  await page.getByLabel('Base URL').fill(base)
  await shot(page, 'w2')
  await page.getByRole('button', { name: 'Continue' }).click()

  await page.getByRole('button', { name: 'Set credentials' }).click()
  await page.getByLabel('Type').selectOption('API_KEY')
  await page.getByLabel('API key', { exact: true }).fill('their-secret-key-9876')
  await page.getByRole('button', { name: 'Save credentials' }).click()
  await expect(page.getByText('••••9876')).toBeVisible()
  await page.getByRole('button', { name: /^Master data/ }).click()
  await page.getByLabel('Items', { exact: true }).check()
  await page.getByRole('button', { name: 'Save access' }).click()
  await expect(page.getByRole('button', { name: 'Save access' })).toBeDisabled()
  await shot(page, 'w3')
  await page.getByRole('button', { name: 'Create key' }).click()
  await page.getByLabel('Name *').fill('Server')
  await page.getByRole('button', { name: 'Create', exact: true }).click()
  const key = (await page.locator('[role=dialog] code').textContent())!
  await shot(page, 'w3key')
  await page.getByRole('button', { name: 'I have saved it' }).click()
  await page.getByRole('button', { name: 'Continue' }).click()

  await page.getByRole('button', { name: 'Add request' }).click()
  await page.getByLabel('Name *').fill('Get products')
  await page.getByLabel('Address').fill('/products')
  await page.getByLabel('Records are at').fill('data.items')
  await page.getByRole('button', { name: 'Send test request' }).click()
  await expect(page.getByText('3 records')).toBeVisible()
  await shot(page, 'w4')
  await page.getByRole('button', { name: 'Save request' }).click()
  await page.getByRole('button', { name: 'Continue' }).click()

  await page.getByRole('button', { name: 'Add mapping' }).click()
  await page.getByLabel('Name *').fill('Products to items')
  await page.getByRole('button', { name: 'Match by name' }).click()
  await page.getByRole('button', { name: 'Rules of name' }).click()
  await page.getByRole('button', { name: 'Add change' }).click()
  await page.getByLabel('Change 1', { exact: true }).selectOption('upper')
  await page.getByRole('button', { name: 'Try with the sample' }).click()
  await expect(page.getByText('"BOLT 1"', { exact: true })).toBeVisible()
  await shot(page, 'w5')
  await page.getByRole('button', { name: 'Save mapping' }).click()
  await page.getByRole('button', { name: 'Continue' }).click()
  await page.getByRole('button', { name: 'Test connection' }).click()
  await expect(page.getByText('Connected', { exact: true })).toBeVisible()
  await shot(page, 'w6')
  await page.getByRole('button', { name: 'Continue' }).click()
  await shot(page, 'w7')
  await page.getByRole('button', { name: 'Activate' }).click()
  await expect(page.getByRole('button', { name: 'Deactivate' })).toBeVisible()
  await shot(page, 'detail')

  // synchronization: their products become items, once
  await page.getByRole('tab', { name: 'Synchronization' }).click()
  await page.getByRole('button', { name: 'New synchronization' }).click()
  await page.getByLabel('Name *').fill('Products')
  await page.getByLabel('Field mapping *').selectOption({ index: 1 })
  await page.getByLabel('Request *').selectOption({ index: 1 })
  await shot(page, 'syncform')
  await page.getByRole('button', { name: 'Save', exact: true }).click()
  await page.getByRole('button', { name: 'Run now' }).click()
  await expect(page.getByText('3 new').first()).toBeVisible()
  await page.getByRole('button', { name: 'Run now' }).click()
  await expect(page.getByText('3 unchanged').first()).toBeVisible()
  await shot(page, 'sync')

  // the key reads them back, a wrong one does not
  const read = await request.get(`${API_URL}/api/v1/items/E2E.${TAG}.2`, { headers: { Authorization: `Bearer ${key}` } })
  expect(await read.json()).toMatchObject({ data: { name: 'BOLT 2' } })
  expect((await request.get(`${API_URL}/api/v1/items`, { headers: { Authorization: 'Bearer nope' } })).status()).toBe(401)

  await page.getByRole('tab', { name: 'Webhooks' }).click()
  await page.getByRole('button', { name: 'New webhook' }).click()
  await page.getByLabel('Name *').fill('Item events')
  await page.getByLabel('Send to *').fill(`${base}/hook`)
  await page.getByLabel('An item was added to the product master').check()
  await shot(page, 'hookform')
  await page.getByRole('button', { name: 'Save webhook' }).click()
  await page.getByRole('button', { name: 'I have saved it' }).click()
  await page.getByRole('button', { name: /Item events/ }).click()
  await page.getByRole('button', { name: 'Send test event' }).click()
  await expect(page.getByRole('cell', { name: 'Delivered' })).toBeVisible()
  await shot(page, 'hook')
  expect(received.find((r) => r.url === '/hook')?.headers['x-stockwise-signature']).toMatch(/^t=\d+,v1=[a-f0-9]{64}$/)

  const id = page.url().match(/integrations\/(\d+)/)![1]
  for (const [path, seen] of [['dashboard', name], ['logs', '/api/v1/items'], ['published', '/api/v1/items'], ['webhooks', 'Item events'], ['syncs', 'Products'], ['docs', '/items'], ['', name]]) {
    await page.goto(`/integrations${path && `/${path}`}`)
    await expect(page.getByText(seen).first()).toBeVisible({ timeout: 20_000 })
    await page.waitForLoadState('networkidle')
    await shot(page, `p-${path || 'list'}`)
  }
  await page.goto('/integrations/logs?result=failed')
  await page.getByRole('row').nth(1).click()
  await expect(page.getByRole('dialog').getByText('Request ID')).toBeVisible()
  await shot(page, 'log')

  await page.setViewportSize({ width: 390, height: 844 })
  for (const path of ['dashboard', 'logs', 'published', 'webhooks', 'syncs', '', id, `${id}?tab=access`, `${id}/setup?step=5`]) {
    await page.goto(`/integrations${path && `/${path}`}`)
    await page.waitForLoadState('networkidle')
    expect(await page.evaluate(() => document.documentElement.scrollWidth - window.innerWidth), path).toBeLessThanOrEqual(0)
    await shot(page, `m-${(path || 'list').replace(/\W+/g, '_')}`)
  }
  expect(errors).toEqual([])
})
