import { useState } from 'react'
import { Ban, Check, Loader2, Pencil, Undo2, X } from 'lucide-react'
import { CORRECTION_STATUS, correctionDone, useDecideRiCorrection, useRequestRiCorrection, useRiCorrections, type RiCorrection, type RiCorrectionLine } from '@/features/ri/corrections'
import { apiErrorMessage } from '@/lib/api'
import { invalidTo, toast } from '@/lib/notify'
import { DocSection } from '@/components/doc/DocLayout'
import { Badge } from '@/components/ui/badge'
import { Button } from '@/components/ui/button'
import { Input } from '@/components/ui/input'
import { Label } from '@/components/ui/label'
import { Modal } from '@/components/ui/modal'
import { Select } from '@/components/ui/select'
import { Textarea } from '@/components/ui/textarea'
import { cn } from '@/lib/utils'

const num = (n: number | null | undefined) => (n == null ? '–' : n.toLocaleString('id-ID', { maximumFractionDigits: 2 }))
const at = (v: string | null) => (v ? new Date(v).toLocaleString('en-GB', { dateStyle: 'medium', timeStyle: 'short' }) : '')
const qtyOk = (v: string) => /^\d+([.,]\d{1,2})?$/.test(v.trim())

/** "10 → 8 PCS" or "Cancel (10 PCS)" */
export function CorrectionChange({ c, unit }: { c: Pick<RiCorrection, 'old_qty' | 'new_qty' | 'cancels' | 'serials_remove' | 'serials_add'>; unit: string | null }) {
  return (
    <span>
      {c.cancels ? <b className="text-red-700 dark:text-red-400">Cancel ({num(c.old_qty)} {unit ?? ''})</b> : <><span className="tabular-nums">{num(c.old_qty)}</span> → <b className="tabular-nums">{num(c.new_qty)}</b> {unit ?? ''}</>}
      {c.serials_remove.length > 0 && <span className="block text-xs text-muted-foreground">Serials removed: {c.serials_remove.join(', ')}</span>}
      {c.serials_add.length > 0 && <span className="block text-xs text-muted-foreground">Serials added: {c.serials_add.join(', ')}</span>}
    </span>
  )
}

/** Ask for a correction of one line: a new quantity (0 = cancel), the counted stock, serials out / in, the reason. */
function RequestModal({ riId, lines, first, onClose }: { riId: number; lines: RiCorrectionLine[]; first: number; onClose: () => void }) {
  const ask = useRequestRiCorrection()
  const open = lines.filter((l) => l.can_request)
  const [lineId, setLineId] = useState(open.some((l) => l.id === first) ? first : open[0]?.id ?? 0)
  const line = lines.find((l) => l.id === lineId)
  const [qty, setQty] = useState('')
  const [stock, setStock] = useState('')
  const [remove, setRemove] = useState<string[]>([])
  const [add, setAdd] = useState('')
  const [reason, setReason] = useState('')
  const [err, setErr] = useState<string | null>(null)
  const cancelling = qty.trim() !== '' && Number(qty.replace(',', '.')) === 0
  const pick = (id: number) => { setLineId(id); setQty(''); setStock(''); setRemove([]); setAdd(''); setErr(null) }

  const submit = () => {
    setErr(null)
    if (!line) return
    if (!qtyOk(qty)) return invalidTo(setErr, 'Write the right quantity (0 = cancel the line), 2 decimals at most.', 'ric-qty')
    if (line.counted && !cancelling && !qtyOk(stock)) return invalidTo(setErr, `This line was counted: write the new count in ${line.base_satuan ?? 'the stock unit'}.`, 'ric-stock')
    if (!reason.trim()) return invalidTo(setErr, 'Write why it is corrected.', 'ric-why')
    const serialsAdd = add.split(/[\n,;]+/).map((s) => s.trim()).filter(Boolean)
    ask.mutate({ riId: line.id, body: { qty: qty.trim().replace(',', '.'), stock_qty: line.counted && !cancelling ? stock.trim().replace(',', '.') : null, serials_remove: cancelling ? line.serials : remove, serials_add: cancelling ? [] : serialsAdd, reason: reason.trim() } }, {
      onSuccess: () => { toast.success('Correction sent for approval. Nothing changes until it is approved.'); onClose() },
      onError: (e) => setErr(apiErrorMessage(e)),
    })
  }
  void riId

  return (
    <Modal open onClose={onClose} className="max-w-lg" title="Request a correction" description="The receipt, stock and PO change only after a Manager or the Director approves it. You cannot approve your own request."
      footer={<>
        <Button variant="outline" size="sm" onClick={onClose}>Close</Button>
        <Button size="sm" disabled={ask.isPending || !line} onClick={submit}>{ask.isPending && <Loader2 className="size-4 animate-spin" />}Send for approval</Button>
      </>}>
      <div className="space-y-3">
        {err && <p role="alert" className="rounded-md bg-destructive/10 px-3 py-2 text-sm text-destructive">{err}</p>}
        {lines.length > 1 && (
          <div className="space-y-1.5"><Label htmlFor="ric-line">Line</Label>
            <Select id="ric-line" value={lineId} onChange={(e) => pick(Number(e.target.value))}>
              {lines.map((l) => <option key={l.id} value={l.id} disabled={!l.can_request}>{l.deskripsi_barang} · {num(l.kuantitas)} {l.satuan ?? ''}{l.refusal ? ` — ${l.refusal}` : ''}</option>)}
            </Select>
          </div>
        )}
        {line && <>
          <p className="rounded-md bg-muted/40 px-3 py-2 text-sm"><b>{line.deskripsi_barang}</b> <span className="text-muted-foreground">{line.kode_barang}</span><br />Written now: <b className="tabular-nums">{num(line.kuantitas)} {line.satuan}</b>{line.base_satuan && line.stock_qty != null && <span className="text-muted-foreground"> = {num(line.stock_qty)} {line.base_satuan} in stock</span>}</p>
          <div className="grid gap-3 sm:grid-cols-2">
            <div className="space-y-1.5"><Label htmlFor="ric-qty">Right quantity ({line.satuan ?? 'unit'}) *</Label><Input id="ric-qty" inputMode="decimal" autoFocus value={qty} onChange={(e) => setQty(e.target.value)} placeholder="0 = cancel the line" /></div>
            {line.counted && !cancelling && <div className="space-y-1.5"><Label htmlFor="ric-stock">New count ({line.base_satuan}) *</Label><Input id="ric-stock" inputMode="decimal" value={stock} onChange={(e) => setStock(e.target.value)} /></div>}
          </div>
          {cancelling && <p className="rounded-md border border-red-200 bg-red-50 px-3 py-2 text-sm text-red-800 dark:border-red-900 dark:bg-red-950/40 dark:text-red-200">The whole line is cancelled: its stock{line.serials.length ? ' and all its serial numbers' : ''} go out when approved.</p>}
          {line.manage_sn && !cancelling && line.serials.length > 0 && (
            <div className="space-y-1.5">
              <Label>Serial numbers to remove from this receipt</Label>
              <div className="max-h-40 overflow-auto rounded-md border p-2 text-sm">
                {line.serials.map((s) => (
                  <label key={s} className="flex items-center gap-2 py-0.5">
                    <input type="checkbox" className="size-4 accent-primary" checked={remove.includes(s)} onChange={(e) => setRemove((r) => (e.target.checked ? [...r, s] : r.filter((x) => x !== s)))} />
                    <span className="tabular-nums">{s}</span>
                  </label>
                ))}
              </div>
            </div>
          )}
          {line.manage_sn && !cancelling && (
            <div className="space-y-1.5"><Label htmlFor="ric-add">Serial numbers to add (one per line)</Label><Textarea id="ric-add" rows={2} value={add} onChange={(e) => setAdd(e.target.value)} placeholder="Only when more units came than written" /></div>
          )}
          <div className="space-y-1.5"><Label htmlFor="ric-why">Reason *</Label><Textarea id="ric-why" rows={2} maxLength={500} value={reason} onChange={(e) => setReason(e.target.value)} placeholder="What was wrong, how it was checked" /></div>
        </>}
      </div>
    </Modal>
  )
}

/** The corrections of a receipt: asked, decided, and the button to ask one. */
export function RiCorrections({ riId, canRequest }: { riId: number; canRequest: boolean }) {
  const { data } = useRiCorrections(riId)
  const decide = useDecideRiCorrection()
  const [asking, setAsking] = useState(false)
  const [rejecting, setRejecting] = useState<number | null>(null)
  const [note, setNote] = useState('')
  if (!data) return null
  const any = data.lines.some((l) => l.can_request)
  if (data.corrections.length === 0 && !(canRequest && any)) return null
  const unitOf = (c: RiCorrection) => data.lines.find((l) => l.id === c.ri_id)?.satuan ?? null
  const itemOf = (c: RiCorrection) => data.lines.find((l) => l.id === c.ri_id)?.deskripsi_barang ?? ''
  const run = (id: number, action: 'approve' | 'reject' | 'cancel', n?: string) =>
    decide.mutate({ id, action, note: n }, { onSuccess: () => { toast.success(correctionDone[action]); setRejecting(null); setNote('') }, onError: (e) => toast.fromError(e, apiErrorMessage(e)) })

  return (
    <DocSection title="Corrections" count={data.corrections.length || undefined}
      actions={canRequest && any && <Button size="sm" variant="outline" onClick={() => setAsking(true)}><Pencil className="size-4" /> Request correction</Button>}>
      {data.corrections.length === 0 ? (
        <p className="text-sm text-muted-foreground">A wrong quantity is corrected, or the line cancelled, through a request a Manager or the Director approves.</p>
      ) : (
        <ul className="divide-y text-sm">
          {data.corrections.map((c) => (
            <li key={c.id} className="space-y-1 py-2.5 first:pt-0 last:pb-0">
              <div className="flex flex-wrap items-start justify-between gap-2">
                <div className="min-w-0">
                  {data.lines.length > 1 && <div className="text-xs text-muted-foreground">{itemOf(c)}</div>}
                  <CorrectionChange c={c} unit={unitOf(c)} />
                </div>
                <Badge variant={CORRECTION_STATUS[c.status].variant}>{CORRECTION_STATUS[c.status].label}</Badge>
              </div>
              <p className="text-muted-foreground">“{c.reason}” — {c.requested_by} · {at(c.requested_at)}</p>
              {c.decided_by && c.status !== 'CANCELLED' && <p className={cn('text-xs', c.status === 'REJECTED' ? 'text-red-700 dark:text-red-400' : 'text-muted-foreground')}>{CORRECTION_STATUS[c.status].label} by {c.decided_by} · {at(c.decided_at)}{c.decision_note ? `: ${c.decision_note}` : ''}</p>}
              {(c.can.decide || c.can.cancel) && (rejecting === c.id ? (
                <div className="flex flex-wrap gap-2 pt-1">
                  <Input className="h-9 min-w-[14rem] flex-1" autoFocus value={note} maxLength={500} onChange={(e) => setNote(e.target.value)} placeholder="Rejection reason (required)" aria-label="Rejection reason" />
                  <Button size="sm" variant="ghost" onClick={() => setRejecting(null)}>Back</Button>
                  <Button size="sm" className="bg-red-600 text-white hover:bg-red-700" disabled={decide.isPending} onClick={() => (note.trim() ? run(c.id, 'reject', note.trim()) : invalidTo(null, 'The rejection reason is required.', 'Rejection reason'))}><X className="size-4" /> Reject</Button>
                </div>
              ) : (
                <div className="flex flex-wrap gap-2 pt-1">
                  {c.can.cancel && <Button size="sm" variant="outline" disabled={decide.isPending} onClick={() => run(c.id, 'cancel')}><Undo2 className="size-4" /> Withdraw</Button>}
                  {c.can.decide && <>
                    <Button size="sm" variant="outline" className="border-red-300 text-red-700 hover:bg-red-50" onClick={() => { setNote(''); setRejecting(c.id) }}><Ban className="size-4" /> Reject</Button>
                    <Button size="sm" disabled={decide.isPending} onClick={() => run(c.id, 'approve')}>{decide.isPending ? <Loader2 className="size-4 animate-spin" /> : <Check className="size-4" />} Approve</Button>
                  </>}
                </div>
              ))}
            </li>
          ))}
        </ul>
      )}
      {asking && <RequestModal riId={riId} lines={data.lines} first={riId} onClose={() => setAsking(false)} />}
    </DocSection>
  )
}
