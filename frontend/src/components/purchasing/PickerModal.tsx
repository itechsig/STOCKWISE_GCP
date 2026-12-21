import { useMemo, useState, type ReactNode } from 'react'
import { Search } from 'lucide-react'
import { smartScore } from '@/lib/search'
import { cn } from '@/lib/utils'
import { Button } from '@/components/ui/button'
import { Input } from '@/components/ui/input'
import { Modal } from '@/components/ui/modal'

export interface PickRow {
  key: string
  title: ReactNode
  sub?: ReactNode
  right?: ReactNode
  /** what the search looks in */
  text: string
  /** why it cannot be picked (shown greyed, apart) */
  disabled?: string
}

/**
 * A popup list with a box per row: search (flexible, best match first), tick one, several or all shown, apply. What
 * was picked before comes ticked; untick it to take it out.
 */
export function PickerModal({ title, description, rows, selected, value, onChange, initialSearch = '', placeholder, applyLabel, empty, offTitle, footerExtra, onApply, onClose }: {
  title: string
  description?: string
  rows: PickRow[]
  selected: string[]
  /** the ticks kept by the caller instead (it may answer a tick, e.g. with a popup of the row's items) */
  value?: string[]
  onChange?: (keys: string[]) => void
  initialSearch?: string
  placeholder: string
  applyLabel: (n: number) => string
  empty: string
  offTitle?: string
  footerExtra?: ReactNode
  onApply: (keys: string[]) => void
  onClose: () => void
}) {
  const [q, setQ] = useState(initialSearch)
  const [own, setOwn] = useState<Set<string>>(new Set(selected))
  const on = value ? new Set(value) : own
  const setOn = (f: (s: Set<string>) => Set<string>) => { const n = f(on); if (onChange) onChange([...n]); else setOwn(n) }
  const ranked = useMemo(() => rows.map((r, i) => ({ r, i, s: smartScore(r.text, q) })).filter((x) => x.s > 0)
    .sort((a, b) => b.s - a.s || a.i - b.i).map((x) => x.r), [rows, q])
  const ok = ranked.filter((r) => !r.disabled)
  const off = ranked.filter((r) => r.disabled)
  const allOn = ok.length > 0 && ok.every((r) => on.has(r.key))
  const toggle = (k: string) => setOn((s) => { const n = new Set(s); if (n.has(k)) n.delete(k); else n.add(k); return n })
  const toggleAll = () => setOn((s) => { const n = new Set(s); ok.forEach((r) => (allOn ? n.delete(r.key) : n.add(r.key))); return n })
  // the order they were picked in stays: the ones kept first, then the new ones as listed
  const apply = () => onApply([...selected.filter((k) => on.has(k)), ...rows.map((r) => r.key).filter((k) => on.has(k) && !selected.includes(k))])

  return (
    <Modal open onClose={onClose} title={title} description={description} className="max-w-5xl"
      footer={<>
        {footerExtra && <span className="mr-auto">{footerExtra}</span>}
        <span className={cn('text-sm text-muted-foreground', !footerExtra && 'mr-auto')}>{on.size} selected</span>
        <Button variant="outline" size="sm" onClick={onClose}>Cancel</Button>
        <Button size="sm" onClick={apply}>{applyLabel(on.size)}</Button>
      </>}>
      <div className="space-y-2">
        <div className="relative">
          <Search className="pointer-events-none absolute left-3 top-1/2 size-4 -translate-y-1/2 text-muted-foreground" />
          <Input autoFocus className="pl-9" value={q} onChange={(e) => setQ(e.target.value)} placeholder={placeholder} aria-label={placeholder}
            onKeyDown={(e) => { if (e.key === 'Enter') { e.preventDefault(); if (ok.length === 1) toggle(ok[0].key) } }} />
        </div>
        <div className="max-h-[60vh] overflow-y-auto rounded-md border">
          {ok.length > 0 && (
            <label className="sticky top-0 z-10 flex cursor-pointer items-center gap-3 border-b bg-muted/60 px-3 py-2 text-xs font-medium text-muted-foreground backdrop-blur">
              <input type="checkbox" className="size-4 accent-primary" checked={allOn} onChange={toggleAll} />
              {q.trim() ? `All ${ok.length} found` : `All (${ok.length})`}
            </label>
          )}
          {ok.length === 0 && <p className="px-3 py-6 text-center text-sm text-muted-foreground">{q.trim() ? 'Nothing matches. Try fewer or other words.' : empty}</p>}
          <ul className="divide-y">
            {ok.map((r) => (
              <li key={r.key}>
                <label className={cn('flex cursor-pointer items-start gap-3 px-3 py-2 text-sm hover:bg-muted/50', on.has(r.key) && 'bg-primary/5')}>
                  <input type="checkbox" className="mt-0.5 size-4 shrink-0 accent-primary" checked={on.has(r.key)} onChange={() => toggle(r.key)} />
                  <span className="min-w-0 flex-1"><span className="block">{r.title}</span>{r.sub && <span className="block text-xs text-muted-foreground">{r.sub}</span>}</span>
                  {r.right && <span className="shrink-0 text-xs tabular-nums text-muted-foreground">{r.right}</span>}
                </label>
              </li>
            ))}
          </ul>
          {off.length > 0 && (
            <>
              <div className="border-y bg-muted/40 px-3 py-1.5 text-xs font-medium text-muted-foreground">{offTitle ?? 'Cannot be picked'} ({off.length})</div>
              <ul className="divide-y opacity-70">
                {off.map((r) => (
                  <li key={r.key} className="flex items-start gap-3 px-3 py-2 text-sm">
                    <input type="checkbox" className="mt-0.5 size-4 shrink-0" disabled aria-label={`${r.text}: ${r.disabled}`} />
                    <span className="min-w-0 flex-1"><span className="block">{r.title}</span>{r.sub && <span className="block text-xs text-muted-foreground">{r.sub}</span>}
                      <span className="block text-xs text-amber-700 dark:text-amber-400">{r.disabled}</span></span>
                    {r.right && <span className="shrink-0 text-xs tabular-nums text-muted-foreground">{r.right}</span>}
                  </li>
                ))}
              </ul>
            </>
          )}
        </div>
      </div>
    </Modal>
  )
}

/** Looks like a search field: clicking or typing in it opens the picker (with what was typed). */
export function PickerField({ placeholder, onOpen, disabled }: { placeholder: string; onOpen: (typed: string) => void; disabled?: boolean }) {
  return (
    <div className="relative sm:max-w-md">
      <Search className="pointer-events-none absolute left-3 top-1/2 size-4 -translate-y-1/2 text-muted-foreground" />
      <Input className="cursor-pointer pl-9" value="" disabled={disabled} placeholder={placeholder} aria-label={placeholder} aria-haspopup="dialog"
        onChange={(e) => onOpen(e.target.value)} onClick={() => onOpen('')} onKeyDown={(e) => { if (e.key === 'Enter' || e.key === 'ArrowDown') { e.preventDefault(); onOpen('') } }} />
    </div>
  )
}
