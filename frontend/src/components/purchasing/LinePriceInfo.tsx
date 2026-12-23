import { rupiah } from '@/lib/money'
import { useState } from 'react'
import { Button } from '@/components/ui/button'
import { Modal } from '@/components/ui/modal'
import type { PoLine } from '@/features/purchasing/api'

const fmtDate = (v: string | null) => (v ? new Date(v).toLocaleDateString('en-GB', { day: 'numeric', month: 'short', year: 'numeric' }) : '—')

function Rows({ title, empty, rows }: { title: string; empty: string; rows: { head: string; sub: string; note?: string | null; price: number; unit?: string | null }[] }) {
  return (
    <section className="space-y-2">
      <h3 className="text-sm font-semibold">{title}</h3>
      {rows.length === 0 ? <p className="text-sm text-muted-foreground">{empty}</p> : (
        <ul className="divide-y rounded-lg border text-left text-sm">
          {rows.map((r, i) => (
            <li key={i} className="flex items-baseline justify-between gap-3 px-3 py-2">
              <span className="min-w-0"><span className="block">{r.head}</span><span className="block truncate text-xs text-muted-foreground">{r.sub}</span>
                {r.note && <span className="block whitespace-pre-wrap break-words text-xs text-muted-foreground">{r.note}</span>}</span>
              <span className="shrink-0 font-medium tabular-nums">{rupiah(r.price)}{r.unit && <span className="text-xs font-normal text-muted-foreground"> · 1 {r.unit}</span>}</span>
            </li>
          ))}
        </ul>
      )}
    </section>
  )
}

/** Under a PO line's quantity: what was requested in the item's own unit, and that the receipt counts it. */
export function PoUnitNote({ line }: { line: PoLine }) {
  if (!line.variable && line.requested_base_qty == null) return null
  return (
    <span className="block text-[11px] font-normal text-muted-foreground">
      {line.requested_base_qty != null && <span className="block">requested {line.requested_base_qty.toLocaleString('id-ID')} {line.base_unit}</span>}
      {line.variable && <span className="block text-sky-700 dark:text-sky-300">counted in {line.base_unit} at receipt</span>}
    </span>
  )
}

/** Under a PO line's price: when the vendor's price was last updated, and the last 3 prices on a click. */
export function LinePriceInfo({ line, vendor }: { line: PoLine; vendor?: string | null }) {
  const [open, setOpen] = useState(false)
  const updates = line.price_updates ?? []
  const bought = line.price_history ?? []
  // an Accurate PO / an item outside the master has neither
  if (updates.length === 0 && bought.length === 0) return null
  const label = updates[0] ? `Last update ${fmtDate(updates[0].at)}` : `Last bought ${fmtDate(bought[0].date)}`
  return (
    <>
      <button type="button" onClick={() => setOpen(true)} aria-label={`Last 3 prices of ${line.description}`}
        className="mt-0.5 block w-full whitespace-nowrap text-right text-[11px] text-muted-foreground underline-offset-2 hover:text-primary hover:underline">
        {label}<span className="block text-primary">Last 3 prices</span>
      </button>
      {open && (
        <Modal open onClose={() => setOpen(false)} title="Last 3 prices" className="max-w-md" description={[line.description, vendor].filter(Boolean).join(' · ')}
          footer={<Button variant="outline" size="sm" onClick={() => setOpen(false)}>Close</Button>}>
          <div className="space-y-4">
            <Rows title="Price updates of this vendor" empty="No price of this vendor in the Purchase Information."
              rows={updates.map((u) => ({ head: fmtDate(u.at), sub: u.by ?? '—', note: u.note, price: u.price, unit: u.unit }))} />
            <Rows title="Last purchases" empty="Never purchased before."
              rows={bought.map((h) => ({ head: h.vendor ?? '—', sub: `${fmtDate(h.date)} · ${h.po}`, price: h.unit_price, unit: h.unit }))} />
          </div>
        </Modal>
      )}
    </>
  )
}
