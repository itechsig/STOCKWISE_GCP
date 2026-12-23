import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'
import { screen } from '@testing-library/react'
import userEvent from '@testing-library/user-event'
import { api } from '@/lib/api'
import { renderWithProviders } from '@/test/utils'
import { MoFormModal } from './MoListPage'

const bom = { id: 5, code: 'BOM/26/XI/001', revision: 2, name: 'Panel', status: 'ACTIVE', item_id: 9, product_code: 'PNL.001', product_name: 'PANEL CONTROL', base_unit: 'PCS', effective_date: null, lines_count: 4 }
const item = (id: number, code: string, description: string) => ({ id, code, description, unit: 'PCS', available: 3, stock_known: true, active_bom_id: null })

function mockApi() {
  vi.spyOn(api, 'get').mockImplementation((url: string, cfg?) => {
    if (url === '/api/me') return Promise.resolve({ data: { user: { id: 1, name: 'Budi', roles: ['admin_gudang'], permissions: ['mrp.view', 'mrp.create'] } } }) as never
    if (url === '/api/mrp/boms') return Promise.resolve({ data: { data: [bom], meta: { page: 1, per_page: 20, total: 1, last_page: 1 } } }) as never
    if (url === '/api/mrp/items') return Promise.resolve({ data: { data: [(cfg?.params as { q?: string } | undefined)?.q === 'baut' ? item(21, 'BLT.001', 'BAUT') : item(20, 'RAK.001', 'RAK BESI')] } }) as never
    return Promise.resolve({ data: { data: [] } }) as never
  })
  return vi.spyOn(api, 'post').mockResolvedValue({ data: { data: { id: 1, number: 'MO/26/XI/001' } } } as never)
}

describe('New Manufacturing Order', () => {
  beforeEach(() => localStorage.setItem('stockwise_token', 't'))
  afterEach(() => { vi.restoreAllMocks(); localStorage.clear() })

  it('from a BoM: the BoM is picked and its product follows', async () => {
    const post = mockApi()
    renderWithProviders(<MoFormModal open onClose={() => {}} />)
    expect(await screen.findByRole('radio', { name: /From BoM/ })).toBeChecked()
    await userEvent.click(screen.getByLabelText('BoM', { selector: 'input' }))
    await userEvent.click(await screen.findByText('PANEL CONTROL'))
    await userEvent.type(screen.getByLabelText(/Planned quantity/), '2')
    await userEvent.click(screen.getByRole('button', { name: 'Create' }))
    const body = post.mock.calls[0][1] as Record<string, unknown>
    expect([body.bom_id, body.without_bom, body.planned_qty]).toEqual([5, undefined, '2'])
  })

  it('without a BoM: the product and at least one material are typed in', async () => {
    const post = mockApi()
    renderWithProviders(<MoFormModal open onClose={() => {}} />)
    await userEvent.click(await screen.findByRole('radio', { name: /Without BoM/ }))
    await userEvent.type(screen.getByPlaceholderText('Search a product…'), 'rak')
    await userEvent.click(await screen.findByText(/RAK BESI/))
    await userEvent.type(screen.getByLabelText(/Planned quantity/), '1')
    await userEvent.click(screen.getByRole('button', { name: 'Create' }))
    expect(screen.getByPlaceholderText(/^Add a material/)).toHaveFocus()
    expect(post).not.toHaveBeenCalled()

    await userEvent.type(screen.getByPlaceholderText('Add a material…'), 'baut')
    await userEvent.click(await screen.findByText(/BAUT/))
    await userEvent.type(screen.getByLabelText('Quantity of BLT.001'), '12,5')
    // the estimated leftover of each material is asked too (0 when none)
    await userEvent.click(screen.getByRole('button', { name: 'Create' }))
    expect(await screen.findByText(/Fill in the estimated leftover of BLT.001/)).toBeInTheDocument()
    expect(post).not.toHaveBeenCalled()
    await userEvent.type(screen.getByLabelText('Estimated leftover of BLT.001'), '1,5')
    await userEvent.click(screen.getByRole('button', { name: 'Create' }))
    const body = post.mock.calls[0][1] as Record<string, unknown>
    expect([body.item_id, body.without_bom, body.components, body.leftovers]).toEqual([20, true, [{ item_id: 21, qty: '12.5' }], [{ item_id: 21, qty: '1.5' }]])
  })
})
