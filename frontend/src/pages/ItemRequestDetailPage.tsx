import { useEffect, useMemo, useRef, useState } from 'react'
import { ProxyPickup } from '@/components/itemRequests/ProxyPickup'
import { Link, useLocation, useParams } from 'react-router-dom'
import { AlertTriangle, Ban, CheckCircle2, ChevronDown, Loader2, Copy, Lock, PackageCheck, Plus, Search, Undo2 } from 'lucide-react'
import { toast, invalidTo } from '@/lib/notify'
import { useAuth } from '@/auth/AuthContext'
import { apiErrorMessage } from '@/lib/api'
import {
  STAGE_INFO, isSale, trackUrl, type RequestOrigin, useCancelItemRequest, useRequestProxy, useShareBase, useMatchLine, useCloseRemaining, useFulfill, useFulfillmentFile, useHandoverFile, useItemRequest,
  useProcessItemRequest, useSetUrgency,
  type Fulfillment, type ItemRequestDetail, type ItemRequestLine, type LineStatus, type StockRecommendation,
} from '@/features/itemRequests/api'
import { ApprovalActions } from '@/components/itemRequests/ApprovalActions'
import { deliveryText } from '@/components/sales/DeliveryMethod'
import { StepsBar } from '@/components/itemRequests/RequestTimeline'
import { useUnits, type ItemLookupResult } from '@/features/inventory/api'
import { UomEquivalent } from '@/components/UomEquivalent'
import { VerifySerials } from '@/components/itemRequests/VerifySerials'
import { askedQty } from '@/lib/askedText'
import { RequestStatusBadge } from '@/pages/ItemRequestListPage'
import { BackLink } from '@/components/BackLink'
import { TemplatePrintButton } from '@/components/TemplatePrintButton'
import { ItemPicker } from '@/components/ItemPicker'
import { ItemFormModal } from '@/components/ItemFormModal'
import { Button } from '@/components/ui/button'
import { Card } from '@/components/ui/card'
import { Input } from '@/components/ui/input'
import { Label } from '@/components/ui/label'
import { Textarea } from '@/components/ui/textarea'
import { Select } from '@/components/ui/select'
import { cn, copyText } from '@/lib/utils'
import { BYPASS_TEXT, isAutoApproval } from '@/lib/approval'
import { confirmDialog } from '@/components/ui/confirm'
import { openImage } from '@/components/ui/lightbox'
import { purchaseStage } from '@/lib/purchaseStage'
import { DetailFallback } from '@/components/DetailFallback'
import { LineImagesCell, RequestImages } from '@/components/itemRequests/RequestImages'
import { QtyProgress } from '@/components/QtyProgress'
import { SmartButtons } from '@/components/documents/SmartButtons'
import { Chatter } from '@/components/documents/Chatter'

const fmtDate = (v: string | null) => (v ? new Date(v).toLocaleDateString('en-GB', { day: 'numeric', month: 'short', year: 'numeric' }) : '-')
const fmtDateTime = (v: string | null) => (v ? new Date(v).toLocaleString('en-GB', { day: 'numeric', month: 'short', year: 'numeric', hour: '2-digit', minute: '2-digit' }) : '-')
const fmtQty = (n: number | string | null) => (n == null ? '?' : Number(n).toLocaleString('id-ID', { maximumFractionDigits: 2 }))
/** "1,5" or "1.5" → 1.5; NaN when not a number */
const num = (v: string) => Number(v.trim().replace(',', '.'))
/** older notes saved with a long dash: shown with a comma instead */
const clean = (t: string | null | undefined) => (t ? t.replace(/\s*—\s*/g, ', ') : t)

interface Choice {
  /** the unit asked, when the warehouse corrects it */
  unit?: string
  /** the Master Produk items picked for this requested item (one or more, in the order picked) */
  items: StockRecommendation[]
  /** how many of each picked item (its id → qty as typed) */
  qtys: Record<number, string>
  /** given less than asked (e.g. 9 of 10, 1 kept in stock): why — required then */
  reason?: string
  /** items with serial numbers: the serials picked per item (its id → serials), held for this request */
  serials?: Record<number, string[]>
  /** how many serials each of those items needs (its id → count) */
  snNeed?: Record<number, number | null>
}

/** "1,5" / "1.5" → 1.5; 0 when empty or not a number (a qty field) */
const qtyOf = (v: string | undefined) => { const n = num(v ?? ''); return Number.isFinite(n) && n > 0 ? n : 0 }
const round2 = (n: number) => Math.round(n * 100) / 100
/** how many of the item's own unit one unit asked makes (1 DUS = 5 RIM); 1 when it is the same unit */
const ratioOf = (item: StockRecommendation) => (item.unit_ratio && item.unit_ratio > 0 ? item.unit_ratio : 1)
/** what a master item can give from stock now, in the unit asked (unknown stock counts as none) */
const inStock = (item: StockRecommendation) => (item.stock_known ? Math.max(0, item.available ?? 0) / ratioOf(item) : 0)

/**
 * How many of each picked item: from stock first (in the order picked), the rest on the first item —
 * that part is bought (Draft PPB) after the approval. Verifying is only "which item, how many".
 */
function distribute(items: StockRecommendation[], needed: number): Record<number, string> {
  const qtys: Record<number, string> = {}
  if (items.length === 0) return qtys
  if (items.length === 1) return { [items[0].id]: String(needed) }
  let left = needed
  for (const it of items) {
    const take = round2(Math.min(left, Math.floor(inStock(it))))
    qtys[it.id] = String(take)
    left = round2(left - take)
  }
  qtys[items[0].id] = String(round2(qtyOf(qtys[items[0].id]) + left))
  return qtys
}

/** The total picked, and what the stock gives now (NPBG) vs what is bought (Draft PPB). */
function split(choice: Choice) {
  let total = 0, stock = 0
  for (const it of choice.items) {
    const q = qtyOf(choice.qtys[it.id])
    total += q
    stock += Math.min(q, inStock(it))
  }
  return { total: round2(total), stock: round2(stock), buy: round2(total - stock) }
}

/** Stock of a master item in its own unit, as a short colored text; $qty is in the unit asked. */
function stockText(item: StockRecommendation, qty: number) {
  if (!item.stock_known) return <span className="text-muted-foreground">stock ?</span>
  const a = item.available ?? 0
  const need = qty * ratioOf(item)
  return <span className={a >= need ? 'text-emerald-700' : a > 0 ? 'text-amber-700' : 'text-red-600'}>stock {fmtQty(a)} {item.unit ?? ''}</span>
}

/** The master item already saved on a line, as a pick option. */
const savedItem = (l: ItemRequestLine): StockRecommendation | null => (l.item_id ? {
  id: l.item_id, code: l.kode_barang ?? '', description: l.item_description ?? l.deskripsi_barang, unit: l.satuan,
  available: l.available ?? null, stock_known: l.available != null, score: 0,
  unit_ratio: l.asked_ratio ?? null, unit_problem: l.asked_unit_problem ?? null,
} : null)

/** One requested item to verify, a row of the list: which Master Produk item(s) and how many (stock decides NPBG / PPB later). */
function OpenLine({ no, line, requestId, origin, choice, onChange, onPatch, onPick, saving, open, onToggle }: {
  no: number; open: boolean; onToggle: () => void
  /** asked by this document: its item and unit are not swapped */
  origin?: RequestOrigin | null
  line: ItemRequestLine; requestId: number; choice: Choice; onChange: (c: Choice) => void
  /** change from the latest choice (several updates in one render never overwrite each other) */
  onPatch: (f: (c: Choice) => Choice) => void
  /** save the pick at once (the Item table below follows) */
  onPick: (itemId: number) => void
  saving: boolean
}) {
  const { hasPermission } = useAuth()
  const saved = savedItem(line)
  // items found by search / added to the master: kept in the list (several), beside the recommendations
  const [extras, setExtras] = useState<StockRecommendation[]>(saved && !line.recommendations.some((r) => r.id === saved.id) ? [saved] : [])
  const addExtra = (r: StockRecommendation) => setExtras((xs) => (xs.some((x) => x.id === r.id) ? xs : [r, ...xs]))
  const [searching, setSearching] = useState(false)
  const [adding, setAdding] = useState(false)
  // the origin document decides the item (a Sales Order line typed freely is picked here, and may be changed)
  const fixed = line.item_fixed ?? (!!origin && !!saved)
  // the items ticked first (a searched one too), then the recommendations: what is picked is always in view
  const pool = [...choice.items, ...extras, ...line.recommendations].filter((r, i, all) => all.findIndex((x) => x.id === r.id) === i)
    .map((r) => line.recommendations.find((x) => x.id === r.id) ?? extras.find((x) => x.id === r.id) ?? r)
  const options = fixed ? [line.recommendations.find((r) => r.id === saved!.id) ?? saved!]
    : [...pool.filter((r) => choice.items.some((i) => i.id === r.id)), ...pool.filter((r) => !choice.items.some((i) => i.id === r.id))]
  const needed = Number(line.qty)
  // the requester's unit; picking an item does not lose it
  const askedUnit = choice.unit ?? line.requested_unit ?? line.satuan ?? ''
  const { data: units } = useUnits()
  const unitCodes = [...new Set([...(units ?? []).map((u) => u.code), ...(askedUnit ? [askedUnit] : [])])].sort()

  const toggleItem = (item: StockRecommendation) => {
    const on = choice.items.some((i) => i.id === item.id)
    const items = on ? choice.items.filter((i) => i.id !== item.id) : [...choice.items, item]
    if (!on && item.id !== line.item_id && choice.items.length === 0) onPick(item.id)
    onChange({ ...choice, items, qtys: distribute(items, needed) })
  }
  const fromLookup = (it: ItemLookupResult) => {
    const r: StockRecommendation = { id: it.id, code: it.code, description: it.description, unit: it.unit, available: it.available, stock_known: it.stock_known, score: 0 }
    addExtra(r)
    setSearching(false)
    if (!choice.items.some((i) => i.id === r.id)) toggleItem(r)
  }
  // more than the stock is fine (the rest is bought after the approval) — but never more than asked in all:
  // while typing, an item takes at most what the others leave of the request
  const [capped, setCapped] = useState<{ id: number; max: number } | null>(null)
  const maxFor = (itemId: number) => round2(Math.max(0, needed - choice.items.filter((i) => i.id !== itemId).reduce((n, i) => n + qtyOf(choice.qtys[i.id]), 0)))
  const setQty = (itemId: number, v: string) => {
    const typed = v.replace(/[^\d.,]/g, '')
    const max = maxFor(itemId)
    if (qtyOf(typed) > max) {
      setCapped({ id: itemId, max })
      onChange({ ...choice, qtys: { ...choice.qtys, [itemId]: String(max) } })
      return
    }
    setCapped(null)
    onChange({ ...choice, qtys: { ...choice.qtys, [itemId]: typed } })
  }

  const sum = split(choice)
  const diff = round2(sum.total - needed)
  const asked = line.deskripsi_peminta ?? line.deskripsi_barang
  const differs = (name: string) => name.trim().toLowerCase() !== asked.trim().toLowerCase()
  // the document's own item needs no choosing: its row stays unfolded
  const unfolded = open || fixed

  return (
    <li id={`verify-${line.id}`} className="scroll-mt-20 px-4 py-3">
      <div className="flex flex-wrap items-center gap-x-3 gap-y-2">
        <button type="button" disabled={fixed} aria-expanded={unfolded} onClick={onToggle} className="flex min-w-0 flex-1 basis-56 items-start gap-3 text-left">
          <span className="w-4 shrink-0 text-sm tabular-nums text-muted-foreground">{no}</span>
          <span className="min-w-0">
            <span className="block break-words text-sm font-medium">{asked}</span>
            {line.note && <span className="block break-words text-xs text-muted-foreground">{line.note}</span>}
            {!unfolded && choice.items.length > 0 && <span className="block break-words text-xs text-emerald-700">{choice.items.map((i) => (differs(i.description) ? `${i.code} ${i.description}` : i.code)).join(', ')}</span>}
          </span>
        </button>
        <RequestImages requestId={requestId} lineId={line.id} slots={line.images} size="size-10" className="shrink-0 gap-1" />
        <div className={cn('flex shrink-0 items-center gap-2 text-sm tabular-nums', !fixed && 'w-full pl-7 sm:w-auto sm:pl-0')}>
          {/* a document's own item: the qty under it says it, until less is given */}
          {(!fixed || diff !== 0) && <span className="font-semibold">{fmtQty(line.qty)}</span>}
          {fixed ? diff !== 0 && <span className="text-xs text-muted-foreground">{askedUnit} asked</span> : (
            <Select className="h-9 w-20 py-0 sm:h-8" aria-label={`Requested unit ${asked}`} value={askedUnit} onChange={(e) => onChange({ ...choice, unit: e.target.value })}>
              {!askedUnit && <option value="">Unit…</option>}
              {unitCodes.map((c) => <option key={c} value={c}>{c}</option>)}
            </Select>
          )}
          {!fixed && <button type="button" onClick={onToggle} aria-label={open ? 'Close' : `Verify ${asked}`} className="ml-auto flex w-24 items-center justify-end gap-1 whitespace-nowrap text-xs">
            {saving ? <Loader2 className="size-4 animate-spin text-muted-foreground" /> : choice.items.length > 0 ? <CheckCircle2 className="size-4 text-emerald-600" /> : <span className="text-amber-700">Select item</span>}
            <ChevronDown className={cn('size-4 text-muted-foreground transition-transform', !open && '-rotate-90')} />
          </button>}
        </div>
      </div>

      {unfolded && <div className={cn('mt-2 space-y-3', !fixed && 'sm:pl-7')}>
      <div className={cn(!fixed && 'divide-y rounded-lg border')}>
        {/* every recommendation, best match first: 5 rows in view, the rest by scrolling */}
        <div className="max-h-[14.5rem] divide-y overflow-y-auto overscroll-contain">
          {options.length === 0 && <p className="px-3 py-3 text-sm text-muted-foreground">No recommendations.</p>}
          {options.map((r) => {
            const isSelected = choice.items.some((item) => item.id === r.id)
            const q = qtyOf(choice.qtys[r.id])
            const fromStock = Math.min(q, inStock(r))
            return (
              <div key={r.id} className={cn('flex flex-wrap items-center gap-x-3 gap-y-1.5 text-sm', fixed ? 'pl-7' : 'px-3 py-2.5', !fixed && (isSelected ? 'bg-primary/5' : 'hover:bg-muted/50'))}>
                <label className={cn('flex min-w-0 flex-1 basis-60 items-center gap-3', !fixed && 'cursor-pointer')}>
                  {!fixed && <input type="checkbox" className="size-4 shrink-0 accent-primary" checked={isSelected} onChange={() => toggleItem(r)} />}
                  <span className="min-w-0 flex-1 break-words">{(!fixed || differs(r.description)) && <span className="mr-1.5">{r.description}</span>}<span className="text-[13px] text-muted-foreground">{r.code}</span></span>
                  <span className="shrink-0 text-right text-xs">
                    {stockText(r, isSelected ? q : needed)}
                    {askedUnit && r.unit && askedUnit !== r.unit && r.unit_ratio && <span className="block text-[11px] text-muted-foreground">1 {askedUnit} = {fmtQty(r.unit_ratio)} {r.unit}</span>}
                    {!isSelected && r.unit_ratio == null && r.unit_problem && <span className="block text-[11px] text-red-600">no {askedUnit} ratio</span>}
                  </span>
                </label>
                {isSelected && (
                  // phone: its own row under the name; wider: on the right
                  <div className={cn('flex items-center gap-2', !fixed && 'ml-7 sm:ml-0')}>
                    <Input className={cn('h-8 w-20 text-right tabular-nums', capped?.id === r.id && 'border-red-400 focus-visible:border-red-500 focus-visible:ring-red-200')} inputMode="decimal"
                      aria-label={`Quantity ${r.description}`} aria-invalid={capped?.id === r.id} title={`Maximum ${fmtQty(maxFor(r.id))}`}
                      value={choice.qtys[r.id] ?? ''} onChange={(e) => setQty(r.id, e.target.value)} onBlur={() => setCapped(null)} />
                    <span className="w-10 text-xs font-medium text-muted-foreground">{askedUnit}</span>
                    <span className="text-xs leading-tight text-muted-foreground">
                      {capped?.id === r.id ? <span className="font-medium text-red-600">Max {fmtQty(capped.max)}: total may not exceed {fmtQty(needed)} {askedUnit}</span>
                        : r.unit_problem && r.unit_ratio == null ? <span className="font-medium text-red-600">{r.unit_problem}</span>
                        : q <= 0 ? 'fill in the quantity' : <>
                        {askedUnit && r.unit && askedUnit !== r.unit && (r.unit_ratio
                          ? <span className="block font-medium tabular-nums text-primary">= {fmtQty(round2(q * r.unit_ratio))} {r.unit}</span>
                          : <UomEquivalent qty={q} unit={askedUnit} itemId={r.id} />)}
                        {q > fromStock && <span className="text-amber-700">{fmtQty(round2(q - fromStock))} to purchase</span>}
                      </>}
                    </span>
                  </div>
                )}
                {isSelected && r.code && q > 0 && (
                  <div className="basis-full sm:pl-8">
                    <VerifySerials code={r.code} itemId={r.id} itemUnit={r.unit} qty={q} unit={askedUnit} requestId={requestId}
                      picked={choice.serials?.[r.id] ?? []}
                      onChange={(v) => onPatch((c) => ({ ...c, serials: { ...c.serials, [r.id]: v } }))}
                      onNeed={(n) => onPatch((c) => ((c.snNeed?.[r.id] ?? null) === n ? c : { ...c, snNeed: { ...c.snNeed, [r.id]: n } }))} />
                  </div>
                )}
              </div>
            )
          })}
        </div>
        {fixed ? null : searching ? (
          <div className="p-2"><ItemPicker onPick={fromLookup} /></div>
        ) : (
          <div className="flex flex-wrap gap-x-5 px-3 py-2">
            <button type="button" onClick={() => setSearching(true)} className="flex items-center gap-1.5 py-1 text-sm text-primary">
              <Search className="size-4" /> Search another item
            </button>
            {hasPermission('item.create') && (
              <button type="button" onClick={() => setAdding(true)} className="flex items-center gap-1.5 py-1 text-sm text-primary">
                <Plus className="size-4" /> Add to Product Master
              </button>
            )}
          </div>
        )}
      </div>
      {/* not in the master yet: added there first (Barang / Jasa, stock 0), then picked here */}
      <ItemFormModal open={adding} onClose={() => setAdding(false)} initial={{ description: (line.deskripsi_peminta ?? line.deskripsi_barang).toUpperCase() }}
        onCreated={(it) => {
          const r: StockRecommendation = { id: it.id, code: it.code, description: it.description, unit: it.unit?.code ?? null, available: 0, stock_known: true, score: 0 }
          addExtra(r)
          if (!choice.items.some((i) => i.id === r.id)) toggleItem(r)
        }} />

      {/* the total says something only over several items, or when it is not what was asked */}
      {choice.items.length > 0 && (choice.items.length > 1 || diff !== 0) && (
        <div className="flex flex-wrap items-center gap-x-4 gap-y-2 rounded-lg bg-muted/40 px-3 py-2 text-sm">
          <span>
            <span className="text-muted-foreground">Total </span>
            <span className={cn('font-semibold tabular-nums', diff === 0 ? 'text-emerald-700' : 'text-red-600')}>{fmtQty(sum.total)}</span>
            <span className="text-muted-foreground"> / {fmtQty(needed)} {askedUnit}</span>
            {diff !== 0 && <span className={cn('ml-1.5 text-xs font-medium', diff > 0 ? 'text-red-600' : 'text-amber-700')}>{diff > 0 ? `more ${fmtQty(diff)}` : `given less ${fmtQty(-diff)}`}</span>}
          </span>
          {choice.items.length > 1 && (
            <button type="button" className="ml-auto text-xs font-medium text-primary hover:underline" onClick={() => onChange({ ...choice, qtys: distribute(choice.items, needed) })}>
              Redistribute automatically
            </button>
          )}
          {diff < 0 && sum.total > 0 && (
            // given less than asked on purpose (e.g. 1 kept in stock): why — the approvers and the requester read it
            <div className="basis-full space-y-1">
              <Label htmlFor={`reason-${line.id}`} className="text-xs text-amber-800">Reason for giving less than requested *</Label>
              <Input id={`reason-${line.id}`} maxLength={255} value={choice.reason ?? ''} onChange={(e) => onChange({ ...choice, reason: e.target.value })}
                placeholder="e.g. 1 left kept as warehouse reserve" className={cn('h-9 bg-card', !(choice.reason ?? '').trim() && 'border-amber-400')} />
            </div>
          )}
        </div>
      )}
      </div>}
    </li>
  )
}

/** One color per line status: [text, background]. */
const LINE_TONE: Partial<Record<LineStatus, string>> = {
  MENUNGGU: 'bg-amber-50 text-amber-800', PERLU_PERBAIKAN: 'bg-orange-50 text-orange-800',
  CEK_LAPANGAN: 'bg-cyan-50 text-cyan-800', APPROVAL_MANAGER: 'bg-blue-50 text-blue-800', APPROVAL_DIREKTUR: 'bg-blue-50 text-blue-800',
  DISIAPKAN: 'bg-violet-50 text-violet-800', SIAP_DISERAHKAN: 'bg-cyan-50 text-cyan-800',
  DIPENUHI_SEBAGIAN: 'bg-teal-50 text-teal-800', MENUNGGU_PENGADAAN: 'bg-indigo-50 text-indigo-800', MENUNGGU_BARANG: 'bg-indigo-50 text-indigo-800',
  SELESAI: 'bg-emerald-50 text-emerald-800', DITUTUP: 'bg-slate-100 text-slate-700', DITOLAK: 'bg-red-50 text-red-800', DIBATALKAN: 'bg-slate-100 text-slate-600',
}

/** What a decided line became: its status, and its Draft PPB / PPB document, or why it was rejected / closed. */
function DecisionCell({ line }: { line: ItemRequestLine }) {
  const badge = <span className={cn('inline-block rounded px-1.5 py-0.5 text-xs font-medium', LINE_TONE[line.line_status] ?? 'bg-muted')}>{line.line_status_label}</span>
  if (line.decision === null) return badge
  if (line.decision === 'TOLAK') return <div className="space-y-0.5 leading-tight">{badge}<div className="text-xs text-muted-foreground">{line.reject_reason}</div></div>
  return (
    <div className="space-y-0.5 leading-tight">
      {badge}
      {line.closed_reason && <div className="text-xs text-muted-foreground">Closed: {clean(line.closed_reason)}</div>}
    </div>
  )
}

/** Before the system decides (until the approval): what the stock now would give — an estimate. */
const BEFORE_ALLOCATION = ['MENUNGGU', 'DIPROSES', 'PERLU_PERBAIKAN', 'CEK_LAPANGAN', 'APPROVAL_MANAGER', 'APPROVAL_DIREKTUR']
function estimate(l: ItemRequestLine, status: string): { npbg: number; ppb: number } | null {
  if (!BEFORE_ALLOCATION.includes(status) || l.decision === 'TOLAK') return null
  const need = Number(l.approved_qty ?? l.qty)
  // still to verify: the qty is in the unit asked (1 DUS), the stock in the item's own unit (RIM)
  const ratio = l.decision === null && l.asked_ratio ? l.asked_ratio : 1
  const fromStock = l.item_id ? Math.min(need, Math.max(0, l.available ?? 0) / ratio) : 0
  return { npbg: Math.round(fromStock * 100) / 100, ppb: Math.round((need - fromStock) * 100) / 100 }
}

/** NPBG column: only the quantity given from stock (its NPBG and state in the tooltip). */
function NpbgCell({ line, status }: { line: ItemRequestLine; status: string }) {
  const est = estimate(line, status)
  if (est) return <span className="text-muted-foreground" title="Estimated from current stock, set by the system after approval">{fmtQty(est.npbg)}</span>
  if (!line.npbg) return <span className="text-muted-foreground">0</span>
  const tip = line.npbg.docs.map((d) => `${d.no} · ${d.handed ? 'diserahkan' : 'siap diserahkan'}`).join(' | ')
  return <span className="font-semibold text-emerald-700" title={tip}>{fmtQty(line.npbg.qty)}</span>
}

/** PPB column: the quantity to be bought and whether it is ordered yet (its Draft / PPB / PO in the tooltip). */
function PpbCell({ line, status }: { line: ItemRequestLine; status: string }) {
  const est = estimate(line, status)
  if (est) return <span className="text-muted-foreground" title="Estimated from current stock, set by the system after approval">{fmtQty(est.ppb)}</span>
  const p = line.ppb
  if (!p) return <span className="text-muted-foreground">0</span>
  const s = purchaseStage(p.stage)
  return (
    <span className={cn('block', s.tone)} title={p.po_number ?? p.no_ppb ?? `Draft ${p.draft_number}`}>
      <span className="font-semibold">{fmtQty(p.qty)}</span>
      <span className="block text-[11px] font-medium leading-tight">{s.label}</span>
    </span>
  )
}

/** An item's name (and what the requester typed), its images beside it: this item, these photos. */
function LineName({ line, requestId, nested }: { line: ItemRequestLine; requestId: number; nested?: boolean }) {
  const asked = line.deskripsi_peminta ?? line.deskripsi_barang
  const name = nested ? (line.item_description ?? line.deskripsi_barang) : asked
  // the warehouse item, when it is called something else than what was asked
  const item = !nested && line.item_description && line.item_description.trim().toLowerCase() !== asked.trim().toLowerCase() ? line.item_description : null
  return (
    <div className="min-w-0">
      <div className="break-words font-medium">{name}</div>
      <div className="break-words text-xs text-muted-foreground">
        {[[line.kode_barang, item].filter(Boolean).join(' '), line.note].filter(Boolean).join(' · ')}
      </div>
      {line.requested_qty != null && line.unit_ratio != null && <div className="mt-0.5 text-xs tabular-nums text-primary">Requested {fmtQty(line.requested_qty)} {line.requested_unit} = {fmtQty(line.qty)} {line.satuan}</div>}
      {line.decision === null && line.asked_unit_problem && <div className="mt-0.5 text-xs text-red-600">{line.asked_unit_problem}</div>}
      {line.uom_unmapped && <div className="mt-0.5 text-xs text-amber-700">Requested in "{line.requested_unit}", not in the UOM master: counted as written</div>}
      {line.short_reason && <div className="mt-0.5 text-xs text-amber-700">Given less: {line.short_reason}</div>}
      {(line.serials?.length ?? 0) > 0 && <div className="mt-0.5 break-words text-xs text-violet-700">SN: <span className="font-mono">{line.serials!.join(', ')}</span></div>}
      {/* phone (cards): the images under the name */}
      {(line.images?.length ?? 0) > 0 && <RequestImages requestId={requestId} lineId={line.id} slots={line.images} size="size-11" className="mt-1.5 gap-1 sm:hidden" />}
    </div>
  )
}

/** a unit beside a quantity: small and muted */
function Unit({ u }: { u: string | null | undefined }) {
  return u ? <span className="text-[11px] font-normal text-muted-foreground">{u}</span> : null
}

/**
 * One requested item: admin gudang may verify it as several Master Produk items (each its own line,
 * keeping the requester's words). Those lines group back under what was asked; a line still to
 * verify stands alone (two asks with the same words are two asks).
 */
export function groupAsked(lines: ItemRequestLine[]): { key: string; lines: ItemRequestLine[] }[] {
  const groups: { key: string; lines: ItemRequestLine[] }[] = []
  for (const l of lines) {
    const key = l.decision === null ? `#${l.id}` : (l.deskripsi_peminta ?? l.deskripsi_barang ?? '').trim().toLowerCase() + '|' + (l.note ?? '')
    const g = groups.find((x) => x.key === key)
    if (g) g.lines.push(l)
    else groups.push({ key, lines: [l] })
  }
  return groups
}

/**
 * The items: asked → approved → handed over → left, the stock now, the status (a table; cards on a phone).
 * Manager / Direktur do not change quantities here: they send the request back to admin gudang.
 */
function ItemsTable({ req }: { req: ItemRequestDetail }) {
  const live = req.lines.filter((l) => l.decision !== 'TOLAK')
  const decided = req.lines.some((l) => l.approved_qty != null)
  // during the Manager / Direktur approval nothing is handed over yet
  const handing = decided && !['PERLU_PERBAIKAN', 'CEK_LAPANGAN', 'APPROVAL_MANAGER', 'APPROVAL_DIREKTUR'].includes(req.status)
  const ended = ['SELESAI', 'DITOLAK', 'DIBATALKAN'].includes(req.status)
  // a line still to verify holds what was asked (1 DUS); once verified, the item's own unit (5 RIM)
  const pending = (l: ItemRequestLine) => l.decision === null && !!l.asked_unit
  // the stock of Master Produk (it drops with the serah terima); what is held for prepared NPBG under it
  const stockOf = (l: ItemRequestLine) => {
    const stock = l.on_hand ?? l.available
    if (stock == null) return ''
    const held = l.on_hand != null && l.available != null ? Math.round((l.on_hand - l.available) * 100) / 100 : 0
    const need = pending(l) ? Number(l.qty) * (l.asked_ratio ?? 1) : l.remaining > 0 ? l.remaining : Number(l.approved_qty ?? l.qty)
    const tone = l.available == null ? 'text-muted-foreground' : l.decision !== 'TOLAK' && l.available < need ? 'font-semibold text-red-600' : 'text-emerald-700'
    return <span className={tone}>{fmtQty(stock)} <Unit u={l.satuan} />{held > 0 && <span className="block text-[11px] font-normal text-muted-foreground">reserved {fmtQty(held)}</span>}</span>
  }

  // the lines of one requested item group under it; its verified items drop down
  const groups = groupAsked(req.lines)
  const [open, setOpen] = useState<Record<string, boolean>>({})
  const toggle = (k: string) => setOpen((o) => ({ ...o, [k]: !o[k] }))
  const sum = (ls: ItemRequestLine[], f: (l: ItemRequestLine) => number) => Math.round(ls.reduce((n, l) => n + f(l), 0) * 100) / 100
  const sameUnit = (ls: ItemRequestLine[]) => (new Set(ls.map((l) => l.satuan)).size === 1 ? ls[0].satuan : null)
  const groupName = (ls: ItemRequestLine[]) => (ls[0].deskripsi_peminta ?? ls[0].deskripsi_barang ?? '').trim()
  const npbgQty = (l: ItemRequestLine, status: string) => (l.decision === 'TOLAK' ? 0 : estimate(l, status)?.npbg ?? l.npbg?.qty ?? 0)
  const ppbQty = (l: ItemRequestLine, status: string) => (l.decision === 'TOLAK' ? 0 : estimate(l, status)?.ppb ?? l.ppb?.qty ?? 0)

  // a column shows only when it tells something the others do not
  const changed = live.some((l) => l.approved_qty != null && Number(l.approved_qty) !== Number(l.qty))
  const buying = live.some((l) => ppbQty(l, req.status) > 0)
  const ownStatus = req.lines.some((l) => l.line_status_label !== req.status_label || l.reject_reason || l.closed_reason)
  const pictures = req.lines.some((l) => (l.images?.length ?? 0) > 0)
  const given = isSale(req) ? 'shipped' : 'handed over'
  interface Col { key: string; label: string; left?: boolean; cell: (l: ItemRequestLine) => React.ReactNode; group: (ls: ItemRequestLine[]) => React.ReactNode }
  const cols: Col[] = [
    ...(!handing || changed ? [{
      key: 'asked', label: 'Requested',
      cell: (l: ItemRequestLine) => pending(l) ? <>
        {fmtQty(l.qty)} <Unit u={l.asked_unit} />
        {l.item_id && l.asked_ratio && l.asked_unit !== l.satuan && <span className="block text-[11px] font-normal text-primary">= {fmtQty(Math.round(Number(l.qty) * l.asked_ratio * 100) / 100)} {l.satuan}</span>}
      </> : <>{fmtQty(l.qty)} <Unit u={l.satuan} /></>,
      group: (ls: ItemRequestLine[]) => {
        const units = new Set(ls.map((l) => askedQty(l).unit))
        return units.size === 1 ? <>{fmtQty(sum(ls, (l) => askedQty(l).qty))} <Unit u={[...units][0]} /></> : ''
      },
    }] : []),
    ...(decided && !handing && changed ? [{
      key: 'approved', label: 'Approved',
      cell: (l: ItemRequestLine) => (l.approved_qty != null ? <>{fmtQty(l.approved_qty)} <Unit u={l.satuan} /></> : ''),
      group: (ls: ItemRequestLine[]) => <>{fmtQty(sum(ls, (l) => Number(l.approved_qty ?? 0)))} <Unit u={sameUnit(ls)} /></>,
    }] : []),
    // approved / handed over so far, e.g. 10/5
    ...(handing ? [{
      key: 'given', label: `${changed ? 'Approved' : 'Requested'} / ${given}`, left: true,
      cell: (l: ItemRequestLine) => (l.approved_qty != null && l.decision !== 'TOLAK' ? <QtyProgress total={Number(l.approved_qty)} done={l.fulfilled_qty} unit={l.satuan} /> : ''),
      group: (ls: ItemRequestLine[]) => (sameUnit(ls) ? <QtyProgress total={sum(ls, (l) => Number(l.approved_qty ?? 0))} done={sum(ls, (l) => Number(l.fulfilled_qty ?? 0))} unit={sameUnit(ls)} /> : ''),
    }] : []),
    ...(!ended ? [{ key: 'stock', label: 'Stock', cell: stockOf, group: () => '' }] : []),
    ...(buying ? [
      { key: 'do', label: 'From stock', cell: (l: ItemRequestLine) => (l.decision === 'TOLAK' ? 0 : <NpbgCell line={l} status={req.status} />), group: (ls: ItemRequestLine[]) => fmtQty(sum(ls, (l) => npbgQty(l, req.status))) },
      { key: 'pr', label: 'Purchased', cell: (l: ItemRequestLine) => (l.decision === 'TOLAK' ? 0 : <PpbCell line={l} status={req.status} />), group: (ls: ItemRequestLine[]) => fmtQty(sum(ls, (l) => ppbQty(l, req.status))) },
    ] : []),
  ]
  const oneStatus = (ls: ItemRequestLine[]) => new Set(ls.map((l) => l.line_status)).size === 1

  const card = (l: ItemRequestLine, nested = false) => (
    <li key={l.id} className={cn('space-y-2 p-4 text-sm', nested && 'bg-muted/20 pl-8')}>
      <div className="flex items-start justify-between gap-3"><LineName line={l} requestId={req.id} nested={nested} />{ownStatus && <DecisionCell line={l} />}</div>
      <dl className="grid grid-cols-2 gap-x-4 gap-y-1.5">
        {cols.map((c) => <div key={c.key}><dt className="text-xs text-muted-foreground">{c.label}</dt><dd className="tabular-nums">{c.cell(l)}</dd></div>)}
      </dl>
    </li>
  )
  const cellClass = (c: Col) => cn('whitespace-nowrap px-3 py-3 tabular-nums', !c.left && 'text-right')
  const row = (l: ItemRequestLine, num: number, nested = false) => (
    <tr key={l.id} className={cn('align-top', nested && 'bg-muted/20')}>
      <td className="px-4 py-3 tabular-nums text-muted-foreground">{nested ? '' : num}</td>
      <td className={cn('px-3 py-3', nested && 'pl-9')}><LineName line={l} requestId={req.id} nested={nested} /></td>
      {cols.map((c) => <td key={c.key} className={cellClass(c)}>{c.cell(l)}</td>)}
      {ownStatus && <td className="px-4 py-3"><DecisionCell line={l} /></td>}
      {/* the requester's images of this item, rightmost: from the request to its end */}
      {pictures && <td className="px-4 py-3"><LineImagesCell requestId={req.id} lineId={l.id} slots={l.images} /></td>}
    </tr>
  )

  return (
    <>
      {/* phone: one block per item */}
      <ul className="divide-y sm:hidden">
        {groups.map((g) => g.lines.length === 1 ? card(g.lines[0]) : (
          <li key={g.key}>
            <button type="button" onClick={() => toggle(g.key)} aria-expanded={!!open[g.key]} className="flex w-full items-start gap-2 p-4 text-left text-sm">
              <ChevronDown className={cn('mt-0.5 size-4 shrink-0 text-muted-foreground transition-transform', !open[g.key] && '-rotate-90')} />
              <span className="min-w-0 flex-1"><span className="block break-words font-medium">{groupName(g.lines)}</span><span className="block text-xs text-muted-foreground">{g.lines.length} warehouse items</span></span>
              <span className="shrink-0 text-right tabular-nums">{cols[0]?.group(g.lines)}</span>
            </button>
            {open[g.key] && <ul className="divide-y border-t">{g.lines.map((l) => card(l, true))}</ul>}
          </li>
        ))}
      </ul>

      <div className="hidden overflow-x-auto sm:block">
        <table className="w-full text-sm">
          <thead className="whitespace-nowrap border-b bg-muted/40 text-left text-xs text-muted-foreground">
            <tr>
              <th className="w-10 px-4 py-2.5 font-medium">#</th>
              <th className="min-w-[14rem] px-3 py-2.5 font-medium">Item</th>
              {cols.map((c) => <th key={c.key} className={cn('px-3 py-2.5 font-medium', !c.left && 'text-right')}>{c.label}</th>)}
              {ownStatus && <th className="min-w-[9rem] px-4 py-2.5 font-medium">Status</th>}
              {pictures && <th className="px-4 py-2.5 text-right font-medium">Image</th>}
            </tr>
          </thead>
          <tbody className="divide-y">
            {groups.map((g, gi) => g.lines.length === 1 ? row(g.lines[0], gi + 1) : [
              <tr key={g.key} className="cursor-pointer align-top hover:bg-muted/50" onClick={() => toggle(g.key)} aria-expanded={!!open[g.key]}>
                <td className="px-4 py-3 tabular-nums text-muted-foreground">{gi + 1}</td>
                <td className="px-3 py-3">
                  <div className="flex items-start gap-1.5">
                    <ChevronDown className={cn('mt-0.5 size-4 shrink-0 text-muted-foreground transition-transform', !open[g.key] && '-rotate-90')} />
                    <div className="min-w-0">
                      <div className="break-words font-medium">{groupName(g.lines)}</div>
                      <div className="text-xs text-muted-foreground">{g.lines.length} warehouse items{g.lines[0].note ? ` · ${g.lines[0].note}` : ''}</div>
                    </div>
                  </div>
                </td>
                {cols.map((c) => <td key={c.key} className={cellClass(c)}>{c.group(g.lines)}</td>)}
                {ownStatus && <td className="px-4 py-3">{oneStatus(g.lines) && <DecisionCell line={g.lines[0]} />}</td>}
                {pictures && <td className="px-4 py-3" onClick={(e) => e.stopPropagation()}><LineImagesCell requestId={req.id} lineId={g.lines[0].id} slots={g.lines[0].images} /></td>}
              </tr>,
              ...(open[g.key] ? g.lines.map((l) => row(l, gi + 1, true)) : []),
            ])}
          </tbody>
        </table>
      </div>
    </>
  )
}

/**
 * Gudang: how much of each item it gives now, from the real stock (≤ what is left, ≤ the stock).
 * That becomes one NPBG; what cannot be given may go to a Draft PPB. Or the rest is closed.
 */
function FulfillPanel({ req, panelRef }: { req: ItemRequestDetail; panelRef: React.RefObject<HTMLDivElement | null> }) {
  const fulfill = useFulfill(req.id)
  const close = useCloseRemaining(req.id)
  const plan = req.plan ?? []
  const [qty, setQty] = useState<Record<number, string>>({})
  const [toPpb, setToPpb] = useState<Record<number, boolean>>({})
  const [closing, setClosing] = useState(false)
  const [reason, setReason] = useState('')
  const [err, setErr] = useState<string | null>(null)
  useEffect(() => {
    setQty((q) => Object.fromEntries(plan.map((p) => [p.line_id, q[p.line_id] ?? String(p.suggested)])))
    setToPpb((t) => Object.fromEntries(plan.map((p) => [p.line_id, t[p.line_id] ?? !p.in_procurement])))
  }, [req.plan]) // eslint-disable-line react-hooks/exhaustive-deps

  if (!req.can_fulfill && !req.can_close) return null
  const rows = plan.map((p) => {
    const v = num(qty[p.line_id] ?? '0')
    const left = Number.isFinite(v) ? Math.max(0, p.remaining - v) : p.remaining
    return { p, v, left }
  })
  const giving = rows.filter((r) => r.v > 0).length
  const shortage = rows.filter((r) => r.left > 0 && !r.p.in_procurement && toPpb[r.p.line_id]).length

  const submit = () => {
    setErr(null)
    for (const { p, v } of rows) {
      if (!Number.isFinite(v) || v < 0) return invalidTo(setErr, `Quantity ${p.deskripsi} is not valid.`)
      if (v > p.remaining) return invalidTo(setErr, `${p.deskripsi}: at most the remaining need (${fmtQty(p.remaining)}).`)
      if (v > 0 && p.available != null && v > p.available) return invalidTo(setErr, `${p.deskripsi}: stock is only ${fmtQty(p.available)}.`)
    }
    if (giving === 0 && shortage === 0) return invalidTo(setErr, 'Fill in the quantity handed over, or pass the shortage on to Draft Purchase Request.')
    fulfill.mutate(rows.map(({ p, v }) => ({ line_id: p.line_id, qty: v, shortage_to_ppb: !!toPpb[p.line_id] && !p.in_procurement })), {
      onError: (e) => setErr(apiErrorMessage(e)),
    })
  }
  const doClose = () => {
    setErr(null)
    if (!reason.trim()) return invalidTo(setErr, 'Write the reason for closing the remaining need.', 'close-reason')
    close.mutate({ reason: reason.trim() }, { onSuccess: () => { setClosing(false); setReason('') }, onError: (e) => setErr(apiErrorMessage(e)) })
  }

  return (
    <div ref={panelRef} id="siapkan" className="scroll-mt-4">
      <Panel title="Prepare items from stock" className="border-primary/30">
        {req.can_fulfill && plan.length > 0 && (
          <ul className="divide-y">
            {rows.map(({ p, left }) => (
              <li key={p.line_id} className="grid gap-3 p-4 text-sm sm:grid-cols-[minmax(0,1fr)_auto] sm:items-start">
                <div className="min-w-0">
                  <div className="break-words font-medium">{p.deskripsi}</div>
                  <div className="text-xs text-muted-foreground">
                    {p.kode_barang && <span className="">{p.kode_barang} · </span>}
                    remaining need <b className="text-foreground">{fmtQty(p.remaining)} {p.satuan ?? ''}</b> · stock available{' '}
                    <b className={(p.available ?? 0) < p.remaining ? 'text-red-600' : 'text-emerald-700'}>{p.available != null ? fmtQty(p.available) : ''}</b>
                  </div>
                  {!p.item_id && <div className="mt-1 text-xs text-amber-700">Not matched to a warehouse item yet, cannot be issued from stock.</div>}
                </div>
                <div className="flex flex-wrap items-center gap-x-4 gap-y-2 sm:justify-end">
                  {/* what the stock has now, never less: Gudang does not hand over part of it */}
                  <span className="text-xs text-muted-foreground">Handed Over <b className="text-sm tabular-nums text-foreground">{fmtQty(num(qty[p.line_id] ?? '0') || 0)}</b> {p.satuan ?? ''}</span>
                  {left > 0 && (p.in_procurement ? (
                    <span className="text-xs text-indigo-700">{fmtQty(left)} being purchased</span>
                  ) : (
                    <label className="flex cursor-pointer items-center gap-2 text-xs">
                      <input type="checkbox" className="size-4 accent-primary" checked={!!toPpb[p.line_id]} onChange={(e) => setToPpb((t) => ({ ...t, [p.line_id]: e.target.checked }))} />
                      short {fmtQty(left)} to Draft PPB
                    </label>
                  ))}
                </div>
              </li>
            ))}
          </ul>
        )}
        <div className="space-y-3 border-t p-4">
          {closing && (
            <div className="space-y-2 rounded-lg border bg-muted/30 p-3">
              <Label htmlFor="close-reason">Reason for closing the remaining need *</Label>
              <Input id="close-reason" autoFocus maxLength={255} value={reason} onChange={(e) => setReason(e.target.value)} placeholder="e.g. No longer needed / replaced by another item" />
              <div className="flex justify-end gap-2">
                <Button size="sm" variant="ghost" onClick={() => { setClosing(false); setErr(null) }}>Cancel</Button>
                <Button size="sm" onClick={doClose} disabled={close.isPending}><Lock className="size-4" /> Close the rest</Button>
              </div>
            </div>
          )}
          {err && <p className="rounded-md bg-destructive/10 px-3 py-2 text-sm text-destructive">{err}</p>}
          <div className="flex flex-col gap-2 sm:flex-row sm:items-center sm:justify-between">
            <span className="text-sm text-muted-foreground">
              {req.can_fulfill ? `${giving} items ${isSale(req) ? 'to ship' : 'handed over'}${shortage ? ` · ${shortage} shortage to Draft Purchase Request` : ''} · stock is reduced right away` : 'There is still a remaining need.'}
            </span>
            <div className="flex flex-wrap gap-2">
              {req.can_close && !closing && <Button variant="outline" onClick={() => setClosing(true)}><Lock className="size-4" /> Close the rest</Button>}
              {req.can_fulfill && plan.length > 0 && (
                <Button onClick={submit} disabled={fulfill.isPending}><PackageCheck className="size-4" /> {fulfill.isPending ? 'Saving…' : 'Create Delivery Order & prepare'}</Button>
              )}
            </div>
          </div>
        </div>
      </Panel>
    </div>
  )
}

/** Every giving of goods: NPBG #1, #2 …, and its serah terima proof; its items only when they are not simply all of the request. */
function Fulfillments({ req }: { req: ItemRequestDetail }) {
  const list = req.fulfillments ?? []
  if (list.length === 0) return null
  const asked = req.lines.filter((l) => l.decision !== 'TOLAK')
  const whole = (f: Fulfillment) => list.length === 1 && f.lines.length === asked.length
    && f.lines.every((x) => Number(x.handed_qty ?? x.qty) === Number(asked.find((l) => l.id === x.line_id)?.approved_qty))
  return (
    <Panel title="Delivery Order">
      <ul className="divide-y">{list.map((f) => <FulfillmentRow key={f.id} reqId={req.id} f={f} sale={isSale(req)} several={list.length > 1} items={!whole(f)} />)}</ul>
    </Panel>
  )
}

const FULFIL_TONE: Record<Fulfillment['status'], [string, string]> = {
  DISIAPKAN: ['bg-violet-50 text-violet-800', 'Ready for handover'],
  SIAP: ['bg-cyan-50 text-cyan-800', 'Ready for handover'],
  DISERAHKAN: ['bg-emerald-50 text-emerald-800', 'Handed over'],
}

function FulfillmentRow({ reqId, f, sale, several, items }: { reqId: number; f: Fulfillment; sale: boolean; several: boolean; items: boolean }) {
  const photo = useFulfillmentFile(reqId, f.id, 'handover', f.photo)
  const sign = useFulfillmentFile(reqId, f.id, 'signature', f.signature)
  const readyPhoto = useFulfillmentFile(reqId, f.id, 'ready', !!f.ready?.photo)
  const npbgId = f.lines.find((l) => l.npbg_id)?.npbg_id
  return (
    <li className="space-y-2 p-4 text-sm">
      <div className="flex flex-wrap items-center justify-between gap-2">
        <div className="flex items-center gap-2">
          {several && <span className="font-semibold">#{f.seq}</span>}
          {npbgId ? <Link to={`/npbg/${npbgId}`} className=" text-primary hover:underline">{f.no_npbg}</Link> : <span className="">{f.no_npbg}</span>}
        </div>
        <span className={cn('rounded px-1.5 py-0.5 text-xs font-medium', FULFIL_TONE[f.status][0])}>{sale ? (f.status === 'DISERAHKAN' ? 'Picked up' : f.status === 'SIAP' ? 'Ready Order' : 'Prepared') : FULFIL_TONE[f.status][1]}</span>
      </div>
      {items && <ul className="space-y-1">
        {f.lines.map((l) => (
          <li key={l.id} className="flex items-center justify-between gap-3">
            <span className="min-w-0 break-words">{l.deskripsi}</span>
            <span className="shrink-0 tabular-nums">
              {l.handed_qty != null && l.handed_qty !== l.qty ? <><s className="text-muted-foreground">{fmtQty(l.qty)}</s> {fmtQty(l.handed_qty)}</> : fmtQty(l.handed_qty ?? l.qty)} {l.satuan ?? ''}
            </span>
          </li>
        ))}
      </ul>}
      <div className="text-xs text-muted-foreground">
        Prepared {fmtDateTime(f.prepared_at)}{f.prepared_by ? ` · ${f.prepared_by}` : ''}
        {f.ready && <> · {sale ? 'Ready Order' : 'ready'} {fmtDateTime(f.ready.at)}{f.ready.by ? ` · ${f.ready.by}` : ''}</>}
        {f.handed_at && <> · {sale ? 'picked up' : 'handed over'} {fmtDateTime(f.handed_at)}{f.handed_by ? ` · ${f.handed_by}` : ''} · {sale ? 'taken by' : 'received'} {f.received_by ?? '-'}</>}
      </div>
      {f.note && <div className="text-xs">{f.note}</div>}
      {readyPhoto.data && (
        <button type="button" onClick={() => openImage({ src: readyPhoto.data, alt: `Ready Order #${f.seq}` })} className="block w-full cursor-zoom-in overflow-hidden rounded-md border bg-muted" title="View photo">
          <img src={readyPhoto.data} alt={`Ready Order #${f.seq}`} className="h-28 w-full object-cover" />
        </button>
      )}
      {f.status === 'DISERAHKAN' && (f.photo || f.signature) && (
        <div className="grid grid-cols-2 gap-2 pt-1">
          <button type="button" onClick={() => openImage([{ src: photo.data, alt: `Handover photo #${f.seq}` }, ...(sign.data ? [{ src: sign.data, alt: `Tanda tangan ${f.received_by ?? ''}` }] : [])])}
            className="block cursor-zoom-in overflow-hidden rounded-md border bg-muted" title="View photo">
            {photo.data ? <img src={photo.data} alt={`Handover photo #${f.seq}`} className="h-28 w-full object-cover" /> : <div className="h-28" />}
          </button>
          <div className="flex cursor-zoom-in flex-col rounded-md border bg-white p-1" onClick={() => sign.data && openImage({ src: sign.data, alt: `Tanda tangan ${f.received_by ?? ''}` })}>
            <div className="flex flex-1 items-center justify-center">{sign.data && <img src={sign.data} alt={`Signature #${f.seq}`} className="max-h-24 w-full object-contain" />}</div>
            <div className="border-t pt-0.5 text-center text-xs text-slate-600">{f.received_by ?? '-'}</div>
          </div>
        </div>
      )}
    </li>
  )
}

/** The proof of the serah terima: photo and signature. */
function HandoverProof({ req }: { req: ItemRequestDetail }) {
  // the old flow's single serah terima (newer ones are listed per NPBG)
  const h = (req.fulfillments ?? []).length === 0 ? req.handover : null
  const photo = useHandoverFile(req.id, 'handover', !!h?.photo)
  const sign = useHandoverFile(req.id, 'signature', !!h?.signature)
  if (!h) return null
  return (
    <Panel title="Handover proof" aside={<span className="text-xs text-muted-foreground">{fmtDateTime(h.at)}</span>}>
      <div className="grid grid-cols-2 gap-3 p-4">
        <button type="button" onClick={() => openImage([{ src: photo.data, alt: 'Handover photo' }, ...(sign.data ? [{ src: sign.data, alt: 'Recipient signature' }] : [])])}
          className="block cursor-zoom-in overflow-hidden rounded-md border bg-muted" title="View photo">
          {photo.data ? <img src={photo.data} alt="Handover photo" className="h-44 w-full object-cover" /> : <div className="h-44" />}
        </button>
        <div className="flex cursor-zoom-in flex-col rounded-md border bg-white p-2" onClick={() => sign.data && openImage({ src: sign.data, alt: 'Recipient signature' })}>
          <div className="flex flex-1 items-center justify-center">{sign.data && <img src={sign.data} alt="Recipient signature" className="max-h-36 w-full object-contain" />}</div>
          <div className="border-t pt-1 text-center text-xs text-slate-600">{h.received_by ?? '-'}</div>
        </div>
      </div>
      <dl className="divide-y border-t px-4 text-sm">
        <Row label="Received by">{h.received_by ?? '-'}</Row>
        <Row label="Handed over by">{h.by ?? '-'}</Row>
      </dl>
    </Panel>
  )
}

/** A titled card (Classroom-like: rounded, a plain title). */
function Panel({ title, aside, children, className }: { title: string; aside?: React.ReactNode; children: React.ReactNode; className?: string }) {
  return (
    <Card className={cn('overflow-hidden rounded-lg', className)}>
      <div className="flex items-center justify-between gap-2 border-b px-4 py-3 sm:px-5">
        <h2 className="text-[15px] font-medium">{title}</h2>
        {aside}
      </div>
      {children}
    </Card>
  )
}

function Row({ label, children }: { label: string; children: React.ReactNode }) {
  return (
    <div className="flex items-start justify-between gap-4 py-2">
      <dt className="shrink-0 text-muted-foreground">{label}</dt>
      <dd className="min-w-0 break-words text-right font-medium">{children}</dd>
    </div>
  )
}

const LOG_TEXT: Record<string, string> = {
  'ADMIN.VALIDASI': 'Verified by warehouse admin',
  'LAPANGAN.APPROVE': 'Ready Order: goods as the system says', 'LAPANGAN.RETURN': 'Goods do not match, back to admin',
  'MANAGER.APPROVE': 'Approved by Manager', 'MANAGER.REJECT': 'Rejected by Manager', 'MANAGER.RETURN': 'Returned by Manager for correction',
  'DIREKTUR.APPROVE': 'Approved by Director', 'DIREKTUR.REJECT': 'Rejected by Director', 'DIREKTUR.RETURN': 'Returned by Director for correction',
  'GUDANG.APPROVE': 'Prepared by warehouse', 'GUDANG.REJECT': 'Rejected by warehouse',
  'GUDANG.FULFILL': 'Delivery Order created from stock', 'GUDANG.CONFIRM': 'Quantity handed over is set by the warehouse', 'GUDANG.SHORTAGE': 'Shortage to Draft Purchase Request', 'GUDANG.CLOSE': 'Remaining need closed',
  'SERAH_TERIMA.HANDOVER': 'Items handed over',
}

/** Everything that happened to the request, oldest first. */
function Activity({ req }: { req: ItemRequestDetail }) {
  const items = [
    { at: req.created_at, text: 'Request created', by: req.requester_name, note: null as string | null, bad: false },
    ...(req.approval_log.length === 0 && req.processed_at ? [{ at: req.processed_at, text: 'Processed by warehouse admin', by: req.processed_by_name, note: null, bad: false }] : []),
    ...[...req.approval_log].reverse().map((a) => ({ at: a.at ?? '', text: isAutoApproval(a.note) ? BYPASS_TEXT : LOG_TEXT[`${a.stage}.${a.action}`] ?? a.action,
      by: isAutoApproval(a.note) ? `bypass ${a.user_name ?? 'Director'}` : a.user_name, note: isAutoApproval(a.note) ? null : clean(a.note) ?? null, bad: a.action === 'REJECT' || a.action === 'RETURN' })),
    ...(req.status === 'DIBATALKAN' ? [{ at: '', text: 'Request cancelled', by: null, note: null, bad: true }] : []),
  ]
  return (
    <ol className="space-y-3 p-4">
      {items.map((a, i) => (
        <li key={i} className="flex gap-3 text-sm">
          <span className={cn('mt-1.5 size-2 shrink-0 rounded-full', a.bad ? 'bg-red-500' : i === items.length - 1 ? 'bg-primary' : 'bg-muted-foreground/40')} />
          <div className="min-w-0">
            <div className={cn('font-medium', a.bad && 'text-red-700')}>{a.text}</div>
            <div className="text-xs text-muted-foreground">{[a.at ? fmtDateTime(a.at) : null, a.by].filter(Boolean).join(' · ')}</div>
            {a.note && <div className="mt-0.5 text-xs">{a.note}</div>}
          </div>
        </li>
      ))}
    </ol>
  )
}

export function ItemRequestDetailPage() {
  const { id } = useParams()
  const { user, hasPermission } = useAuth()
  const { data: req, isLoading } = useItemRequest(Number(id))
  const cancel = useCancelItemRequest(Number(id))
  const proxy = useRequestProxy(Number(id))
  const proc = useProcessItemRequest(Number(id))
  const urgency = useSetUrgency(Number(id))
  const match = useMatchLine(Number(id))
  const share = useShareBase()
  const location = useLocation()
  const prepareRef = useRef<HTMLDivElement>(null)
  const confirmRef = useRef<HTMLDivElement>(null)

  // only while admin gudang still validates (or fixes what was sent back); afterwards the request is in approval
  const canProcess = !!req && hasPermission('item_request.process') && ['MENUNGGU', 'DIPROSES', 'PERLU_PERBAIKAN'].includes(req.status)
  const open = useMemo(() => (canProcess && req ? req.lines.filter((l) => l.decision === null) : []), [req, canProcess])
  const [choices, setChoices] = useState<Record<number, Choice>>({})
  // the item being verified: the row that is unfolded (the first one by default)
  const [selectedLineId, setSelectedLineId] = useState<number | null>(null)
  useEffect(() => {
    setSelectedLineId((id) => (id === 0 || (id !== null && open.some((l) => l.id === id)) ? id : open[0]?.id ?? null))
  }, [open])
  const [pelanggan, setPelanggan] = useState('')
  const [verifyNote, setVerifyNote] = useState('')
  const [tipe, setTipe] = useState<'Penjualan' | 'Non Penjualan'>('Non Penjualan')
  const [err, setErr] = useState<string | null>(null)

  // default per line: the best recommendation, the quantity asked
  useEffect(() => {
    // the item already saved on the line; nothing picked for the admin (no blue row before a click)
    setChoices((prev) => Object.fromEntries(open.map((l) => {
      if (prev[l.id]) return [l.id, prev[l.id]]
      const items = savedItem(l) ? [savedItem(l)!] : []
      return [l.id, { items, qtys: distribute(items, Number(l.qty)), serials: l.item_id && l.serials?.length ? { [l.item_id]: l.serials } : {} }]
    })))
  }, [open])
  useEffect(() => { if (req) setPelanggan((p) => p || req.npbg_pelanggan || req.divisi || req.requester_name || '') }, [req])
  useEffect(() => { if (req?.npbg_tipe) setTipe(req.npbg_tipe) }, [req?.npbg_tipe])
  // opened from the Approval page's "Siapkan barang"
  const wantsPrepare = location.hash === '#siapkan' && (!!req?.can_fulfill || !!req?.can_handover)
  useEffect(() => {
    if (wantsPrepare) (req?.can_handover ? confirmRef : prepareRef).current?.scrollIntoView({ behavior: 'smooth', block: 'start' })
  }, [wantsPrepare]) // eslint-disable-line react-hooks/exhaustive-deps

  if (isLoading || !req) return <div className="space-y-4"><BackLink to="/item-requests" label="Item Request" /><DetailFallback loading={isLoading} /></div>

  const canCancel = req.status === 'MENUNGGU' && (req.requester_id === user?.id || hasPermission('item_request.process'))
  const info = STAGE_INFO[req.status]
  const myTurn = !!info && (req.can_approve || req.can_handover || !!req.can_fulfill)
  const sentBack = req.status === 'PERLU_PERBAIKAN' ? req.approval_log.find((a) => a.action === 'RETURN') : undefined

  const submit = () => {
    setErr(null)
    const unmatched = open.find((l) => choices[l.id]?.items.length === 0)
    if (unmatched) { setSelectedLineId(unmatched.id); return invalidTo(setErr, `"${unmatched.deskripsi_peminta ?? unmatched.deskripsi_barang}" is not selected from the Product Master yet; if it is not there, add it first.`) }
    if (!pelanggan.trim()) return invalidTo(setErr, 'Fill in the Customer for the Delivery Order.', 'pr-pelanggan')
    
    // the picked items together: exactly what was asked (the stock decides NPBG / Draft PPB after the approval)
    const empty = open.find((l) => choices[l.id]?.items.some((it) => qtyOf(choices[l.id].qtys[it.id]) <= 0))
    if (empty) { setSelectedLineId(empty.id); return invalidTo(setErr, `Fill in the quantity of each item for "${empty.deskripsi_peminta ?? empty.deskripsi_barang}", or untick it.`) }
    const over = open.find((l) => split(choices[l.id]).total > Number(l.qty) || split(choices[l.id]).total <= 0)
    if (over) { setSelectedLineId(over.id); return invalidTo(setErr, `Quantity of "${over.deskripsi_peminta ?? over.deskripsi_barang}" 1–${fmtQty(over.qty)} ${over.satuan ?? ''} (requested). Short stock is fine: the rest is bought through Draft Purchase Request.`) }
    const noReason = open.find((l) => split(choices[l.id]).total < Number(l.qty) && !(choices[l.id].reason ?? '').trim())
    if (noReason) { setSelectedLineId(noReason.id); return invalidTo(setErr, `"${noReason.deskripsi_peminta ?? noReason.deskripsi_barang}" is given less than requested: fill in the reason.`, `reason-${noReason.id}`) }

    // items with serial numbers: one serial per unit given from stock, picked here
    const snShort = open.find((l) => choices[l.id].items.some((it) => { const n = choices[l.id].snNeed?.[it.id]; return n != null && (choices[l.id].serials?.[it.id] ?? []).length !== n }))
    if (snShort) {
      setSelectedLineId(snShort.id)
      const it = choices[snShort.id].items.find((i) => { const n = choices[snShort.id].snNeed?.[i.id]; return n != null && (choices[snShort.id].serials?.[i.id] ?? []).length !== n })!
      return invalidTo(setErr, `Select ${choices[snShort.id].snNeed?.[it.id]} serial number(s) for ${it.description}.`)
    }

    proc.mutate({
      lines: Object.fromEntries(open.map((l) => [l.id, {
        items: choices[l.id].items.map((it) => ({ item_id: it.id, qty: qtyOf(choices[l.id].qtys[it.id]),
          ...(choices[l.id].serials?.[it.id]?.length ? { serials: choices[l.id].serials![it.id] } : {}) })),
        reason: split(choices[l.id]).total < Number(l.qty) ? (choices[l.id].reason ?? '').trim() : null,
        ...(choices[l.id].unit ? { unit: choices[l.id].unit } : {}),
      }])),
      note: verifyNote.trim() || null,
      npbg: { pelanggan: pelanggan.trim(), tipe_npbg: tipe },
    }, { onError: (e) => setErr(apiErrorMessage(e)) })
  }

  const copyLink = async () => {
    const url = trackUrl(req.track_token, share.base)
    if (await copyText(url)) toast.success('Status link copied. Send it to the requester to follow the status.')
    else toast.error(`Cannot copy automatically. Copy by hand: ${url}`, { duration: 15000 })
  }

  const overdue = !!req.needed_date && !['SELESAI', 'DITOLAK', 'DIBATALKAN'].includes(req.status) && new Date(req.needed_date) < new Date(new Date().toDateString())

  const matched = open.filter((l) => (choices[l.id]?.items.length ?? 0) > 0).length
  const decidedLines = req.lines.filter((l) => !open.includes(l))
  const heading = open.length > 0 ? 'Verification'
    : !myTurn ? null
      : req.can_handover ? (isSale(req) ? 'Ship to the customer' : 'Hand over the items')
        : req.can_fulfill ? 'Prepare the items'
          : req.status === 'CEK_LAPANGAN' ? 'Ready Order: check the goods'
          : req.approve_as === 'DIREKTUR' && req.status === 'APPROVAL_MANAGER' ? 'Your approval, ahead of the Manager' : 'Your approval'
  const links = !!req.track_token || canProcess || canCancel
  const proxied = !!(req.can_proxy || req.proxy?.code)

  return (
    <div className="pb-8">
      {/*
        Left: the request (its steps, its facts once, its items). Right: what this user does now, then the Chatter.
        On a phone the action comes first, except while verifying: there it follows the items.
      */}
      <div className="grid gap-4 lg:grid-cols-[minmax(0,1fr)_20rem] lg:grid-rows-[auto_1fr]">
        <header className="flex min-w-0 flex-wrap items-center justify-between gap-3">
          <div className="min-w-0">
          <div className="flex flex-wrap items-center gap-2">
            <h1 className="mr-1 text-xl font-semibold tracking-tight">{req.number}</h1>
            <RequestStatusBadge status={req.status} label={req.status_label} />
            {req.urgency === 'URGENT' && <span className="inline-flex items-center gap-1 rounded-md bg-red-50 px-2 py-0.5 text-xs font-semibold text-red-700"><AlertTriangle className="size-3.5" />Urgent</span>}
          </div>
          <p className="mt-0.5 text-sm text-muted-foreground">{isSale(req) ? req.origin?.customer ?? '-' : [req.requester_name, req.divisi].filter(Boolean).join(' · ')}</p>
          </div>
          <div className="flex flex-wrap items-center gap-2"><SmartButtons type="item_request" id={Number(id)} /><TemplatePrintButton docType="REQ" id={req.id} /></div>
        </header>

        {/* ---- your part, then the Chatter (right); on a phone the Chatter drops under the request */}
        <aside className="contents lg:col-start-2 lg:row-span-2 lg:row-start-1 lg:block lg:space-y-4">
          {(heading || links || proxied) && <div className={cn(open.length > 0 && 'order-2 lg:order-none')}>
            <Card className="overflow-hidden rounded-lg">
              {heading && <div className="space-y-3 p-4">
                <h2 className="text-[15px] font-medium">{heading}</h2>

                {open.length > 0 ? (
                  // admin gudang: verify, then send to approval
                  <div className="space-y-3">
                    {/* a Sales Order already says who it is for, and that it is a sale */}
                    {!isSale(req) && <><div className="space-y-1"><Label htmlFor="pr-pelanggan" className="text-xs">Delivery Order Customer</Label><Input id="pr-pelanggan" value={pelanggan} maxLength={200} onChange={(e) => setPelanggan(e.target.value)} /></div>
                    <div className="space-y-1"><Label htmlFor="pr-tipe" className="text-xs">Delivery Order Type</Label>
                      <Select id="pr-tipe" value={tipe} onChange={(e) => setTipe(e.target.value as typeof tipe)}><option>Non Penjualan</option><option>Penjualan</option></Select>
                    </div></>}
                    <div className="space-y-1"><Label htmlFor="pr-note" className="text-xs">Admin notes (optional)</Label>
                      <Textarea id="pr-note" rows={2} maxLength={1000} value={verifyNote} onChange={(e) => setVerifyNote(e.target.value)} placeholder="Read by Manager, Director & requester" />
                    </div>
                    {err && <p className="rounded-md bg-destructive/10 px-3 py-2 text-sm text-destructive">{err}</p>}
                    <Button className="w-full" onClick={submit} disabled={proc.isPending}>
                      <CheckCircle2 className="size-4" /> {proc.isPending ? 'Sending…' : 'Send to approval'}
                    </Button>
                  </div>
                ) : (
                  <div className="[&>button]:w-full [&>div]:w-full [&>div]:items-stretch [&_.flex-wrap>button]:flex-[1_1_40%]">
                    <ApprovalActions req={req} onPrepare={() => prepareRef.current?.scrollIntoView({ behavior: 'smooth', block: 'start' })} />
                  </div>
                )}
              </div>}

              {proxied && (
                <div className="border-t p-4 first:border-t-0">
                  <ProxyPickup number={req.number} proxy={req.proxy} busy={proxy.create.isPending || proxy.cancel.isPending}
                    onCreate={(name) => proxy.create.mutateAsync(name)} onCancel={() => proxy.cancel.mutateAsync()} searchPeople={proxy.people} />
                </div>
              )}
              {links && (
                <div className="flex flex-wrap gap-1 border-t px-2 py-1.5 first:border-t-0">
                  {req.track_token && <Button size="sm" variant="ghost" className="h-8 text-xs" onClick={copyLink}><Copy className="size-3.5" /> Copy status link</Button>}
                  {canProcess && (
                    <Button size="sm" variant="ghost" className={cn('h-8 text-xs', req.urgency !== 'URGENT' && 'text-red-700 hover:text-red-800')} disabled={urgency.isPending}
                      onClick={() => urgency.mutate(req.urgency === 'URGENT' ? null : 'URGENT')}>
                      <AlertTriangle className="size-3.5" /> {req.urgency === 'URGENT' ? 'Remove urgent' : 'Mark urgent'}
                    </Button>
                  )}
                  {canCancel && (
                    <Button size="sm" variant="ghost" className="h-8 text-xs text-destructive hover:text-destructive" disabled={cancel.isPending}
                      onClick={async () => { if ((await confirmDialog('Cancel this request?'))) cancel.mutate() }}>
                      <Ban className="size-3.5" /> Cancel
                    </Button>
                  )}
                </div>
              )}
            </Card>
          </div>}
          <Chatter type="item_request" id={Number(id)} className="order-last lg:sticky lg:top-20 lg:order-none" />
        </aside>

        {/* ---- the request (left) */}
        <main className="min-w-0 space-y-4 lg:col-start-1 lg:row-start-2">
          {sentBack && (
            <div className="flex gap-3 rounded-lg border border-orange-300 bg-orange-50 p-4 text-sm">
              <Undo2 className="mt-0.5 size-4 shrink-0 text-orange-700" />
              <div>
                <div className="font-semibold text-orange-900">Returned for correction{sentBack.user_name ? ` by ${sentBack.user_name}` : ''}</div>
                <p className="text-orange-900/80">{clean(sentBack.note)}</p>
              </div>
            </div>
          )}

          <Card className="rounded-lg">
            <div className="px-4 py-4 sm:px-5"><StepsBar steps={req.timeline} /></div>
            <Facts req={req} overdue={overdue} />
          </Card>

          {/* admin gudang verifies in the list itself: a row unfolds to pick its item(s) */}
          {open.length > 0 && (
            <Panel title="Items" aside={!req.origin && <span className="text-xs tabular-nums text-muted-foreground">{matched} / {open.length} matched</span>}>
              <ol id="verifikasi" className="divide-y">
                {open.map((l, i) => choices[l.id] && (
                  <OpenLine key={l.id} no={i + 1} line={l} requestId={req.id} origin={req.origin} choice={choices[l.id]}
                    open={selectedLineId === l.id} onToggle={() => setSelectedLineId(selectedLineId === l.id ? 0 : l.id)}
                    onChange={(c) => setChoices((x) => ({ ...x, [l.id]: c }))}
                    onPatch={(f) => setChoices((x) => (x[l.id] ? { ...x, [l.id]: f(x[l.id]) } : x))}
                    saving={match.isPending && match.variables?.lineId === l.id}
                    onPick={(itemId) => match.mutate({ lineId: l.id, itemId }, { onError: (e) => setErr(apiErrorMessage(e)) })} />
                ))}
              </ol>
              {(req.images?.length ?? 0) > 0 && <div className="border-t px-4 py-3"><RequestImages requestId={req.id} slots={req.images} size="size-24" /></div>}
            </Panel>
          )}
          {/* what was asked → approved → given (NPBG) / bought (PPB) */}
          {decidedLines.length > 0 && (
            <Panel title={open.length > 0 ? 'Already decided' : 'Items'}>
              <ItemsTable req={{ ...req, lines: decidedLines }} />
              {open.length === 0 && (req.images?.length ?? 0) > 0 && <div className="border-t px-4 py-3"><RequestImages requestId={req.id} slots={req.images} size="size-24" /></div>}
            </Panel>
          )}

          <FulfillPanel req={req} panelRef={prepareRef} />
          <div id="konfirmasi" ref={confirmRef} className="scroll-mt-20"><Fulfillments req={req} /></div>
          <HandoverProof req={req} />

          {/* who did what, for whoever wants to know: the steps above already say where it stands */}
          <details className="group overflow-hidden rounded-lg border bg-card">
            <summary className="flex cursor-pointer list-none items-center justify-between px-4 py-3 text-[15px] font-medium sm:px-5">Activity <ChevronDown className="size-4 -rotate-90 text-muted-foreground transition-transform group-open:rotate-0" /></summary>
            <div className="border-t"><Activity req={req} /></div>
          </details>
        </main>
      </div>
    </div>
  )
}

/** What there is to know about the request, each thing once, only what is filled in. */
function Facts({ req, overdue }: { req: ItemRequestDetail; overdue: boolean }) {
  const o = req.origin
  const sale = isSale(req)
  const d = req.sale_delivery
  const path = o && (o.type === 'SO' ? `/sales-orders/${o.id}` : o.type === 'MO' ? `/mrp/orders/${o.id}` : `/disassembly/orders/${o.id}`)
  // the automatic note of a document's request only repeats that document
  const note = req.note && !(o && req.note.includes(o.number)) ? req.note : null
  const facts: [string, React.ReactNode][] = [
    ['Request date', fmtDate(req.request_date)],
    [o?.label ?? 'Form', o ? <Link to={path!} className="text-primary hover:underline">{o.number}</Link> : req.form_label],
    [req.form_detail_label ?? 'Detail', o ? null : req.form_detail],
    ['Sales', sale ? req.requester_name : null],
    ['Customer PO no.', sale ? o?.customer_po : null],
    ['Delivery method', sale ? deliveryText(d?.method, d?.note) ?? 'Not set on the Sales Order' : null],
    ['Delivery address', sale && d?.method !== 'PICKUP' ? o?.address : null],
    ['Delivery date', sale && o?.delivery_date && o.delivery_date !== req.needed_date ? fmtDate(o.delivery_date) : null],
    ['Needed', req.needed_date ? <span className={cn(overdue && 'font-medium text-red-600')}>{fmtDate(req.needed_date)}{overdue && ' · late'}</span> : null],
    ['Contact', req.requester_contact],
    ['Sent via', !o && req.source === 'LINK' ? 'Form link' : null],
    ['Network', req.requester_location === 'Outside Office' ? <span className="text-amber-700">{req.requester_location}</span> : null],
  ]
  const shown = facts.filter(([, v]) => v)
  // what the approvers wrote; a revision has its own notice above, and an item's own reason stands at the item
  const said = [...req.approval_log].reverse()
    .filter((a) => a.note && (a.action === 'REJECT' || (a.action === 'APPROVE' && !['GUDANG', 'LAPANGAN'].includes(a.stage))) && !isAutoApproval(a.note) && a.note !== req.verify_note && !req.lines.some((l) => l.reject_reason === a.note))
    .map((a): [string, string] => [`${a.action === 'REJECT' ? 'Rejection reason' : 'Notes'}${a.user_name ? ` · ${a.user_name}` : ''}`, clean(a.note) ?? ''])
  const notes = [['Requester notes', note] as const, ['Warehouse admin notes', req.verify_note] as const, ...said].filter(([, v]) => v)
  return (
    <dl className="grid grid-cols-2 gap-x-6 gap-y-3 border-t px-4 py-3 text-sm sm:px-5 lg:grid-cols-4">
      {shown.map(([k, v]) => <div key={k} className="min-w-0"><dt className="text-xs text-muted-foreground">{k}</dt><dd className="break-words">{v}</dd></div>)}
      {notes.map(([k, v], i) => <div key={`${i}-${k}`} className="col-span-full"><dt className="text-xs text-muted-foreground">{k}</dt><dd className="whitespace-pre-wrap break-words">{v}</dd></div>)}
    </dl>
  )
}
