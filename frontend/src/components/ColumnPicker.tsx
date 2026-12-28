import { useEffect, useRef, useState } from 'react'
import { createPortal } from 'react-dom'
import { SlidersHorizontal } from 'lucide-react'
import type { ReactNode } from 'react'
import { cn } from '@/lib/utils'

export interface PickColumn { key: string; label: ReactNode; /** stays shown now (it holds something that must be seen) */ locked?: boolean }

/** The small button at the right end of a table header (as in Odoo): a tick for every column to show. */
export function ColumnPicker({ columns, hidden, onToggle, label = 'Columns', className }: {
  columns: PickColumn[]; hidden: Set<string>; onToggle: (key: string) => void; label?: string; className?: string
}) {
  const button = useRef<HTMLButtonElement>(null)
  // drawn on the page itself: a table that scrolls inside its box would cut it off
  const [at, setAt] = useState<{ top: number; right: number } | null>(null)
  useEffect(() => {
    if (!at) return
    const close = () => setAt(null)
    const key = (e: KeyboardEvent) => { if (e.key === 'Escape') { close(); button.current?.focus() } }
    window.addEventListener('keydown', key)
    window.addEventListener('resize', close)
    return () => { window.removeEventListener('keydown', key); window.removeEventListener('resize', close) }
  }, [at])
  if (columns.length === 0) return null
  const open = () => {
    const r = button.current!.getBoundingClientRect()
    setAt({ top: Math.max(8, Math.min(r.bottom + 4, window.innerHeight - (columns.length * 36 + 24))), right: Math.max(document.documentElement.clientWidth - r.right, 8) })
  }
  return (
    <>
      <button ref={button} type="button" aria-label={label} title={label} aria-expanded={!!at} onClick={(e) => { e.stopPropagation(); if (at) setAt(null); else open() }}
        className={cn('inline-flex size-7 items-center justify-center rounded text-muted-foreground hover:bg-background hover:text-foreground', className)}>
        <SlidersHorizontal className="size-4" />
      </button>
      {at && createPortal(
        <>
          <div className="fixed inset-0 z-[60]" onClick={() => setAt(null)} />
          <div role="group" aria-label={label} style={{ top: at.top, right: at.right, maxHeight: `calc(100vh - ${at.top + 8}px)` }}
            className="fixed z-[61] min-w-44 overflow-y-auto rounded-lg border bg-card p-1.5 text-foreground shadow-lg">
            {columns.map((c) => (
              <label key={c.key} className={cn('flex min-h-9 items-center gap-2 rounded px-2 text-sm hover:bg-muted/60', c.locked && 'opacity-60')}>
                <input type="checkbox" className="size-4 accent-primary" disabled={c.locked} checked={!!c.locked || !hidden.has(c.key)} onChange={() => onToggle(c.key)} />
                {c.label}
              </label>
            ))}
          </div>
        </>, document.body)}
    </>
  )
}
