import { rupiah } from '@/lib/money'
import { useState } from 'react'
import { cn } from '@/lib/utils'
import { Button } from '@/components/ui/button'
import { Modal } from '@/components/ui/modal'

export interface PriceUpdate { price: number; unit: string | null; at: string | null; by: string | null; note: string | null }

const fmtDate = (v: string | null | undefined) => (v ? new Date(v).toLocaleDateString('en-GB', { day: 'numeric', month: 'short', year: 'numeric' }) : '—')

/**
 * Under any price of purchasing: when the vendor's price was last updated and what it was; a click shows the last 3.
 * With `now` (a price being set or decided) also how far it is from that one, when both are per the same unit.
 */
export function LastUpdate({ updates, now, unit, label, className }: { updates?: PriceUpdate[] | null; now?: number | null; unit?: string | null; label: string; className?: string }) {
  const [open, setOpen] = useState(false)
  const last = updates?.[0]
  if (!last) return <span className={cn('block text-[11px] font-normal text-muted-foreground', className)}>No earlier price</span>
  const same = !unit || !last.unit || unit === last.unit
  const diff = now != null && now > 0 && last.price > 0 && same ? ((now - last.price) / last.price) * 100 : null
  const moved = diff != null && Math.abs(diff) >= 0.05
  return (
    <>
      <button type="button" onClick={(e) => { e.stopPropagation(); setOpen(true) }} aria-label={`Last price updates of ${label}`}
        className={cn('mt-0.5 block text-right text-[11px] font-normal leading-tight text-muted-foreground underline-offset-2 hover:text-primary hover:underline', className)}>
        <span className="block whitespace-nowrap">Last update {fmtDate(last.at)}</span>
        {(now == null || moved || !same) && <span className="block whitespace-nowrap tabular-nums">{rupiah(last.price)}{last.unit && !same ? ` · 1 ${last.unit}` : ''}{moved && <span className={cn('ml-1 font-medium', diff! > 0 ? 'text-red-600' : 'text-emerald-700')}>{diff! > 0 ? '▲' : '▼'} {Math.abs(diff!).toLocaleString('id-ID', { maximumFractionDigits: 1 })}%</span>}</span>}
      </button>
      {open && (
        <Modal open onClose={() => setOpen(false)} title="Last price updates" className="max-w-md" description={label}
          footer={<Button variant="outline" size="sm" onClick={() => setOpen(false)}>Close</Button>}>
          <ul className="divide-y rounded-lg border text-left text-sm">
            {updates!.map((u, i) => (
              <li key={i} className="flex items-baseline justify-between gap-3 px-3 py-2">
                <span className="min-w-0"><span className="block">{fmtDate(u.at)}</span><span className="block text-xs text-muted-foreground">{u.by ?? '—'}</span>{u.note && <span className="block whitespace-pre-wrap break-words text-xs text-muted-foreground">{u.note}</span>}</span>
                <span className="shrink-0 font-medium tabular-nums">{rupiah(u.price)}{u.unit && <span className="text-xs font-normal text-muted-foreground"> · 1 {u.unit}</span>}</span>
              </li>
            ))}
          </ul>
        </Modal>
      )}
    </>
  )
}
