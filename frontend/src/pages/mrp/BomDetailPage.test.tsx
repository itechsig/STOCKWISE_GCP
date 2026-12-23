import { afterEach, beforeEach, expect, it, vi } from 'vitest'
import { screen } from '@testing-library/react'
import userEvent from '@testing-library/user-event'
import { Route, Routes } from 'react-router-dom'
import { api } from '@/lib/api'
import { renderWithProviders } from '@/test/utils'
import { BomDetailPage } from './BomDetailPage'

const bom = {
  id: 3, code: 'BOM/26/XI/003', revision: 1, name: 'Panel', status: 'DRAFT', item_id: 1, product_code: 'PNL.1', product_name: 'Panel', base_unit: 'PCS', output_qty: 1,
  effective_date: null, lines_count: 1, notes: null, created_by_name: 'Budi', created_at: null, activated_by_name: null, activated_at: null, archived_at: null,
  lines: [{ id: 1, item_id: 2, code: 'KBL.1', description: 'Kabel', qty: 5, qty_text: '5', base_unit: 'MTR', note: null, item_active: true }],
  leftovers: [{ id: 1, item_id: 2, code: 'KBL.1', description: 'Kabel', qty: 0.5, qty_text: '0.5', base_unit: 'MTR', note: 'potongan' }], leftovers_ready: true,
  revisions: [], used_by: 0, activity: [],
}

beforeEach(() => {
  localStorage.setItem('stockwise_token', 't')
  vi.spyOn(api, 'get').mockImplementation((url: string) => {
    if (url === '/api/me') return Promise.resolve({ data: { user: { id: 1, name: 'Budi', roles: ['admin_gudang'], permissions: ['mrp.view', 'mrp.bom.manage'] } } }) as never
    if (url === '/api/mrp/boms/3') return Promise.resolve({ data: { data: bom } }) as never
    return Promise.resolve({ data: { data: [] } }) as never
  })
})
afterEach(() => { vi.restoreAllMocks(); localStorage.clear() })

it('a BoM shows its leftover material, and the editor sends it with the components', async () => {
  const put = vi.spyOn(api, 'put').mockResolvedValue({ data: { data: bom } } as never)
  renderWithProviders(<Routes><Route path="/mrp/boms/:id" element={<BomDetailPage />} /></Routes>, { route: '/mrp/boms/3' })
  expect(await screen.findByText(/ · potongan/)).toBeInTheDocument()
  expect(screen.getAllByText(/Kabel/).length).toBeGreaterThan(0)
  await userEvent.click(screen.getByRole('button', { name: /Edit/ }))
  // the leftover of a component sits on its row
  const qty = screen.getByRole('textbox', { name: 'Estimated leftover KBL.1' })
  await userEvent.clear(qty)
  await userEvent.type(qty, '0.75')
  await userEvent.click(screen.getByRole('button', { name: /Save draft/ }))
  expect(put).toHaveBeenCalledWith('/api/mrp/boms/3', expect.objectContaining({ leftovers: [{ item_id: 2, qty: '0.75', note: 'potongan' }] }))
})
