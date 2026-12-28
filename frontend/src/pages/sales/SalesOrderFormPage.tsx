import type { FieldTarget } from '@/lib/fieldError'
import { DraftRestored } from '@/components/FormDraftNote'
import { useFormDraft, useKeepDraft } from '@/lib/formDraft'
import { rowField } from '@/lib/fieldError'
import { type CSSProperties, useRef, useState } from 'react'
import { useLocation, useNavigate, useParams } from 'react-router-dom'
import { useQuery, useQueryClient } from '@tanstack/react-query'
import { Loader2, Plus, Save, Send, X } from 'lucide-react'
import { api, apiErrorMessage } from '@/lib/api'
import { invalidTo, toast } from '@/lib/notify'
import { matchesWords } from '@/lib/search'
import { cn } from '@/lib/utils'
import { useAuth } from '@/auth/AuthContext'
import { AddressField, customerAddresses, defaultDelivery, defaultInvoicing, useMasterCustomer } from '@/components/sales/CustomerLocations'
import { useNextNumber } from '@/features/nextNumber'
import { deleteSoFile, downloadSoFile, uploadSoFiles, quotationFor, useCustomers, useSaveSo, useSiPrices, useSo, type Customer, type SalesPrefill, type SiPrice, type SoDetail } from '@/features/salesOrders/api'
import { SoFiles } from '@/components/sales/SoFiles'
import { DeliveryMethodField, type DeliveryMethod } from '@/components/sales/DeliveryMethod'
import { fmtDate, fmtQty } from '@/features/mrp/api'
import { useItemLookup, type ItemLookupResult } from '@/features/inventory/api'
import { CustomerForm } from './CustomersPage'
import { rupiah, typed } from '@/lib/money'
import { BackLink } from '@/components/BackLink'
import { DetailFallback } from '@/components/DetailFallback'
import { PageHeader } from '@/components/PageHeader'
import { Button } from '@/components/ui/button'
import { ActionBar, Cell, Field, FormSection } from '@/components/sales/FormParts'
import { AddTextRow, RowMarks, RowMenu, TextRow } from '@/components/sales/RowActions'
import { DragRow, RowList } from '@/components/sales/RowDrag'
import { ColumnPicker } from '@/components/ColumnPicker'
import { PaymentTermField } from '@/components/sales/PaymentTermField'
import { termOf, usePaymentTerms } from '@/features/salesOrders/paymentTerms'
import { useFormColumns } from '@/components/ColumnVisibility'
import { isHead, NO_FLAGS, flagsOf, groupItems, isCounted, rowNumbers, type RowType, type SalesRow } from '@/lib/salesRows'
import { Input } from '@/components/ui/input'
import { Select } from '@/components/ui/select'
import { Textarea } from '@/components/ui/textarea'

interface Line extends SalesRow { item_id: number | null; code: string | null; description: string; unit: string; baseUnit: string | null; qty: string; note: string; price: string; discount: string; /** picked up from; none = the item's in the Product Master */ warehouse_id?: number | null }
let seq = 0
const emptyLine = (row: RowType = 'ITEM'): Line => ({ ...NO_FLAGS, row, key: `n${++seq}`, item_id: null, code: null, description: '', unit: '', baseUnit: null, qty: '', note: '', price: '', discount: '' })
/** "1.250,5" and "1250.5" both read as the number */
const num = (v: string) => {
  const t = v.trim().replace(/\s/g, '')
  if (/^\d{1,3}(\.\d{3})+(,\d+)?$/.test(t)) return Number(t.replace(/\./g, '').replace(',', '.'))
  return Number(t.replace(',', '.') || 0)
}
const today = () => { const d = new Date(); return `${d.getFullYear()}-${String(d.getMonth() + 1).padStart(2, '0')}-${String(d.getDate()).padStart(2, '0')}` }
/** Units people usually type; any other is fine too. */
const UNITS = ['PCS', 'UNIT', 'SET', 'BOX', 'PACK', 'ROLL', 'LEMBAR', 'RIM', 'BOTOL', 'KALENG', 'METER', 'LITER', 'KG', 'PASANG', 'LUSIN']

interface ItemOptions { data: { unit_id: number; code: string; ratio: number }[]; warehouse_id?: number | null; warehouses?: { id: number; code: string; name: string }[] }
/** what an item of the master can be ordered in, and where it lies */
const useItemOptions = (itemId: number | null) => useQuery({
  queryKey: ['sales-orders', 'units', itemId], enabled: !!itemId, queryFn: async () => (await api.get<ItemOptions>(`/api/sales-orders/items/${itemId}/units`)).data,
})

/** Where the item is picked up from: filled in with its warehouse in the Product Master. */
function WarehouseSelect({ line, no, onChange }: { line: Line; no: string | number | null; onChange: (id: number) => void }) {
  const { data } = useItemOptions(line.item_id)
  const list = data?.warehouses ?? []
  if (!list.length) return <Input disabled aria-label={`Warehouse ${no}`} placeholder="—" /> // no item yet, or a service
  const value = line.warehouse_id ?? data?.warehouse_id ?? ''
  return (
    <Select className="h-9" aria-label={`Warehouse ${no}`} value={value} onChange={(e) => onChange(Number(e.target.value))}>
      {!list.some((w) => w.id === value) && <option value={value}>Select…</option>}
      {list.map((w) => <option key={w.id} value={w.id} title={w.name}>{w.code}</option>)}
    </Select>
  )
}

/** The units an item of the master can be sold in. */
export function UnitSelect({ line, onChange }: { line: Pick<Line, 'item_id' | 'unit' | 'baseUnit' | 'description'>; onChange: (unit: string) => void }) {
  const data = useItemOptions(line.item_id).data?.data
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
      <div className="flex h-9 items-center justify-between gap-2 rounded-md border border-input bg-card pl-3 pr-1 text-sm">
        <div className="min-w-0 truncate font-medium">{value.name}</div>
        <Button type="button" variant="ghost" size="sm" className="h-7 px-2" aria-label="Change customer" onClick={() => onChange(null)}><X className="size-4" /></Button>
      </div>
    )
  }
  const rows = (data ?? []).filter((c) => matchesWords(`${c.name} ${c.code ?? ''} ${c.address ?? ''} ${(c.locations ?? []).map((l) => `${l.name} ${l.address}`).join(' ')}`, q)).slice(0, 30)
  return (
    <div className="relative" onBlur={(e) => { if (!e.currentTarget.contains(e.relatedTarget as Node | null)) setOpen(false) }}>
      <div className="flex gap-2">
        <Input aria-label="Customer" placeholder="Search customer…" value={q} onFocus={() => setOpen(true)} onChange={(e) => { setQ(e.target.value); setOpen(true) }} />
        {hasPermission('master.customer.manage') && <Button type="button" variant="outline" size="sm" className="h-9" onClick={() => setAdding(true)}><Plus className="size-4" /> New</Button>}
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

const addressText = (kind: string) => ({ placeholder: `Choose the ${kind} address`, other: 'Another address (type it)…', back: 'Choose from the list' })
const plain = (v: string | null) => (v ?? '').trim().replace(/\s+/g, ' ').toLowerCase()
/** the price a line gets: by its item, or by the name it was quoted under (the server decides the same way) */
const priceOf = (prices: SiPrice[], l: Line) => prices.find((p) => (l.item_id ? p.item_id === l.item_id : !p.item_id && plain(p.description) === plain(l.description)))

/** what of the form is kept when it is left */
interface SoDraft { customer: Customer | null; h: Record<string, string>; terms: string | null; payment?: string | null; lines: Line[]; method: DeliveryMethod | ''; methodNote: string }

function SoForm({ so, from, onRestart }: { so?: SoDetail; from?: SalesPrefill | null; onRestart: () => void }) {
  const navigate = useNavigate()
  const draft = useFormDraft<SoDraft>(from ? null : so ? `so-${so.id}` : 'so', so?.lines.map((l) => l.id).join() ?? '')
  const kept = draft.saved?.data
  // an order of before keeps the prices it has
  const si = !so || !!so.price_from_si
  const { hasPermission } = useAuth()
  const save = useSaveSo()
  const [customer, setCustomer] = useState<Customer | null>(kept ? kept.customer : so?.customer ?? from?.customer ?? null)
  const nextNumber = useNextNumber('sales-orders', !so)
  const priceList = useSiPrices(si ? customer?.id ?? null : null)
  const prices = priceList.data?.prices ?? []
  const [h, setH] = useState(() => ({ customer_po: so?.customer_po ?? from?.customer_po ?? '', order_date: so?.order_date ?? today(), delivery_date: so?.delivery_date ?? '', delivery_address: so?.delivery_address ?? from?.delivery_address ?? '', billing_address: so?.billing_address ?? from?.billing_address ?? (so ? '' : from?.customer.address ?? ''), contact_person: so?.contact_person ?? from?.contact_person ?? (so ? '' : from?.customer.contact_person ?? ''), notes: so?.notes ?? '', ...kept?.h }))
  const master = useMasterCustomer(customer)
  const payment = usePaymentTerms()
  // the customer's usual payment term, until the user picks another (null = not picked)
  const [typedPayment, setTypedPayment] = useState<string | null>(kept?.payment !== undefined ? kept.payment : kept?.h.payment_terms || so?.payment_terms || from?.payment_terms || (so ? '' : null))
  const paymentTerms = typedPayment ?? termOf(payment.all, master)
  const addresses = customerAddresses(master, 'delivery')
  // the customer's default Terms & Condition, until the user types: null = not typed
  const [typedTerms, setTypedTerms] = useState<string | null>(kept ? kept.terms : so ? so.terms_conditions ?? '' : null)
  const terms = typedTerms ?? from?.terms_conditions ?? master?.terms_conditions ?? ''
  const billing = so ? so.billing_ready !== false : priceList.data?.billingReady !== false
  const pics = [...new Set([master?.contact_person, ...(master?.locations ?? []).map((l) => l.contact_person)].filter((p): p is string => !!p))]
  /** another customer: its address when there is one; with several, the admin says which. One typed by hand stays. */
  const pickCustomer = (c: Customer | null) => {
    const before = addresses.map((a) => a.address)
    // terms that are still the old customer's default do not go along to another one
    if (typedTerms !== null && typedTerms.trim() === (master?.terms_conditions ?? '').trim()) setTypedTerms(null)
    if (typedPayment !== null && typedPayment === termOf(payment.all, master)) setTypedPayment(null)
    setCustomer(c)
    setH((x) => ({ ...x, billing_address: defaultInvoicing(c), contact_person: c?.contact_person ?? '', delivery_address: !x.delivery_address || before.includes(x.delivery_address) ? defaultDelivery(c) : x.delivery_address }))
  }
  // a price already on an older order is kept as it is
  const [lines, setLines] = useState<Line[]>(() => kept ? kept.lines.map((l) => ({ ...l, key: emptyLine().key })) : [...(so?.lines ?? []).map((l) => ({ ...flagsOf(l), row: l.line_type ?? 'ITEM', key: `l${l.id}`, item_id: l.item_id, warehouse_id: l.warehouse_id ?? null, code: l.item_code, description: l.description ?? '', unit: l.unit ?? '', baseUnit: l.base_unit, qty: l.qty ? typed(l.qty) : '', note: l.note ?? '', price: l.price ? typed(l.price) : '', discount: l.discount_pct ? typed(l.discount_pct) : '' })), ...(from?.lines ?? []).map((l) => ({ ...emptyLine(), item_id: l.item_id, code: l.code, description: l.description, unit: l.unit ?? '', baseUnit: l.baseUnit, qty: l.qty, note: l.note ?? '' })), ...(so?.lines.length ? [] : [emptyLine()])])
  const [err, setErr] = useState<string | null>(null)
  // what is still to be filled in cannot be hidden
  const unitless = lines.some((l) => l.row === 'ITEM' && l.description.trim() !== '' && !l.unit.trim())
  const qtyless = lines.some((l) => l.row === 'ITEM' && l.description.trim() !== '' && /^[0.,\s]*$/.test(l.qty))
  const [hidden, toggleCol] = useFormColumns('stockwise:so-form-hidden-columns', { qty: qtyless, unit: unitless })
  const withNote = !hidden.has('note')
  const withQty = !hidden.has('qty')
  const withUnit = !hidden.has('unit')
  const withWarehouse = !hidden.has('warehouse')
  const withPrice = !!si && !hidden.has('price')
  const withSubtotal = !!si && !hidden.has('subtotal')
  // how the goods reach the customer: always asked
  const [method, setMethod] = useState<DeliveryMethod | ''>(kept?.method ?? so?.delivery_method ?? from?.delivery_method ?? '')
  const [methodNote, setMethodNote] = useState(kept?.methodNote ?? so?.delivery_note ?? from?.delivery_note ?? '')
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
  /** the form always has an item row to type in */
  const setRows = (next: (rows: Line[]) => Line[]) => setLines((ls) => { const rows = next(ls); return rows.some((l) => l.row === 'ITEM') ? rows : [...rows, emptyLine()] })
  const filled = lines.filter((l) => l.row === 'ITEM' && (l.description.trim() || l.qty.trim()))
  const numbers = rowNumbers(lines)
  const lineActions = (so ? so.line_actions : priceList.data?.lineActions) === true
  /** at the end, but above the empty item row waiting there */
  const addText = (type: RowType) => setLines((ls) => { const last = ls[ls.length - 1]; const at = last?.row === 'ITEM' && !last.description.trim() && !last.qty.trim() ? ls.length - 1 : ls.length; return [...ls.slice(0, at), emptyLine(type), ...ls.slice(at)] })
  const add = () => { setLines((ls) => [...ls, emptyLine()]); setTimeout(() => { const all = root.current?.querySelectorAll<HTMLInputElement>('[data-name]'); all?.[all.length - 1]?.focus() }, 0) }

  const unpriced = si && customer && priceList.data ? filled.filter((l) => isCounted(l) && l.description.trim() && !priceOf(prices, l)).length : 0
  // shown while typing; an item ordered in another unit than its price is converted by the server when saved
  const known = filled.filter(isCounted).map((l) => ({ l, p: priceOf(prices, l) })).filter((x) => x.p)
  const sameUnits = known.every(({ l, p }) => !p!.unit || !l.unit.trim() || l.unit.trim().toUpperCase() === p!.unit)
  const worth = (l: Line, p: SiPrice) => Math.round(num(l.qty) * p.price * (100 - p.discount_pct)) / 100
  const subtotal = known.reduce((sum, { l, p }) => sum + worth(l, p!), 0)
  /** what a line comes to; null without a price, or in another unit than its price */
  const [sending, setSending] = useState(false)
  const busy = save.isPending || sending
  const amount = (l: Line) => {
    const p = si && customer && l.description.trim() ? priceOf(prices, l) : undefined
    return p && num(l.qty) > 0 && (!p.unit || !l.unit.trim() || l.unit.trim().toUpperCase() === p.unit) ? worth(l, p) : null
  }

  const problem = (): [string, FieldTarget] | null => {
    if (!customer) return ['Select the customer.', 'Customer']
    if (filled.length === 0) return ['Fill in at least one item.', root.current?.querySelector<HTMLElement>('[data-name]')]
    if (!method) return ['Choose how the goods reach the customer (delivered by us, picked up, or parcel).', 'delivery-method']
    if (si && method !== 'PICKUP' && !h.delivery_address.trim()) return ['Choose the delivery address of the customer.', 'so-addr']
    const untitled = lines.find((l) => l.row !== 'ITEM' && !l.description.trim())
    if (untitled) return [untitled.row === 'NOTE' ? 'Fill in the note, or delete the row.' : `Fill in the ${untitled.row === 'SECT' ? 'section' : 'subsection'} title, or delete the row.`, rowField(untitled.key)]
    const loose = filled.findIndex((l) => !l.item_id)
    if (loose >= 0) return [`Item ${loose + 1}${filled[loose].description.trim() ? ` (${filled[loose].description.trim()})` : ''}: pick it from the Product Master.`, rowField(filled[loose].key)]
    const bad = filled.findIndex((l) => !(num(l.qty) > 0))
    if (bad >= 0) return [`Item ${bad + 1}: fill in the quantity (more than 0).`, rowField(filled[bad].key, 'Quantity')]
    return null
  }
  const payload = () => ({
      id: so?.id,
      data: {
        customer_id: customer!.id, customer_po: h.customer_po.trim() || null, order_date: h.order_date, delivery_date: h.delivery_date || null, delivery_address: h.delivery_address.trim() || null, billing_address: h.billing_address.trim() || null, contact_person: h.contact_person.trim() || null, terms_conditions: terms.trim() || null,
        payment_terms: paymentTerms.trim() || null, ppn_rate: so?.ppn_rate ?? 11, notes: h.notes.trim() || null,
        delivery_method: method as DeliveryMethod, delivery_note: method === 'DELIVERY' ? null : methodNote.trim() || null,
        lines: lines.filter((l) => l.row !== 'ITEM' || filled.includes(l)).map((l) => ({ ...flagsOf(l), line_type: l.row, item_id: l.item_id, warehouse_id: l.warehouse_id ?? null, description: l.description.trim(), qty: String(num(l.qty)), unit: l.unit.trim() || null, price: String(num(l.price)), discount_pct: String(num(l.discount)), note: l.note.trim() || null })),
      },
  })
  useKeepDraft<SoDraft>(draft, { customer, h, terms: typedTerms, payment: typedPayment, lines, method, methodNote }, {
    title: [customer?.name, filled.length && `${filled.length} items`].filter(Boolean).join(' · '),
    worth: !!customer || filled.length > 0,
    // complete enough: a real draft in the list, like Odoo; else it stays here to be finished
    onLeave: !save.isPending && !problem() ? async () => {
      const d = await save.mutateAsync(payload())
      if (!so && pending.length) await uploadSoFiles(d.id, pending).catch((e) => toast.error(`Documents not uploaded: ${apiErrorMessage(e)}`))
      toast.success(`${d.number} saved as draft.`)
    } : undefined,
  })
  /** saves the draft; then sends it to approval, or starts the quotation for its items without a price */
  const submit = (then?: 'approval' | 'quote') => {
    const shown = nextNumber
    setErr(null)
    const wrong = problem()
    if (wrong) return invalidTo(setErr, ...wrong)
    if (then === 'approval' && unpriced > 0) return setErr(`${unpriced} item(s) without a price in Sales Information: make the quotation first, or save it as a draft.`)
    draft.clear()
    save.mutate(payload(), {
      onSuccess: async (d) => {
        if (then !== 'approval') toast.success(so ? 'Sales Order saved.' : `${d.number} created.${shown && shown !== d.number ? ` ${shown} was just taken by another order.` : ''}`)
        // the documents picked go up with the new order; a failure is said, the order stays
        if (!so && pending.length) {
          try { await uploadSoFiles(d.id, pending) } catch (e) { toast.error(`Documents not uploaded: ${apiErrorMessage(e)}`) }
        }
        if (then === 'approval') {
          setSending(true)
          try {
            await api.post(`/api/sales-orders/${d.id}/submit`, { note: null })
            toast.success(`${d.number} sent to approval.`)
          } catch (e) {
            toast.error(`${d.number} is saved as a draft, but was not sent to approval: ${apiErrorMessage(e)}`)
          } finally {
            setSending(false)
          }
          for (const k of ['sales-orders', 'item-requests', 'approvals']) void qc.invalidateQueries({ queryKey: [k] })
        }
        navigate(`/sales-orders/${d.id}`, { replace: true })
        const ask = then === 'quote' ? quotationFor(d) : null
        if (ask?.lines.length) navigate('/sales-quotations/new', { state: ask })
      },
      onError: (e) => { draft.resume(); setErr(apiErrorMessage(e)) },
    })
  }

  return (
    <div className="space-y-4">
      <BackLink to={so ? `/sales-orders/${so.id}` : '/sales-orders'} label={so ? so.number : 'Sales Orders'} />
      <PageHeader title={so ? `Edit ${so.number}` : 'New Sales Order'} />
      {si && priceList.data?.ready === false && <p className="rounded-md border border-amber-300 bg-amber-50 px-3 py-2 text-sm dark:bg-amber-950/30">Sales Orders cannot be made here until the database migration has run.</p>}
      <DraftRestored draft={draft} onRestart={onRestart} />
      <section className="grid min-w-0 gap-x-4 gap-y-4 rounded-lg border bg-card p-4 sm:grid-cols-2 lg:grid-cols-4">
          <Field label="Customer *" wide><CustomerPicker value={customer} onChange={pickCustomer} /></Field>
          <Field label="SO no."><div className="flex h-9 items-center truncate rounded-md border bg-muted/40 px-3 text-sm">{so?.number ?? nextNumber ?? '…'}</div></Field>
          <Field label="Payment terms" htmlFor="so-terms"><PaymentTermField id="so-terms" value={paymentTerms} onChange={setTypedPayment} /></Field>
        <Field wide label="Invoicing address" htmlFor="so-bill">
          {customer && billing
            ? <AddressField key={customer.id} id="so-bill" addresses={customerAddresses(master, 'invoicing')} value={h.billing_address} onChange={(a) => setH((x) => ({ ...x, billing_address: a }))} text={addressText('invoicing')} />
            : <Input id="so-bill" disabled placeholder={customer ? 'Available after the database migration' : 'Select the customer first'} />}
        </Field>
        <Field wide label={`Delivery address${si && method !== 'PICKUP' ? ' *' : ''}`} htmlFor="so-addr">
          {customer
            ? <AddressField key={customer.id} id="so-addr" addresses={addresses} value={h.delivery_address} onChange={(a) => setH((x) => ({ ...x, delivery_address: a }))} text={addressText('delivery')} />
            : <Input id="so-addr" disabled placeholder="Select the customer first" />}
        </Field>
        {customer && addresses.length === 0 && <p className="text-xs text-muted-foreground sm:col-span-2 lg:col-span-4">This customer has no address in the master yet: type it here, or add it in Master Data › Customers.</p>}
        <Field wide label="Delivery method *" htmlFor="delivery-method"><DeliveryMethodField value={method} note={methodNote} onChange={setMethod} onNote={setMethodNote} /></Field>
          <Field label="Delivery date" htmlFor="so-del"><Input id="so-del" type="date" min={h.order_date} value={h.delivery_date} onChange={set('delivery_date')} /></Field>
          <Field label="Order date *" htmlFor="so-date"><Input id="so-date" type="date" value={h.order_date} onChange={set('order_date')} /></Field>
          <Field wide label="PIC (requested by)" htmlFor="so-pic">
            <Input id="so-pic" list="so-pics" maxLength={150} disabled={!customer || !billing} placeholder={customer ? 'Who asked for it at the customer' : 'Select the customer first'} value={h.contact_person} onChange={set('contact_person')} />
            <datalist id="so-pics">{pics.map((p) => <option key={p} value={p} />)}</datalist></Field>
          <Field wide label="Customer PO no." htmlFor="so-po"><Input id="so-po" maxLength={60} value={h.customer_po} onChange={set('customer_po')} /></Field>
      </section>

      <div ref={root} style={{ '--cols': `1.5rem minmax(0,1fr) ${withNote ? 'minmax(6rem,0.45fr) ' : ''}${withQty ? '6.5rem ' : ''}${withUnit ? '7.5rem ' : ''}${withWarehouse ? '8.5rem ' : ''}${withPrice ? '8.5rem ' : ''}${withSubtotal ? '8.5rem ' : ''}2.25rem` } as CSSProperties}>
        <FormSection title="Items" hint={`${filled.length} items · prices come from Sales Information`} flush>
          <datalist id="so-units">{UNITS.map((u) => <option key={u} value={u} />)}</datalist>
          <div className="hidden lg:grid-cols-[var(--cols)] gap-2 border-b py-2 pl-6 pr-4 text-xs font-medium text-muted-foreground lg:grid">
            <span>#</span><span>Item *</span>{withNote && <span>Note</span>}{withQty && <span className="text-right">Quantity *</span>}{withUnit && <span>Unit</span>}{withWarehouse && <span>Warehouse</span>}{withPrice && <span className="text-right">Price</span>}{withSubtotal && <span className="text-right">Subtotal</span>}
            <ColumnPicker className="-my-1.5 justify-self-end" hidden={hidden} onToggle={toggleCol} columns={[{ key: 'item', label: 'Item', locked: true }, { key: 'note', label: 'Note' }, { key: 'qty', label: 'Quantity', locked: qtyless }, { key: 'unit', label: 'Unit', locked: unitless }, { key: 'warehouse', label: 'Warehouse' }, ...(si ? [{ key: 'price', label: 'Price' }, { key: 'subtotal', label: 'Subtotal' }] : [])]} />
          </div>
          <RowList rows={lines} onRows={setRows} label="Drag row">
            {lines.map((l, i) => {
              const menu = <RowMenu rows={lines} row={l} no={numbers[i]} name={l.description.trim()} onRows={setRows} blank={emptyLine} ready={lineActions} />
              return l.row !== 'ITEM' ? (
              <TextRow key={l.key} row={l} value={l.description} onChange={(description) => change(l.key, { description })} menu={menu}
                total={isHead(l.row) && withSubtotal ? groupItems(lines, l.key).filter(isCounted).reduce((sum, x) => sum + (amount(x) ?? 0), 0) : null} />
            ) : (
              <DragRow key={l.key} row={l} className="grid grid-cols-2 gap-2 py-3 pl-6 pr-4 lg:grid-cols-[var(--cols)] lg:items-start">
                <span className="hidden pt-2 text-sm tabular-nums text-muted-foreground lg:block">{numbers[i]}</span>
                <div className="col-span-2 min-w-0 pr-10 lg:col-span-1 lg:pr-0">
                  <NameInput line={l} prices={prices} onType={(v) => change(l.key, { description: v, ...(l.item_id ? { item_id: null, code: null, baseUnit: null, warehouse_id: null } : {}) })}
                    onPick={(it) => change(l.key, { item_id: it.id, code: it.code, description: it.description, unit: prices.find((p) => p.item_id === it.id)?.unit ?? it.unit ?? l.unit, baseUnit: it.unit })}
                    onPrice={(p) => change(l.key, { item_id: p.item_id, code: p.item_code, description: p.description ?? '', unit: p.unit ?? l.unit, baseUnit: p.unit })} />
                  {si && customer && priceList.data && l.description.trim() && <PriceNote line={l} price={priceOf(prices, l)} />}
                  <RowMarks row={l} onSelect={(selected) => change(l.key, { selected })} onClear={(off) => change(l.key, off)} />
                </div>
                {withNote && <Cell label="Note" className="col-span-2 lg:col-span-1"><Input aria-label={`Notes ${numbers[i]}`} maxLength={255} value={l.note} onChange={(e) => change(l.key, { note: e.target.value })} /></Cell>}
                {withQty && <Cell label="Quantity"><Input className="text-right tabular-nums" inputMode="decimal" aria-label={`Quantity ${numbers[i]}`} placeholder="0" value={l.qty} onChange={(e) => change(l.key, { qty: e.target.value })} /></Cell>}
                {withUnit && <Cell label="Unit">{l.item_id ? <UnitSelect line={l} onChange={(unit) => change(l.key, { unit })} />
                  : <Input list="so-units" aria-label={`Unit ${numbers[i]}`} placeholder="PCS" maxLength={20} value={l.unit} onChange={(e) => change(l.key, { unit: e.target.value })} />}</Cell>}
                {withWarehouse && <Cell label="Warehouse" className="col-span-2 lg:col-span-1"><WarehouseSelect line={l} no={numbers[i]} onChange={(warehouse_id) => change(l.key, { warehouse_id })} /></Cell>}
                {withPrice && <PriceCell line={l} price={customer && l.description.trim() ? priceOf(prices, l) : undefined} />}
                {withSubtotal && <div className="col-span-2 flex items-center justify-between pt-1 text-sm tabular-nums lg:col-span-1 lg:block lg:pt-2 lg:text-right"><span className="text-xs text-muted-foreground lg:hidden">Subtotal</span><span className={cn('font-medium', !isCounted(l) && 'font-normal text-muted-foreground')}>{amount(l) == null ? '—' : rupiah(amount(l))}</span></div>}
                <div className="absolute right-2 top-2 lg:static">{menu}</div>
              </DragRow>
            )})}
          </RowList>
          <div className="flex flex-wrap items-center justify-between gap-3 border-t px-4 py-3 text-sm">
            <div className="flex flex-wrap items-center gap-1"><Button type="button" variant="outline" size="sm" onClick={add}><Plus className="size-4" /> Add item</Button>{lineActions && <AddTextRow onAdd={addText} />}</div>
            {si && customer && unpriced > 0 && <div className="flex flex-wrap items-center gap-2"><span className="text-amber-700 dark:text-amber-400">{unpriced} item(s) without a price in Sales Information: a quotation is needed first.</span>
              {hasPermission('sq.create') && <Button type="button" size="sm" variant="outline" disabled={save.isPending} onClick={() => submit('quote')}>Save draft &amp; create quotation</Button>}</div>}
          </div>
          <div className="grid gap-x-4 gap-y-3 border-t p-4 sm:grid-cols-2">
        {billing && <Field label="Terms & Condition" htmlFor="so-tc" wide><Textarea id="so-tc" rows={4} maxLength={5000} placeholder="Filled in from the customer's default; can be changed here" value={terms} onChange={(e) => setTypedTerms(e.target.value)} /></Field>}
        <Field label="Notes" htmlFor="so-notes" wide={!filesReady}><Textarea id="so-notes" rows={3} maxLength={2000} value={h.notes} onChange={set('notes')} /></Field>
        {filesReady && (
          <Field label="Documents">
            <SoFiles saved={so?.attachments ?? []} pending={pending} busy={uploading} onPick={pick}
              onOpen={so ? (id) => { const f = so.attachments?.find((x) => x.id === id); if (f) void downloadSoFile(so.id, f) } : undefined}
              onRemoveSaved={so ? async (id) => { try { qc.setQueryData(['sales-orders', so.id], await deleteSoFile(so.id, id)) } catch (e) { toast.error(apiErrorMessage(e)) } } : undefined}
              onRemovePending={(i) => setPending((p) => p.filter((_, j) => j !== i))} />
            <p className="text-xs text-muted-foreground">PDF, image, Word or Excel, up to 10 MB each.</p>
          </Field>
        )}
          </div>
        </FormSection>
      </div>

      <ActionBar error={err} summary={known.length === 0 ? <span className="text-muted-foreground">{filled.length} items</span>
        : sameUnits ? <><span className="text-muted-foreground">Total before PPN </span><span className="font-semibold tabular-nums">{rupiah(subtotal)}</span></>
          : <span className="text-muted-foreground">Totals are calculated when saved</span>}>
        <Button type="button" variant="outline" disabled={busy} onClick={() => submit()}><Save className="size-4" /> Save draft</Button>
        <Button type="button" disabled={busy} onClick={() => submit('approval')}>{busy ? <Loader2 className="size-4 animate-spin" /> : <Send className="size-4" />} Save &amp; send to approval</Button>
      </ActionBar>
    </div>
  )
}

/** The price a line takes from Sales Information, or that there is none. */
const otherUnit = (line: Line, price: SiPrice) => !!price.unit && !!line.unit.trim() && line.unit.trim().toUpperCase() !== price.unit

/** The price of Sales Information (never typed), per its own unit when the line has another one. */
function PriceCell({ line, price }: { line: Line; price?: SiPrice }) {
  return (
    <div className="col-span-2 flex items-center justify-between pt-1 text-sm tabular-nums lg:col-span-1 lg:block lg:pt-2 lg:text-right"><span className="text-xs text-muted-foreground lg:hidden">Price</span>
      <span>{price ? rupiah(price.price) : '—'}{price && (otherUnit(line, price) || !!price.discount_pct) && <span className="block text-[11px] text-muted-foreground">{[otherUnit(line, price) && `/ ${price.unit}`, price.discount_pct && `disc. ${fmtQty(price.discount_pct)}%`].filter(Boolean).join(' · ')}</span>}</span></div>
  )
}

/** Where the price comes from. */
function PriceNote({ line, price }: { line: Line; price?: SiPrice }) {
  if (!price) return <div className="mt-0.5 text-[11px] text-amber-700">No price in Sales Information yet</div>
  const other = otherUnit(line, price)
  return (
    <div className="mt-0.5 text-[11px] text-sky-700 dark:text-sky-300">
      {price.source}{price.date ? ` · ${fmtDate(price.date)}` : ''}{price.every_customer ? ' · every customer' : ''}
      {other && <span className="text-amber-700"> · {line.item_id ? `converted to ${line.unit.trim().toUpperCase()} when saved` : `only in ${price.unit}`}</span>}
    </div>
  )
}

/** New Sales Order, or an existing draft. */
export function SalesOrderFormPage() {
  const { id } = useParams()
  const from = useLocation().state as SalesPrefill | null
  const [round, setRound] = useState(0)
  const restart = () => setRound((r) => r + 1)
  return id ? <EditForm key={round} id={Number(id)} onRestart={restart} /> : <SoForm key={round} from={from?.customer ? from : null} onRestart={restart} />
}

function EditForm({ id, onRestart }: { id: number; onRestart: () => void }) {
  const { data, isLoading } = useSo(id)
  if (isLoading || !data) return <DetailFallback loading={isLoading} />
  if (data.status !== 'DRAFT') return <p className="mt-10 text-center text-sm text-muted-foreground">{data.number} is no longer a draft.</p>
  return <SoForm key={data.id} so={data} onRestart={onRestart} />
}
