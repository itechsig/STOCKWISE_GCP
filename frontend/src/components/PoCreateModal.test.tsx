import { beforeEach, describe, expect, it, vi } from 'vitest'
import { fireEvent, render, screen } from '@testing-library/react'
import { MemoryRouter } from 'react-router-dom'
import { PoCreateModal } from './PoCreateModal'

const create = vi.fn()
const direct = vi.fn()
const pi = (price: number) => ({ vendor_id: 7, vendor_name: 'PT VENDOR', unit_price: price, po_unit: 'PCS', po_unit_id: 1, po_qty: 4, ratio: 1, base_unit: null, variable: false, need_base: 4, price_type: null, ppn_rate: null, valid_until: null })
const line = (id: number, description: string, no: string, price?: number) => ({ id, item_id: id, item_code: `C${id}`, description, qty: 4, unit: 'PCS', unit_id: 1, stage: 'SIAP', po: null, ppb: { id: 1, no_ppb: no, divisi: 'IT', peminta: 'Budi', tgl_ppb: null, tgl_diperlukan: null }, pi: price ? pi(price) : null, quotes: [] })
const lines = [line(1, 'Bearing', 'PR/001', 1000), line(2, 'Kabel', 'PR/001', 2000), line(3, 'Baut', 'PR/001'), line(4, 'Cat', 'PR/002', 500), { ...line(5, 'Lampu', 'PR/001'), pi: { ...pi(9), vendor_id: 8, vendor_name: 'PT LAIN' } },
  { ...line(6, 'Oli', 'PR/003'), pi: { ...pi(9), vendor_id: 8, vendor_name: 'PT LAIN' } }]

vi.mock('@/features/poDrafts/api', () => ({ usePoDraftLines: () => ({ data: { data: lines, meta: {} }, isLoading: false }), usePoDraftActions: () => ({ createPo: { mutate: create, isPending: false } }) }))
vi.mock('@/features/purchasing/api', () => ({ useCreatePo: () => ({ mutate: direct, isPending: false }), usePoSuppliers: () => ({ data: { data: [{ id: 7, name: 'PT VENDOR', address: 'Jl. Satu 1', phone: '0812', email: null, items: 1, waiting: 3 }, { id: 8, name: 'PT LAIN', address: null, phone: null, email: null, items: 0, waiting: 1 }], meta: { ship_to_ready: true, places: [{ key: 'site-1', name: 'Pusat', address: 'Jl. Pusat', site_id: 1 }] } } }), usePoSupplierItems: (id: number | null) => ({ data: id === 7 ? [{ item_id: 11, code: 'X.1', description: 'Bearing X', price: 1500, unit: 'PCS', stock_unit: 'PCS', variable: false, updates: [] }] : [] }) }))
vi.mock('@/pages/PriceListDraftPages', () => ({ NewDraftModal: () => null }))
vi.mock('@/auth/AuthContext', () => ({ useAuth: () => ({ hasPermission: () => true }) }))

const open = (props: Partial<Parameters<typeof PoCreateModal>[0]> = {}) => render(<MemoryRouter><PoCreateModal mode="PR" onClose={() => {}} onDone={() => {}} {...props} /></MemoryRouter>)

/** the Purchase Request field opens the popup list: tick the numbers, use them */
const pickPrs = (...nos: string[]) => {
  fireEvent.click(screen.getByLabelText(/pick approved Purchase Requests|Add or remove Purchase Requests/))
  for (const no of nos) {
    fireEvent.click(screen.getByRole('checkbox', { name: new RegExp(no) }))
    // ticked: the popup of its items, all ticked
    if (screen.queryByText(`Items of ${no}`)) fireEvent.click(screen.getByRole('button', { name: /^Use \d+ items?$/ }))
  }
  fireEvent.click(screen.getByRole('button', { name: /^Use .*Purchase Request|^Use none$/ }))
}

const supplier = (name: string) => { fireEvent.click(screen.getByRole('button', { name: 'Supplier' })); fireEvent.click(screen.getByText(new RegExp(`^${name}`))) }

describe('Create PO', () => {
  beforeEach(() => create.mockClear())

  it('starts from a Purchase Request number; a deleted item is not ordered and can be put back', () => {
    open()
    expect(screen.queryByText('PR/001')).toBeNull() // the supplier first
    supplier('PT VENDOR')
    expect(screen.getByLabelText('Supplier address')).toHaveValue('Jl. Satu 1')
    expect(screen.queryByLabelText('Qty Bearing')).toBeNull()
    pickPrs('PR/001')
    expect(screen.getByLabelText('Qty Bearing')).toHaveValue('4')
    expect(screen.queryByLabelText('Qty Cat')).toBeNull()
    expect(screen.getByText(/No Purchase Information yet/)).toBeInTheDocument() // Baut
    expect(screen.getByText(/^Lampu/).textContent).toContain('PT LAIN')
    expect(screen.queryByLabelText('Qty Lampu')).toBeNull()

    fireEvent.click(screen.getByLabelText('Delete Kabel'))
    expect(screen.getByText(/stays in the Purchase Request/)).toBeInTheDocument()
    fireEvent.click(screen.getByRole('button', { name: /Create PO & submit/ }))
    expect(create.mock.calls[0][0]).toMatchObject({ vendor_id: 7, site_id: 1, supplier_address: 'Jl. Satu 1', ship_to_name: 'Pusat', ship_to_address: 'Jl. Pusat', line_ids: [1], lines: [{ id: 1, qty: 4 }] })

    fireEvent.click(screen.getByText('Put back'))
    fireEvent.click(screen.getByRole('button', { name: /Create PO & submit/ }))
    expect(create.mock.calls[1][0].line_ids).toEqual([1, 2])
  })

  it('opened with ticked items: only those, the rest of their Purchase Request is left out', () => {
    open({ lineIds: [2] })
    expect(screen.getByLabelText('Qty Kabel')).toBeInTheDocument()
    expect(screen.queryByLabelText('Qty Bearing')).toBeNull()
    expect(screen.getByText(/Not in this PO \(3\)/)).toBeInTheDocument()
  })

  it('a Purchase Request ticked opens its items: some are chosen, then another request is added; X unticks it', () => {
    open()
    supplier('PT VENDOR')
    fireEvent.click(screen.getByLabelText(/pick approved Purchase Requests/))
    fireEvent.click(screen.getByRole('checkbox', { name: /PR\/001/ }))
    expect(screen.getByText('Items of PR/001')).toBeInTheDocument()
    fireEvent.click(screen.getByRole('checkbox', { name: /^Kabel/ }))
    fireEvent.click(screen.getByRole('button', { name: 'Use 3 items' }))
    expect(screen.getByRole('button', { name: 'Choose items of PR/001' })).toHaveTextContent('3 of 4 items')
    // another one, closed with X: not ticked
    fireEvent.click(screen.getByRole('checkbox', { name: /PR\/003/ }))
    fireEvent.click(screen.getAllByRole('button', { name: 'Close' }).at(-1)!)
    expect(screen.getByRole('checkbox', { name: /PR\/003/ })).not.toBeChecked()
    fireEvent.click(screen.getByRole('checkbox', { name: /PR\/002/ }))
    fireEvent.click(screen.getByRole('button', { name: 'Use 1 item' }))
    fireEvent.click(screen.getByRole('button', { name: 'Use 2 Purchase Requests' }))
    expect(screen.getByLabelText('Qty Bearing')).toBeInTheDocument()
    expect(screen.getByLabelText('Qty Cat')).toBeInTheDocument()
    expect(screen.queryByLabelText('Qty Kabel')).toBeNull()
    expect(screen.getByText(/Not in this PO \(1\)/)).toBeInTheDocument()
  })

  it('or from items, at the pick of the Purchase Information; without one it cannot be ordered', () => {
    open()
    fireEvent.click(screen.getByRole('radio', { name: 'From items' }))
    expect(screen.queryByLabelText(/pick approved Purchase Requests/)).toBeNull()
    expect(screen.queryByLabelText(/^Price/)).toBeNull() // never typed
    supplier('PT VENDOR')
    // typed in the field: the popup opens with it, searched flexibly (a typo, no punctuation in the code)
    fireEvent.change(screen.getByLabelText(/add items/), { target: { value: 'bearng' } })
    expect(screen.getByLabelText('Search code, name, size, brand…')).toHaveValue('bearng')
    fireEvent.click(screen.getByRole('checkbox', { name: /Bearing X/ }))
    fireEvent.click(screen.getByRole('button', { name: 'Use 1 item' }))
    fireEvent.change(screen.getByLabelText('Qty Bearing X'), { target: { value: '3' } })
    fireEvent.click(screen.getByRole('button', { name: /Create PO & submit/ }))
    expect(direct.mock.calls[0][0]).toMatchObject({ vendor_id: 7, site_id: 1, ship_to_name: 'Pusat', items: [{ item_id: 11, qty: 3 }] })
  })

  it('the popup lists every approved Purchase Request, before a supplier too: several are ticked and the supplier comes from their PI', () => {
    open()
    fireEvent.click(screen.getByLabelText(/pick approved Purchase Requests/))
    expect(screen.getByText(/1 no PI yet/)).toBeInTheDocument() // PR/001: Baut
    fireEvent.click(screen.getByRole('checkbox', { name: /^All/ }))
    fireEvent.click(screen.getByRole('button', { name: 'Use 3 Purchase Requests' }))
    // most of them are priced for PT VENDOR: it is the supplier
    expect(screen.getByLabelText('Qty Bearing')).toBeInTheDocument()
    expect(screen.getByLabelText('Qty Cat')).toBeInTheDocument()
    expect(screen.getByText(/Priced for another supplier \(2\)/)).toBeInTheDocument() // Lampu, Oli
    expect(screen.getByRole('button', { name: /Create PI for these/ })).toBeInTheDocument()
    // the others: the same PO made for their supplier instead
    fireEvent.click(screen.getByRole('button', { name: 'Make this PO for PT LAIN' }))
    expect(screen.getByLabelText('Qty Lampu')).toBeInTheDocument()
    expect(screen.queryByLabelText('Qty Bearing')).toBeNull()
    // unticked again: out of the PO
    pickPrs('PR/001')
    expect(screen.queryByLabelText('Qty Lampu')).toBeNull()
    expect(screen.getByLabelText('Qty Oli')).toBeInTheDocument()
  })
})
