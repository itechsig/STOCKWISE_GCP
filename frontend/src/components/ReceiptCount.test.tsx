import { useState } from 'react'
import { describe, expect, it, vi } from 'vitest'
import { fireEvent, render, screen } from '@testing-library/react'
import { ReceiptCount, EMPTY_COUNT, countPayload, countProblem, countWarning, stockUnits, type Count } from './ReceiptCount'
import type { LineConversion } from '@/features/ri/api'

vi.mock('@/features/ri/api', () => ({ useConversionHistory: () => ({ data: undefined, isLoading: true }) }))

const history = { unit: 'KG', base_unit: 'PCS', receipts: 4, average: 22, min: 20, max: 25, latest: 22, latest_at: '2026-11-20' }
const variable: LineConversion = { mode: 'VARIABLE', unit_ratio: null, base_unit: 'PCS', stock_unit: 'PCS', unit_problem: null, variable: true, history, warn_pct: 25, warn_min_receipts: 3 }
const fixed: LineConversion = { mode: 'FIXED', unit_ratio: 12, base_unit: 'PCS', stock_unit: 'PCS', unit_problem: null, history: null }

function Host({ conv, qty = '5' }: { conv: LineConversion; qty?: string }) {
  const [value, setValue] = useState<Count>(EMPTY_COUNT)
  const [typed, setTyped] = useState(qty)
  return <><ReceiptCount conv={conv} unit="KG" typedQty={Number(typed)} value={value} onChange={setValue} onQty={setTyped} label="Bolt" itemId={1} />
    <output data-testid="qty">{typed}</output><output data-testid="payload">{JSON.stringify(countPayload(conv.mode, value, Number(typed)))}</output></>
}

describe('units a line adds to stock (one serial number each)', () => {
  it('follows the fixed ratio, or the count', () => {
    expect(stockUnits('FIXED', EMPTY_COUNT, 1, 2)).toBe(2)
    expect(stockUnits('FIXED', EMPTY_COUNT, 3, null)).toBe(3)
    expect(stockUnits(undefined, EMPTY_COUNT, 3, undefined)).toBe(3)
    expect(stockUnits('VARIABLE', { ...EMPTY_COUNT, counted: '110' }, 5, null)).toBe(110)
    expect(stockUnits('FIXED', { ...EMPTY_COUNT, manual: true, counted: '3' }, 1, 2)).toBe(3)
  })
})

describe('actual count of a receipt', () => {
  it('is never filled in from the history', () => {
    render(<Host conv={variable} />)
    expect(screen.getByLabelText('Counted PCS Bolt')).toHaveValue('')
    expect(countProblem('VARIABLE', EMPTY_COUNT, 5, 'KG', 'PCS')).toContain('PCS were counted')
  })

  it('shows the actual ratio and sends the count', () => {
    render(<Host conv={variable} />)
    fireEvent.change(screen.getByLabelText('Counted PCS Bolt'), { target: { value: '110' } })
    expect(screen.getByText(/5 KG = 110 PCS · 22 PCS\/KG/)).toBeInTheDocument()
    expect(screen.queryByText(/check the count again/)).toBeNull()
    expect(JSON.parse(screen.getByTestId('payload').textContent!)).toEqual({ qty_counted: 110, conversion_note: null })
  })

  it('warns about an unusual count, and only warns', () => {
    render(<Host conv={variable} />)
    fireEvent.change(screen.getByLabelText('Counted PCS Bolt'), { target: { value: '300' } })
    expect(screen.getByText(/check the count again/)).toBeInTheDocument()
    expect(JSON.parse(screen.getByTestId('payload').textContent!).qty_counted).toBe(300)
    expect(countWarning({ ...variable, history: { ...history, receipts: 2 } }, 60)).toBeNull()
  })

  it('adds up packages with different counts', () => {
    render(<Host conv={variable} qty="" />)
    fireEvent.click(screen.getByText('Count per package'))
    fireEvent.change(screen.getByLabelText('Package 1 quantity Bolt'), { target: { value: '1' } })
    fireEvent.change(screen.getByLabelText('Package 1 count Bolt'), { target: { value: '20' } })
    fireEvent.click(screen.getByText('Package'))
    fireEvent.change(screen.getByLabelText('Package 2 count Bolt'), { target: { value: '25' } })
    expect(screen.getByTestId('qty')).toHaveTextContent('2')
    expect(JSON.parse(screen.getByTestId('payload').textContent!)).toMatchObject({ qty_counted: 45, packages: [{ qty: 1, counted: 20 }, { qty: 1, counted: 25 }] })
  })

  it('refuses packages that are not the received quantity', () => {
    const c: Count = { ...EMPTY_COUNT, packages: [{ qty: '1', counted: '20', note: '' }] }
    expect(countProblem('VARIABLE', c, 5, 'KG', 'PCS')).toContain('add up to 1 KG')
    expect(countProblem('VARIABLE', c, 1, 'KG', 'PCS')).toBeNull()
  })

  it('uses a fixed ratio unless it is counted by hand, with a note', () => {
    render(<Host conv={fixed} qty="2" />)
    expect(screen.getByText('= 24 PCS in stock')).toBeInTheDocument()
    expect(screen.getByTestId('payload')).toHaveTextContent('{}')
    fireEvent.click(screen.getByRole('checkbox'))
    fireEvent.change(screen.getByLabelText('Counted PCS Bolt'), { target: { value: '23' } })
    expect(JSON.parse(screen.getByTestId('payload').textContent!)).toMatchObject({ qty_counted: 23, count_manually: true })
    expect(countProblem('FIXED', { ...EMPTY_COUNT, manual: true, counted: '23' }, 2, 'BOX', 'PCS')).toContain('note')
  })
})
