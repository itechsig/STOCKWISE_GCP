/** The rows of a sales document: items, and between them sections (SECT), subsections (GROUP) and notes (NOTE) that are never counted. */
export type TextType = 'SECT' | 'GROUP' | 'NOTE'
export type RowType = 'ITEM' | TextType

/** What the ⋮ menu of a row switches. The hidden ones only change the customer's document, never the stored price. */
export interface RowFlags { optional: boolean; selected: boolean; hide_prices: boolean; hide_composition: boolean }
export interface SalesRow extends RowFlags { key: string; row: RowType }

export const NO_FLAGS: RowFlags = { optional: false, selected: false, hide_prices: false, hide_composition: false }

/** A saved row, as the API gives it. */
export const flagsOf = (l: Partial<RowFlags>): RowFlags => ({ optional: !!l.optional, selected: !!l.selected, hide_prices: !!l.hide_prices, hide_composition: !!l.hide_composition })
export const isHead = (type?: string) => type === 'SECT' || type === 'GROUP'
export const isText = (l: { line_type?: string }) => isHead(l.line_type) || l.line_type === 'NOTE'
export const rowType = (l: { line_type?: string }): RowType => (isText(l) ? (l.line_type as TextType) : 'ITEM')
/** In the total: an item that is not an option left out. */
export const isCounted = (l: { row?: RowType; line_type?: string; optional?: boolean; selected?: boolean }) =>
  (l.row ?? 'ITEM') === 'ITEM' && !isText(l) && (!l.optional || !!l.selected)

/** Where what is under the heading at `at` ends: a section at the next section, a subsection at the next heading. Any other row is alone. */
export const headEnd = (types: (string | undefined)[], at: number) => {
  if (!isHead(types[at])) return at + 1
  const next = types.findIndex((t, i) => i > at && (types[at] === 'SECT' ? t === 'SECT' : isHead(t)))
  return next < 0 ? types.length : next
}
const endOf = (rows: { row: RowType }[], at: number) => headEnd(rows.map((r) => r.row), at)
export const groupItems = <T extends SalesRow>(rows: T[], key: string): T[] => {
  const at = rows.findIndex((r) => r.key === key)
  return at < 0 ? [] : rows.slice(at + 1, endOf(rows, at)).filter((r) => r.row === 'ITEM')
}

export const insertAfter = <T extends SalesRow>(rows: T[], key: string, row: T): T[] => {
  const at = rows.findIndex((r) => r.key === key)
  if (at < 0) return rows
  // a heading added from a heading comes after what that one holds, not in between
  const to = isHead(row.row) ? endOf(rows, at) : at + 1
  return [...rows.slice(0, to), row, ...rows.slice(to)]
}

/** One place up (-1) or down (1). */
export function moveRow<T extends SalesRow>(rows: T[], key: string, by: 1 | -1): T[] {
  const at = rows.findIndex((r) => r.key === key)
  if (at < 0 || !rows[at + by]) return rows
  const next = [...rows]
  ;[next[at], next[at + by]] = [next[at + by], next[at]]
  return next
}

/** What a dragged row takes along: a heading, everything in it; dropped between its own rows it goes alone (the section starts there). */
export const movedWith = <T extends SalesRow>(rows: T[], key: string, overKey: string): T[] => {
  const at = rows.findIndex((r) => r.key === key)
  const over = rows.findIndex((r) => r.key === overKey)
  return at < 0 ? [] : rows.slice(at, over > at && over < endOf(rows, at) ? at + 1 : endOf(rows, at))
}

/**
 * Where a row dragged onto `overKey` lands: before the row at this index (rows.length = at the end), null = it stays.
 * An item, a note and an empty heading land exactly there. A heading with rows in it does not cut another one in two:
 * it goes before or after the whole section (subsection) it is dropped on.
 */
export function dropAt(rows: SalesRow[], key: string, overKey: string): number | null {
  const at = rows.findIndex((r) => r.key === key)
  const over = rows.findIndex((r) => r.key === overKey)
  if (at < 0 || over < 0) return null
  const end = endOf(rows, at)
  if (over === at) return null
  if (over > at && over < end) return over + 1
  const type = rows[at].row
  const whole = isHead(type) && end > at + 1
  const same = (r: SalesRow) => (type === 'SECT' ? r.row === 'SECT' : isHead(r.row))
  let to = over > at ? over + 1 : over
  if (whole && over > at) while (to < rows.length && !same(rows[to])) to++
  if (whole && over < at) {
    let head = over
    while (head >= 0 && !same(rows[head])) head--
    if (head >= 0 && rows[head].row === type) to = head
  }
  return to === end ? null : to
}

/** The rows after that drop. */
export function dropRow<T extends SalesRow>(rows: T[], key: string, overKey: string): T[] {
  const to = dropAt(rows, key, overKey)
  if (to === null) return rows
  const block = movedWith(rows, key, overKey)
  const stay = (r: T) => !block.includes(r)
  return [...rows.slice(0, to).filter(stay), ...block, ...rows.slice(to).filter(stay)]
}

/** A copy right after it, each with a key (and, once saved, an id) of its own; a heading is copied with what is in it. */
export function duplicateRow<T extends SalesRow>(rows: T[], key: string, newKey: () => string): T[] {
  const at = rows.findIndex((r) => r.key === key)
  if (at < 0) return rows
  const end = endOf(rows, at)
  return [...rows.slice(0, end), ...rows.slice(at, end).map((r) => ({ ...r, key: newKey() })), ...rows.slice(end)]
}

/** A heading goes with what is in it. */
export function removeRow<T extends SalesRow>(rows: T[], key: string): T[] {
  const at = rows.findIndex((r) => r.key === key)
  if (at < 0) return rows
  const end = endOf(rows, at)
  return [...rows.slice(0, at), ...rows.slice(end)]
}

/** One item, or every item under a heading: optional (left out until selected), or an ordinary item again. */
export function toggleOptional<T extends SalesRow>(rows: T[], key: string): T[] {
  const target = rows.find((r) => r.key === key)
  if (!target) return rows
  const items = isHead(target.row) ? groupItems(rows, key) : [target]
  const optional = !items.every((r) => r.optional)
  return rows.map((r) => (items.includes(r) ? { ...r, optional, selected: false } : r))
}

/** No. of every item: headings and notes have none. */
export function rowNumbers(rows: { row: RowType }[]): (number | null)[] {
  let n = 0
  return rows.map((r) => (r.row === 'ITEM' ? ++n : null))
}
