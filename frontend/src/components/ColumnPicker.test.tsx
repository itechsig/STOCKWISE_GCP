import { QueryClient, QueryClientProvider } from '@tanstack/react-query'
import { fireEvent, render, screen } from '@testing-library/react'
import { expect, it } from 'vitest'
import { DataTable } from './DataTable'

it('a table hides the unticked columns and remembers it; the first column and the buttons stay', () => {
  const cols = ['number', 'customer', 'total'].map((k) => ({ key: k, header: k, cell: () => `${k} 1` })).concat([{ key: 'edit', header: 'edit', cell: () => 'edit 1' }])
  const table = () => render(<QueryClientProvider client={new QueryClient()}><DataTable columns={cols} rows={[{ id: 1 }]} rowKey={(r) => r.id} pickColumns="t" /></QueryClientProvider>)
  const first = table()
  fireEvent.click(screen.getByRole('button', { name: 'Columns' }))
  expect(screen.getAllByRole('checkbox')).toHaveLength(2)
  fireEvent.click(screen.getByLabelText('customer'))
  expect(screen.queryByText('customer 1')).toBeNull()
  fireEvent.keyDown(window, { key: 'Escape' })
  expect(screen.queryAllByRole('checkbox')).toHaveLength(0)
  first.unmount()
  table()
  expect(screen.queryByText('customer 1')).toBeNull()
  expect(screen.getByText('total 1')).toBeTruthy()
})
