import { expect, it } from 'vitest'
import { NO_FLAGS, duplicateRow, groupItems, insertAfter, isCounted, removeRow, rowNumbers, toggleOptional, type RowType, type SalesRow } from './salesRows'

const r = (key: string, row: RowType = 'ITEM', extra: Partial<SalesRow> = {}): SalesRow => ({ ...NO_FLAGS, key, row, ...extra })
const rows = [r('a'), r('G', 'GROUP'), r('b'), r('n', 'NOTE'), r('c'), r('H', 'GROUP'), r('d')]
const keys = (x: SalesRow[]) => x.map((y) => y.key).join('')
let n = 0
const key = () => String(++n)

it('a subsection holds the rows up to the next one, and is copied and removed with them', () => {
  expect(keys(groupItems(rows, 'G'))).toBe('bc')
  expect(keys(removeRow(rows, 'G'))).toBe('aHd')
  expect(keys(removeRow(rows, 'b'))).toBe('aGncHd')
  expect(keys(duplicateRow(rows, 'G', key))).toBe('aGbnc1234Hd')
  expect(keys(duplicateRow(rows, 'a', key))).toBe('a5GbncHd')
  expect(keys(insertAfter(rows, 'n', r('x')))).toBe('aGbnxcHd')
  expect(rowNumbers(rows)).toEqual([1, null, 2, null, 3, null, 4])
})

it('an optional item counts once it is selected; a subsection makes all of its items optional, and back', () => {
  const on = toggleOptional(rows, 'G')
  expect(on.filter((x) => x.optional).map((x) => x.key)).toEqual(['b', 'c'])
  expect(on.filter(isCounted).map((x) => x.key)).toEqual(['a', 'd'])
  expect(isCounted({ ...on[2], selected: true })).toBe(true)
  expect(toggleOptional(on, 'G').some((x) => x.optional)).toBe(false)
})
