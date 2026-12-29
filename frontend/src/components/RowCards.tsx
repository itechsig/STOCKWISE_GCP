import type { ReactNode } from 'react'

interface Props<T> {
  rows: T[]
  rowKey: (row: T) => string | number
  isLoading?: boolean
  emptyText: string
  onOpen?: (row: T) => void
  title: (row: T) => ReactNode
  /** top right: usually the status */
  badge?: (row: T) => ReactNode
  /** the lines under the title */
  children: (row: T) => ReactNode
  footer?: ReactNode
}

/** A list on a phone: one card per row, in place of a table that would have to be scrolled sideways. Its table is `max-md:hidden`. */
export function RowCards<T>({ rows, rowKey, isLoading, emptyText, onOpen, title, badge, children, footer }: Props<T>) {
  return (
    <div className="overflow-hidden rounded-lg border bg-card md:hidden">
      {rows.length === 0 && <p className="px-4 py-10 text-center text-sm text-muted-foreground">{isLoading ? 'Loading…' : emptyText}</p>}
      <ul className="divide-y">
        {rows.map((r) => (
          <li key={rowKey(r)} className={onOpen && 'cursor-pointer active:bg-muted/50'} onClick={() => onOpen?.(r)}>
            <div className="space-y-1 px-3.5 py-3 text-sm">
              <div className="flex items-start justify-between gap-2">
                <div className="min-w-0 break-words font-medium">{title(r)}</div>
                {badge && <div className="shrink-0">{badge(r)}</div>}
              </div>
              {children(r)}
            </div>
          </li>
        ))}
      </ul>
      {footer && rows.length > 0 && <div className="border-t">{footer}</div>}
    </div>
  )
}
