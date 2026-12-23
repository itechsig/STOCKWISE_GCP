import { describe, expect, it } from 'vitest'
import { parseAmount, parsePastedCosts } from './api'

describe('parseAmount', () => {
  it('reads Indonesian and English numbers', () => {
    expect(parseAmount('2.500')).toBe(2500)
    expect(parseAmount('1.234.567,89')).toBe(1234567.89)
    expect(parseAmount('1,234,567.89')).toBe(1234567.89)
    expect(parseAmount('Rp 15.000')).toBe(15000)
    expect(parseAmount('12,5')).toBe(12.5)
    expect(parseAmount('750')).toBe(750)
    expect(parseAmount('')).toBeNull()
    expect(parseAmount('Harga')).toBeNull()
  })
})

describe('parsePastedCosts', () => {
  it('takes the code from the first column and the price from the last, never the quantity', () => {
    const rows = parsePastedCosts('Kode\tDeskripsi\tSatuan\tQty\tHarga per satuan\nABC.1\tBAUT M10\tPCS\t12\t2.500\nABC.2\tMUR\tPCS\t40\t\n')
    expect(rows).toEqual([
      { code: 'Kode', cost: null, raw: 'Kode\tDeskripsi\tSatuan\tQty\tHarga per satuan' },
      { code: 'ABC.1', cost: 2500, raw: 'ABC.1\tBAUT M10\tPCS\t12\t2.500' },
      { code: 'ABC.2', cost: null, raw: 'ABC.2\tMUR\tPCS\t40' },
    ])
  })

  it('reads two columns split by semicolon or spaces', () => {
    expect(parsePastedCosts('A1;1.000\nB2 2500')).toEqual([
      { code: 'A1', cost: 1000, raw: 'A1;1.000' },
      { code: 'B2', cost: 2500, raw: 'B2 2500' },
    ])
  })
})
