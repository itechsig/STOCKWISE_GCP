import { useRef, useState } from 'react'
import { useLocation, useNavigate, useParams } from 'react-router-dom'
import { useQuery, useQueryClient } from '@tanstack/react-query'
import { Loader2, Plus, Trash2, X } from 'lucide-react'
import { api, apiErrorMessage } from '@/lib/api'
import { toast } from '@/lib/notify'
import { matchesWords } from '@/lib/search'
import { useAuth } from '@/auth/AuthContext'
import { AddressField, customerAddresses, useCustomerAddresses } from '@/components/sales/CustomerLocations'
import { deleteSoFile, downloadSoFile, uploadSoFiles, quotationFor, useCustomers, useSaveSo, useSiPrices, useSo, type Customer, type SalesPrefill, type SiPrice, type SoDetail } from '@/features/salesOrders/api'
import { SoFiles } from '@/components/sales/SoFiles'
import { DeliveryMethodField, type DeliveryMethod } from '@/components/sales/DeliveryMethod'
import { fmtDate, fmtQty } from '@/features/mrp/api'
import { useItemLookup, type ItemLookupResult } from '@/features/inventory/api'
import { CustomerForm } from './CustomersPage'
import { rupiah } from './SalesOrderDetailPage'
import { BackLink } from '@/components/BackLink'
import { DetailFallback } from '@/components/DetailFallback'
import { PageHeader } from '@/components/PageHeader'
import { Button } from '@/components/ui/button'
import { Card } from '@/components/ui/card'
import { Input } from '@/components/ui/input'
import { Label } from '@/components/ui/label'
import { Select } from '@/components/ui/select'
import { Textarea } from '@/components/ui/textarea'

interface Line { key: string; item_id: number | null; code: string | null; description: string; unit: string; baseUnit: string | null; qty: string; note: string; price: string; discount: string; alias: string }
let seq = 0
const emptyLine = (): Line => ({ key: `n${++seq}`, item_id: null, code: null, description: '', unit: '', baseUnit: null, qty: '', note: '', price: '', discount: '', alias: '' })
/** "1.250,5" and "1250.5" both read as the number */
const num = (v: string) => {
  const t = v.trim().replace(/\s/g, '')
  if (/^\d{1,3}(\.\d{3})+(,\d+)?$/.test(t)) return Number(t.replace(/\./g, '').replace(',', '.'))
  return Number(t.replace(',', '.') || 0)
}
const today = () => { const d = new Date(); return `${d.getFullYear()}-${String(d.getMonth() + 1).padStart(2, '0')}-${String(d.getDate()).padStart(2, '0')}` }
/** Units people usually type; any other is fine too. */
const UNITS = ['PCS', 'UNIT', 'SET', 'BOX', 'PACK', 'ROLL', 'LEMBAR', 'RIM', 'BOTOL', 'KALENG', 'METER', 'LITER', 'KG', 'PASANG', 'LUSIN']

/** The units an item of the master can be sold in. */
export function UnitSelect({ line, onChange }: { line: Pick<Line, 'item_id' | 'unit' | 'baseUnit' | 'description'>; onChange: (unit: string) => void }) {
  const { data } = useQuery({
    queryKey: ['sales-orders', 'units', line.item_id],
    queryFn: async () => (await api.get<{ data: { unit_id: number; code: string; ratio: number }[] }>(`/api/sales-orders/items/${line.item_id}/units`)).data.data,
  })
  // a service has no unit in the master: typed
  if (data?.length === 0) return <Input aria-label={`Unit ${line.description}`} placeholder="LOT" maxLength={20} value={line.unit} onChange={(e) => onChange(e.target.value.toUpperCase())} />
  const units = data ?? (line.unit ? [{ unit_id: 0, code: line.unit, ratio: 1 }] : [])
  return (
    <Select className="h-9" aria-label={`Unit ${line.description}`} value={line.unit} onChange={(e) => onChange(e.target.value)}>
      {units.map((u) => <option key={u.code} value={u.code} title={u.ratio !== 1 ? `1 = ${fmtQty(u.ratio)} ${line.baseUnit}` : undefined}>{u.code}</option>)}
    </Select>
  )
}

/**
 * The item: always one of the Product Master (decided 2026-12-21). What is typed searches it (code, name, alias); the
 * line counts once an item is picked.
 */
function NameInput({ line, prices, onType, onPick, onPrice }: { line: Line; prices: SiPrice[]; onType: (v: string) => void; onPick: (it: ItemLookupResult) => void; onPrice: (p: SiPrice) => void }) {
  const [open, setOpen] = useState(false)
  const lookup = useItemLookup(open && !line.item_id ? line.description : '')
  const priced = line.item_id ? [] : prices.filter((p) => matchesWords(`${p.item_code ?? ''} ${p.description ?? ''}`, line.description)).slice(0, 8)
  const found = (lookup.data ?? []).filter((it) => !priced.some((p) => p.item_id === it.id)).slice(0, 8)
  return (
    <div className="relative" onBlur={(e) => { if (!e.currentTarget.contains(e.relatedTarget as Node | null)) setOpen(false) }}>
      <Input data-name aria-label={`Item name ${line.key}`} placeholder="Search the Product Master: code, name, alias…" maxLength={400} value={line.description}
        onFocus={() => setOpen(true)} onChange={(e) => { onType(e.target.value); setOpen(true) }} />
      {line.item_id ? <div className="mt-0.5 text-[11px] text-emerald-700">{line.code} · from the Product Master</div>
        : line.description.trim() ? <div className="mt-0.5 text-[11px] text-amber-700">Not picked yet: click an item of the Product Master</div> : null}
      {open && !line.item_id && (found.length > 0 || priced.length > 0) && (
        <ul className="absolute z-20 mt-1 max-h-64 w-full min-w-[20rem] overflow-auto rounded-md border bg-card text-sm shadow-md">
          {priced.length > 0 && <li className="px-3 py-1.5 text-[11px] text-muted-foreground">With a price in Sales Information</li>}
          {priced.map((p) => (
            <li key={`si${p.si_id}`}><button type="button" className="flex w-full justify-between gap-3 px-3 py-2 text-left hover:bg-muted" onClick={() => { onPrice(p); setOpen(false) }}>
              <span><span className="text-[13px] text-muted-foreground">{p.item_code}</span> {p.description}</span><span className="shrink-0 tabular-nums">{rupiah(p.price)}{p.unit ? ` / ${p.unit}` : ''}</span></button></li>
          ))}
          {found.length > 0 && <li className="px-3 py-1.5 text-[11px] text-muted-foreground">From the Product Master</li>}
          {found.map((it) => (
            <li key={it.id}><button type="button" className="block w-full px-3 py-2 text-left hover:bg-muted" onClick={() => { onPick(it); setOpen(false) }}>
              <span className="text-[13px] text-muted-foreground">{it.code}</span> {it.description}</button></li>
          ))}
        </ul>
      )}
    </div>
  )
}

export function CustomerPicker({ value, onChange }: { value: Customer | null; onChange: (c: Customer | null) => void }) {
  const { hasPermission } = useAuth()
  const { data } = useCustomers({ is_active: '1' })
  const [q, setQ] = useState('')
  const [open, setOpen] = useState(false)
  const [adding, setAdding] = useState(false)
  if (value) {
    return (
      <div className="flex items-center justify-between gap-2 rounded-md border px-3 py-2 text-sm">
        <div className="min-w-0 truncate font-medium">{value.name}</div>
        <Button variant="ghost" size="sm" aria-label="Change customer" onClick={() => onChange(null)}><X className="size-4" /></Button>
      </div>
    )
  }
  const rows = (data ?? []).filter((c) => matchesWords(`${c.name} ${c.code ?? ''} ${c.address ?? ''} ${(c.locations ?? []).map((l) => `${l.name} ${l.address}`).join(' ')}`, q)).slice(0, 30)
  return (
    <div className="relative" onBlur={(e) => { if (!e.currentTarget.contains(e.relatedTarget as Node | null)) setOpen(false) }}>
      <div className="flex gap-2">
        <Input aria-label="Customer" placeholder="Search customer…" value={q} onFocus={() => setOpen(true)} onChange={(e) => { setQ(e.target.value); setOpen(true) }} />
        {hasPermission('master.customer.manage') && <Button type="button" variant="outline" size="sm" className="h-10" onClick={() => setAdding(true)}><Plus className="size-4" /> New</Button>}
      </div>
      {open && (
        <ul className="absolute z-20 mt-1 max-h-64 w-full overflow-auto rounded-md border bg-card shadow-md">
          {rows.length === 0 && <li className="px-3 py-2 text-sm text-muted-foreground">No customers.</li>}
          {rows.map((c) => <li key={c.id}><button type="button" className="block w-full px-3 py-2 text-left text-sm hover:bg-muted" onClick={() => { onChange(c); setOpen(false) }}>{c.name}</button></li>)}
        </ul>
      )}
      {adding && <CustomerForm name={q} onClose={() => setAdding(false)} onSaved={onChange} />}
    </div>
  )
}

const plain = (v: string | null) => (v ?? '').trim().replace(/\s+/g, ' ').toLowerCase()
/** the price a line gets: by its item, or by the name it was quoted under (the server decides the same way) */
const priceOf = (prices: SiPrice[], l: Line) => prices.find((p) => (l.item_id ? p.item_id === l.item_id : !p.item_id && plain(p.description) === plain(l.description)))

function SoForm({ so, from }: { so?: SoDetail; from?: SalesPrefill | null }) {
  const navigate = useNavigate()
  // an order of before keeps the prices it has
  const si = !so || !!so.price_from_si
  const { hasPermission } = useAuth()
  const save = useSaveSo()
  const [customer, setCustomer] = useState<Customer | null>(so?.customer ?? from?.customer ?? null)
  const priceList = useSiPrices(si ? customer?.id ?? null : null)
  const prices = priceList.data?.prices ?? []
  const [h, setH] = useState({ customer_po: so?.customer_po ?? from?.customer_po ?? '', order_date: so?.order_date ?? today(), delivery_date: so?.delivery_date ?? '', delivery_address: so?.delivery_address ?? from?.delivery_address ?? '', payment_terms: so?.payment_terms ?? from?.payment_terms ?? '', notes: so?.notes ?? '' })
  const addresses = useCustomerAddresses(customer)
  /** another customer: its address when there is one; with several, the admin says which. One typed by hand stays. */
  const pickCustomer = (c: Customer | null) => {
    const before = addresses.map((a) => a.address)
    const own = customerAddresses(c)
    setCustomer(c)
    setH((x) => ({ ...x, delivery_address: !x.delivery_address || before.includes(x.delivery_address) ? (own.length === 1 ? own[0].address : '') : x.delivery_address }))
  }
  // a price already on an older order is kept as it is
  const [lines, setLines] = useState<Line[]>(() => [...(so?.lines ?? []).map((l) => ({ key: `l${l.id}`, item_id: l.item_id, code: l.item_code, description: l.description ?? '', unit: l.unit ?? '', baseUnit: l.base_unit, qty: String(l.qty), note: l.note ?? '', price: l.price ? String(l.price) : '', discount: l.discount_pct ? String(l.discount_pct) : '', alias: '' })), ...(from?.lines ?? []).map((l) => ({ ...emptyLine(), item_id: l.item_id, code: l.code, description: l.description, unit: l.unit ?? '', baseUnit: l.baseUnit, qty: l.qty, note: l.note ?? '' })), emptyLine()])
  const [err, setErr] = useState<string | null>(null)
  // how the goods reach the customer: always asked
  const [method, setMethod] = useState<DeliveryMethod | ''>(so?.delivery_method ?? from?.delivery_method ?? '')
  const [methodNote, setMethodNote] = useState(so?.delivery_note ?? from?.delivery_note ?? '')
  // documents: on a new order picked here and uploaded with it; on a draft uploaded at once
  const qc = useQueryClient()
  const [pending, setPending] = useState<File[]>([])
  const [uploading, setUploading] = useState(false)
  const filesReady = so ? so.attachments_ready !== false : true
  const pick = async (files: File[], tooBig?: string) => {
    if (tooBig) toast.error(tooBig)
    if (!files.length) return
    if (!so) return setPending((p) => [...p, ...files].slice(0, 10))
    setUploading(true)
    try { qc.setQueryData(['sales-orders', so.id], await uploadSoFiles(so.id, files)); toast.success('Documents uploaded.') } catch (e) { toast.error(apiErrorMessage(e)) } finally { setUploading(false) }
  }
  const root = useRef<HTMLDivElement>(null)
  const set = (k: keyof typeof h) => (e: React.ChangeEvent<HTMLInputElement | HTMLTextAreaElement>) => setH((x) => ({ ...x, [k]: e.target.value }))
  const change = (key: string, patch: Partial<Line>) => setLines((ls) => ls.map((l) => (l.key === key ? { ...l, ...patch } : l)))
  const remove = (key: string) => setLines((ls) => (ls.length > 1 ? ls.filter((l) => l.key !== key) : [emptyLine()]))
  const filled = lines.filter((l) => l.description.trim() || l.qty.trim())
  const add = () => { setLines((ls) => [...ls, emptyLine()]); setTimeout(() => { const all = root.current?.querySelectorAll<HTMLInputElement>('[data-name]'); all?.[all.length - 1]?.focus() }, 0) }

  const unpriced = si && customer && priceList.data ? filled.filter((l) => l.description.trim() && !priceOf(prices, l)).length : 0
  // shown while typing; an item ordered in another unit than its price is converted by the server when saved
  const known = filled.map((l) => ({ l, p: priceOf(prices, l) })).filter((x) => x.p)
  const sameUnits = known.every(({ l, p }) => !p!.unit || !l.unit.trim() || l.unit.trim().toUpperCase() === p!.unit)
  const subtotal = known.reduce((sum, { l, p }) => sum + Math.round(num(l.qty) * p!.price * (100 - p!.discount_pct)) / 100, 0)

  /** saves the draft; with `quote`, then starts the quotation for its items without a price */
  const submit = (quote = false) => {
    setErr(null)
    if (!customer) return setErr('Select the customer.')
    if (filled.length === 0) return setErr('Fill in at least one item.')
    if (!method) return setErr('Choose how the goods reach the customer (delivered by us, picked up, or parcel).')
    if (si && method !== 'PICKUP' && !h.delivery_address.trim()) return setErr('Choose the delivery address of the customer.')
    const loose = filled.findIndex((l) => !l.item_id)
    if (loose >= 0) return setErr(`Item ${loose + 1}${filled[loose].description.trim() ? ` (${filled[loose].description.trim()})` : ''}: pick it from the Product Master.`)
    const bad = filled.findIndex((l) => !(num(l.qty) > 0))
    if (bad >= 0) return setErr(`Item ${bad + 1}: fill in the quantity (more than 0).`)
    save.mutate({
      id: so?.id,
      data: {
        customer_id: customer.id, customer_po: h.customer_po.trim() || null, order_date: h.order_date, delivery_date: h.delivery_date || null, delivery_address: h.delivery_address.trim() || null,
        payment_terms: h.payment_terms.trim() || null, ppn_rate: so?.ppn_rate ?? 11, notes: h.notes.trim() || null,
        delivery_method: method, delivery_note: methodNote.trim() || null,
        lines: filled.map((l) => ({ item_id: l.item_id, description: l.description.trim(), qty: String(num(l.qty)), unit: l.unit.trim() || null, price: String(num(l.price)), discount_pct: String(num(l.discount)), note: l.note.trim() || null, alias: l.alias.trim() || null })),
      },
    }, {
      onSuccess: async (d) => {
        toast.success(so ? 'Sales Order saved.' : `${d.number} created.`)
        // the documents picked go up with the new order; a failure is said, the order stays
        if (!so && pending.length) {
          try { await uploadSoFiles(d.id, pending) } catch (e) { toast.error(`Documents not uploaded: ${apiErrorMessage(e)}`) }
        }
        navigate(`/sales-orders/${d.id}`, { replace: true })
        const ask = quote ? quotationFor(d) : null
        if (ask?.lines.length) navigate('/sales-quotations/new', { state: ask })
      },
      onError: (e) => setErr(apiErrorMessage(e)),
    })
  }

  return (
    <div className="space-y-4">
      <BackLink to={so ? `/sales-orders/${so.id}` : '/sales-orders'} label={so ? so.number : 'Sales Orders'} />
      <PageHeader title={so ? `Edit ${so.number}` : 'New Sales Order'} actions={<Button size="sm" disabled={save.isPending} onClick={() => submit()}>{save.isPending && <Loader2 className="size-4 animate-spin" />} Save draft</Button>} />
      <Card className="grid gap-3 p-4 sm:grid-cols-2 lg:grid-cols-4">
        <div className="space-y-1.5 sm:col-span-2"><Label>Customer *</Label><CustomerPicker value={customer} onChange={pickCustomer} /></div>
        <div className="space-y-1.5"><Label htmlFor="so-po">Customer PO no.</Label><Input id="so-po" maxLength={60} value={h.customer_po} onChange={set('customer_po')} /></div>
        <div className="space-y-1.5"><Label htmlFor="so-terms">Payment terms</Label><Input id="so-terms" maxLength={100} placeholder="e.g. Net 30" value={h.payment_terms} onChange={set('payment_terms')} /></div>
        <div className="space-y-1.5"><Label htmlFor="so-date">Order date *</Label><Input id="so-date" type="date" value={h.order_date} onChange={set('order_date')} /></div>
        <div className="space-y-1.5"><Label htmlFor="so-del">Delivery date</Label><Input id="so-del" type="date" min={h.order_date} value={h.delivery_date} onChange={set('delivery_date')} /></div>
        <div className="space-y-1.5 sm:col-span-2"><Label htmlFor="so-addr">Delivery address{si && method !== 'PICKUP' ? ' *' : ''}</Label>
          <AddressField key={customer?.id ?? 0} id="so-addr" addresses={addresses} value={h.delivery_address} onChange={(a) => setH((x) => ({ ...x, delivery_address: a }))} text={{ placeholder: 'Choose the delivery address', other: 'Another address (type it)…', back: 'Choose from the list' }} /></div>
        <div className="space-y-1.5 sm:col-span-2 lg:col-span-4"><Label>Delivery *</Label>
          <DeliveryMethodField value={method} note={methodNote} onChange={setMethod} onNote={setMethodNote} /></div>
        {filesReady && (
          <div className="space-y-1.5 sm:col-span-2"><Label>Documents</Label>
            <SoFiles saved={so?.attachments ?? []} pending={pending} busy={uploading} onPick={pick}
              onOpen={so ? (id) => { const f = so.attachments?.find((x) => x.id === id); if (f) void downloadSoFile(so.id, f) } : undefined}
              onRemoveSaved={so ? async (id) => { try { qc.setQueryData(['sales-orders', so.id], await deleteSoFile(so.id, id)) } catch (e) { toast.error(apiErrorMessage(e)) } } : undefined}
              onRemovePending={(i) => setPending((p) => p.filter((_, j) => j !== i))} />
          </div>
        )}
      </Card>

      {si && priceList.data?.ready === false && <p className="rounded-md border border-amber-300 bg-amber-50 px-3 py-2 text-sm dark:bg-amber-950/30">Sales Orders cannot be made here until the database migration has run.</p>}
      <div ref={root} className="overflow-visible rounded-lg border bg-card">
        <div className="flex items-center justify-between border-b bg-muted/40 px-3 py-2">
          <span className="text-sm font-semibold">Ordered items</span>
          <span className="text-xs text-muted-foreground">{filled.length} items · picked from the Product Master; the name the customer uses can go in Alias</span>
        </div>
        <datalist id="so-units">{UNITS.map((u) => <option key={u} value={u} />)}</datalist>
        <div className="hidden grid-cols-[2rem_minmax(0,1.6fr)_6rem_7rem_minmax(0,1fr)_2.25rem] gap-2 border-b px-3 py-2 text-xs font-medium text-muted-foreground sm:grid">
          <span>#</span><span>Item name *</span><span className="text-right">Quantity *</span><span>Unit</span><span>Notes</span><span />
        </div>
        <ul className="divide-y">
          {lines.map((l, i) => (
            <li key={l.key} className="grid grid-cols-[minmax(0,1fr)_minmax(0,1fr)_2.25rem] gap-2 px-3 py-2.5 sm:grid-cols-[2rem_minmax(0,1.6fr)_6rem_7rem_minmax(0,1fr)_2.25rem] sm:items-start">
              <span className="hidden pt-2 text-sm tabular-nums text-muted-foreground sm:block">{i + 1}</span>
              <div className="col-span-3 sm:col-span-1">
                <NameInput line={l} prices={prices} onType={(v) => change(l.key, { description: v, ...(l.item_id ? { item_id: null, code: null, baseUnit: null } : {}) })}
                  onPick={(it) => change(l.key, { item_id: it.id, code: it.code, description: it.description, unit: prices.find((p) => p.item_id === it.id)?.unit ?? it.unit ?? l.unit, baseUnit: it.unit })}
                  onPrice={(p) => change(l.key, { item_id: p.item_id, code: p.item_code, description: p.description ?? '', unit: p.unit ?? l.unit, baseUnit: p.unit })} />
                {si && customer && priceList.data && l.description.trim() && <PriceNote line={l} price={priceOf(prices, l)} />}
                <Input className="mt-1 h-8 text-xs" aria-label={`Alias ${i + 1}`} placeholder="Alias name (optional): kept in this item's master" maxLength={400} value={l.alias} onChange={(e) => change(l.key, { alias: e.target.value })} />
              </div>
              <Input className="text-right tabular-nums" inputMode="decimal" aria-label={`Quantity ${i + 1}`} placeholder="0" value={l.qty} onChange={(e) => change(l.key, { qty: e.target.value })} />
              {l.item_id ? <UnitSelect line={l} onChange={(unit) => change(l.key, { unit })} />
                : <Input list="so-units" aria-label={`Unit ${i + 1}`} placeholder="PCS" maxLength={20} value={l.unit} onChange={(e) => change(l.key, { unit: e.target.value })} />}
              <Input className="col-span-2 sm:col-span-1" aria-label={`Notes ${i + 1}`} placeholder="Optional" maxLength={255} value={l.note} onChange={(e) => change(l.key, { note: e.target.value })} />
              <Button variant="ghost" size="sm" aria-label={`Remove item ${i + 1}`} onClick={() => remove(l.key)}><Trash2 className="size-4" /></Button>
            </li>
          ))}
        </ul>
        <div className="border-t px-3 py-2"><Button variant="outline" size="sm" onClick={add}><Plus className="size-4" /> Add item</Button></div>
        {si && customer && (known.length > 0 || unpriced > 0) && (
          <div className="flex flex-wrap items-center justify-between gap-3 border-t px-4 py-3 text-sm">
            {unpriced > 0 ? <div className="flex flex-wrap items-center gap-2"><span className="text-amber-700">{unpriced} item(s) without a price in Sales Information: a quotation is needed first.</span>
              {hasPermission('sq.create') && <Button size="sm" variant="outline" disabled={save.isPending} onClick={() => submit(true)}>Save draft &amp; create quotation</Button>}</div> : <span />}
            <span className="tabular-nums">{sameUnits ? <>Subtotal <span className="font-semibold">{rupiah(subtotal)}</span></> : <span className="text-muted-foreground">Totals are calculated when saved</span>}</span>
          </div>
        )}
        <div className="space-y-1.5 border-t p-4"><Label htmlFor="so-notes">Notes</Label><Textarea id="so-notes" rows={3} maxLength={2000} value={h.notes} onChange={set('notes')} /></div>
      </div>
      {err && <p role="alert" className="text-sm text-destructive">{err}</p>}
    </div>
  )
}

/** The price a line takes from Sales Information, or that there is none. */
function PriceNote({ line, price }: { line: Line; price?: SiPrice }) {
  if (!price) return <div className="mt-0.5 text-[11px] text-amber-700">No price in Sales Information yet</div>
  const other = price.unit && line.unit.trim() && line.unit.trim().toUpperCase() !== price.unit
  return (
    <div className="mt-0.5 text-[11px] text-sky-700 dark:text-sky-300">
      {rupiah(price.price)}{price.unit ? ` / ${price.unit}` : ''}{price.discount_pct ? ` · disc. ${fmtQty(price.discount_pct)}%` : ''} · {price.source}{price.date ? ` · ${fmtDate(price.date)}` : ''}{price.every_customer ? ' · every customer' : ''}
      {other && <span className="text-amber-700"> · {line.item_id ? `converted to ${line.unit.trim().toUpperCase()} when saved` : `only in ${price.unit}`}</span>}
    </div>
  )
}

/** New Sales Order, or an existing draft. */
export function SalesOrderFormPage() {
  const { id } = useParams()
  const from = useLocation().state as SalesPrefill | null
  return id ? <EditForm id={Number(id)} /> : <SoForm from={from?.customer ? from : null} />
}

function EditForm({ id }: { id: number }) {
  const { data, isLoading } = useSo(id)
  if (isLoading || !data) return <DetailFallback loading={isLoading} />
  if (data.status !== 'DRAFT') return <p className="mt-10 text-center text-sm text-muted-foreground">{data.number} is no longer a draft.</p>
  return <SoForm key={data.id} so={data} />
}
