import { useState } from 'react'
import { describe, expect, it } from 'vitest'
import { fireEvent, render, screen } from '@testing-library/react'
import { SerialPicker, type PickableSerial } from './SerialPicker'

const stock: PickableSerial[] = [{ serial: 'A1', source: 'RI', expired: null }]

function Host({ need, allowTyped }: { need: number; allowTyped?: boolean }) {
  const [picked, setPicked] = useState<string[]>([])
  const typed = picked.filter((p) => !stock.some((s) => s.serial === p)).map((serial) => ({ serial, source: 'TYPED' as const, expired: null }))
  return <><SerialPicker serials={[...typed, ...stock]} loading={false} need={need} picked={picked} onChange={setPicked} allowTyped={allowTyped} /><output data-testid="picked">{picked.join('|')}</output></>
}
const type = (v: string) => fireEvent.change(screen.getByLabelText('Type or search serial number'), { target: { value: v } })
const add = () => fireEvent.click(screen.getByRole('button', { name: 'Add' }))

describe('serial numbers going out', () => {
  it('adds one typed from the label, once, and counts only recorded ones as in stock', () => {
    render(<Host need={2} allowTyped />)
    type('OLD-1'); add()
    type('old-1'); add()
    type('a1'); fireEvent.keyDown(screen.getByLabelText('Type or search serial number'), { key: 'Enter' })
    expect(screen.getByTestId('picked')).toHaveTextContent('OLD-1|A1')
    expect(screen.getByText(/2 of 2 selected · 1 in stock/)).toBeInTheDocument()
    type('B;C')
    expect(screen.getByRole('button', { name: 'Add' })).toBeDisabled()
  })

  it('has no typing when every unit is recorded', () => {
    render(<Host need={1} />)
    expect(screen.queryByRole('button', { name: 'Add' })).toBeNull()
    fireEvent.click(screen.getByRole('checkbox'))
    expect(screen.getByTestId('picked')).toHaveTextContent('A1')
  })
})
