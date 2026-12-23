import { describe, expect, it } from 'vitest'
import { fireEvent, render, screen } from '@testing-library/react'
import { LastUpdate } from './LastUpdate'

const updates = [{ price: 1000, unit: 'KG', at: '2026-11-20T03:00:00+07:00', by: 'Budi', note: null }, { price: 900, unit: 'KG', at: '2026-10-01T03:00:00+07:00', by: 'Sari', note: 'nego' }]

describe('the last update under a price', () => {
  it('says when, and how far a price being set is from it', () => {
    render(<LastUpdate updates={updates} now={1100} unit="KG" label="Baut" />)
    expect(screen.getByText(/Last update 20 Nov 2026/)).toBeInTheDocument()
    expect(screen.getByText(/▲ 10%/)).toBeInTheDocument()
    fireEvent.click(screen.getByRole('button', { name: 'Last price updates of Baut' }))
    expect(screen.getByText('Sari')).toBeInTheDocument()
    expect(screen.getByText('nego')).toBeInTheDocument()
  })

  it('never compares another unit, and says when there is none', () => {
    const { rerender } = render(<LastUpdate updates={updates} now={50} unit="PCS" label="Baut" />)
    expect(screen.queryByText(/%/)).toBeNull()
    expect(screen.getByText(/1\.000,00 · 1 KG/)).toBeInTheDocument()
    rerender(<LastUpdate updates={[]} now={50} label="Baut" />)
    expect(screen.getByText('No earlier price')).toBeInTheDocument()
  })
})
