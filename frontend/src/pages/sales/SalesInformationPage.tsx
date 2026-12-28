import { rupiah } from '@/lib/money'
import { useState } from 'react'
import { Link } from 'react-router-dom'
import { BookOpenText, Loader2, Plus, X } from 'lucide-react'
import { useAuth } from '@/auth/AuthContext'
import { apiErrorMessage } from '@/lib/api'
import { invalidTo, toast } from '@/lib/notify'
import { SI_KIND, useSaveSi, useSi, useSis, type SiKind, type SiPayload, type SiRow } from '@/features/salesQuotations/api'
import { useCustomers, type Customer } from '@/features/salesOrders/api'
import { useItemLookup } from '@/features/inventory/api'
import { fmtDate, fmtDateTime } from '@/features/mrp/api'
import { Tabs } from '@/components/mrp/MrpParts'
import { PageHeader } from '@/components/PageHeader'
import { DataTable, type Column } from '@/components/DataTable'
import { PaymentTermField } from '@/components/sales/PaymentTermField'
import { useInfiniteRows } from '@/components/InfiniteRows'
import { FilterBar } from '@/components/FilterBar'
import { useRemembered } from '@/lib/listMemory'
import { Badge } from '@/components/ui/badge'
import { Button } from '@/components/ui/button'
import { Input } from '@/components/ui/input'
import { Modal } from '@/components/ui/modal'
import { Select } from '@/components/ui/select'
import { Textarea } from '@/components/ui/textarea'

type Scope = '1' | '0' | 'all'
const FIELD: Record<string, string> = { kind: 'Kind', customer_id: 'Customer', item_id: 'Item', title: 'Title', content: 'Content', price: 'Price', unit: 'Unit', payment_terms: 'Payment terms', delivery_terms: 'Delivery terms', valid_from: 'Valid from', valid_until: 'Valid until', is_active: 'Active' }

const columns: Column<SiRow>[] = [
  { key: 'title', header: 'Information', cell: (r) => (
    <div className="leading-tight">{/* a price from a quotation carries its number in the title */}
      {r.sales_quotation_id
        ? <Link className="font-medium text-primary hover:underline" to={`/sales-quotations/${r.sales_quotation_id}`} onClick={(e) => e.stopPropagation()}>{r.title}</Link>
        : <><div className="font-medium">{r.title}</div><div className="text-xs text-muted-foreground">{SI_KIND[r.kind]}</div></>}
    </div>
  ) },
  { key: 'customer', header: 'Customer', cell: (r) => r.customer_name ?? <span className="text-muted-foreground">All customers</span> },
  { key: 'item', header: 'Item', cell: (r) => (r.item_code ? <div className="leading-tight"><div>{r.item_name}</div><div className="text-xs text-muted-foreground">{r.item_code}</div></div> : <span className="text-muted-foreground">—</span>) },
  { key: 'price', header: 'Price', className: 'text-right', cell: (r) => <div><span className="whitespace-nowrap tabular-nums">{r.price != null ? `${rupiah(r.price)}${r.unit ? ` / ${r.unit}` : ''}` : ''}</span>
    {r.qty != null && <div className="text-xs text-muted-foreground">qty {r.qty.toLocaleString('id-ID')}{r.discount_pct ? ` · disc ${r.discount_pct}%` : ''}</div>}</div> },
  { key: 'terms', header: 'Terms', cell: (r) => <span className="text-xs text-muted-foreground">{[r.payment_terms, r.delivery_terms].filter(Boolean).join(' · ')}</span> },
  { key: 'valid', header: 'Valid', cell: (r) => <span className="whitespace-nowrap text-xs">{r.valid_from || r.valid_until ? `${fmtDate(r.valid_from) || '…'} – ${fmtDate(r.valid_until) || '…'}` : 'Always'}</span> },
  { key: 'active', header: '', cell: (r) => (r.is_active ? null : <Badge variant="neutral">Archived</Badge>) },
]

function ItemField({ value, label, onChange }: { value: number | null; label: string | null; onChange: (id: number | null, label: string | null) => void }) {
  const [q, setQ] = useState('')
  const lookup = useItemLookup(q)
  if (value) return <div className="flex items-center justify-between rounded-md border px-3 py-2 text-sm"><span>{label}</span><button type="button" aria-label="Clear item" onClick={() => onChange(null, null)}><X className="size-4" /></button></div>
  return (
    <div className="relative">
      <Input aria-label="Item" placeholder="Search the Product Master (optional)" value={q} onChange={(e) => setQ(e.target.value)} />
      {q.trim().length >= 2 && (lookup.data ?? []).length > 0 && (
        <ul className="absolute z-20 mt-1 max-h-56 w-full overflow-auto rounded-md border bg-card text-sm shadow-md">
          {(lookup.data ?? []).slice(0, 10).map((it) => <li key={it.id}><button type="button" className="block w-full px-3 py-2 text-left hover:bg-muted" onClick={() => { onChange(it.id, `${it.code} · ${it.description}`); setQ('') }}>{it.code} · {it.description}</button></li>)}
        </ul>
      )}
    </div>
  )
}

function SiForm({ row, onClose }: { row: SiRow | null; onClose: () => void }) {
  const save = useSaveSi()
  const { data: customers } = useCustomers({ is_active: '1' })
  const detail = useSi(row?.id ?? null)
  const [f, setF] = useState<SiPayload>(() => ({
    kind: row?.kind ?? 'PRICE', customer_id: row?.customer_id ?? null, item_id: row?.item_id ?? null, title: row?.title ?? '', content: row?.content ?? null, price: row?.price ?? null, unit: row?.unit ?? null,
    payment_terms: row?.payment_terms ?? null, delivery_terms: row?.delivery_terms ?? null, valid_from: row?.valid_from ?? null, valid_until: row?.valid_until ?? null, is_active: row?.is_active ?? true,
  }))
  const [itemLabel, setItemLabel] = useState<string | null>(row?.item_code ? `${row.item_code} · ${row.item_name}` : null)
  const [err, setErr] = useState<string | null>(null)
  const set = <K extends keyof SiPayload>(k: K, v: SiPayload[K]) => setF((x) => ({ ...x, [k]: v }))
  const text = (k: 'title' | 'content' | 'unit' | 'payment_terms' | 'delivery_terms' | 'valid_from' | 'valid_until') => (e: React.ChangeEvent<HTMLInputElement | HTMLTextAreaElement>) => set(k, e.target.value || null as never)
  const submit = () => {
    setErr(null)
    if (!f.title?.trim()) return invalidTo(setErr, 'Fill in the title.', 'Title')
    save.mutate({ id: row?.id, data: f }, { onSuccess: () => { toast.success('Sales Information saved.'); onClose() }, onError: (e) => setErr(apiErrorMessage(e)) })
  }
  return (
    <Modal open onClose={onClose} form title={row ? `Edit · ${row.title}` : 'New Sales Information'} description="Reference data for selling. A quotation shows it as a hint; changing it never changes a quotation or an order."
      footer={<><Button variant="outline" size="sm" onClick={onClose}>Cancel</Button><Button size="sm" disabled={save.isPending} onClick={submit}>{save.isPending && <Loader2 className="size-4 animate-spin" />} Save</Button></>}>
      <div className="grid gap-3 sm:grid-cols-2">
        <label className="space-y-1"><span className="text-xs text-muted-foreground">Kind *</span><Select value={f.kind} onChange={(e) => set('kind', e.target.value as SiKind)}>{(Object.keys(SI_KIND) as SiKind[]).map((k) => <option key={k} value={k}>{SI_KIND[k]}</option>)}</Select></label>
        <label className="space-y-1"><span className="text-xs text-muted-foreground">Customer</span><Select value={f.customer_id ?? ''} onChange={(e) => set('customer_id', e.target.value ? Number(e.target.value) : null)}>
          <option value="">All customers</option>{(customers ?? []).map((c: Customer) => <option key={c.id} value={c.id}>{c.name}</option>)}</Select></label>
        <div className="space-y-1 sm:col-span-2"><span className="text-xs text-muted-foreground">Item{f.kind === 'PRICE' ? ' *' : ''}</span><ItemField value={f.item_id} label={itemLabel} onChange={(id, l) => { set('item_id', id); setItemLabel(l) }} /></div>
        <label className="space-y-1 sm:col-span-2"><span className="text-xs text-muted-foreground">Title *</span><Input value={f.title ?? ''} maxLength={150} onChange={text('title')} placeholder="e.g. Contract price 2026" /></label>
        {f.kind === 'PRICE' && <>
          <label className="space-y-1"><span className="text-xs text-muted-foreground">Price *</span><Input type="number" min="0" step="0.01" inputMode="decimal" value={f.price ?? ''} onChange={(e) => set('price', e.target.value === '' ? null : Number(e.target.value))} /></label>
          <label className="space-y-1"><span className="text-xs text-muted-foreground">Per unit</span><Input value={f.unit ?? ''} maxLength={20} onChange={text('unit')} placeholder="PCS" /></label>
        </>}
        <label className="space-y-1"><span className="text-xs text-muted-foreground">Payment terms</span><PaymentTermField value={f.payment_terms ?? ''} onChange={(v) => set('payment_terms', v || null)} /></label>
        <label className="space-y-1"><span className="text-xs text-muted-foreground">Delivery terms</span><Input value={f.delivery_terms ?? ''} maxLength={255} onChange={text('delivery_terms')} /></label>
        <label className="space-y-1"><span className="text-xs text-muted-foreground">Valid from</span><Input type="date" value={f.valid_from ?? ''} onChange={text('valid_from')} /></label>
        <label className="space-y-1"><span className="text-xs text-muted-foreground">Valid until</span><Input type="date" value={f.valid_until ?? ''} onChange={text('valid_until')} /></label>
        <label className="space-y-1 sm:col-span-2"><span className="text-xs text-muted-foreground">{f.kind === 'SPEC' ? 'Specification' : 'Details'}</span><Textarea rows={3} maxLength={5000} value={f.content ?? ''} onChange={text('content')} /></label>
        {row && <label className="flex items-center gap-2 text-sm"><input type="checkbox" checked={f.is_active} onChange={(e) => set('is_active', e.target.checked)} /> Active</label>}
      </div>
      {err && <p className="mt-3 text-sm text-destructive">{err}</p>}
      {row && (detail.data?.history.length ?? 0) > 0 && (
        <div className="mt-4 border-t pt-3">
          <div className="mb-1 text-xs font-medium text-muted-foreground">History</div>
          <ul className="space-y-1 text-xs">{detail.data!.history.map((h) => (
            <li key={h.id}><span className="font-medium">{h.action === 'FROM_SQ' ? 'from approved quotation' : h.action.toLowerCase()}</span> · {h.user_name ?? '-'} · {fmtDateTime(h.at)}
              {Object.entries(h.changes).map(([k, [a, b]]) => <div key={k} className="ml-3 text-muted-foreground">{FIELD[k] ?? k}: {a ?? '—'} → {b ?? '—'}</div>)}</li>
          ))}</ul>
        </div>
      )}
    </Modal>
  )
}

/** Sales Information (SI): customer-specific prices, product specifications and commercial terms — a reference, not a stage of the sale. */
export function SalesInformationPage() {
  const { hasPermission } = useAuth()
  const [scope, setScope] = useRemembered<Scope>('si', 'scope', '1')
  const [search, setSearch] = useRemembered('si', 'search', '')
  const [kind, setKind] = useRemembered('si', 'kind', '')
  const [page, setPage] = useRemembered('si', 'page', 1)
  const [editing, setEditing] = useState<SiRow | null | 'new'>(null)
  const { data, isLoading } = useSis({ search: search || undefined, kind: kind || undefined, active: scope, page })
  const { rows, footer } = useInfiniteRows(data, page, setPage, 'si')
  const canEdit = hasPermission('si.manage')
  return (
    <div className="space-y-4">
      <PageHeader title="Sales Information" icon={<BookOpenText className="size-5" />} actions={canEdit && <Button size="sm" onClick={() => setEditing('new')}><Plus className="size-4" /> New information</Button>} />
      <Tabs<Scope> value={scope} onChange={(v) => { setScope(v); setPage(1) }} tabs={[{ key: '1', label: 'Active' }, { key: '0', label: 'Archived' }, { key: 'all', label: 'All' }]} />
      <FilterBar>
        <Input className="w-full sm:max-w-sm" placeholder="Search title, customer, item, terms…" value={search} onChange={(e) => { setSearch(e.target.value); setPage(1) }} />
        <div className="w-full sm:w-52"><Select aria-label="Kind" value={kind} onChange={(e) => { setKind(e.target.value); setPage(1) }}>
          <option value="">All kinds</option>{(Object.keys(SI_KIND) as SiKind[]).map((k) => <option key={k} value={k}>{SI_KIND[k]}</option>)}</Select></div>
      </FilterBar>
      <DataTable columns={columns} rows={rows} footer={footer} rowKey={(r) => r.id} isLoading={isLoading} scrollMemoryKey="si" pickColumns="si-list" onRowClick={canEdit ? (r) => setEditing(r) : undefined}
        emptyText="No Sales Information yet." />
      {editing && <SiForm row={editing === 'new' ? null : editing} onClose={() => setEditing(null)} />}
    </div>
  )
}
