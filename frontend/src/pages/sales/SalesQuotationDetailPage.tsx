import { Fragment, useRef, useState } from 'react'
import { Link, useNavigate, useParams } from 'react-router-dom'
import { AlertTriangle, Ban, CheckCircle2, ClipboardCheck, Copy, FilePlus2, GitBranch, Link2, Loader2, MessageSquareReply, Paperclip, Pencil, Send, ShoppingBag, Undo2, XCircle } from 'lucide-react'
import { useQueryClient } from '@tanstack/react-query'
import { useAuth } from '@/auth/AuthContext'
import { apiErrorMessage } from '@/lib/api'
import { toast } from '@/lib/notify'
import { cn } from '@/lib/utils'
import {
  RESPONSE, SQ_ACTIVITY, SQ_STATUS, deleteSqFile, downloadSqFile, uploadSqFiles, useSq, useSqStep,
  type CustomerResponse, type SqDetail, type SqFile,
} from '@/features/salesQuotations/api'
import type { SalesPrefill } from '@/features/salesOrders/api'
import { StepsBar } from '@/components/itemRequests/RequestTimeline'
import type { TimelineStep } from '@/features/itemRequests/api'
import { Card } from '@/components/ui/card'
import { deliveryText } from '@/components/sales/DeliveryMethod'
import { fmtDate, fmtDateTime, fmtQty } from '@/features/mrp/api'
import { NoteModal } from '@/components/mrp/OrderParts'
import { BackLink } from '@/components/BackLink'
import { DetailFallback } from '@/components/DetailFallback'
import { Activity, DocPage, DocSection, FieldGrid, MetaList } from '@/components/doc/DocLayout'
import { Badge } from '@/components/ui/badge'
import { Button } from '@/components/ui/button'
import { Input } from '@/components/ui/input'
import { Modal } from '@/components/ui/modal'
import { Select } from '@/components/ui/select'
import { confirmDialog } from '@/components/ui/confirm'
import { rupiah } from './SalesOrderDetailPage'

/** The lines with their prices, and what the customer's PO said once it was checked. */
export function SqLines({ sq }: { sq: SqDetail }) {
  const po = sq.po.status !== null
  return (
    <div className="overflow-x-auto">
      <table className="w-full text-[13px]">
        <thead className="bg-slate-100 text-left text-xs text-slate-600 dark:bg-muted dark:text-muted-foreground"><tr>
          <th className="px-3 py-2">Item / description</th><th className="px-3 py-2 text-right">Qty</th><th className="px-3 py-2 text-right">Price</th><th className="px-3 py-2 text-right">Disc.</th><th className="px-3 py-2 text-right">Subtotal</th>
          {po && <><th className="px-3 py-2 text-right">PO qty</th><th className="px-3 py-2 text-right">PO price</th></>}
        </tr></thead>
        <tbody>
          {sq.lines.map((l, i) => {
            const qtyOff = po && l.po_qty !== null && l.po_qty !== l.qty
            const priceOff = po && l.po_price !== null && l.po_price !== l.price
            // a section header where the section changes (lines are saved section by section)
            const head = !!l.section && l.section !== (i > 0 ? sq.lines[i - 1].section ?? null : null)
            return (
              <Fragment key={l.id}>
              {head && <tr className="border-t bg-muted/30"><td colSpan={po ? 7 : 5} className="px-3 py-1.5 text-xs font-semibold">{l.section}</td></tr>}
              <tr className="border-t">
                <td className="px-3 py-2"><div className="font-medium">{l.description}</div><div className="text-xs text-muted-foreground">{l.line_type === 'TEXT' ? 'Text line · no stock' : l.line_type === 'FREE' ? 'Nama bebas · item dipilih admin gudang' : `${l.item_code}${l.kind === 'LIQUID' ? ' · Liquid' : l.kind === 'JASA' ? ' · Jasa' : ''}`}{l.note ? ` · ${l.note}` : ''}</div></td>
                <td className="whitespace-nowrap px-3 py-2 text-right tabular-nums">{fmtQty(l.qty)} {l.unit}</td>
                <td className="whitespace-nowrap px-3 py-2 text-right tabular-nums">{rupiah(l.price)}</td>
                <td className="px-3 py-2 text-right tabular-nums">{l.discount_pct ? `${fmtQty(l.discount_pct)}%` : ''}</td>
                <td className="whitespace-nowrap px-3 py-2 text-right font-medium tabular-nums">{rupiah(l.line_total)}</td>
                {po && <>
                  <td className={cn('whitespace-nowrap px-3 py-2 text-right tabular-nums', qtyOff && 'font-semibold text-red-700')}>{l.po_qty === null ? '-' : `${fmtQty(l.po_qty)} ${l.unit ?? ''}`}</td>
                  <td className={cn('whitespace-nowrap px-3 py-2 text-right tabular-nums', priceOff && 'font-semibold text-red-700')}>{l.po_price === null ? '-' : rupiah(l.po_price)}</td>
                </>}
              </tr>
              </Fragment>
            )
          })}
        </tbody>
        <tfoot className="border-t text-right">
          <tr><td colSpan={4} className="px-3 pt-2 text-muted-foreground">Subtotal</td><td className="whitespace-nowrap px-3 pt-2 tabular-nums">{rupiah(sq.subtotal)}</td></tr>
          <tr><td colSpan={4} className="px-3 text-muted-foreground">{sq.ppn_rate ? `PPN ${fmtQty(sq.ppn_rate)}%` : 'No PPN'}</td><td className="whitespace-nowrap px-3 tabular-nums">{rupiah(sq.ppn_amount)}</td></tr>
          <tr className="font-semibold"><td colSpan={4} className="px-3 pb-2">Total</td><td className="whitespace-nowrap px-3 pb-2 tabular-nums">{rupiah(sq.total)}</td></tr>
        </tfoot>
      </table>
    </div>
  )
}

/** What changed against the version before (a revision). */
export function SqChanges({ sq }: { sq: SqDetail }) {
  if (!sq.previous_id) return null
  return (
    <DocSection title={`Changes against the previous version`} count={sq.changes.length} flush>
      {sq.revision_reason && <p className="border-b px-4 py-2 text-sm"><span className="text-muted-foreground">Reason: </span>{sq.revision_reason}</p>}
      {sq.changes.length === 0 ? <p className="px-4 py-3 text-sm text-muted-foreground">Nothing commercial changed.</p> : (
        <table className="w-full text-[13px]"><tbody>
          {sq.changes.map((c, i) => (
            <tr key={i} className="border-t first:border-t-0">
              <td className="px-4 py-2 font-medium">{c.field}</td>
              <td className="px-3 py-2 text-red-700 line-through decoration-red-300 dark:text-red-300">{c.before ?? '—'}</td>
              <td className="px-3 py-2 text-emerald-700 dark:text-emerald-300">{c.after ?? '—'}</td>
            </tr>
          ))}
        </tbody></table>
      )}
    </DocSection>
  )
}

/** The Director's decision: approve, ask for a revision, or reject (a note for the last two). */
export function SqDecision({ sq, onDone }: { sq: SqDetail; onDone?: () => void }) {
  const step = useSqStep(sq.id)
  const [mode, setMode] = useState<'REVISION' | 'REJECT' | null>(null)
  const [note, setNote] = useState('')
  if (!sq.can.decide) return null
  const run = (action: 'APPROVE' | 'REJECT' | 'REVISION') => {
    if (action !== 'APPROVE' && !note.trim()) return toast.invalid(action === 'REJECT' ? 'Write why it is rejected.' : 'Write what Sales must revise.')
    step.decide.mutate({ action, note: note.trim() || null }, {
      onSuccess: () => { toast.success(action === 'APPROVE' ? 'Quotation approved.' : action === 'REJECT' ? 'Quotation rejected.' : 'Sent back for revision.'); setMode(null); setNote(''); onDone?.() },
      onError: (e) => toast.fromError(e, apiErrorMessage(e)),
    })
  }
  return (
    <div className="space-y-2 rounded-lg border border-amber-300 bg-amber-50/60 p-3 dark:bg-amber-950/30">
      <div className="text-sm font-medium">Director approval · selling prices and commercial terms of {sq.label}</div>
      <Input value={note} maxLength={500} onChange={(e) => setNote(e.target.value)} aria-label="Decision note" className="bg-card"
        placeholder={mode === 'REJECT' ? 'Why is it rejected? (required)' : mode === 'REVISION' ? 'What must Sales revise? (required)' : 'Note (optional)'} />
      <div className="flex flex-wrap justify-end gap-2">
        {mode ? <>
          <Button size="sm" variant="ghost" onClick={() => setMode(null)}>Back</Button>
          <Button size="sm" disabled={step.decide.isPending} className={mode === 'REJECT' ? 'bg-red-600 text-white hover:bg-red-700' : undefined} onClick={() => run(mode)}>
            {mode === 'REJECT' ? <><XCircle className="size-4" /> Reject</> : <><Undo2 className="size-4" /> Send back for revision</>}</Button>
        </> : <>
          <Button size="sm" variant="outline" className="border-orange-300 text-orange-700" onClick={() => setMode('REVISION')}><Undo2 className="size-4" /> Request revision</Button>
          <Button size="sm" variant="outline" className="border-red-300 text-red-700" onClick={() => setMode('REJECT')}><XCircle className="size-4" /> Reject</Button>
          <Button size="sm" disabled={step.decide.isPending} onClick={() => run('APPROVE')}>{step.decide.isPending ? <Loader2 className="size-4 animate-spin" /> : <CheckCircle2 className="size-4" />} Approve</Button>
        </>}
      </div>
    </div>
  )
}

/** SQ → Director → customer / PO → Sales Order → warehouse, where this quotation is: the same stepper as an Item Request. */
function FlowSteps({ sq }: { sq: SqDetail }) {
  const s = sq.status
  const approvedOnce = ['APPROVED', 'EXPIRED', 'CONFIRMED', 'SUPERSEDED'].includes(s)
  type State = TimelineStep['state']
  const step = (key: string, label: string, state: State, at: string | null | undefined, note: string | null): TimelineStep =>
    ({ key, label, state, at: at ?? null, by: null, note })
  const steps: TimelineStep[] = [
    step('quotation', 'Quotation', ['DRAFT', 'REVISION'].includes(s) ? 'current' : s === 'CANCELLED' ? 'cancelled' : 'done', sq.submitted?.at,
      s === 'REVISION' ? 'revision required' : null),
    step('director', 'Director approval', s === 'WAITING' ? 'current' : s === 'REJECTED' ? 'rejected' : approvedOnce ? 'done' : 'todo', sq.approved?.at,
      sq.approved?.by ?? (s === 'REJECTED' ? 'rejected' : null)),
    step('customer', 'Customer / PO',
      sq.accepted || sq.po.status === 'VERIFIED' || s === 'CONFIRMED' ? 'done' : sq.po.status === 'MISMATCH' || sq.customer_response?.value === 'DECLINED' ? 'rejected' : s === 'APPROVED' ? 'current' : 'todo',
      sq.po.checked?.at ?? (sq.accepted ? sq.customer_response?.at : null), sq.po.number ? `PO ${sq.po.number}` : sq.customer_response ? RESPONSE[sq.customer_response.value].label : null),
    // an order is made on its own with the prices accepted here; one made from this quotation before is still followed
    ...(sq.order_apart ? [step('si', 'Sales Information', sq.accepted ? 'done' : 'todo', null, sq.accepted ? 'price ready for Sales Orders' : null)] : [
    step('order', 'Sales Order', sq.order ? (sq.order.review_required ? 'rejected' : 'done') : 'todo', sq.confirmed?.at, sq.order?.number ?? null),
    step('warehouse', 'Warehouse', sq.order && !sq.order.review_required ? (sq.order.status === 'DONE' ? 'done' : 'current') : 'todo', null,
      sq.order?.status === 'DONE' ? 'delivered' : null)]),
  ]
  return <Card className="rounded-lg px-4 py-4 sm:px-5"><StepsBar steps={steps} showNote /></Card>
}

/** Sales records the customer's PO and says what it orders per line; any difference blocks the Sales Order. */
function CheckPoModal({ sq, onClose }: { sq: SqDetail; onClose: () => void }) {
  const step = useSqStep(sq.id)
  const [number, setNumber] = useState(sq.po.number ?? '')
  const [date, setDate] = useState(sq.po.date ?? new Date().toLocaleDateString('en-CA'))
  const [extra, setExtra] = useState('')
  const [lines, setLines] = useState<Record<number, { qty: string; price: string }>>(() => Object.fromEntries(sq.lines.map((l) => [l.id, { qty: String(l.po_qty ?? l.qty), price: String(l.po_price ?? l.price) }])))
  const [err, setErr] = useState<string | null>(null)
  const hasPo = sq.attachments.some((a) => a.kind === 'PO')
  const differs = sq.lines.filter((l) => Number(lines[l.id]?.qty || 0) !== l.qty || (lines[l.id]?.price !== '' && Number(lines[l.id]?.price) !== l.price)).length + (extra.trim() ? 1 : 0)
  const submit = () => {
    setErr(null)
    if (!number.trim()) return setErr("Fill in the customer's PO number.")
    step.checkPo.mutate({ po_number: number.trim(), po_date: date, customer_matches: true, terms_match: true, extra_items: extra.trim() || null, lines }, {
      onSuccess: (d) => { if (d.po.status === 'VERIFIED') toast.success('PO matches the approved quotation.'); else toast.error('The PO differs from the quotation: revise it and ask the Director again.'); onClose() },
      onError: (e) => setErr(apiErrorMessage(e)),
    })
  }
  return (
    <Modal open onClose={onClose} form title={`Customer PO · ${sq.label}`} description="Type what the customer's PO says. Any difference from the approved quotation is listed and needs a revision."
      footer={<><Button variant="outline" size="sm" onClick={onClose}>Cancel</Button><Button size="sm" disabled={step.checkPo.isPending} onClick={submit}>{step.checkPo.isPending && <Loader2 className="size-4 animate-spin" />} Check PO</Button></>}>
      <div className="space-y-3">
        {!hasPo && <p className="rounded-md bg-amber-50 px-3 py-2 text-sm text-amber-900 dark:bg-amber-950/40 dark:text-amber-200">Upload the customer's PO document first (Documents › Customer PO).</p>}
        <div className="grid gap-3 sm:grid-cols-2">
          <label className="space-y-1"><span className="text-xs text-muted-foreground">PO number *</span><Input value={number} maxLength={60} onChange={(e) => setNumber(e.target.value)} /></label>
          <label className="space-y-1"><span className="text-xs text-muted-foreground">PO date *</span><Input type="date" value={date} onChange={(e) => setDate(e.target.value)} /></label>
        </div>
        <table className="w-full text-[13px]">
          <thead className="text-left text-xs text-muted-foreground"><tr><th className="py-1">Line</th><th className="py-1 text-right">Quotation</th><th className="w-28 py-1 text-right">PO qty</th><th className="w-32 py-1 text-right">PO price</th></tr></thead>
          <tbody>
            {sq.lines.map((l) => {
              const v = lines[l.id] ?? { qty: '', price: '' }
              const off = Number(v.qty || 0) !== l.qty || (v.price !== '' && Number(v.price) !== l.price)
              return (
                <tr key={l.id} className={cn('border-t', off && 'bg-red-50 dark:bg-red-950/30')}>
                  <td className="py-1.5 pr-2">{l.description}<div className="text-[11px] text-muted-foreground">{l.item_code ?? (l.line_type === 'FREE' ? 'nama bebas' : 'jasa teks')}</div></td>
                  <td className="whitespace-nowrap py-1.5 text-right tabular-nums text-muted-foreground">{fmtQty(l.qty)} {l.unit} × {rupiah(l.price)}</td>
                  <td className="py-1.5 pl-2"><Input className="h-8 text-right" inputMode="decimal" aria-label={`PO qty ${l.description}`} value={v.qty} onChange={(e) => setLines((x) => ({ ...x, [l.id]: { ...v, qty: e.target.value } }))} placeholder="0 = missing" /></td>
                  <td className="py-1.5 pl-2"><Input className="h-8 text-right" inputMode="decimal" aria-label={`PO price ${l.description}`} value={v.price} onChange={(e) => setLines((x) => ({ ...x, [l.id]: { ...v, price: e.target.value } }))} placeholder="not stated" /></td>
                </tr>
              )
            })}
          </tbody>
        </table>
        <label className="block space-y-1"><span className="text-xs text-muted-foreground">Items in the PO that are not in the quotation</span><Input value={extra} maxLength={500} onChange={(e) => setExtra(e.target.value)} placeholder="None" /></label>
        <p className={cn('text-sm', differs ? 'text-red-700' : 'text-emerald-700')}>{differs ? `${differs} difference(s): the quotation will need a revision approved by the Director.` : 'Everything matches the approved quotation.'}</p>
        {err && <p className="text-sm text-destructive">{err}</p>}
      </div>
    </Modal>
  )
}

/** A new Sales Order started with what this quotation says; its prices come from Sales Information. */
const orderFrom = (sq: SqDetail): SalesPrefill => ({
  customer: sq.customer!, delivery_address: sq.delivery_address, delivery_method: sq.delivery_method, delivery_note: sq.delivery_note, customer_po: sq.po.number, payment_terms: sq.payment_terms,
  lines: sq.lines.map((l) => ({ item_id: l.item_id, code: l.item_code, description: l.description ?? '', unit: l.unit, baseUnit: l.base_unit, qty: String(l.qty), note: l.note })),
})

/** The customer's answer, recorded by Sales (phone, e-mail …). */
function RespondModal({ sq, onClose }: { sq: SqDetail; onClose: () => void }) {
  const step = useSqStep(sq.id)
  const [response, setResponse] = useState<CustomerResponse>('ACCEPTED')
  const [name, setName] = useState('')
  const [note, setNote] = useState('')
  const [err, setErr] = useState<string | null>(null)
  const submit = () => {
    setErr(null)
    if (!name.trim()) return setErr('Fill in who answered at the customer.')
    step.respond.mutate({ response, name: name.trim(), note: note.trim() || null }, { onSuccess: () => { toast.success('Answer recorded.'); onClose() }, onError: (e) => setErr(apiErrorMessage(e)) })
  }
  return (
    <Modal open onClose={onClose} form title={`Customer answer · ${sq.label}`}
      footer={<><Button variant="outline" size="sm" onClick={onClose}>Cancel</Button><Button size="sm" disabled={step.respond.isPending} onClick={submit}>Save</Button></>}>
      <div className="grid gap-3 sm:grid-cols-2">
        <label className="space-y-1"><span className="text-xs text-muted-foreground">Answer</span><Select value={response} onChange={(e) => setResponse(e.target.value as CustomerResponse)}>
          {(Object.keys(RESPONSE) as CustomerResponse[]).map((k) => <option key={k} value={k}>{RESPONSE[k].label}</option>)}</Select></label>
        <label className="space-y-1"><span className="text-xs text-muted-foreground">Answered by *</span><Input value={name} maxLength={150} onChange={(e) => setName(e.target.value)} placeholder="Name at the customer" /></label>
        <label className="space-y-1 sm:col-span-2"><span className="text-xs text-muted-foreground">Note</span><Input value={note} maxLength={1000} onChange={(e) => setNote(e.target.value)} /></label>
      </div>
      {err && <p className="mt-3 text-sm text-destructive">{err}</p>}
    </Modal>
  )
}

function ConfirmModal({ sq, onClose }: { sq: SqDetail; onClose: () => void }) {
  const step = useSqStep(sq.id)
  const navigate = useNavigate()
  const [date, setDate] = useState('')
  const applies = sq.can.confirm_applies
  return (
    <Modal open onClose={onClose} form title={applies ? `Apply ${sq.label} to ${sq.order?.number}?` : `Confirm ${sq.label}?`}
      description={applies ? 'The Sales Order follows this approved revision (lines, prices and terms). It never goes below what was already shipped.' : 'One Sales Order is made with the approved lines, prices and terms. It goes to the warehouse at once; no second approval. No stock moves until the Delivery Order is handed over.'}
      footer={<><Button variant="outline" size="sm" onClick={onClose}>Cancel</Button><Button size="sm" disabled={step.confirm.isPending} onClick={() => step.confirm.mutate(date || null, {
        onSuccess: (o) => { toast.success(applies ? `${o.number} updated.` : `${o.number} created.`); navigate(`/sales-orders/${o.id}`) }, onError: (e) => toast.fromError(e, apiErrorMessage(e)),
      })}>{step.confirm.isPending ? <Loader2 className="size-4 animate-spin" /> : <ShoppingBag className="size-4" />} {applies ? 'Apply revision' : 'Create Sales Order'}</Button></>}>
      {!applies && <label className="block space-y-1"><span className="text-xs text-muted-foreground">Delivery date (from the PO, optional)</span><Input type="date" min={new Date().toLocaleDateString('en-CA')} value={date} onChange={(e) => setDate(e.target.value)} /></label>}
    </Modal>
  )
}

function SqDocuments({ sq }: { sq: SqDetail }) {
  const qc = useQueryClient()
  const [busy, setBusy] = useState(false)
  const po = useRef<HTMLInputElement>(null)
  const other = useRef<HTMLInputElement>(null)
  const put = (d: SqDetail) => qc.setQueryData(['sales-quotations', sq.id], d)
  const upload = async (files: FileList | null, kind: 'PO' | 'OTHER') => {
    const list = Array.from(files ?? [])
    if (!list.length) return
    if (list.some((f) => f.size > 10 * 1024 * 1024)) return toast.error('Each document is at most 10 MB.')
    setBusy(true)
    try { put(await uploadSqFiles(sq.id, list, kind)); toast.success('Documents uploaded.') } catch (e) { toast.error(apiErrorMessage(e)) } finally { setBusy(false) }
  }
  const remove = async (f: SqFile) => {
    if (!(await confirmDialog({ message: `Remove ${f.name}?`, danger: true }))) return
    try { put(await deleteSqFile(sq.id, f.id)) } catch (e) { toast.error(apiErrorMessage(e)) }
  }
  return (
    <DocSection title="Documents" count={sq.attachments.length} actions={sq.can.files && <div className="flex gap-2">
      <input ref={po} type="file" multiple hidden onChange={(e) => { void upload(e.target.files, 'PO'); e.target.value = '' }} />
      <input ref={other} type="file" multiple hidden onChange={(e) => { void upload(e.target.files, 'OTHER'); e.target.value = '' }} />
      <Button size="sm" variant="outline" disabled={busy} onClick={() => po.current?.click()}><FilePlus2 className="size-4" /> Customer PO</Button>
      <Button size="sm" variant="outline" disabled={busy} onClick={() => other.current?.click()}><Paperclip className="size-4" /> Other</Button>
    </div>}>
      {sq.attachments.length === 0 ? <p className="text-sm text-muted-foreground">No documents. The customer's PO is uploaded here before it is checked.</p> : (
        <ul className="divide-y text-sm">
          {sq.attachments.map((f) => (
            <li key={f.id} className="flex items-center justify-between gap-2 py-1.5">
              <button type="button" className="min-w-0 truncate text-left text-primary hover:underline" onClick={() => void downloadSqFile(sq.id, f)}>{f.name}</button>
              <span className="flex shrink-0 items-center gap-2 text-xs text-muted-foreground">{f.kind === 'PO' && <Badge variant="default">Customer PO</Badge>}{f.by} · {fmtDate(f.at)}
                {sq.can.files && <button type="button" aria-label={`Remove ${f.name}`} className="hover:text-destructive" onClick={() => void remove(f)}><XCircle className="size-4" /></button>}</span>
            </li>
          ))}
        </ul>
      )}
    </DocSection>
  )
}

export function SalesQuotationDetailPage() {
  const id = Number(useParams().id)
  const navigate = useNavigate()
  const { hasPermission: can } = useAuth()
  const { data: sq, isLoading } = useSq(id)
  const step = useSqStep(id)
  const [ask, setAsk] = useState<'submit' | 'revise' | 'cancel' | 'po' | 'respond' | 'confirm' | null>(null)
  const onError = (e: unknown) => toast.fromError(e, apiErrorMessage(e))
  if (isLoading || !sq) return <div className="space-y-4"><BackLink to="/sales-quotations" label="Sales Quotations" /><DetailFallback loading={isLoading} /></div>
  const done = (msg: string) => ({ onSuccess: () => { toast.success(msg); setAsk(null) }, onError })
  const linkUrl = sq.link ? `${window.location.origin}${sq.link.path}` : null
  const copyLink = async (url: string) => { try { await navigator.clipboard.writeText(url); toast.success('Quotation link copied.') } catch { toast.info(url) } }

  const actions = <>
    {sq.can.edit && <Button size="sm" variant="outline" onClick={() => navigate(`/sales-quotations/${sq.id}/edit`)}><Pencil className="size-4" /> Edit</Button>}
    {sq.can.submit && <Button size="sm" onClick={() => setAsk('submit')}><Send className="size-4" /> Send to Director</Button>}
    {sq.can.link && (linkUrl
      ? <Button size="sm" variant="outline" onClick={() => void copyLink(linkUrl)}><Copy className="size-4" /> Copy customer link</Button>
      : <Button size="sm" variant="outline" disabled={step.link.isPending} onClick={() => step.link.mutate(false, { onSuccess: (d) => { if (d.link) void copyLink(`${window.location.origin}${d.link.path}`) }, onError })}><Link2 className="size-4" /> Customer link</Button>)}
    {sq.can.respond && <Button size="sm" variant="outline" onClick={() => setAsk('respond')}><MessageSquareReply className="size-4" /> Customer answer</Button>}
    {sq.can.check_po && <Button size="sm" variant={sq.po.status || sq.accepted ? 'outline' : 'default'} onClick={() => setAsk('po')}><ClipboardCheck className="size-4" /> {sq.po.status ? 'Check PO again' : 'Record customer PO'}</Button>}
    {sq.can.confirm && <Button size="sm" onClick={() => setAsk('confirm')}><ShoppingBag className="size-4" /> {sq.can.confirm_applies ? 'Apply to Sales Order' : 'Confirm → Sales Order'}</Button>}
    {sq.can.order && sq.customer && <Button size="sm" onClick={() => navigate('/sales-orders/new', { state: orderFrom(sq) })}><ShoppingBag className="size-4" /> Create Sales Order</Button>}
    {sq.can.revise && <Button size="sm" variant="outline" onClick={() => setAsk('revise')}><GitBranch className="size-4" /> Revise</Button>}
    {sq.can.cancel && <Button size="sm" variant="outline" className="text-destructive hover:text-destructive" onClick={() => setAsk('cancel')}><Ban className="size-4" /> Cancel</Button>}
  </>
  const showBlockers = !sq.order_apart && (sq.status === 'APPROVED' || sq.status === 'EXPIRED')

  return (
    <DocPage back={{ to: '/sales-quotations', label: 'Sales Quotations' }} kind="Sales Quotation" number={sq.label} subtitle={sq.customer_name} actions={actions}
      status={<><Badge variant={SQ_STATUS[sq.status].variant}>{SQ_STATUS[sq.status].label}</Badge>
        {sq.customer_response && <Badge variant={RESPONSE[sq.customer_response.value].variant}>{RESPONSE[sq.customer_response.value].label}</Badge>}
        {sq.po.status && <Badge variant={sq.po.status === 'VERIFIED' ? 'success' : 'danger'}>{sq.po.status === 'VERIFIED' ? 'PO verified' : 'PO differs'}</Badge>}</>}
      aside={<>
        <DocSection title="Versions" count={sq.versions.length}>
          <ul className="space-y-1.5 text-sm">
            {sq.versions.map((v) => (
              <li key={v.id} className={cn('flex items-start justify-between gap-2', v.id === sq.id && 'font-semibold')}>
                <div className="min-w-0">{v.id === sq.id ? v.label : <Link className="text-primary hover:underline" to={`/sales-quotations/${v.id}`}>{v.label}</Link>}
                  {v.reason && <div className="truncate text-xs font-normal text-muted-foreground">{v.reason}</div>}
                  {v.in_order && <div className="text-xs font-normal text-emerald-700">in the Sales Order</div>}</div>
                <Badge variant={SQ_STATUS[v.status].variant}>{SQ_STATUS[v.status].label}</Badge>
              </li>
            ))}
          </ul>
        </DocSection>
        <DocSection title="Information">
          <MetaList items={[
            { label: 'Sales', value: sq.responsible_name },
            { label: 'Created', value: `${sq.created_by_name ?? '-'} · ${fmtDateTime(sq.created_at)}` },
            { label: 'Sent to Director', value: sq.submitted ? `${sq.submitted.by ?? '-'} · ${fmtDateTime(sq.submitted.at)}` : null, hidden: !sq.submitted },
            { label: 'Approved', value: sq.approved ? `${sq.approved.by ?? '-'} · ${fmtDateTime(sq.approved.at)}` : null, hidden: !sq.approved },
            { label: 'Director decision', value: sq.decision ? `${sq.decision.value.toLowerCase()} · ${sq.decision.by ?? '-'}${sq.decision.note ? ` · "${sq.decision.note}"` : ''}` : null, hidden: !sq.decision || sq.decision.value === 'APPROVED' },
            { label: 'Customer link', value: sq.link ? `made ${fmtDate(sq.link.created_at)}${sq.link.viewed_at ? ` · opened ${fmtDateTime(sq.link.viewed_at)}` : ' · not opened yet'}` : null, hidden: !sq.link },
            { label: 'Sales Order', value: sq.order ? <Link className="text-primary hover:underline" to={`/sales-orders/${sq.order.id}`}>{sq.order.number}</Link> : null, hidden: !sq.order },
            { label: 'Cancel reason', value: sq.cancel_reason, hidden: !sq.cancel_reason },
          ]} />
          {sq.link && sq.can.link && <div className="mt-2 flex gap-2">
            <Button size="sm" variant="ghost" className="h-7 text-xs" onClick={() => step.link.mutate(true, { onSuccess: () => toast.success('New link made; the old one no longer opens.'), onError })}>Renew link</Button>
            <Button size="sm" variant="ghost" className="h-7 text-xs text-destructive" onClick={() => step.revokeLink.mutate(undefined, { onSuccess: () => toast.success('Link revoked.'), onError })}>Revoke</Button>
          </div>}
        </DocSection>
        <DocSection title="Activity"><Activity items={sq.activity.map((a) => ({ id: a.id, label: `${SQ_ACTIVITY[a.action] ?? a.action}${a.revision ? ` · Rev.${a.revision}` : ''}`, who: a.user_name, at: a.at, note: a.note,
          tone: ['CANCELLED', 'REJECTED', 'PO_MISMATCH', 'CUSTOMER_DECLINED'].includes(a.action) ? 'bad' : ['REVISION_REQUESTED', 'CUSTOMER_CHANGES', 'REVISED'].includes(a.action) ? 'warn' : ['APPROVED', 'PO_VERIFIED', 'CONFIRMED', 'CUSTOMER_ACCEPTED', 'REVISION_APPLIED'].includes(a.action) ? 'ok' : 'info' }))} /></DocSection>
      </>}>
      <FlowSteps sq={sq} />
      {!sq.is_latest && <div className="rounded-md border border-slate-300 bg-slate-50 px-3 py-2 text-sm dark:bg-muted">This is an older version. <Link className="text-primary underline" to={`/sales-quotations/${sq.latest_id}`}>Open the latest version</Link>.</div>}
      {sq.order?.review_required && <div className="flex gap-2 rounded-md border border-red-300 bg-red-50 px-3 py-2 text-sm text-red-900 dark:bg-red-950/40 dark:text-red-200"><AlertTriangle className="mt-0.5 size-4 shrink-0" /> Sales Order {sq.order.number} is on hold for review: the warehouse waits until the revision is approved and applied, or withdrawn.</div>}
      {sq.open_revision && <div className="rounded-md border border-amber-300 bg-amber-50 px-3 py-2 text-sm dark:bg-amber-950/30">A revision is running: <Link className="text-primary underline" to={`/sales-quotations/${sq.open_revision.id}`}>{sq.open_revision.label}</Link> ({SQ_STATUS[sq.open_revision.status].label.toLowerCase()}).</div>}
      {sq.decision?.value === 'REVISION' && sq.status === 'REVISION' && <div className="rounded-md border border-orange-300 bg-orange-50 px-3 py-2 text-sm dark:bg-orange-950/30">The Director asks for a revision: {sq.decision.note}</div>}
      <SqDecision sq={sq} />
      {showBlockers && sq.blockers.length > 0 && (
        <div className="rounded-md border border-amber-300 bg-amber-50/70 px-3 py-2 text-sm dark:bg-amber-950/30">
          <div className="font-medium">Why there is no Sales Order yet</div>
          <ul className="ml-4 list-disc">{sq.blockers.map((b) => <li key={b}>{b}</li>)}</ul>
        </div>
      )}
      {sq.po.status === 'MISMATCH' && (
        <DocSection title="Customer PO differs from the approved quotation" count={sq.po.differences.length}>
          <ul className="space-y-1 text-sm">{sq.po.differences.map((d, i) => <li key={i} className="text-red-800 dark:text-red-300">• {d.label}{d.quotation || d.po ? <span className="text-muted-foreground"> (quotation {d.quotation ?? '-'} · PO {d.po ?? '-'})</span> : null}</li>)}</ul>
          {sq.can.revise && <p className="mt-2 text-sm">Revise the quotation to what the customer ordered and send it to the Director again, or ask the customer to correct the PO.</p>}
        </DocSection>
      )}
      <DocSection title="Quotation">
        <FieldGrid items={[
          { label: 'Business Unit', value: sq.business_unit, hidden: !sq.business_unit }, { label: 'Contact Person', value: sq.contact_person, hidden: !sq.contact_person },
          { label: 'Alamat Penagihan', value: sq.billing_address, hidden: !sq.billing_address }, { label: 'Pengirim', value: sq.sender_name, hidden: !sq.sender_name },
          { label: 'Referensi RFQ', value: sq.rfq_reference, hidden: !sq.rfq_reference },
          { label: 'Customer', value: sq.customer_name }, { label: 'Quotation date', value: fmtDate(sq.quotation_date) }, { label: 'Valid until', value: fmtDate(sq.valid_until) },
          { label: 'Payment terms', value: sq.payment_terms, hidden: !sq.payment_terms }, { label: 'Delivery terms', value: sq.delivery_terms, hidden: !sq.delivery_terms }, { label: 'Delivery', value: deliveryText(sq.delivery_method, sq.delivery_note) ?? '-' },
          { label: 'Delivery address', value: sq.delivery_address, wide: true },
          { label: 'Customer PO', value: sq.po.number ? `${sq.po.number} · ${fmtDate(sq.po.date)}${sq.po.checked ? ` · checked by ${sq.po.checked.by}` : ''}` : null, hidden: !sq.po.number },
          { label: 'Customer answer', value: sq.customer_response ? `${RESPONSE[sq.customer_response.value].label} · ${sq.customer_response.name ?? ''}${sq.customer_response.note ? ` · "${sq.customer_response.note}"` : ''}` : null, hidden: !sq.customer_response, wide: true },
          { label: 'Terms & Condition', value: sq.terms_conditions, hidden: !sq.terms_conditions, wide: true },
          { label: 'Notes', value: sq.notes, wide: true },
        ]} />
      </DocSection>
      <SqChanges sq={sq} />
      <DocSection title="Lines" count={sq.lines.length} flush><SqLines sq={sq} /></DocSection>
      {can('si.view') && sq.references.length > 0 && (
        <DocSection title="Sales Information (reference)" count={sq.references.length}>
          <ul className="space-y-1 text-sm">{sq.references.map((r) => <li key={r.id}><span className="font-medium">{r.kind_label}: {r.title}</span><span className="text-muted-foreground">{[r.item_code, r.price != null ? `${rupiah(r.price)}${r.unit ? ` / ${r.unit}` : ''}` : null, r.payment_terms, r.delivery_terms, r.content].filter(Boolean).map((x) => ` · ${x}`)}</span></li>)}</ul>
        </DocSection>
      )}
      <SqDocuments sq={sq} />
      {ask === 'submit' && <NoteModal title={`Send ${sq.label} to the Director?`} description="The Director approves the selling prices and terms. The quotation is locked meanwhile." label="Note (optional)" confirmLabel="Send" pending={step.submit.isPending} onClose={() => setAsk(null)} onSubmit={(n) => step.submit.mutate(n, done('Sent to the Director.'))} />}
      {ask === 'revise' && <NoteModal title={`Revise ${sq.label}?`} description={sq.order ? `A new version is drafted. ${sq.order.number} is held for review until the revision is approved and applied, or withdrawn.` : 'A new version is drafted; this one stays as it is. The new version needs the Director again.'} label="Reason for the revision" required confirmLabel="Create revision" pending={step.revise.isPending} onClose={() => setAsk(null)}
        onSubmit={(n) => step.revise.mutate(n ?? '', { onSuccess: (d) => { toast.success(`${d.label} drafted.`); setAsk(null); navigate(`/sales-quotations/${d.id}/edit`) }, onError })} />}
      {ask === 'cancel' && <NoteModal title={`Cancel ${sq.label}?`} label={sq.status === 'DRAFT' ? 'Reason (optional)' : 'Reason'} required={sq.status !== 'DRAFT'} confirmLabel="Cancel quotation" pending={step.cancel.isPending} onClose={() => setAsk(null)} onSubmit={(n) => step.cancel.mutate(n, done('Quotation cancelled.'))} />}
      {ask === 'po' && <CheckPoModal sq={sq} onClose={() => setAsk(null)} />}
      {ask === 'respond' && <RespondModal sq={sq} onClose={() => setAsk(null)} />}
      {ask === 'confirm' && <ConfirmModal sq={sq} onClose={() => setAsk(null)} />}
    </DocPage>
  )
}
