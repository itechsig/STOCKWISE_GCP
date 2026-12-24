import { expect, it } from 'vitest'
import { NO_FLAGS, dropRow, duplicateRow, groupItems, insertAfter, isCounted, moveRow, removeRow, rowNumbers, toggleOptional, type RowType, type SalesRow } from './salesRows'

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

it('a section holds its subsections up to the next section; a heading added from a heading comes after what it holds', () => {
  const s = [r('a'), r('S', 'SECT'), r('b'), r('G', 'GROUP'), r('c'), r('T', 'SECT'), r('d')]
  expect(keys(groupItems(s, 'S'))).toBe('bc')
  expect(keys(groupItems(s, 'G'))).toBe('c')
  expect(keys(removeRow(s, 'S'))).toBe('aTd')
  expect(duplicateRow(s, 'S', key).map((x) => x.row).join()).toBe('ITEM,SECT,ITEM,GROUP,ITEM,SECT,ITEM,GROUP,ITEM,SECT,ITEM')
  expect(toggleOptional(s, 'S').filter((x) => x.optional).map((x) => x.key)).toEqual(['b', 'c'])
  expect(keys(insertAfter(s, 'S', r('N', 'SECT')))).toBe('aSbGcNTd')
  expect(keys(insertAfter(s, 'S', r('x')))).toBe('aSxbGcTd')
  expect(keys(moveRow(s, 'S', -1))).toBe('SabGcTd')
  expect(keys(moveRow(s, 'a', -1))).toBe(keys(s))
  expect(rowNumbers(s)).toEqual([1, null, 2, null, 3, null, 4])
})

it('a dragged heading takes along what is in it and never cuts another one in two; an empty one lands where it is dropped', () => {
  const s = [r('a'), r('S', 'SECT'), r('b'), r('G', 'GROUP'), r('c'), r('T', 'SECT'), r('d'), r('e')]
  const drop = (key: string, over: string, of = s) => keys(dropRow(of, key, over))
  expect(drop('T', 'S')).toBe('aTdeSbGc')
  expect(drop('T', 'c')).toBe('aTdeSbGc')
  expect(drop('S', 'T')).toBe('aTdeSbGc')
  expect(drop('T', 'a')).toBe('TdeaSbGc')
  expect(drop('S', 'b')).toBe('abSGcTde') // between its own rows: the section starts there
  expect(drop('S', 'S')).toBe(keys(s))
  expect(drop('G', 'T')).toBe('aSbTdeGc')
  expect(drop('G', 'b')).toBe('aSGcbTde')
  expect(drop('e', 'b')).toBe('aSebGcTd')
  expect(drop('a', 'b')).toBe('SbaGcTde')
  const fresh = [r('a'), r('b'), r('c'), r('N', 'SECT')]
  expect(drop('N', 'b', fresh)).toBe('aNbc')
  expect(drop('N', 'a', fresh)).toBe('Nabc')
  expect(drop('x', 'a')).toBe(keys(s))
})
