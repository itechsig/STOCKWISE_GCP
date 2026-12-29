import { describe, expect, it, vi } from 'vitest'
import { fireEvent, render, screen } from '@testing-library/react'
import { MemoryRouter } from 'react-router-dom'
import { HandoverDialog, ApprovalActions } from './ApprovalActions'
import { OriginBadge } from './OriginBadge'

const ready = vi.hoisted(() => vi.fn())
vi.mock('@/features/itemRequests/api', async (real) => ({ ...(await real<object>()), useReadyToShip: () => ({ mutate: ready, isPending: false }), useHandover: () => ({ mutate: vi.fn(), isPending: false }), useDecideRequest: () => ({ mutate: vi.fn(), isPending: false }) }))
vi.mock('@/features/npbg/api', () => ({ useNpbgSerials: () => ({ data: undefined, isLoading: false }) }))
vi.mock('@/components/itemRequests/SignaturePad', () => ({ SignaturePad: () => <div>sign</div> }))

const origin = { type: 'SO' as const, id: 1, label: 'Sales Order', number: 'SO/26/XI/001', customer: 'PT ODEV', address: 'JL ANU' }
const req = { id: 1, number: 'REQ/1', status: 'DISIAPKAN' as const, requester_name: 'Sari', can_approve: false, can_handover: true, fulfillments: [] }

describe('the goods of a Sales Order', () => {
  it('are shipped to the customer, by whoever takes them along', () => {
    render(<HandoverDialog open onClose={() => {}} req={{ ...req, origin }} />)
    expect(screen.getByText('Pickup')).toBeInTheDocument()
    expect(screen.getByText('PT ODEV')).toBeInTheDocument()
    expect(screen.getByText('JL ANU')).toBeInTheDocument()
    expect(screen.getByLabelText('Taken by')).toHaveValue('') // never the salesperson
    expect(screen.queryByText('Recipient signature')).toBeNull()
  })

  it('an ordinary request is still handed over to its requester', () => {
    render(<HandoverDialog open onClose={() => {}} req={req} />)
    expect(screen.getByText('Recipient signature')).toBeInTheDocument()
    expect(screen.getByText('Sari')).toBeInTheDocument()
    expect(screen.queryByLabelText('Taken by')).toBeNull()
  })

  it('are first made ready to ship, with or without a photo, then picked up', () => {
    const f = { id: 7, seq: 1, status: 'DISIAPKAN' as const, no_npbg: 'DO/1', lines: [{ id: 1, line_id: 1, deskripsi: 'BOLT', satuan: 'PCS', qty: 2, handed_qty: null, npbg_id: null }] as never }
    const { rerender } = render(<MemoryRouter><ApprovalActions req={{ ...req, origin, fulfillments: [f] }} /></MemoryRouter>)
    fireEvent.click(screen.getByRole('button', { name: 'Ready to ship' }))
    fireEvent.click(screen.getAllByRole('button', { name: 'Ready to ship' }).at(-1)!)
    expect(ready.mock.calls[0][0]).toBeNull()
    rerender(<MemoryRouter><ApprovalActions key="2" req={{ ...req, origin, fulfillments: [{ ...f, status: 'SIAP' }] }} /></MemoryRouter>)
    expect(screen.getByRole('button', { name: 'Pickup' })).toBeInTheDocument()
  })

  it('reads Pickup or Handover, and the badge says which', () => {
    const { rerender } = render(<MemoryRouter><ApprovalActions req={{ ...req, origin }} /></MemoryRouter>)
    expect(screen.getByRole('button', { name: 'Pickup' })).toBeInTheDocument()
    rerender(<MemoryRouter><ApprovalActions req={req} /></MemoryRouter>)
    expect(screen.getByRole('button', { name: 'Handover' })).toBeInTheDocument()
    rerender(<><OriginBadge origin={origin} withNumber /><OriginBadge /></>)
    expect(screen.getByText('Sales Order SO/26/XI/001')).toBeInTheDocument()
    expect(screen.getByText('Item Request')).toBeInTheDocument()
  })
})
