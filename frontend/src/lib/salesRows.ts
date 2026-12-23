/** The rows of a sales document: items, and between them subsections (GROUP) and notes (NOTE) that are never counted. */
export type RowType = 'ITEM' | 'GROUP' | 'NOTE'

/** What the ⋮ menu of a row switches. The hidden ones only change the customer's document, never the stored price. */
export interface RowFlags { optional: boolean; selected: boolean; hide_prices: boolean; hide_composition: boolean }
export interface SalesRow extends RowFlags { key: string; row: RowType }

export const NO_FLAGS: RowFlags = { optional: false, selected: false, hide_prices: false, hide_composition: false }

/** A saved row, as the API gives it. */
export const flagsOf = (l: Partial<RowFlags>): RowFlags => ({ optional: !!l.optional, selected: !!l.selected, hide_prices: !!l.hide_prices, hide_composition: !!l.hide_composition })
export const isText = (l: { line_type?: string }) => l.line_type === 'GROUP' || l.line_type === 'NOTE'
/** In the total: an item that is not an option left out. */
export const isCounted = (l: { row?: RowType; line_type?: string; optional?: boolean; selected?: boolean }) =>
  (l.row ?? 'ITEM') === 'ITEM' && !isText(l) && (!l.optional || !!l.selected)

/** The rows of the subsection starting at `at`: up to the next one. */
const endOf = (rows: { row: RowType }[], at: number) => {
  const next = rows.findIndex((r, i) => i > at && r.row === 'GROUP')
  return next < 0 ? rows.length : next
}
export const groupItems = <T extends SalesRow>(rows: T[], key: string): T[] => {
  const at = rows.findIndex((r) => r.key === key)
  return at < 0 ? [] : rows.slice(at + 1, endOf(rows, at)).filter((r) => r.row === 'ITEM')
}

export const insertAfter = <T extends SalesRow>(rows: T[], key: string, row: T): T[] => rows.flatMap((r) => (r.key === key ? [r, row] : [r]))

/** A copy right after it, each with a key (and, once saved, an id) of its own; a subsection is copied with what is in it. */
export function duplicateRow<T extends SalesRow>(rows: T[], key: string, newKey: () => string): T[] {
  const at = rows.findIndex((r) => r.key === key)
  if (at < 0) return rows
  const end = rows[at].row === 'GROUP' ? endOf(rows, at) : at + 1
  return [...rows.slice(0, end), ...rows.slice(at, end).map((r) => ({ ...r, key: newKey() })), ...rows.slice(end)]
}

/** A subsection goes with what is in it. */
export function removeRow<T extends SalesRow>(rows: T[], key: string): T[] {
  const at = rows.findIndex((r) => r.key === key)
  if (at < 0) return rows
  const end = rows[at].row === 'GROUP' ? endOf(rows, at) : at + 1
  return [...rows.slice(0, at), ...rows.slice(end)]
}

/** One item, or every item of a subsection: optional (left out until selected), or an ordinary item again. */
export function toggleOptional<T extends SalesRow>(rows: T[], key: string): T[] {
  const target = rows.find((r) => r.key === key)
  if (!target) return rows
  const items = target.row === 'GROUP' ? groupItems(rows, key) : [target]
  const optional = !items.every((r) => r.optional)
  return rows.map((r) => (items.includes(r) ? { ...r, optional, selected: false } : r))
}

/** No. of every item: subsections and notes have none. */
export function rowNumbers(rows: { row: RowType }[]): (number | null)[] {
  let n = 0
  return rows.map((r) => (r.row === 'ITEM' ? ++n : null))
}
