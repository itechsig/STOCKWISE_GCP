import { rupiah } from '@/lib/money'
import { LostSerials, lostLines } from '@/components/npbg/LostSerials'
import { UomConvert } from '@/components/purchasing/UomConvert'
import { useEffect, useMemo, useState } from 'react'
import { PpbReference } from '@/components/PpbReference'
import { Link, useSearchParams } from 'react-router-dom'
import { ArrowLeft, CheckCheck, CheckCircle2, ChevronDown, ClipboardCheck, ExternalLink, Factory, FileText, Inbox, Loader2, PackageCheck, Scale, Search, ShoppingCart, Tags, TrendingUp, Truck, Undo2, XCircle } from 'lucide-react'
import { useOpnames } from '@/features/opname/api'
import { useFlowActions, useOpnameDetail } from '@/features/opname/workflow'
import { apiErrorMessage } from '@/lib/api'
import { useAuth } from '@/auth/AuthContext'
import { isSale, useApprovalHistory, useApprovals, usePurchasingApprovals, type ApprovalRow } from '@/features/itemRequests/api'
import { useDecidePpb, usePpb } from '@/features/ppb/api'
import { usePo, usePoAction } from '@/features/purchasing/api'
import { useDecideNpbg, useNpbg } from '@/features/npbg/api'
import { cellUnit, lowestVendor, paidPrice, useDraft, useDraftActions } from '@/features/priceList/drafts'
import { taxShort } from '@/features/priceList/api'
import { bomText, useMo, useMoStep, type OrderApproval } from '@/features/mrp/api'
import { useDsa, useDsaStep } from '@/features/disassembly/api'
import { useSo, useSoStep } from '@/features/salesOrders/api'
import { SoLines } from '@/pages/sales/SalesOrderDetailPage'
import { SqChanges, SqDecision, SqLines } from '@/pages/sales/SalesQuotationDetailPage'
import { useSq } from '@/features/salesQuotations/api'
import { matchesWords } from '@/lib/search'
import { adjDone, signed, useAdjAction, useAdjustment, type AdjAction } from '@/features/stockAdjustments/api'
import { AdjLines } from '@/pages/stockAdjustments/StockAdjustmentDetailPage'
import { correctionDone, useDecideRiCorrection, useRiCorrection } from '@/features/ri/corrections'
import { CorrectionChange } from '@/components/ri/RiCorrections'
import { OriginBadge } from '@/components/itemRequests/OriginBadge'
import { ApprovalActions, type HandoverDraft } from '@/components/itemRequests/ApprovalActions'
import { isAutoApproval, stepText } from '@/lib/approval'
import { PageHeader } from '@/components/PageHeader'
import { Button } from '@/components/ui/button'
import { Card } from '@/components/ui/card'
import { Input } from '@/components/ui/input'
import { cn } from '@/lib/utils'
import { askedQty } from '@/lib/askedText'
import { DirectorPickTag } from '@/components/DirectorPickTag'
import { Chatter } from '@/components/documents/Chatter'
import { LastUpdate } from '@/components/purchasing/LastUpdate'
import { LinePriceInfo, PoUnitNote } from '@/components/purchasing/LinePriceInfo'
import { useFeed, type DocType } from '@/features/documents/api'
import { invalidTo, toast } from '@/lib/notify'
import { LineImagesCell, RequestImages } from '@/components/itemRequests/RequestImages'

const fmtQty = (n: number | string | null | undefined) => (n == null ? '' : Number(n).toLocaleString('id-ID', { maximumFractionDigits: 2 }))
const fmtDate = (v: string | null | undefined) => (v ? new Date(v).toLocaleDateString('en-GB', { day: 'numeric', month: 'short', year: 'numeric' }) : '')

/** How long a task has waited — the inbox sorts and colours by it (SAP Fiori "My Inbox" style). */
function age(v: string | null | undefined): { text: string; late: boolean } {
  if (!v) return { text: '', late: false }
  const days = Math.floor((Date.now() - new Date(v).getTime()) / 86_400_000)
  return { text: days <= 0 ? 'today' : `${days} days`, late: days >= 3 }
}

type Kind = 'REQUEST' | 'GUDANG' | 'SHIP' | 'NPBG' | 'PPB' | 'PI' | 'PO' | 'ADJ' | 'RIC' | 'MFG' | 'SO' | 'SQ'

/** One thing waiting for this user, whatever document it is. */
interface Task {
  key: string
  kind: Kind
  id: number
  number: string
  title: string
  subtitle: string
  stage: string
  date: string | null
  urgent: boolean
  amount?: number
  preview: string
  request?: ApprovalRow
}

/** Each module: what the user decides there, in a few words (the cards and the group headings). */
const KIND: Record<Kind, { label: string; what: string; icon: typeof FileText; tone: string; edge: string }> = {
  REQUEST: { label: 'Item Request', what: 'Approve the items and quantities asked', icon: ClipboardCheck, tone: 'bg-blue-50 text-blue-700', edge: 'border-blue-300' },
  GUDANG: { label: 'Warehouse Handover', what: 'Prepare the goods and hand them over', icon: PackageCheck, tone: 'bg-violet-50 text-violet-700', edge: 'border-violet-300' },
  SHIP: { label: 'Sales Shipment', what: 'Prepare a Sales Order and ship it to the customer', icon: Truck, tone: 'bg-orange-50 text-orange-700', edge: 'border-orange-300' },
  NPBG: { label: 'Delivery Order', what: 'Approve a Delivery Order already submitted', icon: PackageCheck, tone: 'bg-teal-50 text-teal-700', edge: 'border-teal-300' },
  PPB: { label: 'Purchase Request', what: 'Approve what is going to be bought', icon: FileText, tone: 'bg-amber-50 text-amber-700', edge: 'border-amber-300' },
  PI: { label: 'Purchase Information', what: 'Pick the vendor of each item', icon: Tags, tone: 'bg-sky-50 text-sky-700', edge: 'border-sky-300' },
  PO: { label: 'Purchase Order', what: 'Approve the vendor, prices and total', icon: ShoppingCart, tone: 'bg-emerald-50 text-emerald-700', edge: 'border-emerald-300' },
  ADJ: { label: 'Stock Adjustment', what: 'Approve changes of stock: adjustments and Stock Opname variances', icon: Scale, tone: 'bg-rose-50 text-rose-700', edge: 'border-rose-300' },
  RIC: { label: 'Receipt Correction', what: 'Approve a correction or cancellation of a receipt (stock and PO change with it)', icon: PackageCheck, tone: 'bg-lime-50 text-lime-800', edge: 'border-lime-300' },
  MFG: { label: 'Manufacturing', what: 'Approve a Manufacturing or Disassembly Order before it starts', icon: Factory, tone: 'bg-indigo-50 text-indigo-700', edge: 'border-indigo-300' },
  SO: { label: 'Sales Order', what: 'Approve the customer, prices and total of a sale', icon: TrendingUp, tone: 'bg-orange-50 text-orange-700', edge: 'border-orange-300' },
  SQ: { label: 'Sales Quotation', what: 'Approve the selling prices and commercial terms offered to a customer', icon: TrendingUp, tone: 'bg-orange-50 text-orange-700', edge: 'border-orange-300' },
}
/** the document a task is about: its Chatter */
const DOC: Partial<Record<Kind, DocType>> = { REQUEST: 'item_request', GUDANG: 'item_request', SHIP: 'item_request', NPBG: 'delivery_order', PPB: 'purchase_request', PI: 'price_list_draft', PO: 'purchase_order', ADJ: 'stock_opname', SO: 'sales_order' }
const docOf = (task: Task): DocType | undefined => (task.key.startsWith('SADJ-') ? 'stock_adjustment' : task.key.startsWith('MO-') ? 'mrp_order' : task.key.startsWith('DSA-') ? 'disassembly_order' : DOC[task.kind])
const ORDER: Kind[] = ['REQUEST', 'GUDANG', 'SHIP', 'NPBG', 'PPB', 'PI', 'PO', 'ADJ', 'RIC', 'MFG', 'SQ', 'SO']

/**
 * Approval — ONE inbox for everything waiting for this user: Request Barang (Manajer / Direktur),
 * Gudang (siapkan barang / serah terima), PPB STOCKWISE (Manajer → Direktur), Draft Purchase Information and
 * PO STOCKWISE (Direktur).
 * List on the left, the document and its actions on the right (on a phone: one after the other).
 */
export function ApprovalPage() {
  const [params, setParams] = useSearchParams()
  const { hasPermission } = useAuth()
  const tab = params.get('tab') === 'done' ? 'done' : 'todo'
  const [pickedKind, setKind] = useState<Kind | ''>('')
  const [search, setSearch] = useState('')
  const requests = useApprovals(tab)
  // Stock Adjustment: the Stock Opnames whose variances wait for the Manager / Direktur
  const adjustments = useOpnames({ source: 'internal', status: 'WAITING_APPROVAL' }, tab === 'todo' && hasPermission('opname.approve'))
  const mayDecide = ['ppb.approve_manager', 'ppb.approve_director', 'po.approve_director', 'npbg.approve_manager', 'npbg.approve_director', 'adjustment.approve', 'mrp.approve_manager', 'mrp.approve_director', 'disassembly.approve_manager', 'disassembly.approve_director', 'so.approve_manager', 'so.approve_director', 'sq.approve', 'ri.correct_approve'].some((p) => hasPermission(p))
  const buying = usePurchasingApprovals(tab === 'todo' && mayDecide)
  const decided = useApprovalHistory(tab === 'done' && mayDecide)

  // a Direktur without the Manager right sees the Manager step too and may approve it straight away
  const bypassNpbg = hasPermission('npbg.approve_director') && !hasPermission('npbg.approve_manager')
  const bypassPpb = hasPermission('ppb.approve_director') && !hasPermission('ppb.approve_manager')
  const tasks = useMemo<Task[]>(() => {
    const out: Task[] = []
    for (const r of requests.data?.data ?? []) {
      const gudang = r.status === 'DISIAPKAN' || r.status === 'SIAP_DISERAHKAN'
      const lines = gudang ? r.lines.filter((l) => l.remaining > 0) : r.lines.filter((l) => l.decision === 'NPBG')
      out.push({
        key: `REQUEST-${r.id}`, kind: tab === 'todo' && gudang ? (isSale(r) ? 'SHIP' : 'GUDANG') : 'REQUEST', id: r.id, number: r.number,
        title: isSale(r) ? r.origin?.customer ?? '-' : r.requester_name ?? '-', subtitle: isSale(r) ? `Sales: ${r.requester_name ?? '-'}` : [r.form_label, r.divisi].filter(Boolean).join(' · '),
        stage: tab === 'todo' && r.status === 'APPROVAL_MANAGER' && r.approve_as === 'DIREKTUR' ? 'Director Approval (skips Manager)' : r.status_label,
        date: r.processed_at ?? r.created_at, urgent: r.urgency === 'URGENT',
        preview: lines.map((l) => `${l.deskripsi_barang} ${fmtQty(gudang ? l.remaining : l.approved_qty ?? l.qty)}${l.satuan ? ` ${l.satuan}` : ''}`).join(', '),
        request: r,
      })
    }
    if (tab === 'done') {
      for (const d of decided.data ?? []) {
        out.push({ key: `${d.type}-${d.id}`, kind: d.type === 'SADJ' ? 'ADJ' : d.type === 'MO' || d.type === 'DSA' ? 'MFG' : d.type, id: d.id, number: d.number ?? '-', title: d.title ?? '-', subtitle: d.subtitle,
          stage: d.decision, date: d.at, urgent: false, amount: d.amount ?? undefined, preview: d.note ?? '' })
      }
      return out.sort((a, b) => String(b.date ?? '').localeCompare(String(a.date ?? '')))
    }
    for (const n of buying.data?.npbg ?? []) {
      out.push({ key: `NPBG-${n.id}`, kind: 'NPBG', id: n.id, number: n.no_npbg, title: n.peminta ?? n.pelanggan ?? 'Delivery Order', subtitle: [n.pelanggan, n.divisi].filter(Boolean).join(' · '),
        stage: n.step === 'DIREKTUR' ? 'Director Approval' : bypassNpbg ? 'Director Approval (skips Manager)' : 'Manager Approval', date: n.tgl_npbg, urgent: false, preview: n.items.join(', ') })
    }
    for (const d of buying.data?.ppb ?? []) {
      out.push({ key: `PPB-${d.id}`, kind: 'PPB', id: d.id, number: d.no_ppb, title: d.peminta ?? 'PPB', subtitle: [`${d.lines} items`, d.divisi].filter(Boolean).join(' · '),
        stage: d.step === 'DIREKTUR' ? 'Director Approval' : bypassPpb ? 'Director Approval (skips Manager)' : 'Manager Approval', date: d.tgl_ppb, urgent: false, preview: d.items.join(', ') })
    }
    for (const d of buying.data?.pi ?? []) {
      out.push({ key: `PI-${d.id}`, kind: 'PI', id: d.id, number: d.number, title: d.submitted_by ?? 'Purchasing', subtitle: `${d.items_count} items · ${d.vendors_count} vendors`,
        stage: 'Director picks vendor', date: d.submitted_at, urgent: false, preview: [d.items.join(', '), d.note].filter(Boolean).join(' · ') })
    }
    for (const p of buying.data?.po ?? []) {
      out.push({ key: `PO-${p.id}`, kind: 'PO', id: p.id, number: p.number, title: p.vendor ?? 'PO', subtitle: `${p.items_count} items${p.off_pick ? ` · ${p.off_pick} not Director pick` : ''}${p.from_ppb ? ` · from Purchase Request ${p.from_ppb}` : ''}`,
        stage: 'Director Approval', date: p.date, urgent: false, amount: p.total, preview: `${rupiah(p.total)}${p.off_pick ? ` · ${p.off_pick} not Director pick` : ''}` })
    }
    for (const a of buying.data?.adj ?? []) {
      out.push({ key: `SADJ-${a.id}`, kind: 'ADJ', id: a.id, number: a.number, title: a.created_by ?? 'Stock Adjustment', subtitle: [a.warehouse, a.reason, `${a.differ} items differ`].filter(Boolean).join(' · '),
        stage: 'Manager / Director Approval', date: a.submitted_at, urgent: false, preview: `${a.lines} items` })
    }
    for (const o of buying.data?.so ?? []) {
      out.push({ key: `SO-${o.id}`, kind: 'SO', id: o.id, number: o.number, title: o.customer, subtitle: [`${o.lines} items`, o.responsible].filter(Boolean).join(' · '),
        stage: o.step === 'DIREKTUR' ? 'Director Approval' : !hasPermission('so.approve_manager') ? 'Director Approval (skips Manager)' : 'Manager Approval', date: o.submitted_at, urgent: false, amount: o.total, preview: `${rupiah(o.total)} · ${o.items.join(', ')}` })
    }
    for (const q of buying.data?.sq ?? []) {
      out.push({ key: `SQ-${q.id}`, kind: 'SQ', id: q.id, number: q.number, title: q.customer, subtitle: [`${q.lines} lines`, q.revision ? `revision ${q.revision}` : null, q.responsible].filter(Boolean).join(' · '),
        stage: 'Director Approval', date: q.submitted_at, urgent: false, amount: q.total, preview: `${rupiah(q.total)} · ${q.items.join(', ')}` })
    }
    for (const c of buying.data?.ric ?? []) {
      out.push({ key: `RIC-${c.id}`, kind: 'RIC', id: c.id, number: c.no_ri ?? 'Receipt', title: c.item ?? c.code ?? 'Receipt', subtitle: c.cancels ? 'Cancel the line' : `${fmtQty(c.old_qty)} → ${fmtQty(c.new_qty)} ${c.unit ?? ''}`,
        stage: 'Manager / Director Approval', date: c.requested_at, urgent: false, preview: `${c.requested_by ?? ''}: ${c.reason}` })
    }
    for (const m of buying.data?.mfg ?? []) {
      const skips = !hasPermission(m.type === 'MO' ? 'mrp.approve_manager' : 'disassembly.approve_manager')
      out.push({ key: `${m.type}-${m.id}`, kind: 'MFG', id: m.id, number: m.number, title: m.product ?? '-', subtitle: [`${fmtQty(m.qty)} ${m.unit ?? ''}`, m.bom ?? 'without BoM', m.responsible].filter(Boolean).join(' · '),
        stage: m.step === 'DIREKTUR' ? 'Director Approval' : skips ? 'Director Approval (skips Manager)' : 'Manager Approval', date: m.submitted_at, urgent: m.urgent, preview: m.items.join(', ') })
    }
    for (const o of adjustments.data?.data ?? []) {
      out.push({ key: `ADJ-${o.id}`, kind: 'ADJ', id: o.id, number: o.number, title: o.warehouse ? `${o.warehouse.code}${o.warehouse.name ? ` — ${o.warehouse.name}` : ''}` : 'Stock Opname',
        subtitle: [o.reviewer ? `sent by ${o.reviewer}` : null, o.diff_count != null ? `${o.diff_count} items differ` : null].filter(Boolean).join(' · '),
        stage: 'Manager / Director Approval', date: o.scheduled_date, urgent: false, preview: `${o.items_count ?? 0} items counted` })
    }
    // urgent first, then the oldest
    return out.sort((a, b) => Number(b.urgent) - Number(a.urgent) || String(a.date ?? '').localeCompare(String(b.date ?? '')))
  }, [requests.data, buying.data, decided.data, adjustments.data, tab, bypassNpbg, bypassPpb, hasPermission])

  // a module picked whose last task is done shows all again
  const kind = pickedKind && tasks.some((t) => t.kind === pickedKind) ? pickedKind : ''
  const counts = useMemo(() => tasks.reduce((m, t) => ({ ...m, [t.kind]: (m[t.kind] ?? 0) + 1 }), {} as Partial<Record<Kind, number>>), [tasks])
  const shown = tasks.filter((t) => (!kind || t.kind === kind)
    && matchesWords(`${t.number} ${t.title} ${t.subtitle} ${t.preview}`, search))

  // the open task: ?sel=KIND-id (or ?focus=<request id> from a notification)
  const focus = params.get('focus')
  const selKey = params.get('sel') ?? (focus ? `REQUEST-${focus}` : null)
  const selected = tasks.find((t) => t.key === selKey) ?? null
  const select = (key: string | null) => setParams((p) => { const n = new URLSearchParams(p); n.delete('focus'); if (key) n.set('sel', key); else n.delete('sel'); return n }, { replace: true })
  // desktop: keep something open
  // the first task as the list shows it (grouped per module)
  const firstShown = ORDER.flatMap((k) => shown.filter((t) => t.kind === k))[0]
  // a link names a document: its list may still be on the way, so do not open another one meanwhile
  const awaited = selKey !== null && (requests.isLoading || buying.isLoading || decided.isLoading || adjustments.isLoading)
  useEffect(() => {
    if (!selected && !awaited && firstShown && window.matchMedia('(min-width: 1024px)').matches) select(firstShown.key)
  }, [selected, awaited, firstShown?.key]) // eslint-disable-line react-hooks/exhaustive-deps

  const loading = (requests.isLoading && !requests.data) || (buying.isLoading && !buying.data && buying.fetchStatus !== 'idle') || (decided.isLoading && decided.fetchStatus !== 'idle')

  return (
    <div className="space-y-4">
      <PageHeader title="Approval" icon={<ClipboardCheck className="size-5" />} />

      <div className="flex flex-col gap-3 sm:flex-row sm:items-center sm:justify-between">
        <div className="inline-flex w-fit rounded-lg border bg-muted/50 p-0.5" role="tablist">
          {([['todo', 'Action needed'], ['done', 'History']] as const).map(([k, label]) => (
            <button key={k} type="button" role="tab" aria-selected={tab === k}
              onClick={() => { setParams(k === 'todo' ? {} : { tab: k }, { replace: true }); setKind('') }}
              className={cn('rounded-md px-3 py-1.5 text-sm font-medium transition-colors', tab === k ? 'bg-card text-foreground ring-1 ring-border' : 'text-muted-foreground hover:text-foreground')}>
              {label}{k === 'todo' && tab === 'todo' && tasks.length > 0 ? ` (${tasks.length})` : ''}
            </button>
          ))}
        </div>
        <div className="relative sm:w-72">
          <Search className="pointer-events-none absolute left-3 top-1/2 size-4 -translate-y-1/2 text-muted-foreground" />
          <Input className="pl-9" value={search} onChange={(e) => setSearch(e.target.value)} placeholder="Search number, name, item…" aria-label="Search" />
        </div>
      </div>

      {/* only one module's tasks */}
      {ORDER.filter((k) => counts[k]).length > 1 && (
        <div className="flex gap-2 overflow-x-auto pb-1 sm:flex-wrap sm:pb-0" role="group" aria-label="Modules">
          {([['', 'All', tasks.length], ...ORDER.filter((k) => counts[k]).map((k) => [k, KIND[k].label, counts[k]!])] as [Kind | '', string, number][]).map(([k, label, n]) => (
            <button key={k} type="button" onClick={() => setKind(k)} aria-pressed={kind === k} title={k ? KIND[k].what : undefined}
              className={cn('inline-flex h-8 shrink-0 items-center gap-1.5 rounded-full border px-3 text-[13px] transition-colors', kind === k ? 'border-primary bg-primary font-medium text-primary-foreground' : 'bg-card hover:bg-muted')}>
              {label} <span className={cn('text-xs tabular-nums', kind === k ? 'text-primary-foreground/80' : 'text-muted-foreground')}>{n}</span>
            </button>
          ))}
        </div>
      )}

      <div className={cn('grid gap-4 lg:items-start', (loading || shown.length > 0) && 'lg:grid-cols-[minmax(0,340px)_minmax(0,1fr)]')}>
        {/* the inbox; nothing in it: that alone, no second empty box */}
        <Card className={cn('overflow-hidden', selected && 'hidden lg:block')}>
          {loading && (
            <ul className="divide-y" aria-busy="true" aria-label="Loading">
              {[0, 1, 2, 3].map((i) => (
                <li key={i} className="flex gap-3 px-4 py-3">
                  <span className="size-8 shrink-0 animate-pulse rounded-md bg-muted" />
                  <span className="flex-1 space-y-2 pt-0.5"><span className="block h-3.5 w-2/3 animate-pulse rounded bg-muted" /><span className="block h-3 w-1/3 animate-pulse rounded bg-muted" /><span className="block h-3 w-5/6 animate-pulse rounded bg-muted" /></span>
                </li>
              ))}
            </ul>
          )}
          {!loading && shown.length === 0 && (
            <div className="flex flex-col items-center gap-2 px-4 py-16 text-center">
              <span className="flex size-12 items-center justify-center rounded-full bg-emerald-50 text-emerald-600"><CheckCheck className="size-6" /></span>
              <p className="font-medium">{tab === 'todo' ? 'All clear, nothing is waiting for you' : 'No history yet'}</p>
            </div>
          )}
          <div className="lg:max-h-[calc(100vh-250px)] overflow-y-auto">
            {ORDER.filter((k) => shown.some((t) => t.kind === k)).map((k) => {
              const K = KIND[k]
              const rows = shown.filter((t) => t.kind === k)
              return (
                <section key={k} aria-label={K.label}>
                  {/* the module heading: sticky while its tasks scroll */}
                  {ORDER.filter((x) => shown.some((t) => t.kind === x)).length > 1 && <div className="sticky top-0 z-[1] flex items-center gap-2 border-b bg-muted/60 px-4 py-1.5 text-xs font-semibold text-foreground/80 backdrop-blur">
                    <K.icon className="size-3.5" /> {K.label} <span className="font-normal text-muted-foreground">· {rows.length}</span>
                  </div>}
                  <ul className="divide-y">
                    {rows.map((t) => {
                      const a = age(t.date)
                      return (
                        <li key={t.key}>
                          <button type="button" onClick={() => select(t.key)}
                            className={cn('w-full px-4 py-2.5 text-left transition-colors hover:bg-muted/50', selected?.key === t.key && 'bg-primary/5 shadow-[inset_3px_0_0_hsl(var(--primary))]')}>
                            <span className="flex items-baseline justify-between gap-2">
                              <span className="truncate text-sm font-semibold">{t.title}</span>
                              {tab === 'done' ? <span className="shrink-0 text-xs text-muted-foreground">{fmtDate(t.date)}</span>
                                : a.text && <span className={cn('shrink-0 text-xs', a.late ? 'font-semibold text-red-600' : 'text-muted-foreground')}>{a.text}</span>}
                            </span>
                            <span className="mt-0.5 flex items-baseline justify-between gap-2 text-[13px] text-muted-foreground">
                              <span className="truncate">{t.number}</span>
                              {t.amount != null && <span className="shrink-0 tabular-nums text-foreground">{rupiah(t.amount)}</span>}
                            </span>
                            {t.subtitle && <span className="block truncate text-xs text-muted-foreground">{t.subtitle}</span>}
                            <span className="mt-1 flex flex-wrap items-center gap-x-2 gap-y-1 text-[11px]">
                              <span className="font-medium text-amber-800 dark:text-amber-400">{t.stage}</span>
                              {t.request?.origin && !isSale(t.request) && <OriginBadge origin={t.request.origin} withNumber />}
                              {t.urgent && <span className="rounded bg-red-50 px-1.5 py-0.5 font-semibold text-red-700">Urgent</span>}
                            </span>
                          </button>
                        </li>
                      )
                    })}
                  </ul>
                </section>
              )
            })}
          </div>
        </Card>

        {/* the open document */}
        <div className={cn('min-w-0', !selected && 'hidden', !selected && (loading || shown.length > 0) && 'lg:block')}>
          {selected ? (
            <TaskDetail key={selected.key} task={selected} history={tab === 'done'} onBack={() => select(null)} onDone={() => select(null)} />
          ) : (
            <Card className="flex flex-col items-center gap-2 border-dashed py-24 text-center text-muted-foreground">
              <Inbox className="size-10 text-muted-foreground/50" />
              <p>Select a task on the left.</p>
            </Card>
          )}
        </div>
      </div>
    </div>
  )
}

/** Header of a document (SAP object header): what, who, the stage, and the actions. */
function DetailHeader({ task, onBack, link, actions }: { task: Task; onBack: () => void; link: string; actions?: React.ReactNode }) {
  const K = KIND[task.kind]
  return (
    <div className="flex flex-col gap-4 border-b p-4 sm:p-5">
      <button type="button" onClick={onBack} className="flex items-center gap-1 text-sm text-muted-foreground hover:text-foreground lg:hidden"><ArrowLeft className="size-4" /> Back</button>
      <div className="flex flex-col gap-3 sm:flex-row sm:items-start sm:justify-between">
        <div className="min-w-0 space-y-1">
          <div className="flex flex-wrap items-center gap-2 text-xs">
            <span className={cn('rounded px-1.5 py-0.5 font-medium', K.tone)} title={K.what}>{K.label}</span>
            <span className="font-medium text-amber-800 dark:text-amber-400">{task.stage}</span>
            {task.urgent && <span className="rounded bg-red-50 px-1.5 py-0.5 font-semibold text-red-700">Urgent</span>}
          </div>
          <h2 className="text-xl font-semibold leading-tight tracking-tight">{task.title}</h2>
          <p className="text-sm text-muted-foreground">{task.number}{task.subtitle ? ` · ${task.subtitle}` : ''}</p>
        </div>
        <div className="flex shrink-0 flex-col gap-2 sm:items-end">
          {task.amount != null && <div className="text-xl font-semibold tabular-nums leading-tight">{rupiah(task.amount)}</div>}
          <Link to={link} className="inline-flex items-center gap-1 text-sm text-primary hover:underline">Open document <ExternalLink className="size-3.5" /></Link>
        </div>
      </div>
      {actions}
    </div>
  )
}

/** The "Field: value" grid of an object page. */
function Facts({ items }: { items: [string, React.ReactNode][] }) {
  return (
    <dl className="grid grid-cols-2 gap-x-6 gap-y-4 p-4 text-sm sm:p-5 lg:grid-cols-4">
      {/* a long text (an address) takes half the width */}
      {items.filter(([, v]) => v != null && v !== '' && v !== '-').map(([k, v]) => <div key={k} className={cn('min-w-0', typeof v === 'string' && v.length > 40 && 'col-span-2')}><dt className="text-xs text-muted-foreground">{k}</dt><dd className="mt-0.5 break-words font-medium">{v}</dd></div>)}
    </dl>
  )
}

/** numericFrom: the first column of numbers (right-aligned); default the last two */
function LinesTable({ head, rows, numericFrom, rowClass }: { head: string[]; rows: React.ReactNode[][]; numericFrom?: number; rowClass?: (i: number) => string | false | undefined }) {
  const from = numericFrom ?? head.length - 2
  return (
    <div className="overflow-x-auto border-t">
      <table className="w-full text-sm">
        <thead className="whitespace-nowrap bg-muted/40 text-left text-xs text-muted-foreground">
          <tr>{head.map((h, i) => <th key={h} className={cn('px-4 py-2 font-medium', i > 0 && i >= from && 'text-right')}>{h}</th>)}</tr>
        </thead>
        <tbody className="divide-y">
          {rows.map((r, i) => <tr key={i} className={cn('align-top transition-colors', rowClass?.(i))}>{r.map((c, j) => <td key={j} className={cn('px-4 py-2.5', j > 0 && j >= from && 'whitespace-nowrap text-right tabular-nums')}>{c}</td>)}</tr>)}
        </tbody>
      </table>
    </div>
  )
}

/** The notes of the document, read and written by everybody who may open it; nothing for one who may not. */
function TaskNotes({ type, id }: { type: DocType; id: number }) {
  const feed = useFeed(type, id)
  if (feed.isLoading || feed.isError) return null
  return <Chatter type={type} id={id} className="lg:max-h-[36rem]" />
}

function TaskDetail(props: { task: Task; history: boolean; onBack: () => void; onDone: () => void }) {
  const doc = docOf(props.task)
  return (
    <div className="space-y-4">
      <TaskBody {...props} />
      {doc && <TaskNotes key={props.task.key} type={doc} id={props.task.id} />}
    </div>
  )
}

function TaskBody({ task, history, onBack, onDone }: { task: Task; history: boolean; onBack: () => void; onDone: () => void }) {
  if (task.kind === 'PPB') return <PpbDetail task={task} onBack={onBack} onDone={onDone} />
  if (task.kind === 'NPBG') return <NpbgDetail task={task} onBack={onBack} onDone={onDone} />
  if (task.kind === 'PI') return <PiDetail task={task} onBack={onBack} onDone={onDone} />
  if (task.kind === 'PO') return <PoDetail task={task} onBack={onBack} onDone={onDone} />
  if (task.kind === 'SO') return <SoApproval task={task} onBack={onBack} onDone={onDone} />
  if (task.kind === 'SQ') return <SqApproval task={task} onBack={onBack} onDone={onDone} />
  if (task.key.startsWith('MO-')) return <MoApproval task={task} onBack={onBack} onDone={onDone} />
  if (task.key.startsWith('DSA-')) return <DsaApproval task={task} onBack={onBack} onDone={onDone} />
  if (task.key.startsWith('SADJ-')) return <StockAdjDetail task={task} onBack={onBack} onDone={onDone} />
  if (task.kind === 'RIC') return <RiCorrectionApproval task={task} onBack={onBack} onDone={onDone} />
  if (task.kind === 'ADJ') return <AdjDetail task={task} onBack={onBack} onDone={onDone} />
  const r = task.request!
  const gudang = task.kind === 'GUDANG' || task.kind === 'SHIP'
  const lines = gudang ? r.lines.filter((l) => l.remaining > 0) : r.lines.filter((l) => l.decision === 'NPBG' || history)
  return <RequestDetail task={task} r={r} gudang={gudang} lines={lines} history={history} onBack={onBack} onDone={onDone} />
}

function RequestDetail({ task, r, gudang, lines, history, onBack, onDone }: {
  task: Task; r: ApprovalRow; gudang: boolean; lines: ApprovalRow['lines']; history: boolean; onBack: () => void; onDone: () => void
}) {
  // the automatic note of a document's request only repeats that document (Source)
  const purpose = r.origin && r.note?.includes(r.origin.number) ? null : r.note
  // the inbox refreshes itself (stock included): when it last did
  const live = useApprovals(history ? 'done' : 'todo')
  // Gudang: what is handed over, fixed in the table before the serah terima
  const [draft] = useState<HandoverDraft>({ qty: {}, drop: {} })
  const openF = gudang && !history ? r.fulfillments?.find((f) => f.status !== 'DISERAHKAN') ?? null : null
  const waiting = openF ? lines.filter((l) => !openF.lines.some((fl) => fl.line_id === l.id)) : lines
  // Manager / Direktur do not change quantities: "Revisi" sends it to admin gudang to revise them
  const approvedOf = (l: ApprovalRow['lines'][number]) => Number(l.approved_qty ?? l.qty)
  // what the requester asked, in their own words: picking one lights up its verified items on the right
  const askedOf = (l: ApprovalRow['lines'][number]) => (l.deskripsi_peminta ?? l.deskripsi_barang ?? '').trim()
  const keyOf = (l: ApprovalRow['lines'][number]) => askedOf(l).toLowerCase()
  const asked = Object.values(r.lines.reduce<Record<string, { key: string; name: string; qty: number; unit: string | null; n: number; askedQty: number; askedUnit: string }>>((m, l) => {
    const k = keyOf(l)
    const a = askedQty(l)
    m[k] ??= { key: k, name: askedOf(l), qty: 0, unit: l.satuan, n: 0, askedQty: 0, askedUnit: a.unit }
    m[k].qty += Number(l.qty)
    m[k].askedQty += a.qty
    m[k].n += 1
    return m
  }, {})).map((g) => ({ ...g, name: `${g.name} ${fmtQty(g.askedQty)}${g.askedUnit ? ` ${g.askedUnit}` : ''}` }))
  return (
    <Card className="overflow-hidden">
      <DetailHeader task={task} onBack={onBack} link={`/item-requests/${r.id}`}
        actions={!history && (
          // empty:hidden: no action for this user at this stage → no empty grey box under the header
          <div className="flex flex-wrap items-center justify-between gap-3 rounded-lg bg-muted/40 p-3 empty:hidden">
            <ApprovalActions req={r} onDone={onDone} handover={openF ? draft : undefined} />
          </div>
        )} />
      <Facts items={[...((isSale(r) ? [['Delivery address', r.origin?.address]] : []) as [string, React.ReactNode][]), ['Source', r.origin ? <OriginBadge origin={r.origin} withNumber /> : r.source_label ?? '-'], ['Verified by', r.verified_step?.user_name], ['Request date', fmtDate(r.request_date)], ['Needed', fmtDate(r.needed_date)]]} />
      {(purpose || r.verify_note) && (
        <dl className="grid grid-cols-[6.5rem_minmax(0,1fr)] gap-x-3 gap-y-1.5 border-t px-4 py-3 text-sm">
          {purpose && <><dt className="text-muted-foreground">Purpose</dt><dd className="whitespace-pre-wrap">{purpose}</dd></>}
          {r.verify_note && <><dt className="text-muted-foreground">Admin note</dt><dd className="whitespace-pre-wrap">{r.verify_note}</dd></>}
        </dl>
      )}
      {r.proxy && (
        <p className="border-t bg-emerald-50/60 px-4 py-3 text-sm">
          <span className="text-emerald-700">Picked up by representative: </span><b>{r.proxy.name}</b>
          <span className="text-muted-foreground"> · scan its QR at handover (valid until {new Date(r.proxy.expires_at).toLocaleString('en-GB', { day: 'numeric', month: 'short', hour: '2-digit', minute: '2-digit' })})</span>
        </p>
      )}
      {/* the requester's images: Manager, Direktur and Gudang see what is asked */}
      {(r.images?.length ?? 0) > 0 && (
        <div className="space-y-1.5 border-t px-4 py-3">
          <div className="text-xs text-muted-foreground">Image from requester</div>
          <RequestImages requestId={r.id} slots={r.images} />
        </div>
      )}
      {openF && (
        // Gudang: only what is handed over (default: the approved NPBG quantity, can be lowered)
        <div className="border-t">
          <div className="px-4 pb-1 pt-3 text-xs text-muted-foreground">Delivery Order <span className="">{openF.no_npbg}</span>{openF.seq > 1 ? ` (#${openF.seq})` : ''}</div>
          {/* the same view as the other approvals, without the bought (PPB) split: all of it leaves the stock */}
          <GudangPicks r={r} lines={r.lines.filter((l) => openF.lines.some((fl) => fl.line_id === l.id))} asked={asked} keyOf={keyOf} forGudang
            approvedOf={(l) => openF.lines.filter((fl) => fl.line_id === l.id).reduce((n, fl) => n + Number(fl.qty), 0)} />
        </div>
      )}
      {gudang && !history && (
        <p className="border-t px-4 py-2 text-right text-xs text-muted-foreground">
          Real-time stock{live.dataUpdatedAt ? `, updated ${new Date(live.dataUpdatedAt).toLocaleTimeString('en-GB', { hour: '2-digit', minute: '2-digit', second: '2-digit' })}` : ''}
        </p>
      )}
      {gudang ? (!openF && waiting.length > 0 && (
        <GudangPicks r={r} lines={waiting} asked={asked} keyOf={keyOf} approvedOf={(l) => Number(l.remaining)} forGudang />
      )) : (
        <GudangPicks r={r} lines={lines} asked={asked} keyOf={keyOf} approvedOf={approvedOf} />
      )}
      {r.last_step && !gudang && (
        <p className="border-t px-4 py-3 text-xs text-muted-foreground">Last step: {stepText(r.last_step.action, r.last_step.note, r.last_step.stage)}{isAutoApproval(r.last_step.note) ? '' : ` · ${r.last_step.user_name ?? 'System'}`}{r.last_step.note && !isAutoApproval(r.last_step.note) ? ` · ${r.last_step.note}` : ''}</p>
      )}
    </Card>
  )
}

/**
 * What admin gudang picked, per item the requester asked — Manager and Direktur alike: one row per asked
 * item ("sabun · 10 PCS · 1 barang dipilih · 10/10 ✓"); a click drops it down to its picked Master Produk
 * items in columns (qty, stock, from stock = NPBG, bought = PPB). The final split is made after the Direktur.
 */
function GudangPicks({ r, lines, asked, keyOf, approvedOf, forGudang }: {
  r: ApprovalRow; lines: ApprovalRow['lines']; asked: { key: string; name: string; qty: number; unit: string | null }[]
  keyOf: (l: ApprovalRow['lines'][number]) => string; approvedOf: (l: ApprovalRow['lines'][number]) => number
  /** Gudang: only what is handed over (no from-stock / bought split — buying is not its task) */
  forGudang?: boolean
}) {
  const round = (n: number) => Math.round(n * 100) / 100
  const split = (l: ApprovalRow['lines'][number]) => {
    const need = approvedOf(l)
    const npbg = l.item_id ? Math.min(need, Math.max(0, l.available ?? 0)) : 0
    return { need, npbg, ppb: round(need - npbg) }
  }
  const groups = asked.map((a) => ({ ...a, lines: lines.filter((l) => keyOf(l) === a.key) })).filter((g) => g.lines.length > 0)
  const [open, setOpen] = useState<Record<string, boolean>>({})
  const allOpen = groups.length > 0 && groups.every((g) => open[g.key])
  const all = lines.map(split)
  const fromStock = round(all.reduce((n, x) => n + x.npbg, 0))
  const bought = round(all.reduce((n, x) => n + x.ppb, 0))

  return (
    <div className="space-y-4 border-t px-4 py-4">
      <div className="flex flex-wrap items-baseline gap-x-3 gap-y-1">
        <h3 className="text-[15px] font-semibold">{forGudang ? 'To hand over' : 'Items'} <span className="font-normal text-muted-foreground">· {lines.length}</span></h3>
        <span className="text-xs text-muted-foreground">
          {!forGudang && <>
            From stock <b className="text-emerald-700">{fmtQty(fromStock)}</b>
            {bought > 0 && <> · To buy <b className="text-indigo-700">{fmtQty(bought)}</b></>}
          </>}
        </span>
        <button type="button" className="ml-auto text-xs font-medium text-primary hover:underline" onClick={() => setOpen(allOpen ? {} : Object.fromEntries(groups.map((g) => [g.key, true])))}>
          {allOpen ? 'Close all' : 'Open all'}
        </button>
      </div>

      <div className="divide-y overflow-hidden rounded-lg border bg-card">
        {groups.map((g) => {
          const total = round(g.lines.reduce((n, l) => n + approvedOf(l), 0))
          const ok = Math.abs(total - g.qty) < 0.005
          const isOpen = !!open[g.key]
          return (
            <div key={g.key}>
              {/* the asked item: click to drop down its picks */}
              <button type="button" onClick={() => setOpen((o) => ({ ...o, [g.key]: !o[g.key] }))} aria-expanded={isOpen}
                className={cn('flex w-full items-center gap-3 px-4 py-3 text-left transition-colors hover:bg-muted/40', isOpen && 'bg-blue-50/70')}>
                <ChevronDown className={cn('size-4 shrink-0 text-muted-foreground transition-transform', !isOpen && '-rotate-90')} />
                <span className="min-w-0 flex-1">
                  <span className="block truncate font-semibold">{g.name}</span>
                  {!forGudang && <span className="block text-xs text-muted-foreground">{g.lines.length} items picked by warehouse</span>}
                  {/* given less than asked on purpose: admin gudang's reason */}
                  {g.lines.find((l) => l.short_reason)?.short_reason && <span className="block text-xs text-amber-700">Reason: {g.lines.find((l) => l.short_reason)!.short_reason}</span>}
                </span>
                <span className="shrink-0 text-right text-sm tabular-nums">
                  <span className="font-semibold">{fmtQty(g.qty)}</span> <span className="text-xs text-muted-foreground">{g.unit ?? ''}</span>
                  <span className={cn('block text-xs font-medium', ok ? 'text-emerald-700' : 'text-amber-700')}>{fmtQty(total)} / {fmtQty(g.qty)}{ok ? ' ✓' : ' given less'}</span>
                </span>
              </button>

              {isOpen && (
                // phone: one small card per pick (no table wider than the screen)
                <ul className="divide-y border-t bg-muted/10 sm:hidden">
                  {g.lines.map((l) => {
                    const x = split(l)
                    return (
                      <li key={l.id} className="space-y-2 px-4 py-3 text-sm">
                        <div className="flex items-start justify-between gap-3">
                          <div className="min-w-0"><div className="break-words font-medium leading-snug">{l.item_description ?? l.deskripsi_barang}</div>
                            <div className="text-xs text-muted-foreground"><span className="">{l.kode_barang ?? '-'}</span>{l.note ? ` · ${l.note}` : ''}</div></div>
                          <LineImagesCell requestId={r.id} lineId={l.id} slots={l.images} />
                        </div>
                        <dl className={cn('grid gap-1 text-center text-xs', forGudang ? 'grid-cols-2' : 'grid-cols-4')}>
                          {([['Stock', l.available == null ? '?' : fmtQty(l.available), l.available == null ? '' : (l.available ?? 0) >= x.need ? 'text-emerald-700' : 'text-red-600'],
                            ...(forGudang ? [['Handed Over', <b>{fmtQty(x.need)}</b>, '']] : [['Requested', <b>{fmtQty(x.need)}</b>, ''], ['Handed Over', fmtQty(x.npbg), 'font-semibold text-emerald-700'], ['Purchased', fmtQty(x.ppb), 'font-semibold text-indigo-700']])] as [string, React.ReactNode, string][]).map(([k, val, tone]) => (
                            <div key={k} className="rounded-md bg-card px-1 py-1.5 ring-1 ring-inset ring-border"><dt className="text-[11px] text-muted-foreground">{k}</dt><dd className={cn('mt-0.5 tabular-nums', tone)}>{val}</dd></div>
                          ))}
                        </dl>
                      </li>
                    )
                  })}
                </ul>
              )}
              {isOpen && (
                <div className="hidden overflow-x-auto border-t bg-muted/10 sm:block">
                  <table className={cn('w-full text-sm', forGudang ? 'min-w-[420px]' : 'min-w-[520px]')}>
                    <thead className="whitespace-nowrap text-left text-xs text-muted-foreground">
                      <tr className="border-b">
                        <th className="py-2 pl-11 pr-3 font-medium">Selected items</th>
                        <th className="px-3 py-2 text-right font-medium">Stock</th>
                        <th className="px-3 py-2 text-right font-medium">{forGudang ? 'Handed Over' : 'Requested'}</th>
                        {!forGudang && <>
                          <th className="px-3 py-2 text-right font-medium" title="Issued from stock and handed over (estimate)">Handed Over</th>
                          <th className="px-3 py-2 text-right font-medium" title="Purchased through Purchase Request until Receipt (estimate)">Purchased</th>
                        </>}
                        <th className="px-4 py-2 text-right font-medium">Image</th>
                      </tr>
                    </thead>
                    <tbody className="divide-y">
                      {g.lines.map((l) => {
                        const x = split(l)
                        return (
                          <tr key={l.id} className="align-top">
                            <td className="py-2.5 pl-11 pr-3"><div className="font-medium leading-snug">{l.item_description ?? l.deskripsi_barang}</div>
                              <div className="text-xs text-muted-foreground"><span className="">{l.kode_barang ?? '-'}</span>{l.note ? ` · ${l.note}` : ''}</div></td>
                            <td className="whitespace-nowrap px-3 py-2.5 text-right"><StockCell onHand={l.on_hand} free={l.available} tone={l.available == null ? 'text-muted-foreground' : (l.available ?? 0) >= x.need ? 'text-emerald-700' : 'text-red-600'} /></td>
                            <td className="whitespace-nowrap px-3 py-2.5 text-right tabular-nums"><b>{fmtQty(x.need)}</b> <span className="text-xs text-muted-foreground">{l.satuan ?? ''}</span></td>
                            {!forGudang && <>
                              <td className="whitespace-nowrap px-3 py-2.5 text-right font-semibold tabular-nums text-emerald-700">{fmtQty(x.npbg)}</td>
                              <td className="whitespace-nowrap px-3 py-2.5 text-right font-semibold tabular-nums text-indigo-700">{fmtQty(x.ppb)}</td>
                            </>}
                            <td className="px-4 py-2"><div className="flex justify-end"><LineImagesCell requestId={r.id} lineId={l.id} slots={l.images} /></div></td>
                          </tr>
                        )
                      })}
                    </tbody>
                  </table>
                </div>
              )}
            </div>
          )
        })}
      </div>
    </div>
  )
}

/**
 * Approve / Revisi (back to the admin who made it, with a required note) / Tolak — the same bar for PPB,
 * NPBG and PO. Every change goes through Revisi: the approver does not edit the document.
 */
/** A Stock Adjustment: the variances of the Stock Opname, posted to the Stock Ledger once approved (or sent back to review). */
function AdjDetail({ task, onBack, onDone }: { task: Task; onBack: () => void; onDone: () => void }) {
  const { data: o, isLoading } = useOpnameDetail(task.id)
  const act = useFlowActions(task.id)
  const busy = act.approve.isPending || act.reject.isPending
  const lines = (o?.lines ?? []).filter((l) => l.review_status !== 'REJECTED' && l.variance != null && l.variance !== 0)
  const [gone, setGone] = useState<Record<number, string[]>>({})
  const snLines = lostLines(lines, (l) => ({ id: l.id, code: l.item_code, label: l.description, diff: l.variance, sn: l.manage_sn }))
  return (
    <div className="space-y-4">
      <DetailHeader task={task} onBack={onBack} link={`/stock-opnames/${task.id}`} />
      {isLoading || !o ? <div className="flex h-32 items-center justify-center"><Loader2 className="size-5 animate-spin text-muted-foreground" /></div> : (
        <>
          <Facts items={[
            ['Warehouse', o.warehouse ? `${o.warehouse.code} — ${o.warehouse.name}` : '—'],
            ['Counted', `${o.summary.counted} of ${o.summary.lines} items`],
            ['Differ', `${lines.length} items (+${fmtQty(o.summary.plus_qty)} / ${fmtQty(o.summary.minus_qty)})`],
            ['Sent by', `${o.reviewer ?? '—'}${o.approval_requested_at ? ` · ${fmtDate(o.approval_requested_at)}` : ''}`],
            ...(o.review_note ? [['Reviewer note', o.review_note] as [string, React.ReactNode]] : []),
          ]} />
          {lines.length === 0 ? <p className="rounded-lg border bg-card px-4 py-6 text-center text-sm text-muted-foreground">No variance: approving closes the count without changing stock.</p> : (
            <LinesTable head={['Item', 'Book', 'Counted', 'Adjustment', 'Note']} numericFrom={1}
              rows={lines.map((l) => [
                <span key="i"><span className="block font-medium">{l.description ?? '-'}</span><span className="text-xs text-muted-foreground">{l.item_code} · {l.uom ?? ''}</span></span>,
                fmtQty(l.system_qty), fmtQty(l.physical_qty),
                <span key="v" className={cn('font-semibold', (l.variance ?? 0) > 0 ? 'text-emerald-700' : 'text-red-600')}>{(l.variance ?? 0) > 0 ? '+' : ''}{fmtQty(l.variance)}</span>,
                <span key="n" className="text-xs text-muted-foreground">{l.review_note ?? l.note ?? ''}</span>,
              ])} />
          )}
          {/* already decided (opened from the History): only read */}
          {o.status === 'WAITING_APPROVAL' && <><LostSerials lines={snLines} value={gone} onChange={setGone} />
          <DecisionBar approveLabel="Approve & Post to stock" rejectLabel="Send back to review" busy={busy} withNote
            onApprove={(note) => act.approve.mutate({ note, serials: snLines.length ? gone : undefined }, { onSuccess: onDone, onError: (e) => toast.fromError(e, apiErrorMessage(e)) })}
            onReject={(note) => act.reject.mutate({ note }, { onSuccess: onDone, onError: (e) => toast.fromError(e, apiErrorMessage(e)) })} /></>}
        </>
      )}
    </div>
  )
}

/** A receipt correction / cancellation: approving changes the receipt, the stock and the PO at once. */
function RiCorrectionApproval({ task, onBack, onDone }: { task: Task; onBack: () => void; onDone: () => void }) {
  const { data: c, isLoading, isError, error } = useRiCorrection(task.id)
  const decide = useDecideRiCorrection()
  if (isError) return <Card className="py-24 text-center text-sm text-destructive">{apiErrorMessage(error)}</Card>
  if (isLoading || !c) return <Card className="flex justify-center py-24"><Loader2 className="size-6 animate-spin text-muted-foreground" /></Card>
  const run = (action: 'approve' | 'reject', note?: string | null) =>
    decide.mutate({ id: task.id, action, note }, { onSuccess: () => { toast.success(correctionDone[action]); onDone() }, onError: (e) => toast.fromError(e, apiErrorMessage(e)) })
  const ri = c.ri
  const stockDown = c.old_stock_qty != null && c.new_stock_qty != null ? Math.round((c.old_stock_qty - c.new_stock_qty) * 100) / 100 : 0
  return (
    <Card className="overflow-hidden">
      <DetailHeader task={task} onBack={onBack} link={`/ri/${c.ri_id}`}
        actions={c.can.decide && <DecisionBar approveLabel={c.cancels ? 'Approve cancellation' : 'Approve correction'} rejectLabel="Reject" busy={decide.isPending} withNote
          onApprove={(note) => run('approve', note ?? null)} onReject={(reason) => run('reject', reason)} />} />
      <Facts items={[['Item', ri ? `${ri.deskripsi_barang ?? ''} (${ri.kode_barang ?? '-'})` : '-'], ['Change', <CorrectionChange key="c" c={c} unit={ri?.satuan ?? null} />],
        ['In stock', c.old_stock_qty != null && ri?.base_satuan ? `${fmtQty(c.old_stock_qty)} → ${fmtQty(c.new_stock_qty)} ${ri.base_satuan}` : '-'],
        ['Free stock now', ri?.free_stock != null ? `${fmtQty(ri.free_stock)} ${ri.base_satuan ?? ''}` : '-'],
        ['Receipt', ri ? [ri.tgl_ri ? fmtDate(ri.tgl_ri) : null, ri.vendor, ri.no_po ? `PO ${ri.no_po}` : null, ri.lokasi_gudang].filter(Boolean).join(' · ') : '-'],
        ['Asked by', `${c.requested_by ?? '-'} · ${fmtDate(c.requested_at)}`]]} />
      <p className="whitespace-pre-wrap border-t px-4 py-3 text-sm"><span className="text-muted-foreground">Reason: </span>{c.reason}</p>
      {stockDown > 0 && ri?.free_stock != null && stockDown > ri.free_stock + 0.0001 && (
        <p className="border-t bg-amber-50 px-4 py-2 text-sm text-amber-900 dark:bg-amber-950/40 dark:text-amber-200">Only {fmtQty(ri.free_stock)} {ri.base_satuan} free now, the correction takes {fmtQty(stockDown)}: approving will be refused until the goods are back.</p>
      )}
      {c.can.decide && <p className="border-t px-4 py-2 text-xs text-muted-foreground">Approving changes the receipt, the stock{ri?.no_po ? ', the PO’s received quantity' : ''} and the serial numbers at once.</p>}
    </Card>
  )
}

/** A Stock Adjustment document: approving it changes the stock at once. */
function StockAdjDetail({ task, onBack, onDone }: { task: Task; onBack: () => void; onDone: () => void }) {
  const { data: d, isLoading, isError, error } = useAdjustment(task.id)
  const act = useAdjAction()
  const [gone, setGone] = useState<Record<number, string[]>>({})
  if (isError) return <Card className="py-24 text-center text-sm text-destructive">{apiErrorMessage(error)}</Card>
  if (isLoading || !d) return <Card className="flex justify-center py-24"><Loader2 className="size-6 animate-spin text-muted-foreground" /></Card>
  const run = (action: AdjAction, data: { note?: string | null; reason?: string; serials?: Record<number, string[]> }) =>
    act.mutate({ id: task.id, action, data }, { onSuccess: () => { toast.success(adjDone(action)); onDone() }, onError: (e) => toast.fromError(e, apiErrorMessage(e)) })
  // items with serial numbers going down: which units are gone
  const snLines = lostLines(d.items, (l) => ({ id: l.id, code: l.code, label: l.description, diff: l.difference, sn: l.manage_sn }))
  return (
    <Card className="overflow-hidden">
      <DetailHeader task={task} onBack={onBack} link={`/stock-adjustments/${d.id}`}
        actions={d.can.decide && <DecisionBar approveLabel="Approve" rejectLabel="Reject" busy={act.isPending} withNote
          onApprove={(note) => run('approve', { note: note ?? null, ...(snLines.length ? { serials: gone } : {}) })} onReject={(reason) => run('reject', { reason })} />} />
      <Facts items={[['Warehouse', d.warehouse?.code], ['Reason', d.reason_label], ['Date', fmtDate(d.date)], ['Net difference', `${signed(d.net_qty)} (${d.differ} of ${d.lines_count} items)`]]} />
      {d.notes && <p className="whitespace-pre-wrap border-t px-4 py-3 text-sm"><span className="text-muted-foreground">Notes: </span>{d.notes}</p>}
      {d.conflicts.length > 0 && <ul className="list-disc border-t bg-amber-50 py-3 pl-9 pr-4 text-sm text-amber-900 dark:bg-amber-950/40 dark:text-amber-200">{d.conflicts.slice(0, 8).map((c) => <li key={c}>{c}</li>)}</ul>}
      <div className="border-t"><AdjLines d={d} /></div>
      {d.can.decide && snLines.length > 0 && <div className="border-t p-4"><LostSerials lines={snLines} value={gone} onChange={setGone} /></div>}
      <p className="border-t px-4 py-2 text-xs text-muted-foreground">Approving changes the stock at once.</p>
    </Card>
  )
}

function DecisionBar({ approveLabel, rejectLabel, busy, onApprove, onReject, onReturn, returnTo = 'admin', withNote }: {
  approveLabel: string; rejectLabel?: string; busy: boolean; onApprove: (note?: string) => void; onReject?: (note: string) => void; hint?: string
  /** Revisi: send it back for a revision (a note is required) */
  onReturn?: (note: string) => void
  /** who revises it (PO: purchasing) */
  returnTo?: string
  /** a note goes with the approval (everyone sees it) */
  withNote?: boolean
}) {
  const [rejecting, setRejecting] = useState<false | 'reject' | 'return'>(false)
  const [note, setNote] = useState('')
  const [approveNote, setApproveNote] = useState('')
  if (rejecting) {
    const back = rejecting === 'return'
    // an empty note is a validation (😆), not a greyed-out button
    const submit = () => {
      if (!note.trim()) return invalidTo(null, back ? 'A note is required: write why it is revised.' : 'The rejection reason is required.', 'Notes')
      if (back) onReturn?.(note.trim())
      else onReject?.(note.trim())
    }
    return (
      <div className={back ? 'space-y-2 rounded-lg border border-orange-200 bg-orange-50/60 p-3' : 'space-y-2 rounded-lg border border-red-200 bg-red-50/60 p-3'}>
        <Input autoFocus value={note} maxLength={1000} onChange={(e) => setNote(e.target.value)} aria-label="Notes"
          onKeyDown={(e) => { if (e.key === 'Enter') submit() }}
          placeholder={back ? 'Why revise? What needs changing? (required)' : 'Rejection reason (required)'} />
        {back && <p className="text-xs text-orange-900/80">Returned to {returnTo} to be revised, then resubmitted to approval.</p>}
        <div className="flex justify-end gap-2">
          <Button size="sm" variant="ghost" onClick={() => setRejecting(false)}>Cancel</Button>
          {back ? (
            <Button size="sm" disabled={busy} onClick={submit}><Undo2 className="size-4" /> Send revision to {returnTo}</Button>
          ) : (
            <Button size="sm" className="bg-red-600 text-white hover:bg-red-700" disabled={busy} onClick={submit}><XCircle className="size-4" /> {rejectLabel}</Button>
          )}
        </div>
      </div>
    )
  }
  return (
    <div className="flex flex-col gap-2 sm:flex-row sm:flex-wrap sm:items-center sm:justify-end">
      {withNote && (
        <Input value={approveNote} maxLength={1000} onChange={(e) => setApproveNote(e.target.value)} aria-label="Approval notes"
          className="h-9 sm:min-w-[14rem] sm:flex-1" placeholder="Notes (optional), visible to everyone" />
      )}
      <div className="flex flex-wrap justify-end gap-2">
        {onReject && <Button size="sm" variant="outline" className="h-9 text-red-700 hover:bg-red-50" disabled={busy} onClick={() => setRejecting('reject')}><XCircle className="size-4" /> {rejectLabel}</Button>}
        {onReturn && <Button size="sm" variant="outline" className="h-9 text-orange-700 hover:bg-orange-50" disabled={busy} onClick={() => setRejecting('return')}><Undo2 className="size-4" /> Revise</Button>}
        <Button size="sm" className="h-9" disabled={busy} onClick={() => onApprove(withNote ? approveNote.trim() || undefined : undefined)}>
          {busy ? <Loader2 className="size-4 animate-spin" /> : <CheckCircle2 className="size-4" />} {approveLabel}
        </Button>
      </div>
    </div>
  )
}

/** A longer text of the document, under its own heading. */
function TextBlock({ label, text }: { label: string; text?: string | null }) {
  return text ? <div className="border-t px-4 py-3 text-sm sm:px-5"><div className="text-xs text-muted-foreground">{label}</div><p className="mt-0.5 whitespace-pre-wrap">{text}</p></div> : null
}

/** Stock of Master Produk; what prepared NPBG hold for other requests is said under it (it leaves with their serah terima). */
function StockCell({ onHand, free, tone }: { onHand?: number | null; free?: number | null; tone?: string }) {
  const stock = onHand ?? free
  if (stock == null) return <span className="text-muted-foreground">?</span>
  const held = free != null && onHand != null ? Math.round((onHand - free) * 100) / 100 : 0
  return (
    <span className="inline-flex flex-col items-end">
      <span className={tone ?? (stock > 0 ? 'text-emerald-700' : 'text-muted-foreground')}>{fmtQty(stock)}</span>
      {held > 0 && <span className="text-[11px] text-muted-foreground">on order {fmtQty(held)}</span>}
    </span>
  )
}

// Manager / Direktur do not change anything (PPB, NPBG): what is not right goes back to admin with "Revisi"
const QTY_HINT = 'Something not right? Click Revise, the admin will correct it.'

function PpbDetail({ task, onBack, onDone }: { task: Task; onBack: () => void; onDone: () => void }) {
  const { data: ppb, isLoading } = usePpb(task.id)
  const decide = useDecidePpb(task.id)
  const [err, setErr] = useState<string | null>(null)
  if (isLoading || !ppb) return <Card className="flex justify-center py-24"><Loader2 className="size-6 animate-spin text-muted-foreground" /></Card>
  const items = ppb.document_items ?? []
  const run = (action: 'APPROVE' | 'REJECT' | 'RETURN', note?: string) =>
    decide.mutate({ action, note: note ?? null }, { onSuccess: onDone, onError: (e) => setErr(apiErrorMessage(e)) })
  return (
    <Card className="overflow-hidden">
      <DetailHeader task={task} onBack={onBack} link={`/ppb/${ppb.id}`}
        actions={ppb.can_decide && <>
          <DecisionBar approveLabel={task.stage.includes('Director') ? 'Approve (Director)' : 'Approve (Manager)'} rejectLabel="Reject" busy={decide.isPending}
            hint={`${task.stage.includes('Director') ? 'Once approved, the Purchase Request goes to the PO table for vendor & price.' : 'After Manager approval, the Purchase Request waits for the Director.'} ${QTY_HINT}`}
            withNote
            onApprove={(n) => run('APPROVE', n)} onReject={(n) => run('REJECT', n)} onReturn={(n) => run('RETURN', n)} />
          {err && <p className="text-sm text-destructive">{err}</p>}
        </>} />
      <Facts items={[['Purchase Request Date', fmtDate(ppb.tgl_ppb)], ['Needed', fmtDate(ppb.tgl_diperlukan)], ['Division', ppb.divisi], ['Item', `${items.length} rows`]]} />
      <LinesTable head={['Item', 'Reference', 'Requester', 'Qty']} numericFrom={3}
        rows={items.map((it) => [
          <div><div className="font-medium">{it.deskripsi_barang}</div><div className="text-[13px] text-muted-foreground">{it.kode_barang ?? ''}</div>{it.catatan_baris && <div className="text-xs text-muted-foreground">{it.catatan_baris}</div>}</div>,
          <PpbReference r={it.reference} />,
          it.peminta ?? '',
          `${fmtQty(it.kuantitas)} ${it.satuan ?? ''}`,
        ])} />
      {(ppb.approval_log?.length ?? 0) > 0 && (
        <ol className="space-y-1 border-t px-4 py-3 text-xs text-muted-foreground">
          {ppb.approval_log!.map((l) => <li key={l.id}>{fmtDate(l.created_at)} · <span className="font-medium text-foreground">{stepText(l.action, l.note)}</span>{isAutoApproval(l.note) ? '' : ` · ${l.user_name ?? 'System'}${l.note ? `, ${l.note}` : ''}`}</li>)}
        </ol>
      )}
    </Card>
  )
}

function NpbgDetail({ task, onBack, onDone }: { task: Task; onBack: () => void; onDone: () => void }) {
  const { data: n, isLoading } = useNpbg(task.id)
  const decide = useDecideNpbg(task.id)
  const [err, setErr] = useState<string | null>(null)
  if (isLoading || !n) return <Card className="flex justify-center py-24"><Loader2 className="size-6 animate-spin text-muted-foreground" /></Card>
  const run = (action: 'APPROVE' | 'REJECT' | 'RETURN', note?: string) =>
    decide.mutate({ action, note: note ?? null }, { onSuccess: onDone, onError: (e) => setErr(apiErrorMessage(e)) })
  return (
    <Card className="overflow-hidden">
      <DetailHeader task={task} onBack={onBack} link={`/npbg/${n.id}`}
        actions={n.can_decide && <>
          <DecisionBar approveLabel={task.stage.includes('Director') ? 'Approve (Director)' : 'Approve (Manager)'} rejectLabel="Reject" busy={decide.isPending}
            hint={`${task.stage.includes('Director') ? 'Once approved, items leave stock right away.' : 'After Manager approval, the Delivery Order waits for the Director.'} ${QTY_HINT}`}
            withNote
            onApprove={(note) => run('APPROVE', note)} onReject={(note) => run('REJECT', note)} onReturn={(note) => run('RETURN', note)} />
          {err && <p className="text-sm text-destructive">{err}</p>}
        </>} />
      <Facts items={[['Date', fmtDate(n.tgl_npbg)], ['Customer', n.pelanggan], ['Requester', n.peminta], ['Type', n.tipe_npbg]]} />
      <LinesTable head={['Item', 'Remarks', 'Qty']}
        rows={[[
          <div><div className="font-medium">{n.deskripsi_barang}</div><div className="text-[13px] text-muted-foreground">{n.kode_barang ?? ''}</div></div>,
          n.deskripsi ?? n.keterangan ?? '',
          `${fmtQty(n.kuantitas)} ${n.satuan ?? ''}`,
        ]]} />
    </Card>
  )
}

/** A Draft Purchase Information: the Direktur picks one vendor per item in the matrix, then approves it or sends it back. */
function PiDetail({ task, onBack, onDone }: { task: Task; onBack: () => void; onDone: () => void }) {
  const { data: d, isLoading, isError, error } = useDraft(task.id)
  const act = useDraftActions(task.id)
  if (isError) return <Card className="py-24 text-center text-sm text-destructive">{apiErrorMessage(error)}</Card>
  if (isLoading || !d) return <Card className="flex justify-center py-24"><Loader2 className="size-6 animate-spin text-muted-foreground" /></Card>
  const busy = act.approve.isPending || act.sendBack.isPending
  const fail = (e: unknown) => toast.fromError(e, apiErrorMessage(e))
  const priced = d.items.filter((i) => d.vendors.some((v) => d.cells[`${i.id}:${v.id}`] != null))
  const unpicked = priced.filter((i) => d.chosen[String(i.id)] == null).length
  return (
    <Card className="overflow-hidden">
      <DetailHeader task={task} onBack={onBack} link={`/price-list/drafts/${d.id}`}
        actions={d.status === 'WAITING' && (
          <DecisionBar approveLabel="Approve (Director)" busy={busy} returnTo="purchasing" withNote
            onApprove={(note) => {
              if (unpicked) return toast.invalid(`Pick a vendor for ${unpicked} more item(s) first.`)
              act.approve.mutate(note ?? null, { onSuccess: onDone, onError: fail })
            }}
            onReturn={(note) => act.sendBack.mutate(note, { onSuccess: onDone, onError: fail })} />
        )} />
      <Facts items={[['Sent by', `${d.submitted_by ?? '-'}${d.submitted_at ? ` · ${fmtDate(d.submitted_at)}` : ''}`], ['Items', d.items.length], ['Vendors', d.vendors.length], ['Picked', `${priced.length - unpicked} / ${priced.length}`]]} />
      {d.note && <p className="whitespace-pre-wrap border-t px-4 py-3 text-sm"><span className="text-muted-foreground">Note: </span>{d.note}</p>}
      <div className="overflow-x-auto border-t">
        <table className="w-full text-sm">
          <thead className="bg-muted text-left text-xs text-muted-foreground">
            <tr>
              <th className="sticky left-0 z-10 min-w-[11rem] bg-muted px-4 py-2 font-medium sm:min-w-[15rem]">Item</th>
              {d.vendors.map((v) => (
                <th key={v.id} className="min-w-[11rem] border-l px-3 py-2 text-right align-top font-medium text-foreground">
                  {v.name}
                  <div className="mt-0.5 text-[11px] font-normal text-muted-foreground">{[taxShort(v.price_type, v.ppn_rate), v.vendor_ref].filter(Boolean).join(' · ')}</div>
                </th>
              ))}
            </tr>
          </thead>
          <tbody className="divide-y">
            {d.items.map((i) => {
              const low = lowestVendor(d, i.id)
              return (
                <tr key={i.id}>
                  <th scope="row" className="sticky left-0 z-10 bg-card px-4 py-2 text-left align-top font-normal">
                    <div className="font-medium">{i.description}</div>
                    <div className="text-xs text-muted-foreground">{i.code} · stock {i.stock_unit ?? i.unit}</div>
                  </th>
                  {d.vendors.map((v) => {
                    const price = d.cells[`${i.id}:${v.id}`]
                    const on = d.chosen[String(i.id)] === v.id
                    if (price == null) return <td key={v.id} className="border-l px-3 py-2 text-right align-top text-muted-foreground">–</td>
                    return (
                      <td key={v.id} className={cn('border-l p-1 align-top', on && 'bg-emerald-50 dark:bg-emerald-950/40')}>
                        <button type="button" aria-pressed={on} aria-label={`Pick ${v.name} for ${i.description}`} disabled={d.status !== 'WAITING' || act.choose.isPending}
                          onClick={() => { if (!on) act.choose.mutate({ item_id: i.id, vendor_id: v.id }, { onError: fail }) }}
                          className={cn('w-full rounded-md border px-2 py-1.5 text-right transition-colors', on ? 'border-emerald-400' : 'border-transparent hover:border-input hover:bg-muted/60')}>
                          <span className="block font-medium tabular-nums">{rupiah(price)}</span>
                          <UomConvert className="justify-end" item={cellUnit(d, i.id, v.id)} />
                          {v.price_type !== 'NETT' && <span className="block text-[11px] tabular-nums text-muted-foreground">incl. PPN {rupiah(paidPrice(v, price))}</span>}
                          {low === v.id && <span className="block text-[11px] text-muted-foreground">Lowest</span>}
                          {on && <span className="flex items-center justify-end gap-1 text-[11px] font-medium text-emerald-700 dark:text-emerald-400"><CheckCircle2 className="size-3" /> Picked</span>}
                        </button>
                        <div className="px-2 pb-1"><LastUpdate className="ml-auto" updates={d.updates?.[`${i.id}:${v.id}`]} now={price} unit={cellUnit(d, i.id, v.id).unit} label={`${i.description} · ${v.name}`} /></div>
                      </td>
                    )
                  })}
                </tr>
              )
            })}
          </tbody>
        </table>
      </div>
    </Card>
  )
}

/** A Manufacturing Order before it starts: what is made, from which materials. */
function MoApproval({ task, onBack, onDone }: { task: Task; onBack: () => void; onDone: () => void }) {
  const { data: mo, isLoading, isError, error } = useMo(task.id)
  const { decide } = useMoStep(task.id)
  if (isError) return <Card className="py-24 text-center text-sm text-destructive">{apiErrorMessage(error)}</Card>
  if (isLoading || !mo) return <Card className="flex justify-center py-24"><Loader2 className="size-6 animate-spin text-muted-foreground" /></Card>
  const run = (action: 'APPROVE' | 'RETURN', note?: string) => decide.mutate({ action, note: note ?? null }, { onSuccess: onDone, onError: (e) => toast.fromError(e, apiErrorMessage(e)) })
  return (
    <Card className="overflow-hidden">
      <DetailHeader task={task} onBack={onBack} link={`/mrp/orders/${mo.id}`}
        actions={mo.approval?.can_decide && <DecisionBar approveLabel={`Approve (${mo.approval.stage === 'MANAGER' && !mo.approval.skips_manager ? 'Manager' : 'Director'})`} busy={decide.isPending} returnTo="the warehouse" withNote
          onApprove={(n) => run('APPROVE', n)} onReturn={(n) => run('RETURN', n)} />} />
      <Facts items={[['Make', `${fmtQty(mo.planned_qty)} ${mo.base_unit ?? ''}`], ['BoM', bomText(mo)], ['Date', fmtDate(mo.order_date)], ['Planned', [fmtDate(mo.planned_start), fmtDate(mo.planned_finish)].filter(Boolean).join(' – ') || '-'], ['Responsible', mo.responsible_name]]} />
      <SentBy approval={mo.approval} notes={mo.notes} activity={mo.activity} />
      <LinesTable head={['Material', 'Required', 'On hand', 'Shortage']} numericFrom={1}
        rows={mo.components.map((c) => [
          <span key="i"><span className="block font-medium">{c.description}</span><span className="text-xs text-muted-foreground">{c.code}{c.is_manual && mo.mrp_bom_id ? ' · added' : ''}</span></span>,
          `${fmtQty(c.required)} ${c.base_unit ?? ''}`, c.stock_known ? fmtQty(c.on_hand) : '?', <span key="s" className={cn(c.shortage > 0 && 'font-semibold text-red-700')}>{fmtQty(c.shortage)}</span>,
        ])} />
    </Card>
  )
}

/** A Disassembly Order before it starts: what is taken apart, and what should come out. */
function DsaApproval({ task, onBack, onDone }: { task: Task; onBack: () => void; onDone: () => void }) {
  const { data: o, isLoading, isError, error } = useDsa(task.id)
  const { decide } = useDsaStep(task.id)
  if (isError) return <Card className="py-24 text-center text-sm text-destructive">{apiErrorMessage(error)}</Card>
  if (isLoading || !o) return <Card className="flex justify-center py-24"><Loader2 className="size-6 animate-spin text-muted-foreground" /></Card>
  const run = (action: 'APPROVE' | 'RETURN', note?: string) => decide.mutate({ action, note: note ?? null }, { onSuccess: onDone, onError: (e) => toast.fromError(e, apiErrorMessage(e)) })
  return (
    <Card className="overflow-hidden">
      <DetailHeader task={task} onBack={onBack} link={`/disassembly/orders/${o.id}`}
        actions={o.approval?.can_decide && <DecisionBar approveLabel={`Approve (${o.approval.stage === 'MANAGER' && !o.approval.skips_manager ? 'Manager' : 'Director'})`} busy={decide.isPending} returnTo="the warehouse" withNote
          onApprove={(n) => run('APPROVE', n)} onReturn={(n) => run('RETURN', n)} />} />
      <Facts items={[['Take apart', `${fmtQty(o.planned_qty)} ${o.base_unit ?? ''}`], ['BoM', bomText(o)], ['Date', fmtDate(o.order_date)], ['From', o.source_warehouse], ['Responsible', o.responsible_name]]} />
      <SentBy approval={o.approval} notes={o.notes} activity={o.activity} />
      <LinesTable head={['Component', 'Expected']} numericFrom={1}
        rows={o.components.map((c) => [
          <span key="i"><span className="block font-medium">{c.description}</span><span className="text-xs text-muted-foreground">{c.code}{c.is_manual && o.mrp_bom_id ? ' · added' : ''}</span></span>,
          `${fmtQty(c.planned)} ${c.base_unit ?? ''}`,
        ])} />
    </Card>
  )
}

/** A Sales Quotation: the selling prices and terms the Director approves, with what a revision changed. */
function SqApproval({ task, onBack, onDone }: { task: Task; onBack: () => void; onDone: () => void }) {
  const { data: sq, isLoading, isError, error } = useSq(task.id)
  if (isError) return <Card className="py-24 text-center text-sm text-destructive">{apiErrorMessage(error)}</Card>
  if (isLoading || !sq) return <Card className="flex justify-center py-24"><Loader2 className="size-6 animate-spin text-muted-foreground" /></Card>
  return (
    <Card className="overflow-hidden">
      <DetailHeader task={task} onBack={onBack} link={`/sales-quotations/${sq.id}`} actions={<SqDecision sq={sq} onDone={onDone} />} />
      <Facts items={[['Quotation date', fmtDate(sq.quotation_date)], ['Valid until', fmtDate(sq.valid_until)], ['Contact person', sq.contact_person || '-'],
        ...([['RFQ reference', sq.rfq_reference], ['Payment terms', sq.payment_terms], ['Delivery terms', sq.delivery_terms], ['Invoicing address', sq.billing_address], ['Delivery address', sq.delivery_address]] as [string, string | null | undefined][]).filter((f): f is [string, string] => !!f[1])]} />
      {sq.previous_id && <div className="border-t p-3"><SqChanges sq={sq} /></div>}
      <div className="border-t"><SqLines sq={sq} /></div>
      <TextBlock label="Terms & Condition" text={sq.terms_conditions} />
      <TextBlock label="Notes" text={sq.notes} />
    </Card>
  )
}

/** A Sales Order: the customer, the prices and the total. */
function SoApproval({ task, onBack, onDone }: { task: Task; onBack: () => void; onDone: () => void }) {
  const { data: so, isLoading, isError, error } = useSo(task.id)
  const { decide } = useSoStep(task.id)
  if (isError) return <Card className="py-24 text-center text-sm text-destructive">{apiErrorMessage(error)}</Card>
  if (isLoading || !so) return <Card className="flex justify-center py-24"><Loader2 className="size-6 animate-spin text-muted-foreground" /></Card>
  const run = (action: 'APPROVE' | 'RETURN', note?: string) => decide.mutate({ action, note: note ?? null }, { onSuccess: onDone, onError: (e) => toast.fromError(e, apiErrorMessage(e)) })
  return (
    <Card className="overflow-hidden">
      <DetailHeader task={task} onBack={onBack} link={`/sales-orders/${so.id}`}
        actions={so.approval?.can_decide && <DecisionBar approveLabel={`Approve (${so.approval.stage === 'MANAGER' && !so.approval.skips_manager ? 'Manager' : 'Director'})`} busy={decide.isPending} returnTo="sales" withNote
          onApprove={(n) => run('APPROVE', n)} onReturn={(n) => run('RETURN', n)} />} />
      <Facts items={[['Order date', fmtDate(so.order_date)], ['Delivery date', fmtDate(so.delivery_date) || '-'],
        ...([['PIC', so.contact_person], ['Customer PO no.', so.customer_po], ['Payment terms', so.payment_terms], ['Invoicing address', so.billing_address], ['Delivery address', so.delivery_address]] as [string, string | null | undefined][]).filter((f): f is [string, string] => !!f[1])]} />
      <div className="border-t"><SoLines so={so} delivery={false} /></div>
      <TextBlock label="Terms & Condition" text={so.terms_conditions} />
      <SentBy approval={so.approval} notes={so.notes} activity={so.activity} />
    </Card>
  )
}

/** Who sent it, the document's notes, and the notes of the approval so far. */
function SentBy({ approval, notes, activity }: { approval: OrderApproval | null; notes: string | null; activity: { id: number; action: string; note: string | null; user_name: string | null }[] }) {
  const said = activity.filter((a) => a.note && ['SUBMITTED', 'APPROVED_MANAGER', 'RETURNED'].includes(a.action))
  return (
    <div className="space-y-1 border-t px-4 py-3 text-sm">
      <p className="text-muted-foreground">Sent by {approval?.submitted.by ?? '-'} · {fmtDate(approval?.submitted.at)}{approval?.manager.at ? ` · approved by ${approval.manager.by} (Manager)` : ''}</p>
      {notes && <p className="whitespace-pre-wrap"><span className="text-muted-foreground">Notes: </span>{notes}</p>}
      {said.map((a) => <p key={a.id} className="whitespace-pre-wrap"><span className="text-muted-foreground">{a.user_name ?? '-'}: </span>{a.note}</p>)}
    </div>
  )
}

function PoDetail({ task, onBack, onDone }: { task: Task; onBack: () => void; onDone: () => void }) {
  const { data: po, isLoading } = usePo(task.id)
  const action = usePoAction(task.id)
  const [err, setErr] = useState<string | null>(null)
  if (isLoading || !po) return <Card className="flex justify-center py-24"><Loader2 className="size-6 animate-spin text-muted-foreground" /></Card>
  const run = (name: string, body?: unknown) => action.mutate({ action: name, body }, { onSuccess: onDone, onError: (e) => setErr(apiErrorMessage(e)) })
  return (
    <Card className="overflow-hidden">
      <DetailHeader task={task} onBack={onBack} link={`/purchase-orders/${po.id}`}
        actions={po.can_approve && <>
          <DecisionBar approveLabel="Approve (Director)" busy={action.isPending} returnTo="purchasing"
            hint="Once approved, purchasing sends the PO to the vendor. Something not right? Click Revise; purchasing corrects it."
            onApprove={() => run('approve')} onReturn={(n) => run('reject', { note: n })} />
          {err && <p className="text-sm text-destructive">{err}</p>}
        </>} />
      <Facts items={[['Vendor', (po.vendors?.length ?? 0) > 1 ? po.vendors!.map((v) => v.name).join(' · ') : po.vendor?.name ?? po.vendor_name], ['Date', fmtDate(po.date)], ['Estimated arrival', fmtDate(po.expected_date)], 
        ...(po.supplier_address ? [['Supplier address', po.supplier_address] as [string, React.ReactNode]] : []),
        ...(po.ship_to_name ? [['Ship to', [po.ship_to_name, po.ship_to_address].filter(Boolean).join(', ')] as [string, React.ReactNode]] : [])]} />
      <LinesTable head={['Item', 'Qty', 'Price', 'Subtotal']}
        rowClass={(i) => (po.items?.[i]?.director_pick?.status === 'BUKAN' ? 'bg-amber-100 dark:bg-amber-950/50' : undefined)}
        rows={(po.items ?? []).map((l) => [
          <div><div className="font-medium">{l.description}</div><div className="text-[13px] text-muted-foreground">{[l.item_code, (po.vendors?.length ?? 0) > 1 ? l.vendor_name : null].filter(Boolean).join(' · ')}</div><DirectorPickTag pick={l.director_pick} /></div>,
          <>{fmtQty(l.qty)} {l.unit ?? ''}<PoUnitNote line={l} /></>, <>{rupiah(l.unit_price)}{l.unit && <span className="text-xs text-muted-foreground"> · 1 {l.unit}</span>}<LinePriceInfo line={l} vendor={l.vendor_name ?? po.vendor?.name} /></>, rupiah(l.line_total),
        ])} />
      {po.notes && <p className="border-t px-4 py-3 text-xs text-muted-foreground">{po.notes}</p>}
    </Card>
  )
}
