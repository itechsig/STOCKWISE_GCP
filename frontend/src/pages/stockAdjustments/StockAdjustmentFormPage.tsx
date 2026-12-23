import { DraftRestored } from '@/components/FormDraftNote'
import { useFormDraft, useKeepDraft } from '@/lib/formDraft'
import { useState } from 'react'
import { useNavigate, useParams } from 'react-router-dom'
import { Loader2, Save, Search, Send, Trash2 } from 'lucide-react'
import { adjDone, diffTone, fetchAdjItems, fmtQty, signed, useAdjAction, useAdjItems, useAdjOptions, useAdjustment, useSaveAdjustment, type AdjItem, type AdjustmentDetail } from '@/features/stockAdjustments/api'
import { apiErrorMessage } from '@/lib/api'
import { invalidTo, toast } from '@/lib/notify'
import { BackLink } from '@/components/BackLink'
import { PageHeader } from '@/components/PageHeader'
import { DetailFallback } from '@/components/DetailFallback'
import { DocSection } from '@/components/doc/DocLayout'
import { confirmDialog } from '@/components/ui/confirm'
import { Button } from '@/components/ui/button'
import { Input } from '@/components/ui/input'
import { Label } from '@/components/ui/label'
import { Select } from '@/components/ui/select'
import { Textarea } from '@/components/ui/textarea'
import { cn } from '@/lib/utils'

interface Row { item_id: number; code: string; description: string; unit: string | null; system: number; actual: string; note: string }

const today = () => { const d = new Date(); return `${d.getFullYear()}-${String(d.getMonth() + 1).padStart(2, '0')}-${String(d.getDate()).padStart(2, '0')}` }
/** "12,5" / "12.5" → 12.5; null when it is not a quantity */
const qty = (v: string): number | null => {
  const t = v.trim().replace(',', '.')
  return /^\d+(\.\d{1,2})?$/.test(t) ? Number(t) : null
}

/** Type a code or name, pick: the item is in with its system quantity. */
function ItemAdd({ warehouseId, taken, onAdd }: { warehouseId: number | null; taken: number[]; onAdd: (i: AdjItem) => void }) {
  const [q, setQ] = useState('')
  const [open, setOpen] = useState(false)
  const on = q.trim().length >= 2
  const { data, isFetching } = useAdjItems(warehouseId, q.trim(), on)
  const list = (data ?? []).filter((i) => !taken.includes(i.id))
  const pick = (i: AdjItem) => { onAdd(i); setQ(''); setOpen(false) }
  return (
    <div className="relative">
      <Search className="pointer-events-none absolute left-2.5 top-1/2 size-4 -translate-y-1/2 text-muted-foreground" />
      <Input className="pl-8" aria-label="Add item" disabled={!warehouseId} placeholder={warehouseId ? 'Add item: type its code or name…' : 'Choose the warehouse first'} value={q}
        onChange={(e) => { setQ(e.target.value); setOpen(true) }} onFocus={() => setOpen(true)} onBlur={() => setOpen(false)}
        onKeyDown={(e) => { if (e.key === 'Enter' && on && list[0]) { e.preventDefault(); pick(list[0]) } if (e.key === 'Escape') setOpen(false) }} />
      {open && on && (
        <ul className="absolute z-30 mt-1 max-h-72 w-full overflow-auto rounded-md border bg-card text-sm shadow-lg">
          {isFetching && !data?.length && <li className="px-3 py-2 text-muted-foreground">Searching…</li>}
          {!isFetching && list.length === 0 && <li className="px-3 py-2 text-muted-foreground">No item found.</li>}
          {list.map((i) => (
            <li key={i.id}>
              <button type="button" className="flex w-full items-baseline gap-2 px-3 py-2 text-left hover:bg-muted" onMouseDown={(e) => e.preventDefault()} onClick={() => pick(i)}>
                <span className="shrink-0 text-xs tabular-nums text-muted-foreground">{i.code}</span>
                <span className="min-w-0 flex-1 truncate">{i.description}</span>
                <span className="shrink-0 text-xs tabular-nums text-muted-foreground">{fmtQty(i.system_qty)} {i.unit}</span>
              </button>
            </li>
          ))}
        </ul>
      )}
    </div>
  )
}

/** New adjustment, or its creator's change of a draft / rejected one. */
export function StockAdjustmentFormPage() {
  const id = Number(useParams().id) || 0
  const { data, isLoading, isError, error } = useAdjustment(id)
  const [round, setRound] = useState(0)
  if (!id) return <AdjForm key={`new${round}`} onRestart={() => setRound((r) => r + 1)} />
  if (isError) return <div className="space-y-4"><BackLink to="/stock-adjustments" label="Stock Adjustment" /><p role="alert" className="text-sm text-destructive">{apiErrorMessage(error)}</p></div>
  if (isLoading || !data) return <div className="space-y-4"><BackLink to="/stock-adjustments" label="Stock Adjustment" /><DetailFallback loading={isLoading} /></div>
  if (!data.can.edit) return <div className="space-y-4"><BackLink to={`/stock-adjustments/${id}`} label={data.number} /><p className="rounded-md border bg-muted/40 px-3 py-2 text-sm">This adjustment can no longer be changed.</p></div>
  return <AdjForm key={`${id}-${round}`} doc={data} onRestart={() => setRound((r) => r + 1)} />
}

interface AdjDraft { date: string; warehouse: number | null; reason: string; notes: string; rows: Row[] }

function AdjForm({ doc, onRestart }: { doc?: AdjustmentDetail; onRestart: () => void }) {
  const draft = useFormDraft<AdjDraft>(doc ? null : 'stock-adjustment')
  const kept = draft.saved?.data
  const navigate = useNavigate()
  const options = useAdjOptions()
  const save = useSaveAdjustment()
  const act = useAdjAction()
  const [date, setDate] = useState(kept?.date ?? doc?.date ?? today())
  const [warehouse, setWarehouse] = useState<number | null>(kept?.warehouse ?? doc?.warehouse?.id ?? null)
  const [reason, setReason] = useState(kept?.reason ?? doc?.reason ?? '')
  const [notes, setNotes] = useState(kept?.notes ?? doc?.notes ?? '')
  const [rows, setRows] = useState<Row[]>(() => kept?.rows ?? (doc?.items ?? []).map((l) => ({
    // the stock of today: saving takes it again
    item_id: l.item_id, code: l.code ?? '', description: l.description ?? '', unit: l.unit, system: l.current_qty ?? l.system_qty, actual: String(l.actual_qty), note: l.note ?? '',
  })))
  const [err, setErr] = useState<string | null>(null)
  const [reading, setReading] = useState(false)
  const busy = save.isPending || act.isPending || reading

  const set = (i: number, patch: Partial<Row>) => setRows((rs) => rs.map((r, j) => (j === i ? { ...r, ...patch } : r)))
  const diff = (r: Row) => { const a = qty(r.actual); return a == null ? null : Math.round((a - r.system) * 100) / 100 }
  const diffs = rows.map(diff).filter((d): d is number => d != null)
  const plus = diffs.filter((d) => d > 0).reduce((a, b) => a + b, 0)
  const minus = diffs.filter((d) => d < 0).reduce((a, b) => a + b, 0)

  // another warehouse has other quantities: the lines take them
  const changeWarehouse = async (next: number | null) => {
    setWarehouse(next)
    if (!next || rows.length === 0) return
    setReading(true)
    try {
      const fresh = new Map((await fetchAdjItems(next, rows.map((r) => r.item_id))).map((i) => [i.id, i.system_qty]))
      setRows((rs) => rs.map((r) => ({ ...r, system: fresh.get(r.item_id) ?? 0 })))
    } catch (e) { setErr(apiErrorMessage(e)) } finally { setReading(false) }
  }

  useKeepDraft<AdjDraft>(draft, { date, warehouse, reason, notes, rows }, { title: [options.data?.warehouses.find((w) => w.id === warehouse)?.code, rows.length && `${rows.length} items`].filter(Boolean).join(' · '), worth: rows.length > 0 })

  const submit = async (andSubmit: boolean) => {
    setErr(null)
    if (!date) return invalidTo(setErr, 'Fill in the date.', 'adj-date')
    if (!warehouse) return invalidTo(setErr, 'Choose the warehouse.', 'adj-wh')
    if (!reason) return invalidTo(setErr, 'Choose the reason.', 'adj-reason')
    if (reason === 'OTHER' && !notes.trim()) return invalidTo(setErr, 'Reason Other: explain it in the notes.', 'adj-notes')
    if (rows.length === 0) return invalidTo(setErr, 'Add at least one item.', 'Add item')
    const bad = rows.find((r) => qty(r.actual) == null)
    if (bad) return invalidTo(setErr, `Fill in the actual quantity of ${bad.code} (0 or more, 2 decimals at most).`, `Actual quantity of ${bad.code}`)
    if (andSubmit && rows.every((r) => diff(r) === 0)) return invalidTo(setErr, 'No difference: the actual quantities equal the system.', `Actual quantity of ${rows[0].code}`)
    if (andSubmit && !(await confirmDialog({ title: 'Submit for approval?', message: `${rows.length} item(s), net difference ${signed(Math.round((plus + minus) * 100) / 100)}. It is locked until it is decided; the stock does not change yet.`, confirmLabel: 'Submit' }))) return
    let saved: AdjustmentDetail
    try {
      saved = await save.mutateAsync({ id: doc?.id, body: { adjustment_date: date, warehouse_id: warehouse, reason, notes: notes.trim() || null,
        lines: rows.map((r) => ({ item_id: r.item_id, actual_qty: qty(r.actual)!, note: r.note.trim() || null })) } })
    } catch (e) { setErr(apiErrorMessage(e)); return }
    draft.clear()
    if (!andSubmit) toast.success(`${saved.number} saved as draft.`)
    else {
      // the draft is saved whatever happens to the submission: its page says why
      try { await act.mutateAsync({ id: saved.id, action: 'submit' }); toast.success(adjDone('submit')) } catch (e) { toast.fromError(e, apiErrorMessage(e)) }
    }
    navigate(`/stock-adjustments/${saved.id}`, { replace: true })
  }

  return (
    <div className="space-y-4">
      <BackLink to={doc ? `/stock-adjustments/${doc.id}` : '/stock-adjustments'} label={doc ? doc.number : 'Stock Adjustment'} />
      <PageHeader title={doc ? `Edit ${doc.number}` : 'New Stock Adjustment'} actions={<>
        <Button size="sm" variant="outline" disabled={busy} onClick={() => void submit(false)}><Save className="size-4" /> Save draft</Button>
        <Button size="sm" disabled={busy} onClick={() => void submit(true)}>{busy ? <Loader2 className="size-4 animate-spin" /> : <Send className="size-4" />} Submit for approval</Button>
      </>} />
      {doc?.status === 'REJECTED' && <p className="rounded-md border border-red-200 bg-red-50 px-3 py-2 text-sm text-red-800 dark:border-red-900 dark:bg-red-950/40 dark:text-red-200"><b>Rejected by {doc.rejected_by}:</b> {doc.reject_reason}</p>}
      <DraftRestored draft={draft} onRestart={onRestart} />
      {err && <p role="alert" className="rounded-md bg-destructive/10 px-3 py-2 text-sm text-destructive">{err}</p>}

      <DocSection title="Information">
        <div className="grid gap-4 sm:grid-cols-3">
          <div className="space-y-1.5"><Label htmlFor="adj-date">Adjustment date *</Label><Input id="adj-date" type="date" max={today()} value={date} onChange={(e) => setDate(e.target.value)} /></div>
          <div className="space-y-1.5"><Label htmlFor="adj-wh">Warehouse *</Label>
            <Select id="adj-wh" value={warehouse ?? ''} onChange={(e) => void changeWarehouse(Number(e.target.value) || null)}>
              <option value="">Choose…</option>
              {options.data?.warehouses.map((w) => <option key={w.id} value={w.id}>{w.code}{w.name && w.name !== w.code ? ` — ${w.name}` : ''}</option>)}
            </Select>
          </div>
          <div className="space-y-1.5"><Label htmlFor="adj-reason">Reason *</Label>
            <Select id="adj-reason" value={reason} onChange={(e) => setReason(e.target.value)}>
              <option value="">Choose…</option>
              {options.data?.reasons.map((r) => <option key={r.key} value={r.key}>{r.label}</option>)}
            </Select>
          </div>
          <div className="space-y-1.5 sm:col-span-3"><Label htmlFor="adj-notes">Notes{reason === 'OTHER' ? ' *' : ''}</Label><Textarea id="adj-notes" rows={2} maxLength={2000} value={notes} onChange={(e) => setNotes(e.target.value)} placeholder="What was found, how it was checked" /></div>
        </div>
      </DocSection>

      <section className="rounded-lg border bg-card">
        <div className="space-y-3 border-b p-4">
          <div className="flex flex-wrap items-baseline justify-between gap-2">
            <h2 className="text-sm font-semibold">Items <span className="font-normal text-muted-foreground">{rows.length}</span></h2>
            <p className="text-sm tabular-nums" aria-live="polite">
              <span className={diffTone(plus)}>In {signed(Math.round(plus * 100) / 100)}</span> · <span className={diffTone(minus)}>Out {fmtQty(Math.round(minus * 100) / 100)}</span> · Net <b className={diffTone(plus + minus)}>{signed(Math.round((plus + minus) * 100) / 100)}</b>
            </p>
          </div>
          <ItemAdd warehouseId={warehouse} taken={rows.map((r) => r.item_id)} onAdd={(i) => setRows((rs) => [...rs, { item_id: i.id, code: i.code, description: i.description, unit: i.unit, system: i.system_qty, actual: '', note: '' }])} />
        </div>
        <div className="overflow-x-auto">
          <table className="w-full min-w-[760px] text-sm">
            <thead className="border-b bg-muted/40 text-left text-xs text-muted-foreground">
              <tr><th className="w-10 px-3 py-2 text-right font-medium">#</th><th className="px-3 py-2 font-medium">Item</th><th className="px-3 py-2 font-medium">UOM</th><th className="px-3 py-2 text-right font-medium">System qty</th>
                <th className="px-3 py-2 text-right font-medium">Actual qty *</th><th className="px-3 py-2 text-right font-medium">Difference</th><th className="px-3 py-2 font-medium">Note</th><th className="w-10" /></tr>
            </thead>
            <tbody className="divide-y">
              {rows.map((r, i) => {
                const d = diff(r)
                return (
                  <tr key={r.item_id} className="align-middle">
                    <td className="px-3 py-2 text-right text-xs tabular-nums text-muted-foreground">{i + 1}</td>
                    <td className="px-3 py-2"><div className="font-medium">{r.description}</div><div className="text-xs text-muted-foreground">{r.code}</div></td>
                    <td className="px-3 py-2">{r.unit ?? '-'}</td>
                    <td className="px-3 py-2 text-right tabular-nums">{fmtQty(r.system)}</td>
                    <td className="px-3 py-2"><Input className="ml-auto h-9 w-28 text-right tabular-nums" inputMode="decimal" aria-label={`Actual quantity of ${r.code}`} value={r.actual} onChange={(e) => set(i, { actual: e.target.value })} /></td>
                    <td className={cn('px-3 py-2 text-right font-semibold tabular-nums', diffTone(d ?? 0))} aria-label={`Difference of ${r.code}`}>{d == null ? '–' : signed(d)}</td>
                    <td className="px-3 py-2"><Input className="h-9 min-w-[10rem]" maxLength={255} aria-label={`Note of ${r.code}`} value={r.note} onChange={(e) => set(i, { note: e.target.value })} placeholder="Optional" /></td>
                    <td className="px-2 py-2"><button type="button" aria-label={`Remove ${r.code}`} className="rounded p-1 text-muted-foreground hover:text-destructive" onClick={() => setRows((rs) => rs.filter((_, j) => j !== i))}><Trash2 className="size-4" /></button></td>
                  </tr>
                )
              })}
              {rows.length === 0 && <tr><td colSpan={8} className="px-4 py-10 text-center text-muted-foreground">No item yet: add one above.</td></tr>}
            </tbody>
          </table>
        </div>
        <p className="border-t px-4 py-2 text-xs text-muted-foreground">The system quantity is read from the stock when the draft is saved. The stock changes only after approval and posting.</p>
      </section>
    </div>
  )
}
