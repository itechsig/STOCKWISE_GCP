import { useState, type ReactNode } from 'react'
import { Link, useNavigate, useParams } from 'react-router-dom'
import { Ban, Check, Loader2, Pencil, RotateCcw, Send, TriangleAlert, Undo2, X } from 'lucide-react'
import { ADJ_STATUS, adjDone, diffTone, fmtQty, signed, useAdjAction, useAdjustment, type AdjAction, type AdjEvent, type AdjustmentDetail } from '@/features/stockAdjustments/api'
import { AdjStatusBadge, DiffTotals } from '@/pages/stockAdjustments/StockAdjustmentListPage'
import { apiErrorMessage } from '@/lib/api'
import { invalidTo, toast } from '@/lib/notify'
import { BackLink } from '@/components/BackLink'
import { DetailFallback } from '@/components/DetailFallback'
import { Chatter } from '@/components/documents/Chatter'
import { DocPage, DocSection, FieldGrid } from '@/components/doc/DocLayout'
import { confirmDialog } from '@/components/ui/confirm'
import { Button } from '@/components/ui/button'
import { Label } from '@/components/ui/label'
import { Modal } from '@/components/ui/modal'
import { Textarea } from '@/components/ui/textarea'
import { cn } from '@/lib/utils'
import { LostSerials, lostLines } from '@/components/npbg/LostSerials'
import { TemplatePrintButton } from '@/components/TemplatePrintButton'

const fmtDate = (v: string | null) => (v ? new Date(v).toLocaleDateString('en-GB', { day: 'numeric', month: 'short', year: 'numeric' }) : '–')
const fmtAt = (v: string | null) => (v ? new Date(v).toLocaleString('en-GB', { dateStyle: 'medium', timeStyle: 'short' }) : '')

const EVENT: Record<string, string> = {
  CREATED: 'Created', UPDATED: 'Changed', SUBMITTED: 'Submitted for approval', APPROVED: 'Approved', REJECTED: 'Rejected', REOPENED: 'Back to draft', POSTED: 'Posted to stock',
  POST_REFUSED: 'Posting refused, stock unchanged', CANCELLED: 'Cancelled', REVERSAL_CREATED: 'Reversal made', ACCURATE_RECORDED: 'Entered in Accurate',
}

/** The lines: system, actual, difference; once posted also the stock before and after. */
export function AdjLines({ d }: { d: AdjustmentDetail }) {
  const posted = d.status === 'POSTED'
  return (
    <div className="overflow-x-auto">
      <table className="w-full min-w-[640px] text-sm">
        <thead className="border-b bg-muted/40 text-left text-xs text-muted-foreground">
          <tr><th className="px-4 py-2 font-medium">Item</th><th className="px-3 py-2 font-medium">UOM</th><th className="px-3 py-2 text-right font-medium">System</th><th className="px-3 py-2 text-right font-medium">Actual</th>
            <th className="px-3 py-2 text-right font-medium">Difference</th>{posted && <th className="px-3 py-2 text-right font-medium">Stock before → after</th>}<th className="px-4 py-2 font-medium">Note</th></tr>
        </thead>
        <tbody className="divide-y">
          {d.items.map((l) => {
            const moved = l.current_qty != null && Math.abs(l.current_qty - l.system_qty) >= 0.005
            return (
              <tr key={l.id} className="align-top">
                <td className="px-4 py-2.5"><div className="font-medium">{l.description ?? '-'}</div><div className="text-xs text-muted-foreground">{l.code}</div></td>
                <td className="px-3 py-2.5">{l.unit ?? '-'}</td>
                <td className="px-3 py-2.5 text-right tabular-nums">{fmtQty(l.system_qty)}{moved && <div className="text-[11px] font-medium text-amber-700">now {fmtQty(l.current_qty)}</div>}</td>
                <td className="px-3 py-2.5 text-right tabular-nums">{fmtQty(l.actual_qty)}</td>
                <td className={cn('px-3 py-2.5 text-right font-semibold tabular-nums', diffTone(l.difference))}>{signed(l.difference)}</td>
                {posted && <td className="whitespace-nowrap px-3 py-2.5 text-right tabular-nums">{l.stock_before == null ? <span className="text-muted-foreground">no change</span> : `${fmtQty(l.stock_before)} → ${fmtQty(l.stock_after)}`}</td>}
                <td className="px-4 py-2.5 text-xs text-muted-foreground">{l.note ?? ''}{!!l.serials?.length && <div className="break-words">SN {l.difference < 0 ? 'gone' : 'back'}: {l.serials.join(', ')}</div>}</td>
              </tr>
            )
          })}
        </tbody>
      </table>
    </div>
  )
}

/** Draft → Pending Approval → Approved (the stock changes with it), with who and when. */
function Steps({ d }: { d: AdjustmentDetail }) {
  const ended = d.status === 'REJECTED' || d.status === 'CANCELLED'
  const at = { DRAFT: 0, SUBMITTED: 1, APPROVED: 2, POSTED: 3, REJECTED: 1, CANCELLED: d.approved_at ? 2 : d.submitted_at ? 1 : 0 }[d.status]
  const steps: [string, string | null, string | null][] = [
    ['Draft', d.created_by, d.created_at], ['Submitted', d.submitted_by, d.submitted_at], ['Approved', d.approved_by, d.approved_at],
    // one approved before approving changed the stock
    ...(d.status === 'APPROVED' || (d.posted_by && d.posted_by !== d.approved_by) ? [['Posted', d.posted_by, d.posted_at] as [string, string | null, string | null]] : []),
  ]
  return (
    <ol className={cn('grid grid-cols-2 gap-x-4 gap-y-3 rounded-lg border bg-card p-4 text-sm', steps.length === 4 ? 'sm:grid-cols-4' : 'sm:grid-cols-3')}>
      {steps.map(([label, by, when], i) => {
        const done = i < at || d.status === 'POSTED'
        const now = i === at && !done
        return (
          <li key={label} className="flex gap-2.5" aria-current={now ? 'step' : undefined}>
            <span className={cn('flex size-6 shrink-0 items-center justify-center rounded-full border text-xs font-semibold', done ? 'border-emerald-600 bg-emerald-600 text-white' : now ? (ended ? 'border-red-600 text-red-600' : 'border-primary text-primary') : 'text-muted-foreground')}>
              {done ? <Check className="size-3.5" /> : now && ended ? <X className="size-3.5" /> : i + 1}
            </span>
            <span className="min-w-0">
              <span className={cn('block font-medium', !done && !now && 'text-muted-foreground')}>{label}</span>
              {(done || now) && by && <span className="block truncate text-xs text-muted-foreground">{by}{when ? ` · ${fmtAt(when)}` : ''}</span>}
            </span>
          </li>
        )
      })}
    </ol>
  )
}

/** The audit trail, newest first: who did what, from → to, what changed. */
function Trail({ events }: { events: AdjEvent[] }) {
  return (
    <ol className="space-y-3">
      {events.map((e) => (
        <li key={e.id} className="border-l-2 pl-3">
          <div className="flex flex-wrap items-baseline justify-between gap-x-3"><span className="font-medium">{EVENT[e.event] ?? e.event}{e.from && e.to && e.from !== e.to && <span className="ml-1.5 text-xs font-normal text-muted-foreground">{ADJ_STATUS[e.from].label} → {ADJ_STATUS[e.to].label}</span>}</span><span className="text-xs text-muted-foreground">{fmtAt(e.at)}</span></div>
          <div className="text-xs text-muted-foreground">{e.user ?? 'System'}{e.note ? ` · ${e.note}` : ''}</div>
          {e.meta?.changes && Object.entries(e.meta.changes).map(([k, [a, b]]) => <div key={k} className="text-xs text-muted-foreground">{k}: {a ?? '–'} <span aria-hidden>⇒</span> {b ?? 'removed'}</div>)}
        </li>
      ))}
    </ol>
  )
}

const ASK: Partial<Record<AdjAction, { title: string; text: string; confirm: string; required: boolean; danger?: boolean }>> = {
  approve: { title: 'Approve this adjustment?', text: 'The stock changes at once and the document becomes final.', confirm: 'Approve', required: false },
  reject: { title: 'Reject this adjustment?', text: 'Its creator sees the reason and may fix it.', confirm: 'Reject', required: true, danger: true },
  reopen: { title: 'Back to draft?', text: 'Its creator saves it with the stock of today; it needs a new approval.', confirm: 'Back to draft', required: true },
  cancel: { title: 'Cancel this adjustment?', text: 'A cancelled adjustment cannot be used again.', confirm: 'Cancel adjustment', required: true, danger: true },
  reverse: { title: 'Make a reversal?', text: 'A new draft takes this difference back off the stock of today, through the same approval.', confirm: 'Make reversal', required: true },
}

/** An adjustment: its steps, lines, what its user may do now, and its audit trail. */
export function StockAdjustmentDetailPage() {
  const id = Number(useParams().id)
  const navigate = useNavigate()
  const { data: d, isLoading, isError, error } = useAdjustment(id)
  const act = useAdjAction()
  const [ask, setAsk] = useState<AdjAction | null>(null)
  const [text, setText] = useState('')
  const [err, setErr] = useState<string | null>(null)
  const [posting, setPosting] = useState(false)
  const [gone, setGone] = useState<Record<number, string[]>>({})

  if (isError) return <div className="space-y-4"><BackLink to="/stock-adjustments" label="Stock Adjustment" /><p role="alert" className="rounded-md bg-destructive/10 px-3 py-2 text-sm text-destructive">{apiErrorMessage(error)}</p></div>
  if (isLoading || !d) return <div className="space-y-4"><BackLink to="/stock-adjustments" label="Stock Adjustment" /><DetailFallback loading={isLoading} /></div>

  const run = (action: AdjAction, data?: { note?: string | null; reason?: string; serials?: Record<number, string[]> }) => {
    setErr(null)
    act.mutate({ id, action, data }, {
      onSuccess: (r) => { toast.success(adjDone(action)); setAsk(null); setPosting(false); setText(''); if (action === 'reverse') navigate(`/stock-adjustments/${r.id}`) },
      onError: (e) => { setErr(apiErrorMessage(e)); setAsk(null); setPosting(false) },
    })
  }
  const confirmAsk = () => {
    if (!ask) return
    const t = text.trim()
    if (ask === 'approve') { run(ask, { note: t || null, ...(snLines.length ? { serials: gone } : {}) }); return }
    if (ASK[ask]!.required && !t) { invalidTo(null, 'Write the reason.', 'adj-why'); return }
    run(ask, { reason: t })
  }
  const snLines = lostLines(d.items, (l) => ({ id: l.id, code: l.code, label: l.description, diff: l.difference, sn: l.manage_sn }))
  const post = async () => {
    // items with serial numbers going down: which units are gone, picked first
    if (snLines.length) { setGone({}); setPosting(true); return }
    if (await confirmDialog({ title: `Post ${d.number} to stock?`, message: `${d.differ} item(s) in ${d.warehouse?.code}: ${signed(d.plus_qty)} in, ${fmtQty(d.minus_qty)} out, net ${signed(d.net_qty)}. The stock changes now and the document becomes final.`, confirmLabel: 'Post to stock' })) run('post')
  }
  const submit = async () => {
    if (await confirmDialog({ title: 'Submit for approval?', message: 'It is locked until it is decided; the stock does not change yet.', confirmLabel: 'Submit' })) run('submit')
  }
  const btn = (a: AdjAction, label: string, icon: ReactNode, variant: 'default' | 'outline' = 'outline', cls?: string) => <Button size="sm" variant={variant} className={cls} disabled={act.isPending} onClick={() => { setText(''); setGone({}); setAsk(a) }}>{icon} {label}</Button>

  return (
    <DocPage
      back={{ to: '/stock-adjustments', label: 'Stock Adjustment' }} number={d.number}
      status={<><AdjStatusBadge status={d.status} /></>}
      subtitle={[d.warehouse?.code, d.reason_label, fmtDate(d.date)].filter(Boolean).join(' · ')}
      chatter={<Chatter type="stock_adjustment" id={id} />}
      actions={<>
        <TemplatePrintButton docType="ADJUSTMENT" id={id} />
        {d.can.cancel && btn('cancel', 'Cancel', <Ban className="size-4" />, 'outline', 'text-destructive hover:bg-destructive/5 hover:text-destructive')}
        {d.can.reopen && btn('reopen', 'Back to draft', <Undo2 className="size-4" />)}
        {d.can.reverse && d.reversals.every((r) => r.status === 'CANCELLED') && btn('reverse', 'Reversal', <RotateCcw className="size-4" />)}
        {d.can.mark_accurate && <Button size="sm" variant="outline" disabled={act.isPending} onClick={async () => { if (await confirmDialog({ title: 'Entered in Accurate?', message: 'From now on Accurate’s own quantity carries this adjustment at the next sync. Only after it was really entered there.', confirmLabel: 'Yes, entered' })) run('accurate-recorded') }}>Entered in Accurate</Button>}
        {d.can.edit && <Button size="sm" variant="outline" onClick={() => navigate(`/stock-adjustments/${id}/edit`)}><Pencil className="size-4" /> Edit</Button>}
        {d.can.submit && <Button size="sm" disabled={act.isPending} onClick={() => void submit()}><Send className="size-4" /> Submit for approval</Button>}
        {d.can.decide && <>
          {btn('reject', 'Reject', <X className="size-4" />, 'outline', 'border-red-300 text-red-700 hover:bg-red-50')}
          {btn('approve', 'Approve', <Check className="size-4" />, 'default')}
        </>}
        {d.can.post && <Button size="sm" disabled={act.isPending} onClick={() => void post()}>{act.isPending ? <Loader2 className="size-4 animate-spin" /> : <Check className="size-4" />} Post to stock</Button>}
      </>}
    >
      <Steps d={d} />
      {err && <p role="alert" className="rounded-md bg-destructive/10 px-3 py-2 text-sm text-destructive">{err}</p>}
      {d.conflicts.length > 0 && (
        <div className="flex gap-2 rounded-md border border-amber-300 bg-amber-50 px-3 py-2 text-sm text-amber-900 dark:border-amber-800 dark:bg-amber-950/40 dark:text-amber-200">
          <TriangleAlert className="mt-0.5 size-4 shrink-0" />
          <div><b>It cannot go on as it is:</b><ul className="list-disc pl-4">{d.conflicts.slice(0, 8).map((c) => <li key={c}>{c}</li>)}</ul></div>
        </div>
      )}
      {d.status === 'REJECTED' && <p className="rounded-md border border-red-200 bg-red-50 px-3 py-2 text-sm text-red-800 dark:border-red-900 dark:bg-red-950/40 dark:text-red-200"><b>Rejected by {d.rejected_by}:</b> {d.reject_reason}</p>}
      {d.status === 'CANCELLED' && <p className="rounded-md border bg-muted/40 px-3 py-2 text-sm"><b>Cancelled by {d.cancelled_by}:</b> {d.cancel_reason}</p>}
      {d.status === 'APPROVED' && !d.can.post && <p className="rounded-md border bg-muted/40 px-3 py-2 text-sm text-muted-foreground">Approved, the stock has not changed. Somebody else than its creator posts it.</p>}

      <DocSection title="Information">
        <FieldGrid cols={3} items={[
          { label: 'Date', value: fmtDate(d.date) },
          { label: 'Warehouse', value: d.warehouse ? `${d.warehouse.code}${d.warehouse.name && d.warehouse.name !== d.warehouse.code ? ` — ${d.warehouse.name}` : ''}` : '–' },
          { label: 'Reason', value: d.reason_label },
          { label: 'Items', value: `${d.lines_count} (${d.differ} differ)` },
          { label: 'Net difference', value: <DiffTotals a={d} /> },
          { label: 'Reversal of', value: d.reversal_of && <Link className="text-primary hover:underline" to={`/stock-adjustments/${d.reversal_of.id}`}>{d.reversal_of.number}</Link>, hidden: !d.reversal_of },
          { label: 'Reversed by', value: d.reversals.map((r) => <Link key={r.id} className="mr-2 text-primary hover:underline" to={`/stock-adjustments/${r.id}`}>{r.number} ({ADJ_STATUS[r.status].label})</Link>), hidden: d.reversals.length === 0 },
          { label: 'Accurate', value: d.accurate_recorded ? 'Entered' : 'Not entered yet', hidden: d.status !== 'POSTED' },
          { label: 'Approval note', value: d.approval_note, hidden: !d.approval_note },
        ]} />
        {d.notes && <p className="mt-3 whitespace-pre-wrap border-t pt-3"><span className="text-muted-foreground">Notes: </span>{d.notes}</p>}
      </DocSection>
      <DocSection title="Items" count={d.lines_count} flush actions={<DiffTotals a={d} />}><AdjLines d={d} /></DocSection>
      <DocSection title="Audit trail" count={d.events.length}><Trail events={d.events} /></DocSection>

      {posting && (
        <Modal open onClose={() => setPosting(false)} className="max-w-lg" title={`Post ${d.number} to stock?`} description="Items with serial numbers go down: name the units that are no longer there. The stock changes now and the document becomes final."
          footer={<>
            <Button variant="outline" size="sm" onClick={() => setPosting(false)}>Back</Button>
            <Button size="sm" disabled={act.isPending} onClick={() => run('post', { serials: gone })}>{act.isPending && <Loader2 className="size-4 animate-spin" />}Post to stock</Button>
          </>}>
          <LostSerials lines={snLines} value={gone} onChange={setGone} />
        </Modal>
      )}
      {ask && ASK[ask] && (
        <Modal open onClose={() => setAsk(null)} className="max-w-md" title={ASK[ask]!.title} description={ASK[ask]!.text}
          footer={<>
            <Button variant="outline" size="sm" onClick={() => setAsk(null)}>Close</Button>
            <Button size="sm" disabled={act.isPending} className={ASK[ask]!.danger ? 'bg-red-600 text-white hover:bg-red-700' : undefined} onClick={confirmAsk}>{act.isPending && <Loader2 className="size-4 animate-spin" />}{ASK[ask]!.confirm}</Button>
          </>}>
          {ask === 'approve' && snLines.length > 0 && <div className="mb-4"><LostSerials lines={snLines} value={gone} onChange={setGone} /></div>}
          <div className="space-y-1.5"><Label htmlFor="adj-why">{ASK[ask]!.required ? 'Reason *' : 'Note (optional)'}</Label><Textarea id="adj-why" rows={3} maxLength={500} autoFocus value={text} onChange={(e) => setText(e.target.value)} /></div>
        </Modal>
      )}
    </DocPage>
  )
}
