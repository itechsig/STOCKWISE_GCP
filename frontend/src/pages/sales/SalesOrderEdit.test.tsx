import { expect, it, vi } from 'vitest'
import { fireEvent, render, screen } from '@testing-library/react'
import { MemoryRouter, Route, Routes } from 'react-router-dom'
import { QueryClient, QueryClientProvider } from '@tanstack/react-query'
import { SalesOrderFormPage } from './SalesOrderFormPage'

const save = vi.fn()
const a = { id: 5, name: 'PT A', code: null, address: 'Jl. A', phone: null, email: null, tax_no: null, contact_person: null, terms_conditions: 'Terms A', is_active: true, locations: [] }
const b = { ...a, id: 6, name: 'PT B', address: 'Jl. B', terms_conditions: 'Terms B' }
const so = { id: 1, number: 'SO/1', status: 'DRAFT', customer: a, order_date: '2026-12-23', delivery_address: 'Jl. A', billing_address: 'Jl. A', terms_conditions: 'Terms A', delivery_method: 'PICKUP', ppn_rate: 11, price_from_si: true, attachments: [],
  lines: [{ id: 1, item_id: 9, item_code: 'BUK.001', description: 'BUKU', unit: 'BOX', base_unit: 'PCS', qty: 1.125, price: 0, discount_pct: 0, note: null }] }
vi.mock('@/features/salesOrders/api', () => ({ useCustomers: () => ({ data: [a, b] }), useSaveSo: () => ({ mutate: save, isPending: false }), useSo: () => ({ data: so }),
  useSiPrices: () => ({ data: { ready: true, prices: [] } }) }))
vi.mock('@/features/inventory/api', () => ({ useItemLookup: () => ({ data: [] }) }))
vi.mock('@/auth/AuthContext', () => ({ useAuth: () => ({ hasPermission: () => false }) }))
vi.mock('./CustomersPage', () => ({ CustomerForm: () => null }))

it('a draft opened again keeps its quantity, and another customer brings its own default terms', () => {
  render(<QueryClientProvider client={new QueryClient()}><MemoryRouter initialEntries={['/sales-orders/1/edit']}><Routes><Route path="/sales-orders/:id/edit" element={<SalesOrderFormPage />} /></Routes></MemoryRouter></QueryClientProvider>)
  expect(screen.getByLabelText('Quantity 1')).toHaveValue('1,125')
  fireEvent.click(screen.getByRole('button', { name: /Save draft/ }))
  expect(save.mock.calls[0][0].data.lines[0].qty).toBe('1.125')

  fireEvent.click(screen.getByLabelText('Change customer'))
  fireEvent.focus(screen.getByLabelText('Customer'))
  fireEvent.click(screen.getByText('PT B'))
  expect(screen.getByLabelText('Terms & Condition')).toHaveValue('Terms B')
  fireEvent.click(screen.getByRole('button', { name: /Save draft/ }))
  expect(save.mock.calls[1][0].data).toMatchObject({ customer_id: 6, billing_address: 'Jl. B', delivery_address: 'Jl. B', terms_conditions: 'Terms B' })
})
