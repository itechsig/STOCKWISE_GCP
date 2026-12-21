import { expect, it, vi } from 'vitest'
import { fireEvent, render, screen } from '@testing-library/react'
import { MemoryRouter } from 'react-router-dom'
import { QueryClient, QueryClientProvider } from '@tanstack/react-query'
import { SalesOrderFormPage } from './SalesOrderFormPage'

const save = vi.fn()
const customer = { id: 5, name: 'PT PELANGGAN', code: null, address: 'Jl. Satu', phone: null, email: null, tax_no: null, is_active: true }
vi.mock('@/features/salesOrders/api', () => ({ useCustomers: () => ({ data: [customer] }), useSaveSo: () => ({ mutate: save, isPending: false }), useSo: () => ({}),
  useSiPrices: () => ({ data: { ready: true, prices: [{ si_id: 1, item_id: 9, item_code: 'BUK.001', description: 'BUKU TULIS 58', unit: 'PCS', price: 5000, discount_pct: 10, non_stock: false, source: 'SQ/XII/26/001', date: '2026-12-01', every_customer: false }] } }) }))
vi.mock('@/features/inventory/api', () => ({ useItemLookup: (q: string) => ({ data: q.length < 2 ? [] : /tebal/i.test(q) ? [{ id: 11, code: 'BUK.002', description: 'BUKU TEBAL A5', unit: 'PCS' }]
  : /pensil/i.test(q) ? [] : [{ id: 9, code: 'BUK.001', description: 'BUKU TULIS 58', unit: 'PCS' }] }) }))
vi.mock('@/auth/AuthContext', () => ({ useAuth: () => ({ hasPermission: () => false }) }))
vi.mock('./CustomersPage', () => ({ CustomerForm: () => null }))

it('the price comes from Sales Information, never typed; an item without one asks for a quotation', () => {
  render(<QueryClientProvider client={new QueryClient()}><MemoryRouter><SalesOrderFormPage /></MemoryRouter></QueryClientProvider>)
  expect(screen.queryByLabelText(/^Price/)).toBeNull()
  fireEvent.focus(screen.getByLabelText('Customer'))
  fireEvent.click(screen.getByText('PT PELANGGAN'))

  const names = () => screen.getAllByPlaceholderText(/Search the Product Master/)
  // every item comes from the Product Master: what is typed searches it
  fireEvent.change(names()[0], { target: { value: 'buku tebal' } })
  fireEvent.click(screen.getByText('BUKU TEBAL A5'))
  fireEvent.change(screen.getByLabelText('Alias 1'), { target: { value: 'buku tebal sampul biru' } })
  fireEvent.change(screen.getByLabelText('Quantity 1'), { target: { value: '3' } })
  fireEvent.click(screen.getByRole('button', { name: /Add item/ }))
  fireEvent.change(names()[1], { target: { value: 'buku' } })
  fireEvent.click(screen.getAllByText(/BUKU TULIS 58/).at(-1)!)
  fireEvent.change(screen.getByLabelText('Quantity 2'), { target: { value: '2' } })
  expect(screen.getByText(/Rp 5.000 \/ PCS · disc. 10% · SQ\/XII\/26\/001/)).toBeInTheDocument()
  expect(screen.getByText('No price in Sales Information yet')).toBeInTheDocument()
  expect(screen.getByText(/1 item\(s\) without a price/)).toBeInTheDocument()
  expect(screen.getByText('Rp 9.000')).toBeInTheDocument()
  fireEvent.click(screen.getByRole('radio', { name: /Picked up by the customer/ }))

  // a name typed but not picked is not saved
  fireEvent.click(screen.getByRole('button', { name: /Add item/ }))
  fireEvent.change(names()[2], { target: { value: 'pensil' } })
  fireEvent.change(screen.getByLabelText('Quantity 3'), { target: { value: '1' } })
  fireEvent.click(screen.getByRole('button', { name: /Save draft/ }))
  expect(screen.getByText(/Item 3 \(pensil\): pick it from the Product Master/)).toBeInTheDocument()
  expect(save).not.toHaveBeenCalled()
  fireEvent.click(screen.getByRole('button', { name: 'Remove item 3' }))

  fireEvent.click(screen.getByRole('button', { name: /Save draft/ }))
  expect(save.mock.calls[0][0].data.delivery_method).toBe('PICKUP')
  expect(save.mock.calls[0][0].data.lines).toMatchObject([
    { item_id: 11, description: 'BUKU TEBAL A5', qty: '3', unit: 'PCS', alias: 'buku tebal sampul biru' },
    { item_id: 9, description: 'BUKU TULIS 58', qty: '2', unit: 'PCS', alias: null },
  ])
})
