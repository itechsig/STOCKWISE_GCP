import { useState } from 'react'
import { rupiah } from '@/lib/money'
import { Link, useNavigate, useParams } from 'react-router-dom'
import { Ban, CheckCircle2, Loader2, PackageCheck, PackagePlus, Pencil, Send } from 'lucide-react'
import { useAuth } from '@/auth/AuthContext'
import { apiErrorMessage } from '@/lib/api'
import { invalidTo, toast } from '@/lib/notify'
import { cn } from '@/lib/utils'
import { DELIVERY, SO_ACTIVITY, SO_STATUS, TRACKING, trackingText, useReadDms, deleteSoFile, downloadSoFile, shipmentProof, quotationFor, uploadSoFiles, useSo, useSoStep, type SoDetail, type SoShipment } from '@/features/salesOrders/api'
import { REQUEST_STATUS, type ItemRequestStatus } from '@/features/itemRequests/api'
import { SalesConnections } from '@/components/sales/SalesConnections'
import { SoFiles } from '@/components/sales/SoFiles'
import { deliveryText } from '@/components/sales/DeliveryMethod'
import { useQueryClient } from '@tanstack/react-query'
import { fmtDate, fmtDateTime, fmtQty } from '@/features/mrp/api'
import { ApprovalPanel, NoteModal } from '@/components/mrp/OrderParts'
import { BackLink } from '@/components/BackLink'
import { DetailFallback } from '@/components/DetailFallback'
import { Activity, DocPage, DocPair, DocSection, DocSheet, FieldGrid, MetaList } from '@/components/doc/DocLayout'
import { Chatter } from '@/components/documents/Chatter'
import { StepsBar } from '@/components/itemRequests/RequestTimeline'
import { soSteps, trackingSteps } from '@/features/salesOrders/steps'
import { Badge } from '@/components/ui/badge'
import { Card } from '@/components/ui/card'
import { Button } from '@/components/ui/button'
import { Input } from '@/components/ui/input'
import { Modal } from '@/components/ui/modal'
import { showBlob } from '@/components/ui/lightbox'
import { photoToDataUrl } from '@/components/tracking/EvidencePhoto'
import { confirmDialog } from '@/components/ui/confirm'
import { usePrices } from '@/auth/prices'
import { TemplatePrintButton } from '@/components/TemplatePrintButton'
import { isCounted, isText } from '@/lib/salesRows'
import { RowMarks } from '@/components/sales/RowActions'
import { ColumnPicker } from '@/components/ColumnPicker'
import { useHiddenColumns } from '@/components/ColumnVisibility'
import { TextLine } from './SalesQuotationDetailPage'

/**
 * The items (the document and its approval): what is ordered, how far the warehouse is, then the money with the totals
 * right under its column. A draft shows the stock only: nothing was asked or shipped yet.
 */
export function SoLines({ so, delivery = true }: { so: SoDetail; delivery?: boolean }) {
  // the warehouse sees what is asked and shipped, not what it costs; no price is typed on a new order: the columns only when there is one
  const { sale: canSee } = usePrices()
  const sale = canSee && so.lines.some((l) => (l.price ?? 0) > 0 || l.price_source || l.price_missing)
  // the approval shows everything; on the order the user picks the columns
  const [hidden, toggle] = useHiddenColumns(delivery ? 'stockwise:so-items-hidden-columns' : '')
  const on = (key: string) => !hidden.has(key)
  const discounted = sale && so.lines.some((l) => l.discount_pct)
  const discount = discounted && on('discount')
  const price = sale && on('price')
  const progress = delivery && (!['DRAFT', 'WAITING'].includes(so.status) || so.lines.some((l) => l.requested > 0 || l.issued > 0))
  const no = new Map(so.lines.filter((l) => !isText(l)).map((l, i) => [l.id, i + 1]))
  const optional = [...(delivery ? [{ key: 'stock', label: 'In stock' }] : []), ...(progress ? [{ key: 'asked', label: 'Asked' }, { key: 'shipped', label: 'Shipped' }, { key: 'remaining', label: 'Remaining' }] : [])]
  const stockCols = optional.filter((c) => on(c.key)).length
  const noted = so.lines.some((l) => !isText(l) && l.note)
  const note = noted && on('note')
  const qty = on('qty')
  const placed = so.lines.some((l) => l.warehouse)
  const warehouse = placed && on('warehouse')
  const sub = sale && on('subtotal')
  // every column but the subtotal
  const span = 2 + (qty ? 1 : 0) + (warehouse ? 1 : 0) + (note ? 1 : 0) + stockCols + (price ? 1 : 0) + (discount ? 1 : 0)
  const picks = [{ key: 'item', label: 'Item', locked: true }, ...(noted ? [{ key: 'note', label: 'Note' }] : []), { key: 'qty', label: 'Qty' }, ...(placed ? [{ key: 'warehouse', label: 'Warehouse' }] : []), ...optional, ...(sale ? [{ key: 'price', label: 'Price' }] : []), ...(discounted ? [{ key: 'discount', label: 'Disc.' }] : []), ...(sale ? [{ key: 'subtotal', label: 'Subtotal' }] : [])]
  const th = 'whitespace-nowrap px-4 py-2.5 font-medium'
  const num = 'whitespace-nowrap px-4 py-3 text-right tabular-nums'
  const unit = (u: string | null) => <span className="text-xs text-muted-foreground"> {u}</span>
  return (
    <div className="relative">
      {delivery && <ColumnPicker className="absolute right-1.5 top-1.5 z-[1] bg-card" columns={picks} hidden={hidden} onToggle={toggle} />}
      <div className="overflow-x-auto">
        <table className={cn('w-full text-[13px]', delivery && '[&_tr>:last-child]:pr-11')}>
          <thead className="border-b bg-muted/40 text-left text-xs text-muted-foreground"><tr>
            <th className={cn(th, 'w-10 pr-0')}>#</th><th className={cn(th, 'min-w-[14rem]')}>Item</th>{note && <th className={cn(th, 'min-w-[9rem]')}>Note</th>}{qty && <th className={cn(th, 'text-right')}>Qty</th>}{warehouse && <th className={th}>Warehouse</th>}
            {delivery && on('stock') && <th className={cn(th, 'text-right')}>In stock</th>}
            {progress && <>{on('asked') && <th className={cn(th, 'text-right')}>Asked</th>}{on('shipped') && <th className={cn(th, 'text-right')}>Shipped</th>}{on('remaining') && <th className={cn(th, 'text-right')}>Remaining</th>}</>}
            {price && <th className={cn(th, 'text-right')}>Price</th>}{discount && <th className={cn(th, 'text-right')}>Disc.</th>}{sub && <th className={cn(th, 'text-right')}>Subtotal</th>}
          </tr></thead>
          <tbody className="divide-y">
            {so.lines.map((l, i) => {
              if (isText(l)) return <TextLine key={l.id} lines={so.lines} at={i} money={sub} span={sub ? span : span - 1} />
              const noStock = !isCounted(l) ? 'Not selected' : l.free ? 'Not matched yet' : l.non_stock ? 'Text line · no stock' : l.kind === 'JASA' ? 'Service' : null
              const short = l.available != null && l.available < l.base_qty - l.issued
              return (
                <tr key={l.id} className="align-top">
                  <td className="px-4 py-3 pr-0 tabular-nums text-muted-foreground">{no.get(l.id)}</td>
                  <td className="px-4 py-3">
                    <div className="font-medium leading-snug">{l.description}</div>
                    <div className="mt-0.5 text-xs text-muted-foreground">{l.free ? <span className="text-amber-700">to be matched by the warehouse</span> : l.item_code}</div>
                    <RowMarks row={l} />
                  </td>
                  {note && <td className="px-4 py-3 text-muted-foreground">{l.note}</td>}
                  {qty && <td className={cn(num, 'font-medium')}>{fmtQty(l.qty)}{unit(l.unit)}{l.unit !== l.base_unit && !l.free && l.base_unit && <div className="text-[11px] font-normal text-muted-foreground">= {fmtQty(l.base_qty)} {l.base_unit}</div>}</td>}
                  {warehouse && <td className="whitespace-nowrap px-4 py-3">{l.warehouse}</td>}
                  {stockCols > 0 && (noStock ? <td colSpan={stockCols} className="px-4 py-3 text-right text-xs text-muted-foreground">{noStock}</td> : <>
                    {on('stock') && <td className={cn(num, short && 'text-red-700 dark:text-red-400')}>{l.available == null ? '' : <>{fmtQty(l.available)}{unit(l.base_unit)}</>}
                      {short && <div className="text-[11px]">short {fmtQty(l.base_qty - l.issued - l.available!)}</div>}</td>}
                    {progress && <>
                      {on('asked') && <td className={num}>{fmtQty(l.requested)}{unit(l.base_unit)}</td>}
                      {on('shipped') && <td className={cn(num, l.issued >= l.base_qty ? 'text-emerald-700 dark:text-emerald-400' : l.issued > 0 && 'text-amber-700 dark:text-amber-400')}>{fmtQty(l.issued)}{unit(l.base_unit)}</td>}
                      {on('remaining') && <td className={num}>{fmtQty(Math.max(l.base_qty - l.issued, 0))}{unit(l.base_unit)}</td>}</>}
                  </>)}
                  {price && <td className={num}>{l.price_missing ? <span className="text-amber-700">No price yet</span> : rupiah(l.price)}{delivery && l.price_source && <div className="ml-auto max-w-[12rem] truncate text-[11px] text-muted-foreground" title={l.price_source}>{l.price_source}</div>}</td>}
                  {discount && <td className={num}>{l.discount_pct ? `${fmtQty(l.discount_pct)}%` : '-'}</td>}
                  {sub && <td className={cn(num, isCounted(l) ? 'font-medium' : 'text-muted-foreground')}>{l.price_missing ? '—' : rupiah(l.line_total)}</td>}
                </tr>
              )
            })}
          </tbody>
        </table>
      </div>
      {sale && (
        <dl className={cn('ml-auto w-full space-y-1.5 border-t px-4 py-3 text-[13px] tabular-nums sm:max-w-xs sm:border-t-0', delivery && 'pr-11')}>
          <div className="flex justify-between gap-4"><dt className="text-muted-foreground">Subtotal</dt><dd>{rupiah(so.subtotal)}</dd></div>
          <div className="flex justify-between gap-4"><dt className="text-muted-foreground">{so.ppn_rate ? `PPN ${fmtQty(so.ppn_rate)}%` : 'No PPN'}</dt><dd>{rupiah(so.ppn_amount)}</dd></div>
          <div className="flex justify-between gap-4 border-t pt-2 text-base font-semibold"><dt>Total</dt><dd>{rupiah(so.total)}</dd></div>
        </dl>
      )}
    </div>
  )
}

function SoSteps({ so }: { so: SoDetail }) {
  if (so.status === 'CANCELLED') return null
  return <Card className="rounded-lg px-4 py-4 sm:px-5"><StepsBar steps={soSteps(so)} showNote /></Card>
}

/** The customer received a shipment: who, when, and the photo of the signed delivery note. */
function DeliveredModal({ so, shipment, onClose }: { so: SoDetail; shipment: SoShipment; onClose: () => void }) {
  const step = useSoStep(so.id)
  const today = new Date().toLocaleDateString('en-CA')
  const [on, setOn] = useState(today)
  // who the driver wrote down as the receiver
  const [to, setTo] = useState(so.deliveries?.find((d) => d.received_by && (!d.delivery_order || d.delivery_order === shipment.no))?.received_by ?? '')
  const [note, setNote] = useState('')
  const [photo, setPhoto] = useState<string | null>(null)
  const [err, setErr] = useState<string | null>(null)
  const submit = () => {
    setErr(null)
    if (!to.trim()) return invalidTo(setErr, 'Fill in who received the goods.', 'Received by')
    if (!photo) return invalidTo(setErr, 'Add the photo of the signed delivery note.', 'Proof photo')
    step.delivered.mutate({ shipment: shipment.id, delivered_on: on, delivered_to: to.trim(), note: note.trim() || null, photo },
      { onSuccess: () => { toast.success(`${shipment.no} delivered.`); onClose() }, onError: (e) => setErr(apiErrorMessage(e)) })
  }
  return (
    <Modal open onClose={onClose} form title={`Delivered · ${shipment.no ?? ''}`} description={`Received by ${so.customer_name}`}
      footer={<><Button variant="outline" size="sm" onClick={onClose}>Cancel</Button><Button size="sm" disabled={step.delivered.isPending} onClick={submit}>{step.delivered.isPending && <Loader2 className="size-4 animate-spin" />} Save</Button></>}>
      <div className="grid gap-3 sm:grid-cols-2">
        <label className="space-y-1"><span className="text-xs text-muted-foreground">Received by *</span><Input value={to} maxLength={150} onChange={(e) => setTo(e.target.value)} placeholder="Name at the customer" /></label>
        <label className="space-y-1"><span className="text-xs text-muted-foreground">Date received *</span><Input type="date" max={today} value={on} onChange={(e) => setOn(e.target.value)} /></label>
        <label className="space-y-1 sm:col-span-2"><span className="text-xs text-muted-foreground">Photo of the signed delivery note *</span>
          <Input type="file" accept="image/*" aria-label="Proof photo" onChange={(e) => { const f = e.target.files?.[0]; if (f) photoToDataUrl(f, 1600).then(setPhoto).catch((x: Error) => setErr(x.message)) }} /></label>
        {photo && <img src={photo} alt="Proof" className="max-h-48 rounded-md border object-contain sm:col-span-2" />}
        <label className="space-y-1 sm:col-span-2"><span className="text-xs text-muted-foreground">Note</span><Input value={note} maxLength={255} onChange={(e) => setNote(e.target.value)} placeholder="Optional" /></label>
      </div>
      {err && <p className="mt-3 text-sm text-destructive">{err}</p>}
    </Modal>
  )
}

export function SalesOrderDetailPage() {
  const id = Number(useParams().id)
  const navigate = useNavigate()
  const { hasPermission: can } = useAuth()
  const { sale } = usePrices()
  const { data: so, isLoading } = useSo(id)
  const step = useSoStep(id)
  const [receiving, setReceiving] = useState<SoShipment | null>(null)
  const [ask, setAsk] = useState<'submit' | 'close' | 'cancel' | null>(null)
  const onError = (e: unknown) => toast.fromError(e, apiErrorMessage(e))
  if (isLoading || !so) return <div className="space-y-4"><BackLink to="/sales-orders" label="Sales Orders" /><DetailFallback loading={isLoading} /></div>
  const backorder = so.lines.some((l) => l.issued > 0)
  const approvedOnce = so.status === 'CONFIRMED' || so.status === 'DONE'
  const done = (msg: string) => ({ onSuccess: () => { toast.success(msg); setAsk(null) }, onError })

  // everything shipped, and what was shipped was received
  const openReady = (r: { id: number; no: string | null }) => void shipmentProof(so.id, r.id, 'ready').then((b) => showBlob(b, { alt: `Ready to ship ${r.no ?? ''}` })).catch(onError)
  const readyPhoto = (r: { id: number; no: string | null }) => <Button size="sm" variant="outline" className="h-8" onClick={() => openReady(r)}>Photo</Button>
  const finished = so.delivery === 'DELIVERED' || (so.delivery === 'FULL' && so.shipments.every((s) => s.delivered))
  const actions = <>
    <SalesConnections />
    {so.status === 'DRAFT' && can('so.create') && <Button size="sm" variant="outline" onClick={() => navigate(`/sales-orders/${so.id}/edit`)}><Pencil className="size-4" /> Edit</Button>}
    {so.status === 'DRAFT' && can('so.create') && <Button size="sm" onClick={() => setAsk('submit')}><Send className="size-4" /> Send to approval</Button>}
    {so.can_request && can('so.process') && <Button size="sm" disabled={step.requestGoods.isPending} onClick={async () => {
      if (await confirmDialog({ message: `Ask the warehouse for the goods of ${so.number}? An Item Request is made; admin verifies it, the Manager and the Director approve it, then the warehouse prepares the goods for ${so.customer_name}.`, confirmLabel: 'Create Item Request' }))
        step.requestGoods.mutate(undefined, { onSuccess: (r) => toast.success(`Item Request ${r.number} created.`), onError })
    }}>{step.requestGoods.isPending ? <Loader2 className="size-4 animate-spin" /> : <PackagePlus className="size-4" />} {backorder ? 'Create backorder' : 'Request from warehouse'}</Button>}
    {so.status === 'CONFIRMED' && can('so.process') && <Button size="sm" variant={finished ? 'default' : 'outline'} onClick={() => (finished ? step.close.mutate(null, done('Sales Order done.')) : setAsk('close'))}><CheckCircle2 className="size-4" /> {finished ? 'Done' : 'Close'}</Button>}
    {['DRAFT', 'WAITING', 'CONFIRMED'].includes(so.status) && can('so.cancel') && <Button size="sm" variant="outline" className="text-destructive hover:text-destructive" onClick={() => setAsk('cancel')}><Ban className="size-4" /> Cancel</Button>}
    <TemplatePrintButton docType="SO" id={so.id} />
  </>

  return (
    <DocPage back={{ to: '/sales-orders', label: 'Sales Orders' }} number={so.number} subtitle={so.customer_name} actions={actions}
      chatter={<Chatter type="sales_order" id={so.id} />}
      status={<><Badge variant={SO_STATUS[so.status].variant}>{SO_STATUS[so.status].label}</Badge>{['CONFIRMED', 'DONE'].includes(so.status) && so.delivery && (so.delivery === 'NONE' && so.ready?.length ? <Badge variant="success">Ready to ship</Badge> : <Badge variant={DELIVERY[so.delivery].variant}>{DELIVERY[so.delivery].label}</Badge>)}</>}
      aside={<>
        {(so.close_reason || so.cancel_reason) && <DocSection title="Information">
          <MetaList items={[
            { label: 'Closed because', value: so.close_reason, hidden: !so.close_reason },
            { label: 'Cancel reason', value: so.cancel_reason, hidden: !so.cancel_reason },
          ]} />
        </DocSection>}
        <DocSection title="Activity"><Activity items={so.activity.map((a) => ({ id: a.id, label: SO_ACTIVITY[a.action] ?? a.action, who: a.user_name, at: a.at, note: a.note, tone: a.action === 'CANCELLED' ? 'bad' : a.action === 'RETURNED' ? 'warn' : a.action.startsWith('APPROVED') ? 'ok' : 'info' }))} /></DocSection>
      </>}>
      <SoSteps so={so} />
      {so.review_required && <div className="rounded-md border border-red-300 bg-red-50 px-3 py-2 text-sm text-red-900 dark:bg-red-950/40 dark:text-red-200">On hold for review: {so.review_note ?? 'its quotation is being revised'}. The warehouse waits.{so.quotation && <> <Link className="underline" to={`/sales-quotations/${so.quotation.latest_id}`}>Open the quotation</Link></>}</div>}
      {so.quotation && <div className="rounded-md border px-3 py-2 text-sm">From quotation <Link className="font-medium text-primary hover:underline" to={`/sales-quotations/${so.quotation.id}`}>{so.quotation.label}</Link>
        {so.quotation.current_id !== so.quotation.id && so.quotation.current_label && <> · now on <Link className="text-primary hover:underline" to={`/sales-quotations/${so.quotation.current_id}`}>{so.quotation.current_label}</Link></>}
        {so.quotation.approved_by && <span className="text-muted-foreground"> · prices approved by {so.quotation.approved_by} {fmtDate(so.quotation.approved_at)}</span>}</div>}
      {so.status === 'DRAFT' && so.lines.some((l) => l.price_missing && isCounted(l)) && (
        <div className="flex flex-col items-start gap-3 rounded-md border border-amber-300 bg-amber-50 px-4 py-3 text-sm sm:flex-row sm:items-center sm:justify-between dark:bg-amber-950/30">
          <span>{so.lines.filter((l) => l.price_missing && isCounted(l)).length} item(s) have no price in Sales Information for this customer. Make a quotation first; once the Direktur and the customer agree, send this order to approval and the price is filled in.</span>
          {can('sq.create') && so.customer && <Button size="sm" className="shrink-0" onClick={() => navigate('/sales-quotations/new', { state: quotationFor(so) })}>Create Quotation</Button>}
        </div>
      )}
      {so.legacy && <div className="rounded-md border border-slate-300 bg-slate-50 px-3 py-2 text-sm text-muted-foreground dark:bg-muted">Legacy Sales Order: made by hand before quotations, without a quotation reference.</div>}
      <ApprovalPanel approval={so.approval} pending={step.decide.isPending}
        onDecide={(action, note, close) => step.decide.mutate({ action, note }, { onSuccess: () => { toast.success(action === 'APPROVE' ? 'Approved.' : 'Returned to draft.'); close() }, onError })} />
      <DocSheet>
      <DocPair>
        <DocSection title="Order">
          <MetaList items={[
            { label: 'Sales', value: so.responsible_name },
            { label: 'PIC (requested by)', value: so.contact_person },
            { label: 'Customer PO no.', value: so.customer_po },
            { label: 'Date', value: fmtDate(so.order_date) }, { label: 'Payment terms', value: so.payment_terms || '—', hidden: !sale },
          ]} />
        </DocSection>
        <DocSection title="Delivery">
          <MetaList items={[
            { label: 'Date', value: so.delivery_date ? fmtDate(so.delivery_date) : '—' }, { label: 'Method', value: deliveryText(so.delivery_method, null) ?? '—' },
            { label: so.delivery_method === 'COURIER' ? 'Courier' : so.delivery_method === 'PICKUP' ? 'Picked up by' : 'Driver / vehicle', value: so.delivery_note, hidden: !so.delivery_note },
            { label: 'Delivery address', value: so.delivery_address }, { label: 'Invoicing address', value: so.billing_address },
          ]} />
        </DocSection>
      </DocPair>
      <DocSection title="Items" count={so.lines.filter((l) => !isText(l)).length} flush><SoLines so={so} /></DocSection>
      <DocPair>
      {so.terms_conditions && <DocSection title="Terms & Condition"><p className="whitespace-pre-wrap">{so.terms_conditions}</p></DocSection>}
      {so.notes && <DocSection title="Notes"><p className="whitespace-pre-wrap">{so.notes}</p></DocSection>}
      </DocPair>
      {sale && so.attachments_ready && <SoDocuments so={so} canEdit={can('so.create') && !['DONE', 'CANCELLED'].includes(so.status)} />}
      </DocSheet>
      {/* where the goods are */}
      <DocSheet>
      <SoTracking so={so} />
      {so.shipments.length + (so.ready?.length ?? 0) > 0 && (
        <DocSection title="Shipments" count={so.shipments.length + (so.ready?.length ?? 0)} flush>
          <ul className="divide-y">
            {so.ready?.map((r) => (
              <li key={r.id} className="flex flex-wrap items-start justify-between gap-3 px-4 py-3 text-sm">
                <div className="min-w-0">
                  <div className="font-medium">{r.no}</div>
                  <div className="text-xs text-muted-foreground">Ready {fmtDateTime(r.at)}{r.by ? ` · ${r.by}` : ''}</div>
                </div>
                <div className="flex items-center gap-2"><Badge variant="success">Ready to ship</Badge>{r.photo && readyPhoto(r)}</div>
              </li>
            ))}
            {so.shipments.map((s) => (
              <li key={s.id} className="flex flex-wrap items-start justify-between gap-3 px-4 py-3 text-sm">
                <div className="min-w-0">
                  <div className="font-medium">{s.no}</div>
                  {s.ready && <div className="text-xs text-muted-foreground">Ready {fmtDateTime(s.ready.at)}{s.ready.by ? ` · ${s.ready.by}` : ''}{s.ready.photo && <> · <button type="button" className="text-primary hover:underline" onClick={() => openReady(s)}>photo</button></>}</div>}
                  <div className="text-xs text-muted-foreground">Picked up {fmtDateTime(s.shipped_at)} · taken by {s.taken_by ?? '-'}{s.note ? ` · ${s.note}` : ''}</div>
                  {s.delivered && <div className="text-xs text-emerald-700 dark:text-emerald-300">Received by {s.delivered.to} on {fmtDate(s.delivered.on)}{s.delivered.note ? ` · ${s.delivered.note}` : ''} <span className="text-muted-foreground">(recorded by {s.delivered.by ?? '-'})</span></div>}
                </div>
                {s.delivered
                  ? <div className="flex items-center gap-2"><Badge variant="success">Delivered</Badge><Button size="sm" variant="outline" className="h-8" onClick={() => void shipmentProof(so.id, s.id).then((b) => showBlob(b, { alt: `Proof ${s.no ?? ''}` })).catch(onError)}>Proof</Button></div>
                  : <div className="flex items-center gap-2">{!so.deliveries?.length && <Badge variant="warning">On the way</Badge>}{so.can_deliver && <Button size="sm" className="h-8" onClick={() => setReceiving(s)}><PackageCheck className="size-4" /> Delivered</Button>}</div>}
              </li>
            ))}
          </ul>
        </DocSection>
      )}
      {(approvedOnce || so.requests.length > 0) && (
        <DocSection title="Warehouse documents">
          {so.requests.length === 0 ? <p className="text-sm text-muted-foreground">No Item Request yet.{so.can_request ? ' Use Request from warehouse.' : ''}</p> : (
            <div className="grid gap-4 text-sm sm:grid-cols-2">
              <div className="space-y-1"><div className="font-medium">Item Request</div>{so.requests.map((r) => <div key={r.id} className="flex justify-between gap-2"><Link className="text-primary hover:underline" to={`/item-requests/${r.id}`}>{r.number}</Link><span className="text-xs text-muted-foreground">{(r.status === 'SIAP_DISERAHKAN' ? 'Ready to ship' : r.status === 'DISIAPKAN' ? 'Prepared by warehouse' : REQUEST_STATUS[r.status as ItemRequestStatus]?.label ?? r.status).toLowerCase()}</span></div>)}</div>
              <div className="space-y-1"><div className="font-medium">Delivery Order (Penjualan)</div>{so.delivery_orders.length === 0 ? <p className="text-muted-foreground">Not yet.</p> : so.delivery_orders.map((d) => <div key={d.no} className="flex justify-between gap-2">{d.id && can('npbg.view') ? <Link className="text-primary hover:underline" to={`/npbg/${d.id}`}>{d.no}</Link> : <span>{d.no}</span>}<span className="text-xs text-muted-foreground">{d.status === 'DISERAHKAN' ? 'picked up' : d.status === 'SIAP' ? 'ready to ship' : 'prepared'}</span></div>)}</div>
              {!!so.purchasing?.length && <div className="space-y-1 sm:col-span-2"><div className="font-medium">Purchasing</div>{so.purchasing.map((b, i) => <div key={i} className="flex flex-wrap justify-between gap-x-3"><span>{b.item}</span><span className="text-xs text-muted-foreground">{b.number} · {b.stage}</span></div>)}</div>}
            </div>
          )}
        </DocSection>
      )}
      </DocSheet>
      {receiving && <DeliveredModal so={so} shipment={receiving} onClose={() => setReceiving(null)} />}
      {ask === 'submit' && <NoteModal title={`Send ${so.number} to approval?`} description="The Director approves it; then the goods are asked with an Item Request. The order is locked meanwhile." label="Note (optional)" confirmLabel="Send" pending={step.submit.isPending} onClose={() => setAsk(null)} onSubmit={(n) => step.submit.mutate(n, done('Sent to approval.'))} />}
      {ask === 'close' && <NoteModal title={`Close ${so.number}?`} description="Not everything was shipped and received by the customer: write why it is closed." label="Reason" required confirmLabel="Close" pending={step.close.isPending} onClose={() => setAsk(null)} onSubmit={(n) => step.close.mutate(n, done('Sales Order closed.'))} />}
      {ask === 'cancel' && <NoteModal title={`Cancel ${so.number}?`} label={so.status === 'DRAFT' ? 'Reason (optional)' : 'Reason'} required={so.status !== 'DRAFT'} confirmLabel="Cancel Sales Order" pending={step.cancel.isPending} onClose={() => setAsk(null)} onSubmit={(n) => step.cancel.mutate(n, done('Sales Order cancelled.'))} />}
    </DocPage>
  )
}

/**
 * The deliveries of an order delivered by us, as the DMS reports them, for who sells: how far each is, who drives what,
 * who received it, and every step with its time.
 */
function SoTracking({ so }: { so: SoDetail }) {
  useReadDms(so)
  if (!so.deliveries?.length && !(so.delivery_method === 'DELIVERY' && ['CONFIRMED', 'DONE'].includes(so.status))) return null
  const checked = so.dms?.checked_at && fmtDateTime(so.dms.checked_at)
  return (
    <DocSection title="Delivery tracking" flush actions={so.dms && so.status === 'CONFIRMED' && (so.dms.ok
      ? checked && <span className="text-xs text-muted-foreground">DMS · {checked}</span>
      : <span className="text-xs text-red-700 dark:text-red-400">DMS cannot be reached{checked ? ` · last read ${checked}` : ''}</span>)}>
      {!so.deliveries?.length && <p className="px-4 py-3 text-sm text-muted-foreground">{so.dms ? 'Not in the DMS yet.' : 'No report from the DMS yet.'}</p>}
      <ul className="divide-y">
        {so.deliveries?.map((d) => (
          <li key={d.number} className="space-y-4 px-4 py-4 text-sm">
            <div className="flex flex-wrap items-center justify-between gap-2">
              <span className="font-medium">{d.number}</span>
              <Badge variant={TRACKING[d.status].variant}>{trackingText(d)}</Badge>
            </div>
            {d.status !== 'CANCELLED' && <StepsBar steps={trackingSteps(d)} />}
            <FieldGrid cols={3} items={[
              { label: 'Driver', value: d.driver ?? '—' },
              { label: 'Vehicle', value: d.vehicle ?? '—' },
              { label: 'Last update', value: fmtDateTime(d.at) },
              { label: 'Delivery Order', value: d.delivery_order, hidden: !d.delivery_order },
              { label: 'Received by', value: d.received_by, hidden: !d.received_by },
            ]} />
            <ol className="space-y-1.5 border-l pl-4">
              {d.steps.map((s, i) => (
                <li key={s.id} className="relative flex flex-wrap justify-between gap-x-3 text-xs">
                  <span className={cn('absolute -left-[1.3rem] top-1 size-2 rounded-full', i === 0 ? 'bg-primary' : 'bg-muted-foreground/40')} />
                  <span className={cn(i > 0 && 'text-muted-foreground')}>{trackingText(s)}{s.note ? ` · ${s.note}` : ''}</span>
                  <span className="tabular-nums text-muted-foreground">{fmtDateTime(s.at)}</span>
                </li>
              ))}
            </ol>
          </li>
        ))}
      </ul>
    </DocSection>
  )
}

/** The order's documents as icons: open one, add more, remove one (until it is done or cancelled). */
function SoDocuments({ so, canEdit }: { so: SoDetail; canEdit: boolean }) {
  const qc = useQueryClient()
  const [busy, setBusy] = useState(false)
  const files = so.attachments ?? []
  const put = (d: SoDetail) => qc.setQueryData(['sales-orders', so.id], d)
  return (
    <DocSection title="Documents" count={files.length}>
      {files.length === 0 && !canEdit ? <p className="text-sm text-muted-foreground">No documents.</p> : (
        <SoFiles saved={files} readOnly={!canEdit} busy={busy}
          onOpen={(id) => { const f = files.find((x) => x.id === id); if (f) void downloadSoFile(so.id, f) }}
          onPick={async (picked, tooBig) => {
            if (tooBig) toast.error(tooBig)
            if (!picked.length) return
            setBusy(true)
            try { put(await uploadSoFiles(so.id, picked)); toast.success('Documents uploaded.') } catch (e) { toast.error(apiErrorMessage(e)) } finally { setBusy(false) }
          }}
          onRemoveSaved={async (id) => {
            const f = files.find((x) => x.id === id)
            if (!(await confirmDialog({ message: `Remove ${f?.name ?? 'this document'}?`, danger: true }))) return
            try { put(await deleteSoFile(so.id, id)) } catch (e) { toast.error(apiErrorMessage(e)) }
          }} />
      )}
    </DocSection>
  )
}
