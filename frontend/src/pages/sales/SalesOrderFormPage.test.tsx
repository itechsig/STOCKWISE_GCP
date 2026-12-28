import { expect, it, vi } from 'vitest'
import { fireEvent, render, screen, waitFor } from '@testing-library/react'
import { MemoryRouter } from 'react-router-dom'
import { QueryClient, QueryClientProvider } from '@tanstack/react-query'
import { SalesOrderFormPage } from './SalesOrderFormPage'

const save = vi.fn()
const customer = { id: 5, name: 'PT PELANGGAN', code: null, address: 'Jl. Satu', phone: null, email: null, tax_no: null, contact_person: 'Budi', terms_conditions: 'Franco gudang', is_active: true, locations: [{ id: 1, name: 'Tutup', address: 'Jl. Tutup', contact_person: null, phone: null, is_active: false }] }
vi.mock('@/features/salesOrders/api', () => ({ useCustomers: () => ({ data: [customer] }), useSaveSo: () => ({ mutate: save, isPending: false }), useSo: () => ({}),
  useSiPrices: () => ({ data: { ready: true, lineActions: true, prices: [{ si_id: 1, item_id: 9, item_code: 'BUK.001', description: 'BUKU TULIS 58', unit: 'PCS', price: 5000, discount_pct: 10, non_stock: false, source: 'SQ/XII/26/001', date: '2026-12-01', every_customer: false }] } }) }))
vi.mock('@/features/inventory/api', () => ({ useItemLookup: (q: string) => ({ data: q.length < 2 ? [] : /tebal/i.test(q) ? [{ id: 11, code: 'BUK.002', description: 'BUKU TEBAL A5', unit: 'PCS' }]
  : /pensil/i.test(q) ? [] : [{ id: 9, code: 'BUK.001', description: 'BUKU TULIS 58', unit: 'PCS' }] }) }))
vi.mock('@/features/nextNumber', () => ({ useNextNumber: () => 'SO/XII/26/007' }))
vi.mock('@/auth/AuthContext', () => ({ useAuth: () => ({ hasPermission: () => false }) }))
vi.mock('./CustomersPage', () => ({ CustomerForm: () => null }))

it('the price comes from Sales Information, never typed; an item without one asks for a quotation', async () => {
  render(<QueryClientProvider client={new QueryClient()}><MemoryRouter><SalesOrderFormPage /></MemoryRouter></QueryClientProvider>)
  expect(screen.queryByLabelText(/^Price/)).toBeNull()
  expect(screen.getByText('SO/XII/26/007')).toBeInTheDocument()
  fireEvent.focus(screen.getByLabelText('Customer'))
  fireEvent.click(screen.getByText('PT PELANGGAN'))
  // the customer's default terms, still to be changed; an address switched off is not offered
  expect(screen.getByLabelText('Terms & Condition')).toHaveValue('Franco gudang')
  fireEvent.change(screen.getByLabelText('Terms & Condition'), { target: { value: 'Franco gudang, 30 hari' } })
  expect(screen.queryByText(/Jl. Tutup/)).toBeNull()

  const names = () => screen.getAllByPlaceholderText(/Search the Product Master/)
  // every item comes from the Product Master: what is typed searches it
  fireEvent.change(names()[0], { target: { value: 'buku tebal' } })
  fireEvent.click(screen.getByText('BUKU TEBAL A5'))
  expect(screen.queryByLabelText(/Alias/)).toBeNull()
  fireEvent.change(screen.getByLabelText('Quantity 1'), { target: { value: '3' } })
  fireEvent.click(screen.getByRole('button', { name: /Add item/ }))
  fireEvent.change(names()[1], { target: { value: 'buku' } })
  fireEvent.click(screen.getAllByText(/BUKU TULIS 58/).at(-1)!)
  fireEvent.change(screen.getByLabelText('Quantity 2'), { target: { value: '2' } })
  expect(screen.getByText('Rp 5.000,00')).toBeInTheDocument()
  expect(screen.getByText('disc. 10%')).toBeInTheDocument()
  expect(screen.getByText(/SQ\/XII\/26\/001/)).toBeInTheDocument()
  expect(screen.getByText('No price in Sales Information yet')).toBeInTheDocument()
  expect(screen.getByText(/1 item\(s\) without a price/)).toBeInTheDocument()
  // the line's subtotal, and the total in the bar
  expect(screen.getAllByText('Rp 9.000,00')).toHaveLength(2)
  fireEvent.change(document.querySelector('#delivery-method')!, { target: { value: 'PICKUP' } })

  // a name typed but not picked is not saved
  fireEvent.click(screen.getByRole('button', { name: /Add item/ }))
  fireEvent.change(names()[2], { target: { value: 'pensil' } })
  fireEvent.change(screen.getByLabelText('Quantity 3'), { target: { value: '1' } })
  fireEvent.click(screen.getByRole('button', { name: /Save draft/ }))
  expect(screen.getByDisplayValue('pensil')).toHaveAttribute('aria-invalid', 'true')
  expect(save).not.toHaveBeenCalled()
  const menu = (action: string) => { fireEvent.click(screen.getByRole('button', { name: 'Row actions' })); fireEvent.click(screen.getByRole('menuitem', { name: action })) }
  const ask = vi.spyOn(window, 'confirm').mockReturnValue(true)
  fireEvent.click(screen.getByRole('button', { name: 'Delete row 3' }))
  await waitFor(() => expect(names()).toHaveLength(2))
  expect(ask).toHaveBeenCalledOnce()

  fireEvent.click(screen.getByRole('button', { name: /Save draft/ }))
  expect(save.mock.calls[0][0].data).toMatchObject({ delivery_method: 'PICKUP', billing_address: 'Jl. Satu', delivery_address: 'Jl. Satu', contact_person: 'Budi', terms_conditions: 'Franco gudang, 30 hari' })
  expect(save.mock.calls[0][0].data.lines).toMatchObject([
    { item_id: 11, description: 'BUKU TEBAL A5', qty: '3', unit: 'PCS' },
    { item_id: 9, description: 'BUKU TULIS 58', qty: '2', unit: 'PCS' },
  ])

  // the menu is on a section only (its title is asked for); an item has its bin
  expect(screen.queryByRole('button', { name: /Row actions/ })).toBeNull()
  fireEvent.click(screen.getByRole('button', { name: /Add a section/ }))
  menu('Hide Prices')
  fireEvent.click(screen.getByRole('button', { name: /Save draft/ }))
  expect(screen.getByLabelText('Section title')).toHaveAttribute('aria-invalid', 'true')
  fireEvent.change(screen.getByLabelText('Section title'), { target: { value: 'Buku tulis' } })
  fireEvent.click(screen.getByRole('button', { name: /Save draft/ }))
  expect(save.mock.calls[1][0].data.lines).toMatchObject([
    { line_type: 'ITEM', item_id: 11, hide_prices: false }, { item_id: 9, optional: false }, { line_type: 'SECT', description: 'Buku tulis', hide_prices: true },
  ])
})
