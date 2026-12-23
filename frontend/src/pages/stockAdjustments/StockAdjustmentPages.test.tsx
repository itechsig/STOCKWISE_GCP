import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'
import { screen, waitFor, within } from '@testing-library/react'
import userEvent from '@testing-library/user-event'
import { AxiosError } from 'axios'
import { Route, Routes } from 'react-router-dom'
import { api } from '@/lib/api'
import { renderWithProviders } from '@/test/utils'
import { StockAdjustmentDetailPage } from './StockAdjustmentDetailPage'
import { StockAdjustmentFormPage } from './StockAdjustmentFormPage'

// the Chatter has its own feed and tests
vi.mock('@/components/documents/Chatter', () => ({ Chatter: () => null }))
const confirm = vi.hoisted(() => vi.fn(() => Promise.resolve(true)))
vi.mock('@/components/ui/confirm', () => ({ confirmDialog: confirm }))

const no = { edit: false, submit: false, decide: false, post: false, reopen: false, cancel: false, reverse: false, mark_accurate: false }
const doc = {
  id: 5, number: 'ADJ/26/XI/001', date: '2026-11-24', warehouse: { id: 1, code: 'GUDANG 4', name: 'GUDANG 4' }, reason: 'DAMAGED', reason_label: 'Damaged Goods', notes: null, status: 'SUBMITTED',
  created_by: 'Budi', created_at: null, submitted_by: 'Budi', submitted_at: null, approved_by: null, approved_at: null, approval_note: null, rejected_by: null, rejected_at: null, reject_reason: null,
  posted_by: null, posted_at: null, cancelled_by: null, cancelled_at: null, cancel_reason: null, accurate_recorded: false, reversal_of: null, reversals: [],
  lines_count: 1, lines: 1, differ: 1, plus_qty: 0, minus_qty: -10, net_qty: -10, conflicts: [], can: no, events: [],
  items: [{ id: 1, item_id: 9, code: 'BRG.1', description: 'Bearing', unit: 'PCS', system_qty: 100, actual_qty: 90, difference: -10, note: null, current_qty: 100, stock_before: null, stock_after: null, stock_movement_id: null }],
}

function mockApi(detail: object = doc) {
  vi.spyOn(api, 'get').mockImplementation((url: string) => {
    if (url === '/api/me') return Promise.resolve({ data: { user: { id: 1, name: 'Budi', roles: [], permissions: ['adjustment.view', 'adjustment.create'] } } }) as never
    if (url === '/api/stock-adjustments/5') return Promise.resolve({ data: { data: detail } }) as never
    if (url === '/api/stock-adjustments/form-options') return Promise.resolve({ data: { data: { warehouses: [{ id: 1, code: 'GUDANG 4', name: 'GUDANG 4' }], reasons: [{ key: 'DAMAGED', label: 'Damaged Goods' }, { key: 'OTHER', label: 'Other' }] } } }) as never
    if (url === '/api/stock-adjustments/items') return Promise.resolve({ data: { data: [{ id: 9, code: 'BRG.1', description: 'Bearing', unit: 'PCS', system_qty: 100 }] } }) as never
    return Promise.resolve({ data: { data: [] } }) as never
  })
}
const open = (route: string) => renderWithProviders(
  <Routes>
    <Route path="/stock-adjustments/new" element={<StockAdjustmentFormPage />} />
    <Route path="/stock-adjustments/:id" element={<StockAdjustmentDetailPage />} />
  </Routes>, { route })

describe('Stock Adjustment', () => {
  beforeEach(() => { localStorage.setItem('stockwise_token', 't'); confirm.mockClear() })
  afterEach(() => { vi.restoreAllMocks(); localStorage.clear() })

  it('the form works the difference out as it is typed, and only sends what was found', async () => {
    mockApi()
    const post = vi.spyOn(api, 'post').mockResolvedValue({ data: { data: { ...doc, status: 'DRAFT' } } } as never)
    open('/stock-adjustments/new')
    await userEvent.click(await screen.findByRole('button', { name: /Submit for approval/ }))
    expect(document.getElementById('adj-wh')).toHaveFocus()
    await screen.findByRole('option', { name: 'Damaged Goods' })
    await userEvent.selectOptions(screen.getByLabelText('Warehouse *'), '1')
    await userEvent.selectOptions(screen.getByLabelText('Reason *'), 'DAMAGED')
    await userEvent.type(screen.getByLabelText('Add item'), 'brg')
    await userEvent.click(await screen.findByRole('button', { name: /BRG\.1/ }))

    const actual = screen.getByLabelText('Actual quantity of BRG.1')
    await userEvent.type(actual, 'x')
    await userEvent.click(screen.getByRole('button', { name: /Save draft/ }))
    expect(screen.getByLabelText('Actual quantity of BRG.1')).toHaveAttribute('aria-invalid', 'true')
    expect(post).not.toHaveBeenCalled()
    await userEvent.clear(actual)
    await userEvent.type(actual, '105')
    expect(screen.getByLabelText('Difference of BRG.1')).toHaveTextContent('+5')
    await userEvent.clear(actual)
    await userEvent.type(actual, '92,5')
    expect(screen.getByLabelText('Difference of BRG.1')).toHaveTextContent('-7,5')

    await userEvent.click(screen.getByRole('button', { name: /Submit for approval/ }))
    await waitFor(() => expect(post).toHaveBeenCalledWith('/api/stock-adjustments/5/submit', {}))
    expect(confirm).toHaveBeenCalledTimes(1)
    expect(post.mock.calls[0]).toEqual(['/api/stock-adjustments', expect.objectContaining({ warehouse_id: 1, reason: 'DAMAGED', lines: [{ item_id: 9, actual_qty: 92.5, note: null }] })])
  })

  it('shows only what the server lets this user do', async () => {
    mockApi()
    open('/stock-adjustments/5')
    expect(await screen.findByRole('heading', { name: 'ADJ/26/XI/001' })).toBeInTheDocument()
    expect(screen.getByText('Pending Approval')).toBeInTheDocument()
    for (const name of ['Approve', 'Reject', /Post to stock/, /Edit/, /Cancel/]) expect(screen.queryByRole('button', { name })).not.toBeInTheDocument()
  })

  it('a rejection needs a reason', async () => {
    mockApi({ ...doc, can: { ...no, decide: true } })
    const post = vi.spyOn(api, 'post').mockResolvedValue({ data: { data: doc } } as never)
    open('/stock-adjustments/5')
    await userEvent.click(await screen.findByRole('button', { name: 'Reject' }))
    const dialog = await screen.findByRole('dialog')
    await userEvent.click(within(dialog).getByRole('button', { name: 'Reject' }))
    expect(post).not.toHaveBeenCalled()
    await userEvent.type(within(dialog).getByLabelText('Reason *'), 'hitung ulang')
    await userEvent.click(within(dialog).getByRole('button', { name: 'Reject' }))
    await waitFor(() => expect(post).toHaveBeenCalledWith('/api/stock-adjustments/5/reject', { reason: 'hitung ulang' }))
  })

  it('asks before posting, and says why a posting is refused', async () => {
    mockApi({ ...doc, status: 'APPROVED', can: { ...no, post: true }, conflicts: ['Stok BRG.1 berubah dari 100 menjadi 95.'], items: [{ ...doc.items[0], current_qty: 95 }] })
    const post = vi.spyOn(api, 'post').mockRejectedValue(new AxiosError('x', '422', undefined, undefined, { status: 422, data: { message: 'x', errors: { posting: ['Posting dibatalkan, stok tidak berubah.'] } } } as never))
    open('/stock-adjustments/5')
    expect(await screen.findByText('Stok BRG.1 berubah dari 100 menjadi 95.')).toBeInTheDocument()
    expect(screen.getByText('now 95')).toBeInTheDocument()
    confirm.mockResolvedValueOnce(false)
    await userEvent.click(screen.getByRole('button', { name: /Post to stock/ }))
    expect(post).not.toHaveBeenCalled()
    await userEvent.click(screen.getByRole('button', { name: /Post to stock/ }))
    expect(await screen.findByRole('alert')).toHaveTextContent('Posting dibatalkan')
  })
})
