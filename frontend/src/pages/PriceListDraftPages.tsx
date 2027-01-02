import { invalidTo } from '@/lib/notify'
import { money } from '@/lib/money'
import { useState } from 'react'
import { Link, useNavigate, useParams } from 'react-router-dom'
import { BadgeCheck, Loader2, PenLine, Plus, Search, Send, Star, Trash2, Undo2, X } from 'lucide-react'
import { useAuth } from '@/auth/AuthContext'
import { LastUpdate } from '@/components/purchasing/LastUpdate'
import { UomConvert } from '@/components/purchasing/UomConvert'
import { PageHeader } from '@/components/PageHeader'
import { BackLink } from '@/components/BackLink'
import { TemplatePrintButton } from '@/components/TemplatePrintButton'
import { DataTable, type Column } from '@/components/DataTable'
import { RowCards } from '@/components/RowCards'
import { useInfiniteRows } from '@/components/InfiniteRows'
import { Badge } from '@/components/ui/badge'
import { Button } from '@/components/ui/button'
import { Card } from '@/components/ui/card'
import { confirmDialog } from '@/components/ui/confirm'
import { Input } from '@/components/ui/input'
import { Label } from '@/components/ui/label'
import { Modal } from '@/components/ui/modal'
import { Textarea } from '@/components/ui/textarea'
import { cellUnit, lowestVendor, paidPrice, useAvailableItems, useDraft, useDraftActions, useDrafts, type Draft, type DraftItem, type DraftSummary } from '@/features/priceList/drafts'
import { taxOptions, taxKey, taxShort } from '@/features/priceList/api'
import { usePpnRates } from '@/features/ppn/api'
import { Chatter } from '@/components/documents/Chatter'
import { Select } from '@/components/ui/select'
import { useVendors } from '@/features/purchasing/api'
import { useUnits } from '@/features/inventory/api'
import { apiErrorMessage } from '@/lib/api'
import { toast } from '@/lib/notify'
import { matchesWords } from '@/lib/search'
import { cn } from '@/lib/utils'
import { VendorPicker } from '@/pages/PoFlowPages'

const fmtDate = (s: string | null) => (s ? new Date(s).toLocaleDateString('en-GB', { day: 'numeric', month: 'short', year: 'numeric' }) : '-')
const fmtNum = (n: number) => n.toLocaleString('id-ID', { maximumFractionDigits: 2 })
const fail = (e: unknown) => toast.error(apiErrorMessage(e))

function StatusBadge({ status }: { status: Draft['status'] }) {
  if (status === 'DONE') return <Badge variant="success">Approved</Badge>
  if (status === 'WAITING') return <Badge variant="warning">Waiting for Director</Badge>
  return <Badge variant="neutral">Draft</Badge>
}

/** Master Items no draft holds yet, to tick: an item in another draft is not offered. */
function ItemChooser({ picked, onChange }: { picked: DraftItem[]; onChange: (items: DraftItem[]) => void }) {
  const [q, setQ] = useState('')
  const { data, isFetching } = useAvailableItems(q)
  const on = new Set(picked.map((i) => i.id))
  const toggle = (i: DraftItem) => onChange(on.has(i.id) ? picked.filter((p) => p.id !== i.id) : [...picked, i])
  return (
    <div className="space-y-2">
      <div className="relative">
        <Search className="pointer-events-none absolute left-2.5 top-1/2 size-4 -translate-y-1/2 text-muted-foreground" />
        <Input className="pl-8" value={q} onChange={(e) => setQ(e.target.value)} placeholder="Search item code or name" aria-label="Search item" />
      </div>
      <div className="max-h-64 overflow-y-auto rounded-md border">
        {isFetching && !data && <p className="p-3 text-sm text-muted-foreground"><Loader2 className="inline size-4 animate-spin" /> Loading…</p>}
        {data?.length === 0 && <p className="p-3 text-sm text-muted-foreground">No item found{q ? ` for “${q}”` : ''}.</p>}
        <ul className="divide-y">
          {data?.map((i) => (
            <li key={i.id}>
              <label className="flex cursor-pointer items-center gap-2.5 px-3 py-2 text-sm hover:bg-muted/50">
                <input type="checkbox" className="size-4 accent-primary" checked={on.has(i.id)} onChange={() => toggle(i)} />
                <span className="min-w-0 flex-1"><span className="block truncate font-medium">{i.description}</span><span className="text-xs text-muted-foreground">{i.code} · {i.unit}</span>
                  {i.in_drafts && i.in_drafts.length > 0 && <span className="ml-2 text-xs text-amber-700 dark:text-amber-400">also in {i.in_drafts.join(', ')}</span>}</span>
              </label>
            </li>
          ))}
        </ul>
      </div>
      {picked.length > 0 && (
        <div className="flex flex-wrap gap-1.5">
          {picked.map((i) => (
            <span key={i.id} className="inline-flex items-center gap-1 rounded-full bg-primary/10 px-2 py-0.5 text-xs text-primary">
              {i.code}<button type="button" aria-label={`Remove ${i.code}`} onClick={() => toggle(i)}><X className="size-3" /></button>
            </span>
          ))}
        </div>
      )}
    </div>
  )
}

/** The active vendors, to tick. */
function VendorChooser({ picked, onChange }: { picked: number[]; onChange: (ids: number[]) => void }) {
  const [q, setQ] = useState('')
  const { data, isLoading } = useVendors({ limit: 2000, is_active: '1' })
  const list = (data ?? []).filter((v) => matchesWords(`${v.name} ${v.code ?? ''}`, q))
  const on = new Set(picked)
  const toggle = (id: number) => onChange(on.has(id) ? picked.filter((p) => p !== id) : [...picked, id])
  return (
    <div className="space-y-2">
      <div className="relative">
        <Search className="pointer-events-none absolute left-2.5 top-1/2 size-4 -translate-y-1/2 text-muted-foreground" />
        <Input className="pl-8" value={q} onChange={(e) => setQ(e.target.value)} placeholder="Search vendor name or code" aria-label="Search vendor" />
      </div>
      <div className="max-h-64 overflow-y-auto rounded-md border">
        {isLoading && <p className="p-3 text-sm text-muted-foreground"><Loader2 className="inline size-4 animate-spin" /> Loading…</p>}
        {!isLoading && list.length === 0 && <p className="p-3 text-sm text-muted-foreground">No vendor{q ? ` for “${q}”` : ''}.</p>}
        <ul className="divide-y">
          {list.map((v) => (
            <li key={v.id}>
              <label className="flex cursor-pointer items-center gap-2.5 px-3 py-2 text-sm hover:bg-muted/50">
                <input type="checkbox" className="size-4 accent-primary" checked={on.has(v.id)} onChange={() => toggle(v.id)} />
                <span className="min-w-0 flex-1"><span className="block truncate font-medium">{v.name}</span>{v.code && <span className="text-xs text-muted-foreground">{v.code}</span>}</span>
              </label>
            </li>
          ))}
        </ul>
      </div>
    </div>
  )
}

/**
 * The unit an item is priced in, in this draft: the unit the vendors sell it in. An item stocked in PCS and
 * sold per KG is priced per KG; its content varies, so nothing is estimated: every receipt counts it. A unit with
 * a fixed content the item does not know yet (1 BOX = 12 PCS) asks for it once.
 */
function ItemUnitModal({ draftId, item, onClose }: { draftId: number; item: DraftItem; onClose: () => void }) {
  const act = useDraftActions(draftId)
  const { data: units } = useUnits()
  const [unitId, setUnitId] = useState<number>(item.unit_id ?? item.stock_unit_id ?? 0)
  const [estimate, setEstimate] = useState(item.ratio != null && item.unit_id !== item.stock_unit_id ? String(item.ratio) : '')
  const [err, setErr] = useState<string | null>(null)
  const other = unitId !== 0 && unitId !== item.stock_unit_id
  const code = units?.find((u) => u.id === unitId)?.code ?? ''
  const save = () => {
    setErr(null)
    act.setItemUnit.mutate({ itemId: item.id, unit_id: other ? unitId : null, estimate: other && estimate.trim() ? Number(estimate.replace(',', '.')) : null },
      { onSuccess: onClose, onError: (e) => setErr(apiErrorMessage(e)) })
  }
  return (
    <Modal open onClose={onClose} title={`Purchase unit · ${item.code}`} description={`Stocked in ${item.stock_unit ?? item.unit}. Pick the unit the vendors sell it in: the prices are typed per that unit.`}
      footer={<>
        <Button variant="outline" onClick={onClose}>Cancel</Button>
        <Button disabled={act.setItemUnit.isPending} onClick={save}>{act.setItemUnit.isPending && <Loader2 className="size-4 animate-spin" />}Save</Button>
      </>}>
      <div className="space-y-4">
        <div className="space-y-1.5">
          <Label htmlFor="iu-unit">Priced per</Label>
          <Select id="iu-unit" value={unitId || ''} onChange={(e) => setUnitId(Number(e.target.value))}>
            {item.stock_unit_id && <option value={item.stock_unit_id}>{item.stock_unit} (stock unit)</option>}
            {(units ?? []).filter((u) => u.id !== item.stock_unit_id).map((u) => <option key={u.id} value={u.id}>{u.code}{u.name && u.name !== u.code ? ` · ${u.name}` : ''}</option>)}
          </Select>
        </div>
        {other && (
          <div className="space-y-1.5">
            <Label htmlFor="iu-est">1 {code} = how many {item.stock_unit}? <span className="font-normal text-muted-foreground">(only a fixed one)</span></Label>
            <Input id="iu-est" inputMode="decimal" value={estimate} onChange={(e) => setEstimate(e.target.value)} placeholder="e.g. 12" />
            <p className="text-xs text-muted-foreground">Only when the content is always the same and the item does not know it yet. When it varies (KG of PCS) leave it empty: every receipt counts the {item.stock_unit}.</p>
          </div>
        )}
        {err && <p className="text-sm text-destructive">{err}</p>}
      </div>
    </Modal>
  )
}

/** Add an item straight into the matrix: type, pick, it is in (no popup). Enter takes the first match. */
function InlineItemAdd({ pending, onAdd }: { pending: boolean; onAdd: (item: DraftItem) => void }) {
  const [q, setQ] = useState('')
  const [open, setOpen] = useState(false)
  const { data, isFetching } = useAvailableItems(q.trim(), q.trim().length >= 2)
  const pick = (it: DraftItem) => { onAdd(it); setQ(''); setOpen(false) }
  return (
    <div className="relative w-full max-w-md">
      <Search className="pointer-events-none absolute left-2.5 top-1/2 size-4 -translate-y-1/2 text-muted-foreground" />
      <Input className="h-9 pl-8" placeholder="Add item: type its code or name…" value={q} aria-label="Add item"
        onChange={(e) => { setQ(e.target.value); setOpen(true) }} onFocus={() => setOpen(true)} onBlur={() => setTimeout(() => setOpen(false), 150)}
        onKeyDown={(e) => { if (e.key === 'Enter' && data?.[0]) { e.preventDefault(); pick(data[0]) } if (e.key === 'Escape') setOpen(false) }} />
      {pending && <Loader2 className="absolute right-2.5 top-1/2 size-4 -translate-y-1/2 animate-spin text-muted-foreground" />}
      {open && q.trim().length >= 2 && (
        <ul className="absolute z-30 mt-1 max-h-72 w-full overflow-auto rounded-md border bg-card text-sm shadow-lg">
          {isFetching && !data?.length && <li className="px-3 py-2 text-muted-foreground">Searching…</li>}
          {!isFetching && data?.length === 0 && <li className="px-3 py-2 text-muted-foreground">No item found (or it is already in a draft).</li>}
          {data?.map((it) => (
            <li key={it.id}>
              <button type="button" className="flex w-full items-baseline gap-2 px-3 py-2 text-left hover:bg-muted" onMouseDown={(e) => e.preventDefault()} onClick={() => pick(it)}>
                <span className="shrink-0 text-xs tabular-nums text-muted-foreground">{it.code}</span>
                <span className="min-w-0 flex-1 truncate">{it.description}</span>
                {it.unit && <span className="shrink-0 text-xs text-muted-foreground">{it.unit}</span>}
              </button>
            </li>
          ))}
        </ul>
      )}
    </div>
  )
}

/** A new draft: two buttons on top, Items and Vendors, each a list to tick; then a note. */
export function NewDraftModal({ open, onClose, initialItems }: { open: boolean; onClose: () => void; initialItems?: DraftItem[] }) {
  const navigate = useNavigate()
  const act = useDraftActions()
  const [items, setItems] = useState<DraftItem[]>(initialItems ?? [])
  const [vendors, setVendors] = useState<number[]>([])
  const [note, setNote] = useState('')
  const [tab, setTab] = useState<'items' | 'vendors'>('items')
  const create = () => act.create.mutate({ item_ids: items.map((i) => i.id), vendor_ids: vendors, note: note || null }, {
    onSuccess: (d) => { onClose(); navigate(`/price-list/drafts/${d.id}`) },
    onError: fail,
  })
  return (
    <Modal open={open} onClose={onClose} title="New Draft Purchase Information" className="max-w-2xl"
      footer={<>
        <Button variant="outline" onClick={onClose}>Cancel</Button>
        <Button disabled={!items.length || !vendors.length || act.create.isPending} onClick={create}>{act.create.isPending && <Loader2 className="size-4 animate-spin" />}Create draft</Button>
      </>}>
      <div className="space-y-4">
        <div role="tablist" aria-label="Pick" className="grid grid-cols-2 gap-2">
          {([['items', 'Items', items.length], ['vendors', 'Vendors', vendors.length]] as const).map(([k, label, n]) => (
            <button key={k} type="button" role="tab" aria-selected={tab === k} onClick={() => setTab(k)}
              className={cn('flex h-10 items-center justify-center gap-2 rounded-md border text-sm font-medium transition-colors',
                tab === k ? 'border-primary bg-primary/10 text-primary' : 'bg-card text-muted-foreground hover:bg-muted hover:text-foreground')}>
              {label}<span className={cn('rounded-full px-1.5 text-[11px] leading-[18px] tabular-nums', n ? 'bg-primary text-primary-foreground' : 'bg-muted text-muted-foreground')}>{n}</span>
            </button>
          ))}
        </div>
        {tab === 'items' ? <ItemChooser picked={items} onChange={setItems} /> : <VendorChooser picked={vendors} onChange={setVendors} />}
        <div className="space-y-1.5"><Label htmlFor="pl-note">Note</Label><Textarea id="pl-note" rows={2} value={note} onChange={(e) => setNote(e.target.value)} placeholder="e.g. Q4 2026 prices" /></div>
      </div>
    </Modal>
  )
}

const draftColumns: Column<DraftSummary>[] = [
  { key: 'number', header: 'Number', cell: (d) => <Link to={`/price-list/drafts/${d.id}`} onClick={(e) => e.stopPropagation()} className="whitespace-nowrap font-medium text-primary hover:underline">{d.number}</Link> },
  { key: 'note', header: 'Note', className: 'max-w-xs', cell: (d) => <span className="block truncate" title={d.note ?? undefined}>{d.note ?? '—'}</span> },
  { key: 'items', header: 'Items', className: 'text-right', cell: (d) => <span className="tabular-nums">{d.items_count}</span> },
  { key: 'vendors', header: 'Vendors', className: 'text-right', cell: (d) => <span className="tabular-nums">{d.vendors_count}</span> },
  { key: 'prices', header: 'Prices', className: 'text-right', cell: (d) => <span className="tabular-nums">{d.cells_count}</span> },
  { key: 'status', header: 'Status', cell: (d) => <StatusBadge status={d.status} /> },
  { key: 'updated', header: 'Last update', cell: (d) => <span className="whitespace-nowrap text-muted-foreground">{fmtDate(d.updated_at)} · {d.done_by ?? d.created_by}</span> },
]

/** The drafts: each one a matrix of items × vendors; "Prices set" once in the Purchase Information. */
export function PriceListDraftListPage() {
  const { hasPermission } = useAuth()
  const canCreate = hasPermission('rfq.create')
  const [status, setStatus] = useState('')
  const [page, setPage] = useState(1)
  const { data, isLoading, isError, error } = useDrafts({ status: status || undefined, page })
  const [creating, setCreating] = useState(false)
  const navigate = useNavigate()
  const { rows, footer } = useInfiniteRows(data && { data: data.data, meta: { ...data.meta, page: data.meta.current_page } }, page, setPage)

  return (
    <div className="space-y-4">
      <PageHeader title="Draft Purchase Information" actions={canCreate && <Button size="sm" onClick={() => setCreating(true)}><Plus className="size-4" /> New Draft</Button>} />
      <div className="inline-flex max-w-full overflow-x-auto rounded-md border bg-card p-0.5" role="tablist">
        {[['', 'All'], ['DRAFT', 'Draft'], ['WAITING', 'Waiting for Director'], ['DONE', 'Approved']].map(([k, label]) => (
          <button key={k} type="button" role="tab" aria-selected={status === k} onClick={() => { setStatus(k); setPage(1) }}
            className={cn('whitespace-nowrap rounded px-3 py-1 text-sm', status === k ? 'bg-primary/10 font-medium text-primary' : 'text-muted-foreground hover:text-foreground')}>{label}</button>
        ))}
      </div>
      {isError ? <p className="rounded-md bg-destructive/10 px-3 py-2 text-sm text-destructive">{apiErrorMessage(error)}</p> : <>
        <RowCards rows={rows} rowKey={(d) => d.id} isLoading={isLoading} emptyText="No draft yet." footer={footer} onOpen={(d) => navigate(`/price-list/drafts/${d.id}`)}
          title={(d) => <span className="text-primary">{d.number}</span>} badge={(d) => <StatusBadge status={d.status} />}>
          {(d) => <>
            {d.note && <div>{d.note}</div>}
            <div className="text-xs text-muted-foreground">{d.items_count} items · {d.vendors_count} vendors · {d.cells_count} prices · {fmtDate(d.updated_at)}</div>
          </>}
        </RowCards>
        <DataTable containerClassName="max-md:hidden" columns={draftColumns} rows={rows} rowKey={(d) => d.id} isLoading={isLoading} emptyText="No draft yet." footer={footer}
          onRowClick={(d) => navigate(`/price-list/drafts/${d.id}`)} />
      </>}
      {creating && <NewDraftModal open onClose={() => setCreating(false)} />}
    </div>
  )
}

/**
 * One draft: the Item × Vendor matrix; a price per crossing (in the item's own unit). Purchasing sends it to the
 * Director, who picks one vendor per item and approves it (the prices go to the Purchase Information, the picks
 * are the vendors a PO takes by default) or returns it with a note.
 */
export function PriceListDraftPage() {
  const id = Number(useParams().id)
  const navigate = useNavigate()
  const { hasPermission } = useAuth()
  const { data: d, isLoading, isError, error } = useDraft(id)
  const act = useDraftActions(id)
  const rates = usePpnRates().all
  const [typed, setTyped] = useState<Record<string, string>>({})
  // a unit picked on a crossing not priced yet: saved with its price
  const [pickedUnit, setPickedUnit] = useState<Record<string, number>>({})
  // the content a vendor says its unit holds, being typed ("itemId:vendorId")
  const [typedRatio, setTypedRatio] = useState<Record<string, string>>({})
  // the confirmation of Send / Approve / Return and its note (hooks before any early return)
  const [step, setStep] = useState<null | 'submit' | 'approve' | 'return'>(null)
  const [doneNote, setDoneNote] = useState('')
  // the item whose purchase unit is being set
  const [unitOf, setUnitOf] = useState<DraftItem | null>(null)
  // the crossing whose note is open
  const [noteOf, setNoteOf] = useState<{ itemId: number; vendorId: number; label: string; text: string } | null>(null)

  if (isLoading) return <Loader2 className="mx-auto mt-10 size-6 animate-spin text-muted-foreground" />
  if (isError || !d) return <p className="mt-10 text-center text-sm text-red-600">{apiErrorMessage(error)}</p>

  const editable = d.status === 'DRAFT' && hasPermission('rfq.create')
  // the Director decides a draft sent to them
  const deciding = d.status === 'WAITING' && hasPermission('po.approve_director')
  const filled = Object.keys(d.cells).length
  const chosen = d.chosen ?? {}
  const pricedItems = d.items.filter((i) => d.vendors.some((v) => d.cells[`${i.id}:${v.id}`] != null))
  const unpicked = pricedItems.filter((i) => chosen[String(i.id)] == null).length
  const save = (itemId: number, vendorId: number) => {
    const key = `${itemId}:${vendorId}`
    const raw = typed[key]
    if (raw === undefined) return
    const price = raw.trim() === '' ? null : Number(raw.replace(/\./g, '').replace(',', '.'))
    if (price !== null && (!Number.isFinite(price) || price <= 0)) { invalidTo(null, 'Price must be above zero.', `price-${key}`); return }
    const ratio = pendingRatio(key)
    if (price === (d.cells[key] ?? null) && pickedUnit[key] == null && ratio === undefined) { setTyped(({ [key]: _, ...t }) => t); return }
    act.setCell.mutate({ item_id: itemId, vendor_id: vendorId, price, ...(pickedUnit[key] != null && price != null ? { unit_id: pickedUnit[key] } : {}), ...(ratio !== undefined && price != null ? { ratio } : {}) },
      { onSuccess: () => { setTyped(({ [key]: _, ...t }) => t); setTypedRatio(({ [key]: _, ...t }) => t) }, onError: fail })
  }
  // the content typed ("1 KG → 7 PCS"): undefined = nothing new, null = cleared
  const pendingRatio = (key: string): number | null | undefined => {
    const raw = typedRatio[key]
    if (raw === undefined) return undefined
    const n = raw.trim() === '' ? null : Number(raw.replace(',', '.'))
    return n === (d.cell_ratios?.[key] ?? null) ? undefined : n
  }
  const saveRatio = (itemId: number, vendorId: number) => {
    const key = `${itemId}:${vendorId}`
    const ratio = pendingRatio(key)
    if (ratio === undefined) return
    if (ratio !== null && (!Number.isFinite(ratio) || ratio <= 0)) { invalidTo(null, 'The content must be above zero.', `ratio-${key}`); return }
    const price = typed[key] !== undefined ? null : d.cells[key] ?? null
    // not priced yet: it goes with the price
    if (price == null) return
    act.setCell.mutate({ item_id: itemId, vendor_id: vendorId, price, ratio, ...(pickedUnit[key] != null ? { unit_id: pickedUnit[key] } : {}) },
      { onSuccess: () => setTypedRatio(({ [key]: _, ...t }) => t), onError: fail })
  }
  // each step asks for a note (optional; required to return): it stays on the draft, approve's in every price's history
  const closeStep = () => { setStep(null); setDoneNote('') }
  const busy = act.submit.isPending || act.approve.isPending || act.sendBack.isPending
  const confirmStep = () => {
    const note = doneNote.trim()
    if (step === 'submit') act.submit.mutate(note || null, { onSuccess: closeStep, onError: fail })
    if (step === 'approve') act.approve.mutate(note || null, { onSuccess: closeStep, onError: fail })
    if (step === 'return') {
      if (!note) { invalidTo(null, 'Write what needs to change.', 'pl-done-note'); return }
      act.sendBack.mutate(note, { onSuccess: closeStep, onError: fail })
    }
  }
  const pick = (itemId: number, vendorId: number) => act.choose.mutate({ item_id: itemId, vendor_id: vendorId }, { onError: fail })
  const remove = async () => {
    if (await confirmDialog({ title: 'Delete draft?', message: `${d.number} and its typed prices are deleted; its items can go into another draft.`, danger: true, confirmLabel: 'Delete' }))
      act.remove.mutate(undefined, { onSuccess: () => navigate('/price-list/drafts'), onError: fail })
  }
  // the cheapest by what is paid (price + its PPN): a nett price is not beaten by a lower price before PPN
  const paid = paidPrice
  const lowest = (itemId: number) => lowestVendor(d, itemId)
  const terms = (v: Draft['vendors'][number], patch: Partial<{ tax: string; vendor_ref: string }>) => {
    const taxes = taxOptions(rates, v.ppn_rate)
    const o = taxes.find((t) => t.key === (patch.tax ?? taxKey(v.price_type, v.ppn_rate))) ?? taxes[0]
    act.setVendorTerms.mutate({ vendorId: v.id, price_type: o.price_type, ppn_rate: o.price_type === 'NETT' ? null : o.ppn_rate, vendor_ref: patch.vendor_ref ?? v.vendor_ref }, { onError: fail })
  }

  return (
    <div className="space-y-4">
      <BackLink to="/price-list/drafts" label="Draft Purchase Information" />
      <PageHeader title={d.number} actions={<>
        {editable && <>
          <Button size="sm" variant="outline" className="text-destructive" onClick={() => void remove()}><Trash2 className="size-4" /> Delete</Button>
          <Button size="sm" disabled={!filled || busy} onClick={() => setStep('submit')}><Send className="size-4" /> Send to Director</Button>
        </>}
        {deciding && <>
          <Button size="sm" variant="outline" disabled={busy} onClick={() => setStep('return')}><Undo2 className="size-4" /> Return</Button>
          <Button size="sm" disabled={busy || unpicked > 0} title={unpicked ? `Pick a vendor for ${unpicked} more item(s)` : undefined} onClick={() => setStep('approve')}><BadgeCheck className="size-4" /> Approve</Button>
        </>}
        <TemplatePrintButton docType="PI" id={d.id} />
      </>} />
      <div className="flex flex-wrap items-center gap-x-4 gap-y-1 text-sm text-muted-foreground">
        <StatusBadge status={d.status} />
        {d.note && <span>{d.note}</span>}
        <span>{d.items.length} items · {d.vendors.length} vendors · {filled} prices</span>
        <span>Last update {fmtDate(d.updated_at)}{d.submitted_at && d.status !== 'DRAFT' ? ` · sent by ${d.submitted_by ?? '-'} ${fmtDate(d.submitted_at)}` : ''}{d.done_at ? ` · approved by ${d.done_by}` : ''}</span>
      </div>
      {d.status === 'DRAFT' && d.return_note && (
        <p className="rounded-md border border-amber-300 bg-amber-50 px-3 py-2 text-sm dark:border-amber-800 dark:bg-amber-950/40"><span className="font-medium">Returned by the Director:</span> {d.return_note}</p>
      )}
      {d.status === 'WAITING' && (
        <p className="rounded-md border bg-muted/40 px-3 py-2 text-sm text-muted-foreground">
          {deciding
            ? <>Click a price to pick that vendor for the item (<Star className="inline size-3.5 fill-emerald-500 text-emerald-600" /> = your pick). {unpicked ? <b className="text-foreground">{unpicked} item(s) still need a pick.</b> : 'Every item is picked: approve to set the prices.'}</>
            : 'Waiting for the Director to pick a vendor per item and approve. The draft is locked meanwhile.'}
        </p>
      )}
      {d.status === 'DONE' && d.done_note && (
        <p className="rounded-md border bg-muted/40 px-3 py-2 text-sm"><span className="text-muted-foreground">Director's note:</span> {d.done_note}</p>
      )}

      <Card className="overflow-hidden">
        {editable && (
          <div className="flex flex-wrap items-center justify-between gap-2 border-b px-4 py-2.5">
            <InlineItemAdd pending={act.addItems.isPending} onAdd={(it) => act.addItems.mutate([it.id], { onSuccess: () => toast.success(`${it.code} added.`), onError: fail })} />
            <VendorPicker picked={[]} exclude={d.vendors.map((v) => v.id)} onChange={(ids) => ids.length && act.addVendors.mutate(ids, { onError: fail })} />
          </div>
        )}
        <div className="overflow-x-auto">
          <table className="w-full text-sm">
            <thead className="border-b bg-muted text-left text-xs text-muted-foreground">
              <tr>
                <th className="sticky left-0 z-10 w-10 bg-muted px-2 py-2.5 text-right font-medium">#</th>
                <th className="sticky left-10 z-10 min-w-[16rem] bg-muted px-3 py-2.5 font-medium">Item</th>
                {d.vendors.map((v) => (
                  <th key={v.id} className="w-48 min-w-[12rem] border-l px-3 py-2.5 text-right align-top font-medium text-foreground">
                    <span className="inline-flex items-center gap-1">{v.name}
                      {editable && <button type="button" aria-label={`Remove column ${v.name}`} className="text-muted-foreground hover:text-destructive" onClick={() => act.removeVendor.mutate(v.id, { onError: fail })}><X className="size-3" /></button>}
                    </span>
                    {/* the vendor's quotation: its tax and number, copied to every price of the column at Set Harga */}
                    {editable ? (
                      <div className="mt-1.5 flex flex-col items-end gap-1 font-normal">
                        <Select aria-label={`PPN ${v.name}`} className="h-7 w-36 text-xs" value={taxKey(v.price_type, v.ppn_rate)} onChange={(e) => terms(v, { tax: e.target.value })}>
                          {taxOptions(rates, v.ppn_rate).map((o) => <option key={o.key} value={o.key}>{o.label}</option>)}
                        </Select>
                      </div>
                    ) : (
                      <div className="mt-0.5 text-[11px] font-normal text-muted-foreground">{[taxShort(v.price_type, v.ppn_rate), v.vendor_ref].filter(Boolean).join(' · ')}</div>
                    )}
                  </th>
                ))}
              </tr>
            </thead>
            <tbody className="divide-y">
              {d.items.map((i, n) => {
                const low = lowest(i.id)
                return (
                  <tr key={i.id}>
                    <td className="sticky left-0 z-10 w-10 bg-card px-2 py-2 text-right align-top text-xs tabular-nums text-muted-foreground">{n + 1}</td>
                    <td className="sticky left-10 z-10 bg-card px-3 py-2 align-top">
                      <div className="flex items-start gap-2">
                        <div className="min-w-0 flex-1"><div className="font-medium">{i.description}</div>
                          <div className="text-xs text-muted-foreground">{i.code}</div>
                          <div className="text-[11px] text-muted-foreground">stock {i.stock_unit ?? i.unit}{editable && <> · <button type="button" className="text-primary hover:underline" aria-label={`Purchase units of ${i.code}`} onClick={() => setUnitOf(i)}>units</button></>}</div>
                        </div>
                        {editable && <button type="button" aria-label={`Remove ${i.code}`} className="mt-0.5 text-muted-foreground hover:text-destructive" onClick={() => act.removeItem.mutate(i.id, { onError: fail })}><Trash2 className="size-3.5" /></button>}
                      </div>
                    </td>
                    {d.vendors.map((v) => {
                      const key = `${i.id}:${v.id}`
                      const price = d.cells[key]
                      const isPick = chosen[String(i.id)] === v.id
                      const canPick = deciding && price != null
                      const note = d.notes?.[key]
                      return (
                        <td key={v.id} className={cn('border-l p-2 align-top', isPick && 'bg-emerald-50 dark:bg-emerald-950/40', canPick && !isPick && 'cursor-pointer hover:bg-muted/60')}
                          onClick={canPick && !isPick ? () => pick(i.id, v.id) : undefined} aria-label={canPick ? `Pick ${v.name} for ${i.description}` : undefined}>
                          <div className="flex min-h-[5.25rem] flex-col gap-1">
                            {/* the note (red when written), and the Director's pick / the lowest */}
                            <div className="flex h-5 items-center justify-between gap-1">
                              {d.notes_ready ? (
                                <button type="button" title={note ?? (editable ? 'Add a note' : 'No note')} aria-label={`${note ? 'Note' : 'Add a note'}: ${i.description} · ${v.name}`}
                                  disabled={!editable && !note} onClick={(e) => { e.stopPropagation(); setNoteOf({ itemId: i.id, vendorId: v.id, label: `${i.description} · ${v.name}`, text: note ?? '' }) }}
                                  className={cn('rounded p-0.5 transition-colors disabled:cursor-default', note ? 'text-red-600 hover:bg-red-50 dark:text-red-400 dark:hover:bg-red-950/40' : 'text-muted-foreground/50 hover:bg-muted hover:text-muted-foreground disabled:opacity-0')}>
                                  <PenLine className="size-3.5" />
                                </button>
                              ) : <span />}
                              {isPick ? <span className="inline-flex items-center gap-1 rounded-full bg-emerald-600 px-1.5 py-0.5 text-[10px] font-semibold text-white"><Star className="size-2.5 fill-white" />Pick</span>
                                : price != null && low === v.id ? <span className="rounded-full bg-sky-100 px-1.5 py-0.5 text-[10px] font-semibold text-sky-800 dark:bg-sky-950 dark:text-sky-300">Lowest</span> : null}
                            </div>
                            {editable ? (
                              <div className="relative">
                                <span className="pointer-events-none absolute left-2.5 top-1/2 -translate-y-1/2 text-xs text-muted-foreground">Rp</span>
                                <Input className="h-9 w-full pl-8 text-right tabular-nums" inputMode="decimal" placeholder="–" data-field={`price-${key}`} aria-label={`Price ${v.name} for ${i.description}`}
                                  value={typed[key] ?? (price != null ? money(price) : '')} onFocus={() => price != null && typed[key] === undefined && setTyped((t) => ({ ...t, [key]: String(price) }))}
                                  onChange={(e) => setTyped((t) => ({ ...t, [key]: e.target.value }))} onBlur={() => save(i.id, v.id)}
                                  onKeyDown={(e) => e.key === 'Enter' && (e.target as HTMLInputElement).blur()} />
                              </div>
                            ) : (
                              <div className="text-right text-[15px] font-semibold tabular-nums">{price != null ? `Rp ${money(price)}` : <span className="font-normal text-muted-foreground">–</span>}</div>
                            )}
                            {/* the vendor's unit (the price is per it) -> the warehouse's stock unit: 1 KG -> 20 PCS */}
                            {(() => {
                              const u = cellUnit(d, i.id, v.id, pickedUnit[key])
                              const units = [...(i.units ?? [])].sort((a, b) => (a.id === i.stock_unit_id ? -1 : b.id === i.stock_unit_id ? 1 : a.code.localeCompare(b.code)))
                              const picker = editable && d.cell_units_ready && units.length >= 2
                              // no fixed conversion of the item for this unit: how many the vendor says one holds (saved to the item by the PO)
                              const stateable = editable && !!d.cell_ratios_ready && u.unit_id != null && u.unit_id !== u.stock_unit_id && u.conversion !== 'FIXED'
                              if (!picker && !stateable) return <UomConvert className="justify-end" item={u} />
                              return (
                                <div className="flex items-center justify-end gap-1 text-xs tabular-nums">
                                  <span className="font-semibold">1</span>
                                  {picker ? (
                                    <Select className="h-8 w-[4.75rem] py-0 text-xs leading-none" aria-label={`Unit ${v.name} for ${i.description}`} value={u.unit_id ?? ''} onClick={(e) => e.stopPropagation()}
                                      onChange={(e) => {
                                        const id = Number(e.target.value)
                                        setTypedRatio(({ [key]: _, ...t }) => t)
                                        if (price != null) act.setCell.mutate({ item_id: i.id, vendor_id: v.id, price, unit_id: id }, { onError: fail })
                                        else setPickedUnit((p) => ({ ...p, [key]: id }))
                                      }}>
                                      {units.map((x) => <option key={x.id} value={x.id}>{x.code}</option>)}
                                    </Select>
                                  ) : <span className="rounded border px-1.5 py-0.5 font-medium">{u.unit}</span>}
                                  {stateable ? (
                                    <>
                                      <span aria-hidden className="px-0.5 text-muted-foreground">→</span>
                                      <Input data-field={`ratio-${key}`} className={cn('h-8 w-16 px-1.5 text-right text-xs tabular-nums', u.ratio == null && typedRatio[key] === undefined && 'border-sky-300')} inputMode="decimal" placeholder="?"
                                        aria-label={`${u.stock_unit ?? ''} in 1 ${u.unit ?? ''}: ${v.name} for ${i.description}`} title="How many the vendor says one holds. Saved to the item's conversion (Master UOM) when the PO is made."
                                        value={typedRatio[key] ?? (d.cell_ratios?.[key] != null ? String(d.cell_ratios[key]) : '')} onClick={(e) => e.stopPropagation()}
                                        onChange={(e) => setTypedRatio((t) => ({ ...t, [key]: e.target.value }))} onBlur={() => saveRatio(i.id, v.id)}
                                        onKeyDown={(e) => e.key === 'Enter' && (e.target as HTMLInputElement).blur()} />
                                      <span className="rounded border border-sky-300 px-1.5 py-0.5 font-medium text-sky-700 dark:text-sky-300">{u.stock_unit}</span>
                                    </>
                                  ) : <UomConvert item={u} rightOnly />}
                                </div>
                              )
                            })()}
                            {price != null && v.price_type !== 'NETT' && <div className="text-right text-[11px] tabular-nums text-muted-foreground">incl. PPN Rp {fmtNum(Math.round(paid(v, price)))}</div>}
                            <LastUpdate className="ml-auto" updates={d.updates?.[key]} now={price ?? null} unit={cellUnit(d, i.id, v.id).unit} label={`${i.description} · ${v.name}`} />
                          </div>
                        </td>
                      )
                    })}
                  </tr>
                )
              })}
              {d.items.length === 0 && <tr><td colSpan={d.vendors.length + 2} className="px-4 py-10 text-center text-muted-foreground">No item in this draft yet: add one above.</td></tr>}
            </tbody>
          </table>
        </div>
      </Card>
      {d.status === 'DONE' && <p className="text-sm text-muted-foreground">These prices (with the Director's pick per item) are in the <Link to="/price-list" className="text-primary hover:underline">Purchase Information</Link>: change them there, each change is kept in its history.</p>}
      {noteOf && (
        <Modal open onClose={() => setNoteOf(null)} className="max-w-md" title="Note" description={noteOf.label}
          footer={editable ? <>
            {d.notes?.[`${noteOf.itemId}:${noteOf.vendorId}`] && <Button variant="outline" size="sm" className="mr-auto text-destructive" disabled={act.setNote.isPending}
              onClick={() => act.setNote.mutate({ item_id: noteOf.itemId, vendor_id: noteOf.vendorId, note: null }, { onSuccess: () => setNoteOf(null), onError: fail })}>Clear</Button>}
            <Button variant="outline" size="sm" onClick={() => setNoteOf(null)}>Cancel</Button>
            <Button size="sm" disabled={act.setNote.isPending} onClick={() => act.setNote.mutate({ item_id: noteOf.itemId, vendor_id: noteOf.vendorId, note: noteOf.text.trim() || null }, { onSuccess: () => setNoteOf(null), onError: fail })}>Save note</Button>
          </> : <Button variant="outline" size="sm" onClick={() => setNoteOf(null)}>Close</Button>}>
          {editable
            ? <Textarea rows={4} maxLength={500} autoFocus aria-label="Note" value={noteOf.text} onChange={(e) => setNoteOf((n) => n && { ...n, text: e.target.value })} placeholder="e.g. indent 2 weeks, stock empty, min. order 10" />
            : <p className="whitespace-pre-wrap text-sm">{noteOf.text}</p>}
        </Modal>
      )}
      {step && (
        <Modal open onClose={closeStep} className="max-w-md"
          title={step === 'submit' ? `Send ${d.number} to the Director?` : step === 'approve' ? `Approve ${d.number}?` : `Return ${d.number} to Purchasing?`}
          description={step === 'submit' ? `${filled} prices of ${pricedItems.length} items. The Director picks a vendor per item (an item with one price is picked already); the draft is locked meanwhile.`
            : step === 'approve' ? `${filled} prices go to the Purchase Information; the ${pricedItems.length} picks are the vendors a PO takes by default.`
            : 'Purchasing can change the draft and send it again.'}
          footer={<>
            <Button variant="outline" size="sm" onClick={closeStep}>Cancel</Button>
            <Button size="sm" disabled={busy} onClick={confirmStep}>{busy && <Loader2 className="size-4 animate-spin" />} {step === 'submit' ? 'Send' : step === 'approve' ? 'Approve' : 'Return'}</Button>
          </>}>
          <div className="space-y-1.5">
            <Label htmlFor="pl-done-note">Note {step !== 'return' && <span className="font-normal text-muted-foreground">(optional)</span>}</Label>
            <Textarea id="pl-done-note" rows={3} maxLength={500} autoFocus value={doneNote} onChange={(e) => setDoneNote(e.target.value)}
              placeholder={step === 'return' ? 'What needs to change' : step === 'approve' ? 'e.g. vendor A for faster delivery' : 'e.g. Q4 quotations, prices confirmed by phone'} />
            <p className="text-xs text-muted-foreground">Kept on this draft{step === 'approve' ? ' and in the history of every price' : ''}. Every step is in Chatter › Audit.</p>
          </div>
        </Modal>
      )}
      {/* the vendors' quotations (files) and the talk about this PI document */}
      <Chatter type="price_list_draft" id={d.id} />
      {unitOf && <ItemUnitModal draftId={d.id} item={unitOf} onClose={() => setUnitOf(null)} />}
    </div>
  )
}
