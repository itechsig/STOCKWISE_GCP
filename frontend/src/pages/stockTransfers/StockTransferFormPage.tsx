import { DraftRestored } from '@/components/FormDraftNote'
import { useFormDraft, useKeepDraft } from '@/lib/formDraft'
import { useState } from 'react'
import { useNavigate } from 'react-router-dom'
import { ArrowRight, Loader2, Search, Send, Trash2 } from 'lucide-react'
import { fmtQty, useCreateTransfer, useTransferItems, useTransferWarehouses, type TransferItem } from '@/features/stockTransfers/api'
import { apiErrorMessage } from '@/lib/api'
import { invalidTo, toast } from '@/lib/notify'
import { BackLink } from '@/components/BackLink'
import { PageHeader } from '@/components/PageHeader'
import { DocSection } from '@/components/doc/DocLayout'
import { confirmDialog } from '@/components/ui/confirm'
import { Button } from '@/components/ui/button'
import { Input } from '@/components/ui/input'
import { Label } from '@/components/ui/label'
import { Select } from '@/components/ui/select'
import { Textarea } from '@/components/ui/textarea'
import { cn } from '@/lib/utils'

interface Row { item: TransferItem; qty: string; note: string }

const today = () => { const d = new Date(); return `${d.getFullYear()}-${String(d.getMonth() + 1).padStart(2, '0')}-${String(d.getDate()).padStart(2, '0')}` }
/** "12,5" / "12.5" → 12.5; null when it is not a quantity above 0 */
const qtyOf = (v: string): number | null => {
  const t = v.trim().replace(',', '.')
  return /^\d+(\.\d{1,2})?$/.test(t) && Number(t) > 0 ? Number(t) : null
}
const freeIn = (i: TransferItem, wh: number | null) => (wh ? i.free[String(wh)] ?? 0 : 0)

/** Type a code or name, pick: the item comes in with its free stock in the source warehouse. */
function ItemAdd({ from, taken, onAdd }: { from: number | null; taken: number[]; onAdd: (i: TransferItem) => void }) {
  const [q, setQ] = useState('')
  const [open, setOpen] = useState(false)
  const on = q.trim().length >= 2
  const { data, isFetching } = useTransferItems(q.trim(), on && !!from)
  const list = (data ?? []).filter((i) => !taken.includes(i.id))
  const pick = (i: TransferItem) => { onAdd(i); setQ(''); setOpen(false) }
  return (
    <div className="relative">
      <Search className="pointer-events-none absolute left-2.5 top-1/2 size-4 -translate-y-1/2 text-muted-foreground" />
      <Input className="pl-8" aria-label="Add item" disabled={!from} placeholder={from ? 'Add item: type its code or name…' : 'Choose the source warehouse first'} value={q}
        onChange={(e) => { setQ(e.target.value); setOpen(true) }} onFocus={() => setOpen(true)} onBlur={() => setOpen(false)}
        onKeyDown={(e) => { if (e.key === 'Enter' && on && list[0]) { e.preventDefault(); pick(list[0]) } if (e.key === 'Escape') setOpen(false) }} />
      {open && on && (
        <ul className="absolute z-30 mt-1 max-h-72 w-full overflow-auto rounded-md border bg-card text-sm shadow-lg">
          {isFetching && !data?.length && <li className="px-3 py-2 text-muted-foreground">Searching…</li>}
          {!isFetching && list.length === 0 && <li className="px-3 py-2 text-muted-foreground">No item found.</li>}
          {list.map((i) => {
            const free = freeIn(i, from)
            return (
              <li key={i.id}>
                <button type="button" className="flex w-full items-baseline gap-2 px-3 py-2 text-left hover:bg-muted" onMouseDown={(e) => e.preventDefault()} onClick={() => pick(i)}>
                  <span className="shrink-0 text-xs tabular-nums text-muted-foreground">{i.code}</span>
                  <span className="min-w-0 flex-1 truncate">{i.description}</span>
                  <span className={cn('shrink-0 text-xs tabular-nums', free > 0 ? 'text-muted-foreground' : 'text-red-600')}>free {fmtQty(free)} {i.unit}</span>
                </button>
              </li>
            )
          })}
        </ul>
      )}
    </div>
  )
}

/** New transfer: the goods move as soon as it is saved. */
export function StockTransferFormPage() {
  const [round, setRound] = useState(0)
  return <TransferForm key={round} onRestart={() => setRound((r) => r + 1)} />
}

interface TrfDraft { from: number | null; to: number | null; notes: string; rows: Row[] }

function TransferForm({ onRestart }: { onRestart: () => void }) {
  const draft = useFormDraft<TrfDraft>('stock-transfer')
  const kept = draft.saved?.data
  const navigate = useNavigate()
  const warehouses = useTransferWarehouses()
  const create = useCreateTransfer()
  const [date, setDate] = useState(today())
  const [from, setFrom] = useState<number | null>(kept?.from ?? null)
  const [to, setTo] = useState<number | null>(kept?.to ?? null)
  const [notes, setNotes] = useState(kept?.notes ?? '')
  const [rows, setRows] = useState<Row[]>(kept?.rows ?? [])
  const [err, setErr] = useState<string | null>(null)
  const code = (id: number | null) => warehouses.data?.find((w) => w.id === id)?.code ?? ''

  const set = (i: number, patch: Partial<Row>) => setRows((rs) => rs.map((r, j) => (j === i ? { ...r, ...patch } : r)))

  useKeepDraft<TrfDraft>(draft, { from, to, notes, rows }, { title: [from && to ? `${code(from)} → ${code(to)}` : code(from), rows.length && `${rows.length} items`].filter(Boolean).join(' · '), worth: rows.length > 0 })

  const submit = async () => {
    setErr(null)
    if (!from) return invalidTo(setErr, 'Choose the source warehouse.', 'trf-from')
    if (!to) return invalidTo(setErr, 'Choose the destination warehouse.', 'trf-to')
    if (from === to) return invalidTo(setErr, 'The destination must be another warehouse.', 'trf-to')
    if (rows.length === 0) return invalidTo(setErr, 'Add at least one item.', 'Add item')
    const bad = rows.find((r) => qtyOf(r.qty) == null)
    if (bad) return invalidTo(setErr, `Fill in the quantity of ${bad.item.code} (more than 0, 2 decimals at most).`, `Quantity of ${bad.item.code}`)
    const over = rows.find((r) => qtyOf(r.qty)! > freeIn(r.item, from) + 0.0001)
    if (over) return invalidTo(setErr, `${over.item.code}: only ${fmtQty(freeIn(over.item, from))} ${over.item.unit ?? ''} free in ${code(from)}.`, `Quantity of ${over.item.code}`)
    if (!(await confirmDialog({ title: 'Move the goods now?', message: `${rows.length} item(s) from ${code(from)} to ${code(to)}. The stock moves as soon as it is saved.`, confirmLabel: 'Move' }))) return
    try {
      const t = await create.mutateAsync({ transfer_date: date, from_warehouse_id: from, to_warehouse_id: to, notes: notes.trim() || null,
        lines: rows.map((r) => ({ item_id: r.item.id, qty: r.qty.trim().replace(',', '.'), note: r.note.trim() || null })) })
      draft.clear()
      toast.success(`${t.number}: the goods are in ${code(to)}.`)
      navigate(`/stock-transfers/${t.id}`, { replace: true })
    } catch (e) { setErr(apiErrorMessage(e)) }
  }

  return (
    <div className="space-y-4">
      <BackLink to="/stock-transfers" label="Stock Transfer" />
      <PageHeader title="New Stock Transfer" actions={
        <Button size="sm" disabled={create.isPending} onClick={() => void submit()}>{create.isPending ? <Loader2 className="size-4 animate-spin" /> : <Send className="size-4" />} Move goods</Button>
      } />
      <DraftRestored draft={draft} onRestart={onRestart} />
      {err && <p role="alert" className="rounded-md bg-destructive/10 px-3 py-2 text-sm text-destructive">{err}</p>}

      <DocSection title="Information">
        <div className="grid gap-4 sm:grid-cols-[1fr_auto_1fr_1fr] sm:items-end">
          <div className="space-y-1.5"><Label htmlFor="trf-from">From warehouse *</Label>
            <Select id="trf-from" value={from ?? ''} onChange={(e) => setFrom(Number(e.target.value) || null)}>
              <option value="">Choose…</option>
              {warehouses.data?.map((w) => <option key={w.id} value={w.id}>{w.code}{w.name && w.name !== w.code ? ` — ${w.name}` : ''}</option>)}
            </Select>
          </div>
          <ArrowRight className="mb-3 hidden size-4 text-muted-foreground sm:block" />
          <div className="space-y-1.5"><Label htmlFor="trf-to">To warehouse *</Label>
            <Select id="trf-to" value={to ?? ''} onChange={(e) => setTo(Number(e.target.value) || null)}>
              <option value="">Choose…</option>
              {warehouses.data?.filter((w) => w.id !== from).map((w) => <option key={w.id} value={w.id}>{w.code}{w.name && w.name !== w.code ? ` — ${w.name}` : ''}</option>)}
            </Select>
          </div>
          <div className="space-y-1.5"><Label htmlFor="trf-date">Date *</Label><Input id="trf-date" type="date" max={today()} value={date} onChange={(e) => setDate(e.target.value)} /></div>
          <div className="space-y-1.5 sm:col-span-4"><Label htmlFor="trf-notes">Notes</Label><Textarea id="trf-notes" rows={2} maxLength={2000} value={notes} onChange={(e) => setNotes(e.target.value)} placeholder="Why, who carried it" /></div>
        </div>
      </DocSection>

      <section className="rounded-lg border bg-card">
        <div className="space-y-3 border-b p-4">
          <h2 className="text-sm font-semibold">Items <span className="font-normal text-muted-foreground">{rows.length}</span></h2>
          <ItemAdd from={from} taken={rows.map((r) => r.item.id)} onAdd={(i) => setRows((rs) => [...rs, { item: i, qty: '', note: '' }])} />
        </div>
        <div className="overflow-x-auto">
          <table className="w-full min-w-[720px] text-sm">
            <thead className="border-b bg-muted/40 text-left text-xs text-muted-foreground">
              <tr><th className="w-10 px-3 py-2 text-right font-medium">#</th><th className="px-3 py-2 font-medium">Item</th><th className="px-3 py-2 font-medium">UOM</th>
                <th className="px-3 py-2 text-right font-medium">Free in {code(from) || 'source'}</th><th className="px-3 py-2 text-right font-medium">Qty to move *</th><th className="px-3 py-2 font-medium">Note</th><th className="w-10" /></tr>
            </thead>
            <tbody className="divide-y">
              {rows.map((r, i) => {
                const free = freeIn(r.item, from)
                const q = qtyOf(r.qty)
                return (
                  <tr key={r.item.id} className="align-middle">
                    <td className="px-3 py-2 text-right text-xs tabular-nums text-muted-foreground">{i + 1}</td>
                    <td className="px-3 py-2"><div className="font-medium">{r.item.description}</div><div className="text-xs text-muted-foreground">{r.item.code}</div></td>
                    <td className="px-3 py-2">{r.item.unit ?? '-'}</td>
                    <td className={cn('px-3 py-2 text-right tabular-nums', free <= 0 && 'text-red-600')}>{fmtQty(free)}</td>
                    <td className="px-3 py-2"><Input className={cn('ml-auto h-9 w-28 text-right tabular-nums', q != null && q > free + 0.0001 && 'border-red-500')} inputMode="decimal" aria-label={`Quantity of ${r.item.code}`} value={r.qty} onChange={(e) => set(i, { qty: e.target.value })} /></td>
                    <td className="px-3 py-2"><Input className="h-9 min-w-[10rem]" maxLength={255} aria-label={`Note of ${r.item.code}`} value={r.note} onChange={(e) => set(i, { note: e.target.value })} placeholder="Optional" /></td>
                    <td className="px-2 py-2"><button type="button" aria-label={`Remove ${r.item.code}`} className="rounded p-1 text-muted-foreground hover:text-destructive" onClick={() => setRows((rs) => rs.filter((_, j) => j !== i))}><Trash2 className="size-4" /></button></td>
                  </tr>
                )
              })}
              {rows.length === 0 && <tr><td colSpan={7} className="px-4 py-10 text-center text-muted-foreground">No item yet: add one above.</td></tr>}
            </tbody>
          </table>
        </div>
        <p className="border-t px-4 py-2 text-xs text-muted-foreground">Only free stock moves: what is held for a request stays. The total of each item does not change, only where it is.</p>
      </section>
    </div>
  )
}
