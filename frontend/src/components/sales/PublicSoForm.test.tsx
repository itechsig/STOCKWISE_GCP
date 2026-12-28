import { expect, it, vi } from 'vitest'
import { fireEvent, render, screen, waitFor } from '@testing-library/react'
import { QueryClient, QueryClientProvider } from '@tanstack/react-query'
import { PublicSoForm } from './PublicSoForm'

const post = vi.fn(async (url: string, _body?: unknown) => { void _body
  if (url.endsWith('/customers')) return { data: { data: [{ id: 5, name: 'PT PELANGGAN', code: null, address: 'Jl. Satu' }] } }
  if (url.endsWith('/items')) return { data: { data: [{ id: 9, code: 'PEN.001', description: 'PULPEN BIRU', unit: 'PCS' }] } }
  return { data: { data: { number: 'SO/26/XI/009' } } }
})
vi.mock('@/lib/api', () => ({ api: { post: (url: string, body: unknown) => post(url, body) }, apiErrorMessage: () => 'x' }))

it('a Sales Order link: the customer, the items picked from the Product Master, sent', async () => {
  render(<QueryClientProvider client={new QueryClient()}><PublicSoForm token="t" session="s" me={{ name: 'SARI', username: 'sari', contact: null, divisi: null, position: null }} onSignOut={() => {}} onExpired={() => {}} /></QueryClientProvider>)
  fireEvent.focus(screen.getByLabelText('Customer *'))
  fireEvent.click(await screen.findByText('PT PELANGGAN'))
  expect(screen.getByLabelText('Delivery address')).toHaveValue('Jl. Satu')
  fireEvent.change(screen.getByPlaceholderText(/Search the Product Master/), { target: { value: 'pulpen biru' } })
  fireEvent.change(screen.getByLabelText('Quantity 1'), { target: { value: '5' } })
  // typed, not picked: not sent
  fireEvent.change(screen.getByLabelText('Delivery method'), { target: { value: 'COURIER' } })
  fireEvent.click(screen.getByRole('button', { name: /Send Sales Order/ }))
  expect(document.activeElement).toHaveAttribute('aria-invalid', 'true')
  fireEvent.focus(screen.getByPlaceholderText(/Search the Product Master/))
  fireEvent.click(await screen.findByText('PULPEN BIRU'))
  fireEvent.change(screen.getByLabelText('Alias 1'), { target: { value: 'pena biru' } })
  fireEvent.change(screen.getByLabelText('Delivery note'), { target: { value: 'JNE' } })
  fireEvent.click(screen.getByRole('button', { name: /Send Sales Order/ }))
  await waitFor(() => expect(screen.getByText('SO/26/XI/009')).toBeInTheDocument())
  expect(post.mock.calls.find((c) => c[0].endsWith('/sales-order'))![1]).toMatchObject({ session: 's', customer_id: 5, delivery_method: 'COURIER', delivery_note: 'JNE', lines: [{ item_id: 9, description: 'PULPEN BIRU', qty: '5', alias: 'pena biru' }] })
})
