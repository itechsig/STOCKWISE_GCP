import { Fragment, useRef, useState } from 'react'
import { Link, useNavigate, useParams } from 'react-router-dom'
import { AlertTriangle, Ban, CheckCircle2, GitBranch, Loader2, Mail, MessageCircle, MessageSquareReply, Paperclip, Pencil, Send, ShoppingBag, Undo2, XCircle } from 'lucide-react'
import { useQueryClient } from '@tanstack/react-query'
import { apiErrorMessage } from '@/lib/api'
import { invalidTo, toast } from '@/lib/notify'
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
import { Activity, DocPage, DocSection, MetaList } from '@/components/doc/DocLayout'
import { Badge } from '@/components/ui/badge'
import { Button } from '@/components/ui/button'
import { Input } from '@/components/ui/input'
import { Modal } from '@/components/ui/modal'
import { Select } from '@/components/ui/select'
import { confirmDialog } from '@/components/ui/confirm'
import { rupiah, typed } from '@/lib/money'
import { headEnd, isCounted, isText } from '@/lib/salesRows'
import { RowMarks } from '@/components/sales/RowActions'
import { ColumnPicker } from '@/components/ColumnPicker'
import { useHiddenColumns } from '@/components/ColumnVisibility'
import { TemplatePrintButton } from '@/components/TemplatePrintButton'

/** A section or subsection with its total, or a note, between the items of an SQ or SO. */
export function TextLine({ lines, at, span, after = 0, money = true }: {
  lines: (Partial<import('@/lib/salesRows').RowFlags> & { line_type?: string; description: string | null; line_total: number | null })[]; at: number
  /** columns before the subtotal, and after it */ span: number; after?: number; money?: boolean
}) {
  const l = lines[at]
  if (l.line_type === 'NOTE') return <tr><td /><td colSpan={span + after} className="px-4 py-2.5 italic text-muted-foreground">{l.description}</td></tr>
  const total = lines.slice(at + 1, headEnd(lines.map((x) => x.line_type), at)).filter(isCounted).reduce((s, x) => s + (x.line_total ?? 0), 0)
  return (
    <tr className={cn('align-top', l.line_type === 'SECT' ? 'bg-muted' : 'bg-muted/40')}>
      <td colSpan={money ? span : span + 1 + after} className={cn('py-2 pl-4 pr-4 font-semibold', l.line_type === 'GROUP' && 'pl-8')}>{l.description}<RowMarks row={l} /></td>
      {money && <td className="whitespace-nowrap px-4 py-2 text-right font-semibold tabular-nums">{rupiah(total)}</td>}
      {money && after > 0 && <td colSpan={after} />}
    </tr>
  )
}

/** The lines with their prices, and what the customer's PO said once it was checked. */
export function SqLines({ sq, pick }: { sq: SqDetail; /** the user may hide columns (not where it is approved: there everything shows) */ pick?: boolean }) {
  const [hidden, toggle] = useHiddenColumns(pick ? 'stockwise:sq-items-hidden-columns' : '')
  const price = !hidden.has('price')
  const po = sq.po.status !== null
  const discounted = sq.lines.some((l) => l.discount_pct)
  const discount = discounted && !hidden.has('discount')
  const noted = sq.lines.some((l) => !isText(l) && l.note)
  const note = noted && !hidden.has('note')
  const qty = !hidden.has('qty')
  const sub = !hidden.has('subtotal')
  // every column but the subtotal and the PO's
  const span = 2 + (qty ? 1 : 0) + (note ? 1 : 0) + (price ? 1 : 0) + (discount ? 1 : 0)
  const th = 'whitespace-nowrap px-4 py-2.5 font-medium'
  const num = 'whitespace-nowrap px-4 py-3 text-right tabular-nums'
  const no = new Map(sq.lines.filter((l) => !isText(l)).map((l, i) => [l.id, i + 1]))
  return (
    <div className="relative">
      {pick && <ColumnPicker className="absolute right-1.5 top-1.5 z-[1] bg-card" hidden={hidden} onToggle={toggle} columns={[{ key: 'item', label: 'Item', locked: true }, ...(noted ? [{ key: 'note', label: 'Note' }] : []), { key: 'qty', label: 'Qty' }, { key: 'price', label: 'Price' }, ...(discounted ? [{ key: 'discount', label: 'Disc.' }] : []), { key: 'subtotal', label: 'Subtotal' }]} />}
      <div className="overflow-x-auto">
        <table className={cn('w-full text-[13px]', pick && '[&_tr>:last-child]:pr-11')}>
          <thead className="border-b bg-muted/40 text-left text-xs text-muted-foreground"><tr>
            <th className={cn(th, 'w-10 pr-0')}>#</th><th className={cn(th, 'min-w-[14rem]')}>Item</th>{note && <th className={cn(th, 'min-w-[9rem]')}>Note</th>}{qty && <th className={cn(th, 'text-right')}>Qty</th>}{price && <th className={cn(th, 'text-right')}>Price</th>}
            {discount && <th className={cn(th, 'text-right')}>Disc.</th>}{sub && <th className={cn(th, 'text-right')}>Subtotal</th>}
            {po && <><th className={cn(th, 'text-right')}>PO qty</th><th className={cn(th, 'text-right')}>PO price</th></>}
          </tr></thead>
          <tbody className="divide-y">
            {sq.lines.map((l, i) => {
              if (isText(l)) return <TextLine key={l.id} lines={sq.lines} at={i} money={sub} span={sub ? span : span - 1} after={po ? 2 : 0} />
              const qtyOff = po && l.po_qty !== null && l.po_qty !== l.qty
              const priceOff = po && l.po_price !== null && l.po_price !== l.price
              // a section header where the section changes (lines are saved section by section)
              const head = !!l.section && l.section !== (i > 0 ? sq.lines[i - 1].section ?? null : null)
              return (
                <Fragment key={l.id}>
                  {head && <tr className="bg-muted/30"><td colSpan={span + (sub ? 1 : 0) + (po ? 2 : 0)} className="px-4 py-1.5 text-xs font-semibold">{l.section}</td></tr>}
                  <tr className="align-top">
                    <td className="px-4 py-3 pr-0 tabular-nums text-muted-foreground">{no.get(l.id)}</td>
                    <td className="px-4 py-3"><div className="font-medium leading-snug">{l.description}</div><div className="mt-0.5 text-xs text-muted-foreground">{l.line_type === 'TEXT' ? 'Text line · no stock' : l.line_type === 'FREE' ? 'Free name · matched by the warehouse' : `${l.item_code}${l.kind === 'LIQUID' ? ' · Liquid' : l.kind === 'JASA' ? ' · Jasa' : ''}`}</div><RowMarks row={l} /></td>
                    {note && <td className="px-4 py-3 text-muted-foreground">{l.note}</td>}
                    {qty && <td className={cn(num, 'font-medium')}>{fmtQty(l.qty)}<span className="text-xs font-normal text-muted-foreground"> {l.unit}</span></td>}
                    {price && <td className={num}>{rupiah(l.price)}</td>}
                    {discount && <td className={num}>{l.discount_pct ? `${fmtQty(l.discount_pct)}%` : '-'}</td>}
                    {sub && <td className={cn(num, isCounted(l) ? 'font-medium' : 'text-muted-foreground')}>{rupiah(l.line_total)}</td>}
                    {po && <>
                      <td className={cn(num, qtyOff && 'font-semibold text-red-700')}>{l.po_qty === null ? '-' : `${fmtQty(l.po_qty)} ${l.unit ?? ''}`}</td>
                      <td className={cn(num, priceOff && 'font-semibold text-red-700')}>{l.po_price === null ? '-' : rupiah(l.po_price)}</td>
                    </>}
                  </tr>
                </Fragment>
              )
            })}
          </tbody>
        </table>
      </div>
      <dl className={cn('ml-auto w-full space-y-1.5 border-t px-4 py-3 text-[13px] tabular-nums sm:max-w-xs sm:border-t-0', pick && 'pr-11')}>
        <div className="flex justify-between gap-4"><dt className="text-muted-foreground">Subtotal</dt><dd>{rupiah(sq.subtotal)}</dd></div>
        <div className="flex justify-between gap-4"><dt className="text-muted-foreground">{sq.ppn_rate ? `PPN ${fmtQty(sq.ppn_rate)}%` : 'No PPN'}</dt><dd>{rupiah(sq.ppn_amount)}</dd></div>
        <div className="flex justify-between gap-4 border-t pt-2 text-base font-semibold"><dt>Total</dt><dd>{rupiah(sq.total)}</dd></div>
      </dl>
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
    if (action !== 'APPROVE' && !note.trim()) return invalidTo(null, action === 'REJECT' ? 'Write why it is rejected.' : 'Write what Sales must revise.', 'Decision note')
    step.decide.mutate({ action, note: note.trim() || null }, {
      onSuccess: () => { toast.success(action === 'APPROVE' ? 'Quotation approved.' : action === 'REJECT' ? 'Quotation rejected.' : 'Sent back for revision.'); setMode(null); setNote(''); onDone?.() },
      onError: (e) => toast.fromError(e, apiErrorMessage(e)),
    })
  }
  return (
    <div className="flex flex-col gap-2 sm:flex-row sm:flex-wrap sm:items-center sm:justify-end">
      <Input value={note} maxLength={500} onChange={(e) => setNote(e.target.value)} aria-label="Decision note" className="h-9 sm:min-w-[14rem] sm:flex-1"
        placeholder={mode === 'REJECT' ? 'Why is it rejected? (required)' : mode === 'REVISION' ? 'What must Sales revise? (required)' : 'Notes (optional)'} />
      <div className="flex flex-wrap justify-end gap-2">
        {mode ? <>
          <Button size="sm" variant="ghost" className="h-9" onClick={() => setMode(null)}>Cancel</Button>
          <Button size="sm" disabled={step.decide.isPending} className={cn('h-9', mode === 'REJECT' && 'bg-red-600 text-white hover:bg-red-700')} onClick={() => run(mode)}>
            {mode === 'REJECT' ? <><XCircle className="size-4" /> Reject</> : <><Undo2 className="size-4" /> Send back for revision</>}</Button>
        </> : <>
          <Button size="sm" variant="outline" className="h-9 text-red-700 hover:bg-red-50" onClick={() => setMode('REJECT')}><XCircle className="size-4" /> Reject</Button>
          <Button size="sm" variant="outline" className="h-9 text-orange-700 hover:bg-orange-50" onClick={() => setMode('REVISION')}><Undo2 className="size-4" /> Request revision</Button>
          <Button size="sm" className="h-9" disabled={step.decide.isPending} onClick={() => run('APPROVE')}>{step.decide.isPending ? <Loader2 className="size-4 animate-spin" /> : <CheckCircle2 className="size-4" />} Approve</Button>
        </>}
      </div>
    </div>
  )
}

/** SQ → Director → customer → Sales Order → warehouse, where this quotation is: the same stepper as an Item Request. */
function FlowSteps({ sq }: { sq: SqDetail }) {
  const s = sq.status
  const approvedOnce = ['APPROVED', 'EXPIRED', 'CLOSED', 'CONFIRMED', 'SUPERSEDED'].includes(s)
  type State = TimelineStep['state']
  const step = (key: string, label: string, state: State, at: string | null | undefined, note: string | null): TimelineStep =>
    ({ key, label, state, at: at ?? null, by: null, note })
  const steps: TimelineStep[] = [
    step('quotation', 'Quotation', ['DRAFT', 'REVISION'].includes(s) ? 'current' : s === 'CANCELLED' ? 'cancelled' : 'done', sq.submitted?.at,
      s === 'REVISION' ? 'revision required' : null),
    step('director', 'Director approval', s === 'WAITING' ? 'current' : s === 'REJECTED' ? 'rejected' : approvedOnce ? 'done' : 'todo', sq.approved?.at,
      sq.approved?.by ?? (s === 'REJECTED' ? 'rejected' : null)),
    step('customer', 'Customer',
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

/** A new Sales Order started with what this quotation says; its prices come from Sales Information. */
const orderFrom = (sq: SqDetail): SalesPrefill => ({
  customer: sq.customer!, billing_address: sq.billing_address, contact_person: sq.contact_person, delivery_address: sq.delivery_address, delivery_method: sq.delivery_method, delivery_note: sq.delivery_note, customer_po: sq.po.number, payment_terms: sq.payment_terms,
  lines: sq.lines.filter(isCounted).map((l) => ({ item_id: l.item_id, code: l.item_code, description: l.description ?? '', unit: l.unit, baseUnit: l.base_unit, qty: typed(l.qty), note: l.note })),
})

/** The customer's answer, recorded by Sales (phone, e-mail …). */
function RespondModal({ sq, onClose }: { sq: SqDetail; onClose: () => void }) {
  const step = useSqStep(sq.id)
  const [response, setResponse] = useState<CustomerResponse>('ACCEPTED')
  const [name, setName] = useState('')
  const [note, setNote] = useState('')
  // the optional items: which of them the customer takes
  const options = sq.lines.filter((l) => !isText(l) && l.optional)
  const [taken, setTaken] = useState<number[]>(() => options.filter((l) => l.selected).map((l) => l.id))
  const [err, setErr] = useState<string | null>(null)
  const submit = () => {
    setErr(null)
    if (!name.trim()) return invalidTo(setErr, 'Fill in who answered at the customer.', 'Answered by')
    step.respond.mutate({ response, name: name.trim(), note: note.trim() || null, ...(response === 'ACCEPTED' && options.length ? { options: taken } : {}) }, { onSuccess: () => { toast.success('Answer recorded.'); onClose() }, onError: (e) => setErr(apiErrorMessage(e)) })
  }
  return (
    <Modal open onClose={onClose} form title={`Customer answer · ${sq.label}`}
      footer={<><Button variant="outline" size="sm" onClick={onClose}>Cancel</Button><Button size="sm" disabled={step.respond.isPending} onClick={submit}>Save</Button></>}>
      <div className="grid gap-3 sm:grid-cols-2">
        <label className="space-y-1"><span className="text-xs text-muted-foreground">Answer</span><Select value={response} onChange={(e) => setResponse(e.target.value as CustomerResponse)}>
          {(Object.keys(RESPONSE) as CustomerResponse[]).map((k) => <option key={k} value={k}>{RESPONSE[k].label}</option>)}</Select></label>
        <label className="space-y-1"><span className="text-xs text-muted-foreground">Answered by *</span><Input value={name} maxLength={150} onChange={(e) => setName(e.target.value)} placeholder="Name at the customer" /></label>
        {response === 'ACCEPTED' && options.length > 0 && (
          <fieldset className="space-y-1 sm:col-span-2"><legend className="text-xs text-muted-foreground">Optional items the customer takes</legend>
            <div className="divide-y rounded-md border">
              {options.map((l) => (
                <label key={l.id} className="flex cursor-pointer items-center gap-3 px-3 py-2 text-sm hover:bg-muted/50">
                  <input type="checkbox" className="size-4 accent-primary" checked={taken.includes(l.id)} onChange={(e) => setTaken((t) => (e.target.checked ? [...t, l.id] : t.filter((x) => x !== l.id)))} />
                  <span className="min-w-0 flex-1">{l.description}</span><span className="shrink-0 tabular-nums">{rupiah(l.line_total)}</span>
                </label>
              ))}
            </div>
          </fieldset>
        )}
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
      {!applies && <label className="block space-y-1"><span className="text-xs text-muted-foreground">Delivery date (optional)</span><Input type="date" min={new Date().toLocaleDateString('en-CA')} value={date} onChange={(e) => setDate(e.target.value)} /></label>}
    </Modal>
  )
}

/** The approved quotation to its customer: emailed by itself after the approval (and again from here), WhatsApp opened with the message ready. */
function SendToCustomer({ sq }: { sq: SqDetail }) {
  const step = useSqStep(sq.id)
  const [email, setEmail] = useState(sq.customer_email ?? '')
  const [wa, setWa] = useState(sq.customer_whatsapp ?? '')
  const s = sq.sending
  if (!s || !sq.can.send) return null
  const send = (channel: 'email' | 'whatsapp') => {
    const to = (channel === 'email' ? email : wa).trim()
    if (!to) return invalidTo(null, channel === 'email' ? 'Fill in the customer email.' : 'Fill in the customer WhatsApp number.', channel === 'email' ? 'Customer email' : 'Customer WhatsApp number')
    // a window opened now (not after the answer) is not stopped by the browser's popup blocker
    const win = channel === 'whatsapp' ? window.open('about:blank', '_blank') : null
    step.send.mutate({ channel, to }, {
      onSuccess: (r) => {
        if (!r.whatsapp_url) return void toast.success(`Emailed to ${to}.`)
        if (win) win.location.href = r.whatsapp_url
        else window.open(r.whatsapp_url, '_blank')
      },
      onError: (e) => { win?.close(); toast.fromError(e, apiErrorMessage(e)) },
    })
  }
  const busy = step.send.isPending
  return (
    <DocSection title="Send to customer">
      <div className="grid gap-4 sm:grid-cols-2">
        <div className="space-y-1.5">
          <span className="text-xs font-medium">Email</span>
          <div className="flex gap-2">
            <Input type="email" aria-label="Customer email" placeholder="pembelian@customer.co.id" maxLength={150} value={email} onChange={(e) => setEmail(e.target.value)} />
            <Button variant="outline" className="shrink-0" disabled={busy || !!s.email_blocked} onClick={() => send('email')}>{busy ? <Loader2 className="size-4 animate-spin" /> : <Mail className="size-4" />} {s.email ? 'Resend' : 'Send'}</Button>
          </div>
          {s.email && <p className={cn('text-xs', s.email.status === 'EMAIL_SENT' ? 'text-emerald-700 dark:text-emerald-300' : 'text-destructive')}>{s.email.status === 'EMAIL_SENT' ? 'Sent' : 'Failed'} · {s.email.to} · {fmtDateTime(s.email.at)}</p>}
          {s.email_blocked && <p className="text-xs text-amber-700 dark:text-amber-300">{s.email_blocked}</p>}
        </div>
        <div className="space-y-1.5">
          <span className="text-xs font-medium">WhatsApp</span>
          <div className="flex gap-2">
            <Input type="tel" aria-label="Customer WhatsApp number" placeholder="0812 3456 7890" maxLength={40} value={wa} onChange={(e) => setWa(e.target.value)} />
            <Button variant="outline" className="shrink-0" disabled={busy} onClick={() => send('whatsapp')}><MessageCircle className="size-4" /> Open WhatsApp</Button>
          </div>
          {s.whatsapp && <p className="text-xs text-muted-foreground">Opened · {s.whatsapp.to} · {fmtDateTime(s.whatsapp.at)}</p>}
        </div>
      </div>
    </DocSection>
  )
}

function SqDocuments({ sq }: { sq: SqDetail }) {
  const qc = useQueryClient()
  const [busy, setBusy] = useState(false)
  const other = useRef<HTMLInputElement>(null)
  const put = (d: SqDetail) => qc.setQueryData(['sales-quotations', sq.id], d)
  const upload = async (files: FileList | null) => {
    const list = Array.from(files ?? [])
    if (!list.length) return
    if (list.some((f) => f.size > 10 * 1024 * 1024)) return toast.error('Each document is at most 10 MB.')
    setBusy(true)
    try { put(await uploadSqFiles(sq.id, list, 'OTHER')); toast.success('Documents uploaded.') } catch (e) { toast.error(apiErrorMessage(e)) } finally { setBusy(false) }
  }
  const remove = async (f: SqFile) => {
    if (!(await confirmDialog({ message: `Remove ${f.name}?`, danger: true }))) return
    try { put(await deleteSqFile(sq.id, f.id)) } catch (e) { toast.error(apiErrorMessage(e)) }
  }
  return (
    <DocSection title="Documents" count={sq.attachments.length} actions={sq.can.files && <div className="flex gap-2">
      <input ref={other} type="file" multiple hidden onChange={(e) => { void upload(e.target.files); e.target.value = '' }} />
      <Button size="sm" variant="outline" disabled={busy} onClick={() => other.current?.click()}><Paperclip className="size-4" /> Add documents</Button>
    </div>}>
      {sq.attachments.length === 0 ? <p className="text-sm text-muted-foreground">No documents.</p> : (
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
  const { data: sq, isLoading } = useSq(id)
  const step = useSqStep(id)
  const [ask, setAsk] = useState<'submit' | 'revise' | 'cancel' | 'respond' | 'confirm' | null>(null)
  const onError = (e: unknown) => toast.fromError(e, apiErrorMessage(e))
  if (isLoading || !sq) return <div className="space-y-4"><BackLink to="/sales-quotations" label="Sales Quotations" /><DetailFallback loading={isLoading} /></div>
  const done = (msg: string) => ({ onSuccess: () => { toast.success(msg); setAsk(null) }, onError })

  const actions = <>
    {sq.can.edit && <Button size="sm" variant="outline" onClick={() => navigate(`/sales-quotations/${sq.id}/edit`)}><Pencil className="size-4" /> Edit</Button>}
    {sq.can.submit && <Button size="sm" onClick={() => setAsk('submit')}><Send className="size-4" /> Send to Director</Button>}
    {sq.can.respond && <Button size="sm" variant="outline" onClick={() => setAsk('respond')}><MessageSquareReply className="size-4" /> Customer answer</Button>}
    {sq.can.confirm && <Button size="sm" onClick={() => setAsk('confirm')}><ShoppingBag className="size-4" /> {sq.can.confirm_applies ? 'Apply to Sales Order' : 'Confirm → Sales Order'}</Button>}
    {sq.can.order && sq.customer && <Button size="sm" onClick={() => navigate('/sales-orders/new', { state: orderFrom(sq) })}><ShoppingBag className="size-4" /> Create Sales Order</Button>}
    {sq.can.revise && <Button size="sm" variant="outline" onClick={() => setAsk('revise')}><GitBranch className="size-4" /> Revise</Button>}
    {sq.can.cancel && <Button size="sm" variant="outline" className="text-destructive hover:text-destructive" onClick={() => setAsk('cancel')}><Ban className="size-4" /> Cancel</Button>}
    <TemplatePrintButton icons docType="SQ" id={sq.id} />
  </>
  const showBlockers = !sq.order_apart && (sq.status === 'APPROVED' || sq.status === 'EXPIRED')

  return (
    <DocPage back={{ to: '/sales-quotations', label: 'Sales Quotations' }} number={sq.label} subtitle={sq.customer_name} actions={actions}
      status={<><Badge variant={SQ_STATUS[sq.status].variant}>{SQ_STATUS[sq.status].label}</Badge>
        {sq.customer_response && <Badge variant={RESPONSE[sq.customer_response.value].variant}>{RESPONSE[sq.customer_response.value].label}</Badge>}
        {sq.po.status && <Badge variant={sq.po.status === 'VERIFIED' ? 'success' : 'danger'}>{sq.po.status === 'VERIFIED' ? 'PO verified' : 'PO differs'}</Badge>}</>}
      aside={<>
        {sq.versions.length > 1 && <DocSection title="Versions" count={sq.versions.length}>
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
        </DocSection>}
        <DocSection title="Information">
          <MetaList items={[
            { label: 'Sales', value: sq.responsible_name },
            // who made, sent and approved it, and when, is in the Activity below
            { label: 'Director decision', value: sq.decision ? `${sq.decision.value.toLowerCase()} · ${sq.decision.by ?? '-'}${sq.decision.note ? ` · "${sq.decision.note}"` : ''}` : null, hidden: !sq.decision || sq.decision.value === 'APPROVED' },
            { label: 'Sales Order', value: sq.order ? <Link className="text-primary hover:underline" to={`/sales-orders/${sq.order.id}`}>{sq.order.number}</Link> : null, hidden: !sq.order },
            { label: 'Cancel reason', value: sq.cancel_reason, hidden: !sq.cancel_reason },
          ]} />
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
      <SendToCustomer key={`${sq.id}-${sq.customer_email}-${sq.customer_whatsapp}`} sq={sq} />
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
      <div className="grid gap-4 md:grid-cols-2">
        <DocSection title="Customer">
          <MetaList items={[
            { label: 'Contact person', value: sq.contact_person || '—' },
            { label: 'Billing address', value: sq.billing_address || '—' }, { label: 'Delivery address', value: sq.delivery_address || '—' },
            { label: 'Customer answer', value: sq.customer_response ? [sq.customer_response.name, sq.customer_response.note && `"${sq.customer_response.note}"`].filter(Boolean).join(' · ') : null, hidden: !sq.customer_response },
            { label: 'Customer PO', value: sq.po.number ? `${sq.po.number} · ${fmtDate(sq.po.date)}${sq.po.checked ? ` · checked by ${sq.po.checked.by}` : ''}` : null, hidden: !sq.po.number },
          ]} />
        </DocSection>
        <DocSection title="Quotation">
          <MetaList items={[
            { label: 'Date', value: fmtDate(sq.quotation_date) }, { label: 'Valid until', value: fmtDate(sq.valid_until) },
            { label: 'RFQ reference', value: sq.rfq_reference || '—' },
            { label: 'Sender', value: sq.sender_name, hidden: !sq.sender_name },
            { label: 'Payment terms', value: sq.payment_terms, hidden: !sq.payment_terms }, { label: 'Delivery terms', value: sq.delivery_terms, hidden: !sq.delivery_terms },
            { label: 'Delivery', value: deliveryText(sq.delivery_method, sq.delivery_note), hidden: !sq.delivery_method && !sq.delivery_note },
          ]} />
        </DocSection>
      </div>
      <DocSection title="Items" count={sq.lines.filter((l) => !isText(l)).length} flush><SqLines sq={sq} pick /></DocSection>
      <SqChanges sq={sq} />
      {(sq.terms_conditions || sq.notes) && (
        <DocSection title="Terms and notes">
          <dl className="grid gap-4 sm:grid-cols-2">
            {sq.terms_conditions && <div className={cn(!sq.notes && 'sm:col-span-2')}><dt className="text-xs text-muted-foreground">Terms &amp; Condition</dt><dd className="mt-1 whitespace-pre-wrap break-words">{sq.terms_conditions}</dd></div>}
            {sq.notes && <div className={cn(!sq.terms_conditions && 'sm:col-span-2')}><dt className="text-xs text-muted-foreground">Notes</dt><dd className="mt-1 whitespace-pre-wrap break-words">{sq.notes}</dd></div>}
          </dl>
        </DocSection>
      )}
      <SqDocuments sq={sq} />
      {ask === 'submit' && <NoteModal title={`Send ${sq.label} to the Director?`} description="The Director approves the selling prices and terms. The quotation is locked meanwhile." label="Note (optional)" confirmLabel="Send" pending={step.submit.isPending} onClose={() => setAsk(null)} onSubmit={(n) => step.submit.mutate(n, done('Sent to the Director.'))} />}
      {ask === 'revise' && <NoteModal title={`Revise ${sq.label}?`} description={sq.order ? `A new version is drafted. ${sq.order.number} is held for review until the revision is approved and applied, or withdrawn.` : 'A new version is drafted; this one stays as it is. The new version needs the Director again.'} label="Reason for the revision" required confirmLabel="Create revision" pending={step.revise.isPending} onClose={() => setAsk(null)}
        onSubmit={(n) => step.revise.mutate(n ?? '', { onSuccess: (d) => { toast.success(`${d.label} drafted.`); setAsk(null); navigate(`/sales-quotations/${d.id}/edit`) }, onError })} />}
      {ask === 'cancel' && <NoteModal title={`Cancel ${sq.label}?`} label={sq.status === 'DRAFT' ? 'Reason (optional)' : 'Reason'} required={sq.status !== 'DRAFT'} confirmLabel="Cancel quotation" pending={step.cancel.isPending} onClose={() => setAsk(null)} onSubmit={(n) => step.cancel.mutate(n, done('Quotation cancelled.'))} />}
      {ask === 'respond' && <RespondModal sq={sq} onClose={() => setAsk(null)} />}
      {ask === 'confirm' && <ConfirmModal sq={sq} onClose={() => setAsk(null)} />}
    </DocPage>
  )
}
