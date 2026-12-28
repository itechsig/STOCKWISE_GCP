import type { ReactNode } from 'react'
import { cn } from '@/lib/utils'
import { Pager } from '@/components/InfiniteRows'
import { NoteCell, useRowNotes } from '@/components/RowNotes'
import { useScrollMemory } from '@/lib/listMemory'
import { ColumnPicker } from '@/components/ColumnPicker'
import { useHiddenColumns } from '@/components/ColumnVisibility'

export interface Column<T> {
  key: string
  header: ReactNode
  cell: (row: T) => ReactNode
  className?: string
}

interface DataTableProps<T> {
  columns: Column<T>[]
  rows: T[]
  rowKey: (row: T) => string | number
  isLoading?: boolean
  emptyText?: string
  onRowClick?: (row: T) => void
  /** Extra classes on the scroll container — e.g. `max-h-[65vh] overflow-y-auto` to cap a tall table instead of letting the whole page grow. */
  containerClassName?: string
  /** Keeps the header row pinned while the body scrolls (use together with a height-capped containerClassName). */
  stickyHeader?: boolean
  /** Rendered inside the scroll container, under the table (e.g. the infinite-scroll sentinel of a height-capped table). */
  footer?: ReactNode
  /**
   * Adds the "Catatan" column: a free note per row, stored under `entity` +
   * `key(row)` (default: rowKey). Use a stable key — the row's own id.
   */
  notes?: { entity: string; key?: (row: T) => string | number }
  /** Remember this table's scroll position under this key; restored when the user comes back with Back. */
  scrollMemoryKey?: string
  /** Lets the user tick which columns to show (button at the right end of the header); kept on this computer under this name. The first column and the row's buttons always stay. */
  pickColumns?: string
}

export function DataTable<T>({
  columns,
  rows,
  rowKey,
  isLoading,
  emptyText = 'No data.',
  onRowClick,
  containerClassName,
  footer,
  notes,
  scrollMemoryKey,
  pickColumns,
}: DataTableProps<T>) {
  const scrollRef = useScrollMemory(scrollMemoryKey, rows.length > 0)
  // rows already on screen (e.g. restored after Back) stay visible while fresh data loads
  const loading = isLoading && rows.length === 0
  const noteKey = notes?.key ?? rowKey
  const { data: noteMap } = useRowNotes(notes?.entity, notes ? rows.map(noteKey) : [])
  const [hidden, toggle] = useHiddenColumns(pickColumns ? `stockwise:${pickColumns}-hidden-columns` : '')
  const optional = pickColumns ? columns.slice(1).filter((c) => c.header && !['edit', 'actions'].includes(c.key)) : []
  const shown = optional.length ? columns.filter((c) => !optional.includes(c) || !hidden.has(c.key)) : columns
  const cols: Column<T>[] = !notes ? shown : [
    ...shown,
    {
      key: '__note',
      header: 'Notes',
      cell: (r: T) => <NoteCell entity={notes.entity} rowKey={noteKey(r)} note={noteMap?.[String(noteKey(r))]} />,
    },
  ]

  return (
    // Every table scrolls inside itself (fixed height, sticky header); more rows load at its bottom (footer).
    <div ref={scrollRef} className={cn('max-h-[70vh] overflow-auto rounded-lg border bg-card shadow-[0_1px_2px_rgb(15_23_42/0.05)]', containerClassName)}>
      <table className="w-full text-[13px]">
        <thead className={cn('sticky top-0 z-10 border-b text-left', 'bg-slate-100')}>
          <tr>
            {cols.map((c, i) => (
              <th key={c.key} className={cn('whitespace-nowrap px-3 py-2 text-xs font-semibold text-slate-600', c.className, optional.length > 0 && i === cols.length - 1 && 'relative pr-10')}>
                {c.header}
                {optional.length > 0 && i === cols.length - 1 && <ColumnPicker className="absolute right-1.5 top-1/2 -translate-y-1/2" columns={optional.map((o) => ({ key: o.key, label: o.header }))} hidden={hidden} onToggle={toggle} />}
              </th>
            ))}
          </tr>
        </thead>
        <tbody>
          {/* loading: the rows' shape, not a word */}
          {loading && Array.from({ length: 6 }, (_, i) => (
            <tr key={`sk-${i}`} className="border-t" aria-hidden>
              {cols.map((c) => (
                <td key={c.key} className="px-3 py-3"><div className="h-3.5 animate-pulse rounded bg-muted" style={{ width: `${45 + ((i * 7 + c.key.length * 5) % 45)}%` }} /></td>
              ))}
            </tr>
          ))}
          {loading && <tr className="sr-only"><td>Loading…</td></tr>}
          {!loading && rows.length === 0 && (
            <tr>
              <td colSpan={cols.length} className="px-3 py-12 text-center">
                <span className="text-sm text-muted-foreground">{emptyText}</span>
              </td>
            </tr>
          )}
          {!loading &&
            rows.map((row) => (
              <tr
                key={rowKey(row)}
                className={cn('border-t transition-colors hover:bg-primary/[0.04]', onRowClick && 'cursor-pointer')}
                onClick={() => onRowClick?.(row)}
              >
                {cols.map((c, i) => (
                  <td key={c.key} className={cn('px-3 py-2', c.className, optional.length > 0 && i === cols.length - 1 && 'pr-10')}>
                    {c.cell(row)}
                  </td>
                ))}
              </tr>
            ))}
        </tbody>
      </table>
      {footer && <div className="sticky bottom-0 left-0 z-10 border-t bg-card">{footer}</div>}
    </div>
  )
}

/** Previous / next pages (older pages call this; same look as the numbered Pager). */
export function Pagination({ page, lastPage, total, onPage }: { page: number; lastPage: number; total: number; onPage: (p: number) => void }) {
  return <Pager page={page} lastPage={lastPage} total={total} perPage={Math.max(1, Math.ceil(total / Math.max(lastPage, 1)))} onPage={onPage}
    className="rounded-lg border" />
}
