import { apiAs, expect, signIn, test } from './fixtures.ts'

/** Every document has the same two icons: a preview of the printed page, and print at once. */
test('preview and print on the documents that had none', async ({ page, request }) => {
  test.setTimeout(180_000)
  const api = await apiAs(request, 'superadmin')
  const make = async (url: string, body: unknown) => {
    const res = await api.post(url, body as never)
    expect(res.ok(), `${url}: ${await res.text()}`).toBeTruthy()
    return (await res.json()).data as { id: number }
  }
  const find = async (url: string) => ((await (await api.get(url)).json()).data as { id: number }[])[0].id
  const [bolt, nut] = [await find('/items?search=E2E.0001'), await find('/items?search=E2E.0002')]
  const wh = ((await (await api.get('/ri/warehouses')).json()).data as { id: number; code: string }[]).find((w) => w.code === 'E2E-GU')!.id

  const req = await make('/item-requests', { needed_date: '2099-12-31', form_type: 'UMUM', lines: [{ deskripsi_barang: 'baut cetak', qty: 4, satuan: 'PCS' }] })
  const bom = await make('/mrp/boms', { item_id: bolt, name: 'BAUT SET', lines: [{ item_id: nut, qty: 2 }] })
  expect((await api.post(`/mrp/boms/${bom.id}/activate`, {})).ok()).toBeTruthy()
  const mo = await make('/mrp/productions', { item_id: bolt, planned_qty: 3 })
  const dsa = await make('/disassembly/orders', { item_id: bolt, planned_qty: 1, source_warehouse_id: wh })
  const pr = await make('/ppb-drafts', { items: [{ item_id: nut, qty: 9 }] })
  const pi = await make('/price-list/drafts', { item_ids: [nut], vendor_ids: [await find('/vendors?search=E2E')] })

  await signIn(page, 'superadmin')
  const docs: [string, string, RegExp][] = [
    ['req', `/item-requests/${req.id}`, /baut cetak/i],
    ['bom', `/mrp/boms/${bom.id}`, /MUR E2E M10/],
    ['mo', `/mrp/orders/${mo.id}`, /MUR E2E M10/],
    ['dsa', `/disassembly/orders/${dsa.id}`, /MUR E2E M10/],
    ['prdraft', `/ppb/drafts/${pr.id}`, /MUR E2E M10/],
    ['pi', `/price-list/drafts/${pi.id}`, /MUR E2E M10/],
  ]
  for (const [name, url, text] of docs) {
    await page.goto(url)
    const eye = page.getByRole('button', { name: 'Preview', exact: true })
    await expect(eye, name).toHaveCount(1)
    await expect(page.getByRole('button', { name: 'Print', exact: true }), name).toHaveCount(1)
    await page.waitForTimeout(500)
    if (process.env.SHOT_DIR) {
      await page.screenshot({ path: `${process.env.SHOT_DIR}/pe-${name}.png` })
      await page.setViewportSize({ width: 390, height: 800 })
      await page.waitForTimeout(300)
      await page.screenshot({ path: `${process.env.SHOT_DIR}/pe-${name}-m.png` })
      await page.setViewportSize({ width: 1280, height: 800 })
    }
    await eye.click()
    await expect(page.frameLocator('iframe[title="Printed document"]').getByText(text).first(), name).toBeVisible({ timeout: 20_000 })
    if (process.env.SHOT_DIR) await page.screenshot({ path: `${process.env.SHOT_DIR}/pe-${name}-p.png` })
  }
})
