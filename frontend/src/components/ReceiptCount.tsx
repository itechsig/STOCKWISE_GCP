import { useState } from 'react'
import { History, Plus, Trash2, TriangleAlert } from 'lucide-react'
import { cn } from '@/lib/utils'
import { useConversionHistory, type ConversionHistory, type ConversionMode, type LineConversion } from '@/features/ri/api'
import { Input } from '@/components/ui/input'
import { Modal } from '@/components/ui/modal'

/** What was counted on one received line. */
export interface Count { counted: string; manual: boolean; note: string; packages: { qty: string; counted: string; note: string }[] | null }
export const EMPTY_COUNT: Count = { counted: '', manual: false, note: '', packages: null }

const num = (v: string) => Number(v.trim().replace(',', '.')) || 0
const fmt = (n: number, d = 2) => n.toLocaleString('id-ID', { maximumFractionDigits: d })
const round2 = (n: number) => Math.round(n * 100) / 100

/** Is this line counted (its content varies, no ratio is known, or the user counts a fixed one)? */
export const isCounted = (mode: ConversionMode | undefined, c: Count) => mode === 'VARIABLE' || mode === 'UNKNOWN' || (mode === 'FIXED' && c.manual)
/** the totals: the packages' sums when they are typed, else what was typed */
export function countTotals(c: Count, typedQty: number) {
  if (!c.packages) return { qty: typedQty, counted: num(c.counted) }
  return { qty: round2(c.packages.reduce((s, p) => s + num(p.qty), 0)), counted: round2(c.packages.reduce((s, p) => s + num(p.counted), 0)) }
}

/** What the line adds to stock, in the item's own unit: the count, else the quantity at its fixed ratio (1 BOX of 2 PCS: 2). One serial number each. */
export const stockUnits = (mode: ConversionMode | undefined, c: Count, typedQty: number, ratio: number | null | undefined) =>
  isCounted(mode, c) ? countTotals(c, typedQty).counted : round2(typedQty * (ratio ?? 1))

/** The first thing wrong with the count, in words; null when it can be saved. */
export function countProblem(mode: ConversionMode | undefined, c: Count, typedQty: number, unit: string | null, base: string | null): string | null {
  if (!isCounted(mode, c)) return null
  const t = countTotals(c, typedQty)
  if (c.packages && c.packages.some((p) => !(num(p.qty) > 0) || p.counted.trim() === '' || num(p.counted) < 0)) return 'fill in the quantity and the count of every package'
  if (c.packages && Math.abs(t.qty - typedQty) > 0.0001) return `the packages add up to ${fmt(t.qty, 4)} ${unit ?? ''}, not the ${fmt(typedQty, 4)} received`
  if (!(t.counted > 0)) return `fill in how many ${base ?? 'pcs'} were counted for the ${unit ?? ''} received`
  if (mode !== 'VARIABLE' && !c.note.trim()) return 'write a note for the manual count'
  return null
}

/** The payload of the count. */
export function countPayload(mode: ConversionMode | undefined, c: Count, typedQty: number) {
  if (!isCounted(mode, c)) return {}
  return {
    qty_counted: countTotals(c, typedQty).counted, ...(mode === 'FIXED' ? { count_manually: true } : {}), conversion_note: c.note.trim() || null,
    ...(c.packages ? { packages: c.packages.map((p) => ({ qty: num(p.qty), counted: num(p.counted), note: p.note.trim() || null })) } : {}),
  }
}

/** Far from the receipts before it? For review only: nothing is changed or refused. */
export function countWarning(conv: Pick<LineConversion, 'history' | 'warn_pct' | 'warn_min_receipts'>, ratio: number): string | null {
  const h = conv.history
  if (!h || !h.average || h.receipts < (conv.warn_min_receipts ?? 3) || !(ratio > 0) || !conv.warn_pct) return null
  const diff = ((ratio - h.average) / h.average) * 100
  return Math.abs(diff) <= conv.warn_pct ? null : `${fmt(Math.abs(diff), 0)}% ${diff > 0 ? 'above' : 'below'} the average of earlier receipts: check the count again.`
}

/** The actual count of a received line: how many of the item's own unit are in what came. */
export function ReceiptCount({ conv, unit, typedQty, value, onChange, onQty, label, itemId }: {
  conv: LineConversion; unit: string | null; typedQty: number; value: Count; onChange: (c: Count) => void
  /** the packages give the received quantity */
  onQty: (qty: string) => void
  label: string; itemId?: number | null
}) {
  const [showing, setShowing] = useState(false)
  const base = conv.stock_unit ?? conv.base_unit
  const counted = isCounted(conv.mode, value)
  const t = countTotals(value, typedQty)
  const ratio = t.qty > 0 && t.counted > 0 ? t.counted / t.qty : 0
  const warning = counted ? countWarning(conv, ratio) : null
  const set = (patch: Partial<Count>) => onChange({ ...value, ...patch })
  const setPackages = (packages: NonNullable<Count['packages']>) => {
    set({ packages })
    onQty(String(round2(packages.reduce((s, p) => s + num(p.qty), 0)) || ''))
  }
  if (!base || conv.mode === 'FIXED' && conv.base_unit == null) return null
  return (
    <div className="space-y-1.5">
      {conv.mode === 'FIXED' && !value.manual && typedQty > 0 && conv.unit_ratio != null && (
        <div className="text-[11px] font-medium tabular-nums text-primary">= {fmt(round2(typedQty * conv.unit_ratio))} {base} in stock</div>
      )}
      {conv.mode === 'FIXED' && (
        <label className="flex items-center gap-1.5 text-[11px] text-muted-foreground"><input type="checkbox" className="size-3.5 accent-primary" checked={value.manual} onChange={(e) => onChange(e.target.checked ? { ...value, manual: true } : EMPTY_COUNT)} /> Counted differently</label>
      )}
      {counted && (
        <>
          {!value.packages && (
            <div className="flex items-center gap-2">
              <Input className="h-9 w-24 border-primary/50 bg-card text-right font-semibold tabular-nums" inputMode="decimal" aria-label={`Counted ${base} ${label}`} placeholder="0" value={value.counted} onChange={(e) => set({ counted: e.target.value })} />
              <span className="text-xs text-muted-foreground">{base} counted *</span>
            </div>
          )}
          {value.packages && (
            <div className="w-64 rounded-md border bg-card p-2">
              <table className="w-full text-xs">
                <thead className="text-left text-muted-foreground"><tr><th className="font-normal">#</th><th className="font-normal">{unit}</th><th className="font-normal">{base}</th><th /></tr></thead>
                <tbody>
                  {value.packages.map((p, i) => (
                    <tr key={i}>
                      <td className="pr-1 text-muted-foreground">{i + 1}</td>
                      <td className="pr-1"><Input className="h-7 text-right tabular-nums" inputMode="decimal" aria-label={`Package ${i + 1} quantity ${label}`} value={p.qty} onChange={(e) => setPackages(value.packages!.map((x, j) => (j === i ? { ...x, qty: e.target.value } : x)))} /></td>
                      <td className="pr-1"><Input className="h-7 text-right tabular-nums" inputMode="decimal" aria-label={`Package ${i + 1} count ${label}`} value={p.counted} onChange={(e) => setPackages(value.packages!.map((x, j) => (j === i ? { ...x, counted: e.target.value } : x)))} /></td>
                      <td><button type="button" aria-label={`Remove package ${i + 1}`} className="text-muted-foreground hover:text-destructive" onClick={() => setPackages(value.packages!.filter((_, j) => j !== i))}><Trash2 className="size-3.5" /></button></td>
                    </tr>
                  ))}
                </tbody>
                <tfoot><tr className="border-t font-medium tabular-nums"><td /><td className="pt-1 text-right">{fmt(t.qty)}</td><td className="pt-1 text-right">{fmt(t.counted)}</td><td /></tr></tfoot>
              </table>
              <button type="button" className="mt-1 inline-flex items-center gap-1 text-xs text-primary hover:underline" onClick={() => setPackages([...value.packages!, { qty: value.packages!.at(-1)?.qty ?? '1', counted: '', note: '' }])}><Plus className="size-3" /> Package</button>
            </div>
          )}
          {ratio > 0 && <div className="text-[11px] font-medium tabular-nums text-primary">{fmt(t.qty)} {unit} = {fmt(t.counted)} {base} · {fmt(ratio)} {base}/{unit}</div>}
          {warning && <div role="status" className="flex max-w-[16rem] items-start gap-1 text-[11px] text-amber-700"><TriangleAlert className="mt-0.5 size-3 shrink-0" />{warning}</div>}
          <div className="flex flex-wrap gap-x-3 text-[11px]">
            <button type="button" className="text-primary hover:underline" onClick={() => onChange(value.packages ? { ...value, packages: null, counted: t.counted ? String(t.counted) : '' } : { ...value, packages: [{ qty: '', counted: '', note: '' }] })}>{value.packages ? 'One total instead' : 'Count per package'}</button>
            {conv.history && conv.history.receipts > 0 && itemId && <button type="button" className="inline-flex items-center gap-1 text-muted-foreground hover:text-primary" onClick={() => setShowing(true)}><History className="size-3" /> Earlier: {fmt(conv.history.min ?? 0)}–{fmt(conv.history.max ?? 0)} {base}/{unit}</button>}
          </div>
          {conv.mode === 'UNKNOWN' && <div className="max-w-[16rem] text-[11px] text-amber-700">No ratio of {unit} to {base} yet: count it and say how.</div>}
          <Input className="h-8 w-64 max-w-full text-xs" maxLength={255} aria-label={`Count note ${label}`} placeholder={conv.mode === 'VARIABLE' ? 'Note (optional)' : 'Note (required)'} value={value.note} onChange={(e) => set({ note: e.target.value })} />
        </>
      )}
      {showing && itemId && unit && <ConversionHistoryModal itemId={itemId} unit={unit} title={label} onClose={() => setShowing(false)} />}
    </div>
  )
}

/** What the receipts before made of one purchase unit: reference only. */
export function ConversionHistoryModal({ itemId, unit, title, onClose }: { itemId: number; unit: string; title: string; onClose: () => void }) {
  const { data, isLoading } = useConversionHistory(itemId, unit)
  return (
    <Modal open onClose={onClose} title={`Earlier receipts per ${unit}`} description={`${title}. For reference only: every receipt is counted.`} className="max-w-lg">
      {isLoading || !data ? <p className="py-6 text-center text-sm text-muted-foreground">Loading…</p> : data.receipts === 0 ? <p className="py-6 text-center text-sm text-muted-foreground">No counted receipts yet.</p> : <HistoryBody h={data} />}
    </Modal>
  )
}

function HistoryBody({ h }: { h: ConversionHistory }) {
  const u = `${h.base_unit}/${h.unit}`
  const top = Math.max(...h.trend.map((t) => t.ratio))
  return (
    <div className="space-y-4">
      <dl className="grid grid-cols-3 gap-2 text-sm sm:grid-cols-5">
        {([['Receipts', h.receipts], ['Average', fmt(h.average ?? 0)], ['Lowest', fmt(h.min ?? 0)], ['Highest', fmt(h.max ?? 0)], ['Latest', fmt(h.latest ?? 0)]] as const).map(([k, v]) => (
          <div key={k} className="rounded-md border px-2 py-1.5"><dt className="text-[11px] text-muted-foreground">{k}</dt><dd className="font-semibold tabular-nums">{v}</dd></div>
        ))}
      </dl>
      <ul className="divide-y rounded-lg border text-sm">
        {[...h.trend].reverse().map((t) => (
          <li key={t.ri_id} className="grid grid-cols-[1fr_auto] items-center gap-3 px-3 py-2">
            <div className="min-w-0">
              <div className="truncate">{t.no_ri} <span className="text-xs text-muted-foreground">{t.date ? new Date(`${t.date}T00:00:00`).toLocaleDateString('en-GB', { day: 'numeric', month: 'short', year: 'numeric' }) : ''}{t.vendor ? ` · ${t.vendor}` : ''}{t.mode === 'MANUAL' ? ' · manual' : ''}</span></div>
              <div className="mt-1 h-1.5 rounded-full bg-muted"><div className={cn('h-full rounded-full bg-primary/60')} style={{ width: `${(t.ratio / top) * 100}%` }} /></div>
            </div>
            <div className="text-right tabular-nums">{fmt(t.ratio)} <span className="text-xs text-muted-foreground">{u}</span><div className="text-[11px] text-muted-foreground">{fmt(t.qty)} {h.unit} = {fmt(t.stock_qty)} {h.base_unit}</div></div>
          </li>
        ))}
      </ul>
    </div>
  )
}
