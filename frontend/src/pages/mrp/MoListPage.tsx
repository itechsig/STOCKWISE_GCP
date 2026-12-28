import { useState } from 'react'
import { useNavigate, useSearchParams } from 'react-router-dom'
import { Factory, Loader2, Plus, X } from 'lucide-react'
import { useAuth } from '@/auth/AuthContext'
import { apiErrorMessage } from '@/lib/api'
import { invalidTo, toast } from '@/lib/notify'
import { MO_STATUS, bomText, fmtDate, fmtQty, useMos, useMrpUsers, useSaveMo, type Mo, type MoDetail, type MrpItem } from '@/features/mrp/api'
import { BomPicker, MoStatusBadge, MrpItemPicker, Tabs } from '@/components/mrp/MrpParts'
import { docDateError, today } from '@/lib/today'
import { MaterialRows, SourceChoice, leftoverLines, materialLines, type MaterialRow, type OrderSource } from '@/components/mrp/OrderParts'
import { PageHeader } from '@/components/PageHeader'
import { DataTable, type Column } from '@/components/DataTable'
import { useInfiniteRows } from '@/components/InfiniteRows'
import { FilterBar } from '@/components/FilterBar'
import { useRemembered } from '@/lib/listMemory'
import { Badge } from '@/components/ui/badge'
import { Button } from '@/components/ui/button'
import { Input } from '@/components/ui/input'
import { Modal } from '@/components/ui/modal'
import { Select } from '@/components/ui/select'
import { Textarea } from '@/components/ui/textarea'

type Scope = 'open' | 'done' | 'all'
const SCOPE: Record<Scope, string | undefined> = { open: 'DRAFT,WAITING,CONFIRMED,IN_PROGRESS,TO_CLOSE', done: 'DONE,CANCELLED', all: undefined }

const columns: Column<Mo>[] = [
  {
    key: 'product', header: 'Finished product',
    cell: (m) => <div className="leading-tight"><div className="font-medium">{m.product_name}</div><div className="text-xs text-muted-foreground">{m.product_code} · {bomText(m)}</div></div>,
  },
  { key: 'number', header: 'MO', cell: (m) => <div className="flex items-center gap-1.5 whitespace-nowrap text-[13px]">{m.number}{m.priority === 'URGENT' && <Badge variant="danger">Urgent</Badge>}</div> },
  { key: 'qty', header: 'Planned / Output', className: 'text-right', cell: (m) => <span className="whitespace-nowrap tabular-nums">{fmtQty(m.planned_qty, 2)} / <b>{fmtQty(m.output_qty, 2)}</b> <span className="text-muted-foreground">{m.base_unit}</span></span> },
  { key: 'resp', header: 'Responsible', cell: (m) => <span className="text-muted-foreground">{m.responsible_name ?? '-'}</span> },
  { key: 'order_date', header: 'Date', cell: (m) => <span className="whitespace-nowrap">{fmtDate(m.order_date)}</span> },
  { key: 'date', header: 'Planned', cell: (m) => <span className="whitespace-nowrap text-muted-foreground">{fmtDate(m.planned_start)} – {fmtDate(m.planned_finish)}</span> },
  {
    key: 'status', header: 'Status',
    cell: (m) => <div className="flex flex-wrap gap-1"><MoStatusBadge status={m.status} />{m.status === 'DONE' && m.posts_stock && !m.accurate_recorded && <Badge variant="warning">Not in Accurate</Badge>}{m.reversed && <Badge variant="neutral">Reversed</Badge>}</div>,
  },
]

/** New Manufacturing Order: a product and how many to make (in its Base UOM), from its active BoM or without one; materials may be added to either. */
export function MoFormModal({ open, onClose, mo }: { open: boolean; onClose: () => void; mo?: MoDetail }) {
  const navigate = useNavigate()
  const save = useSaveMo()
  const users = useMrpUsers(open)
  const [product, setProduct] = useState<{ id: number; code: string | null; description: string | null; unit: string | null } | null>(
    mo ? { id: mo.item_id, code: mo.product_code, description: mo.product_name, unit: mo.base_unit } : null)
  const [qty, setQty] = useState(mo ? String(mo.planned_qty) : '')
  const [date, setDate] = useState(mo?.order_date ?? today())
  const [start, setStart] = useState(mo?.planned_start ?? '')
  const [finish, setFinish] = useState(mo?.planned_finish ?? '')
  const [resp, setResp] = useState(mo?.responsible_id ? String(mo.responsible_id) : '')
  const [priority, setPriority] = useState<'NORMAL' | 'URGENT'>(mo?.priority ?? 'NORMAL')
  const [notes, setNotes] = useState(mo?.notes ?? '')
  const [err, setErr] = useState<string | null>(null)
  // a new MO: from a BoM (its product follows) or without one; the materials typed in
  const [from, setFrom] = useState<OrderSource>('BOM')
  const [bom, setBom] = useState<{ id: number; code: string; revision: number; output: number } | null>(null)
  const [materials, setMaterials] = useState<MaterialRow[]>([])
  const withoutBom = !mo && from === 'NONE'
  const clear = () => { setProduct(null); setBom(null); setMaterials([]) }

  const submit = () => {
    setErr(null)
    if (!product) return invalidTo(setErr, mo || withoutBom ? 'Select the finished product.' : 'Select the BoM.', 'mo-product')
    if (!(Number(qty.replace(',', '.')) > 0)) return invalidTo(setErr, 'Planned quantity must be more than 0.', 'Planned quantity')
    const dateErr = docDateError(date)
    if (dateErr) return invalidTo(setErr, dateErr, 'mo-date')
    const { lines, error } = materialLines(materials)
    if (error) return setErr(error)
    if (withoutBom && lines.length === 0) return invalidTo(setErr, 'Without a BoM, add at least one material.', 'Add a material')
    // without a BoM the estimated leftover of each material is asked (0 when none)
    const left = withoutBom ? leftoverLines(materials) : { lines: [], error: null }
    if (left.error) return setErr(left.error)
    save.mutate({
      id: mo?.id,
      data: {
        ...(mo ? {} : { ...(withoutBom ? { item_id: product.id, without_bom: true } : { bom_id: bom!.id }), components: lines, ...(left.lines.length ? { leftovers: left.lines } : {}) }),
        planned_qty: qty.replace(',', '.').trim(), order_date: date, planned_start: start || null, planned_finish: finish || null,
        responsible_id: resp ? Number(resp) : null, priority, notes: notes.trim() || null,
      },
    }, {
      onSuccess: (d) => { toast.success(mo ? 'Manufacturing Order saved.' : `${d.number} created.`); onClose(); if (!mo) navigate(`/mrp/orders/${d.id}`) },
      onError: (e) => setErr(apiErrorMessage(e)),
    })
  }

  return (
    <Modal open={open} onClose={onClose} form className="max-w-6xl" title={mo ? `Edit ${mo.number}` : 'New Manufacturing Order'}
      footer={<><Button variant="outline" size="sm" onClick={onClose}>Cancel</Button><Button size="sm" disabled={save.isPending} onClick={submit}>{save.isPending && <Loader2 className="size-4 animate-spin" />} {mo ? 'Save' : 'Create'}</Button></>}>
      {!mo && <SourceChoice value={from} onChange={(v) => { if (v !== from) { setFrom(v); clear(); setErr(null) } }} />}
      <div className="grid gap-3 sm:grid-cols-2">
        <div data-field="mo-product" className="space-y-1 sm:col-span-2">
          <span className="text-xs text-muted-foreground">{mo || withoutBom ? 'Finished product' : 'BoM'}</span>
          {product ? (
            <div className="flex items-center justify-between gap-2 rounded-md border px-3 py-2">
              <div><div className="font-medium">{product.description}</div><div className="text-xs text-muted-foreground">{product.code} · {product.unit}{bom ? ` · ${bom.code} rev ${bom.revision}` : ''}</div></div>
              {!mo && <Button variant="ghost" size="sm" aria-label="Change" onClick={clear}><X className="size-4" /></Button>}
            </div>
          ) : withoutBom
            ? <MrpItemPicker placeholder="Search a product…" onPick={(it: MrpItem) => setProduct({ id: it.id, code: it.code, description: it.description, unit: it.unit })} />
            : <BomPicker onPick={(b) => { setBom({ id: b.id, code: b.code, revision: b.revision, output: b.output_qty ?? 1 }); if (!qty.trim() && (b.output_qty ?? 1) !== 1) setQty(String(b.output_qty)); setProduct({ id: b.item_id, code: b.product_code, description: b.product_name, unit: b.base_unit }) }} />}
        </div>
        <label className="space-y-1"><span className="text-xs text-muted-foreground">Planned quantity {product?.unit ? `(${product.unit})` : ''}</span>
          <Input inputMode="decimal" value={qty} onChange={(e) => setQty(e.target.value)} />
          {bom && bom.output !== 1 && Number(qty.replace(',', '.')) > 0 && <span className="block text-xs text-muted-foreground">1 BoM makes {fmtQty(bom.output)} {product?.unit}: this is {fmtQty(Number(qty.replace(',', '.')) / bom.output)} × the BoM</span>}</label>
        <label className="space-y-1"><span className="text-xs text-muted-foreground">Date *</span><Input id="mo-date" type="date" max={today()} value={date} onChange={(e) => setDate(e.target.value)} /></label>
        <label className="space-y-1"><span className="text-xs text-muted-foreground">Planned start</span><Input type="date" value={start} onChange={(e) => setStart(e.target.value)} /></label>
        <label className="space-y-1"><span className="text-xs text-muted-foreground">Planned finish</span><Input type="date" value={finish} onChange={(e) => setFinish(e.target.value)} /></label>
        <label className="space-y-1"><span className="text-xs text-muted-foreground">Priority</span>
          <Select value={priority} onChange={(e) => setPriority(e.target.value as 'NORMAL' | 'URGENT')}><option value="NORMAL">Normal</option><option value="URGENT">Urgent</option></Select></label>
        <label className="space-y-1"><span className="text-xs text-muted-foreground">Responsible person</span>
          <Select value={resp} onChange={(e) => setResp(e.target.value)}><option value="">Me</option>{(users.data ?? []).map((u) => <option key={u.id} value={u.id}>{u.name}</option>)}</Select></label>
        <label className="space-y-1 sm:col-span-2"><span className="text-xs text-muted-foreground">Notes</span><Textarea rows={2} value={notes} maxLength={2000} onChange={(e) => setNotes(e.target.value)} /></label>
      </div>
      {!mo && product && <MaterialRows rows={materials} onChange={setMaterials} productId={product.id} title={withoutBom ? 'Materials' : 'Additional materials (optional)'}
        hint={withoutBom ? "The total needed for this MO, in each item's Base UOM, and the estimated leftover of each that goes back to the warehouse (0 when none). More can be added later." : "The total needed for this MO, in each item's Base UOM. More can be added later."}
        leftover={withoutBom}
        picker={(onPick, exclude) => <MrpItemPicker placeholder="Add a material…" exclude={exclude} onPick={onPick} />} />}
      {err && <p className="mt-3 text-sm text-destructive">{err}</p>}
    </Modal>
  )
}

export function MoListPage() {
  const navigate = useNavigate()
  const [params] = useSearchParams()
  const { hasPermission } = useAuth()
  const [scope, setScope] = useRemembered<Scope>('mrp-mos', 'scope', 'open')
  const [search, setSearch] = useRemembered('mrp-mos', 'search', '')
  const [status, setStatus] = useRemembered('mrp-mos', 'status', params.get('status') ?? '')
  const [page, setPage] = useRemembered('mrp-mos', 'page', 1)
  const notInAccurate = params.get('not_in_accurate') === '1'
  const [creating, setCreating] = useState(false)
  const { data, isLoading } = useMos({ search: search || undefined, status: status || SCOPE[scope], page, not_in_accurate: notInAccurate })
  const { rows, footer } = useInfiniteRows(data, page, setPage, 'mrp-mos')
  const filtered = !!(search || status || notInAccurate)

  return (
    <div className="space-y-4">
      <PageHeader title="Manufacturing Orders" icon={<Factory className="size-5" />}
        actions={hasPermission('mrp.create') && <Button size="sm" onClick={() => setCreating(true)}><Plus className="size-4" /> New MO</Button>} />
      <Tabs<Scope> value={scope} onChange={(v) => { setScope(v); setStatus(''); setPage(1) }} tabs={[{ key: 'open', label: 'Not yet' }, { key: 'done', label: 'Done' }, { key: 'all', label: 'All' }]} />
      <FilterBar>
        <Input className="w-full sm:max-w-sm" placeholder="Search MO number, product or BoM…" value={search} onChange={(e) => { setSearch(e.target.value); setPage(1) }} />
        <div className="w-full sm:w-44"><Select aria-label="Status" value={status} onChange={(e) => { setStatus(e.target.value); setPage(1) }}>
          <option value="">All in this tab</option>
          {Object.entries(MO_STATUS).map(([k, v]) => <option key={k} value={k}>{v.label}</option>)}
        </Select></div>
        {notInAccurate && <Badge variant="warning">Done, not yet entered in Accurate</Badge>}
        {filtered && <Button variant="ghost" size="sm" className="h-10" onClick={() => { setSearch(''); setStatus(''); setPage(1); if (notInAccurate) navigate('/mrp/orders') }}><X className="size-4" /> Reset</Button>}
      </FilterBar>

      <div className="space-y-2 md:hidden">
        {!isLoading && rows.length === 0 && <p className="py-6 text-center text-sm text-muted-foreground">No Manufacturing Orders.</p>}
        {rows.map((m) => (
          <button key={m.id} type="button" onClick={() => navigate(`/mrp/orders/${m.id}`)} className="block w-full rounded-lg border bg-card p-3 text-left active:bg-muted/50">
            <div className="flex items-start justify-between gap-2">
              <div className="min-w-0"><div className="font-medium">{m.product_name}</div><div className="text-xs text-muted-foreground">{m.number} · {fmtDate(m.order_date)} · {fmtQty(m.planned_qty, 2)} {m.base_unit} · output {fmtQty(m.output_qty, 2)}</div></div>
              <MoStatusBadge status={m.status} />
            </div>
          </button>
        ))}
        {footer}
      </div>
      <div className="hidden md:block">
        <DataTable columns={columns} rows={rows} footer={footer} rowKey={(m) => m.id} isLoading={isLoading} scrollMemoryKey="mrp-mos"
          onRowClick={(m) => navigate(`/mrp/orders/${m.id}`)} emptyText={filtered ? 'No Manufacturing Orders for this filter.' : 'No Manufacturing Orders yet.'} />
      </div>
      {creating && <MoFormModal open onClose={() => setCreating(false)} />}
    </div>
  )
}
