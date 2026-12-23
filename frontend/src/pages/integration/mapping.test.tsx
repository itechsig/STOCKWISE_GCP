import { describe, expect, it, vi } from 'vitest'
import { screen } from '@testing-library/react'
import { api } from '@/lib/api'
import { renderWithProviders } from '@/test/utils'
import { IntegrationGate } from './common'
import { pathsOf } from './mapping'

describe('API & Integration', () => {
  it('names the fields of a sample the way the server does', () => {
    expect(pathsOf({ id: 1, stock: { qty: 2 }, lines: [{ code: 'A' }], 'a.b': 3, none: [] })).toEqual(['id', 'stock.qty', 'lines[*].code', '["a.b"]', 'none'])
  })

  it('says so while the module is not active on this server', async () => {
    vi.spyOn(api, 'get').mockResolvedValue({ data: { data: { ready: false } } })
    renderWithProviders(<IntegrationGate><p>content</p></IntegrationGate>)
    expect(await screen.findByText(/not active yet/)).toBeInTheDocument()
    expect(screen.queryByText('content')).not.toBeInTheDocument()
  })
})
