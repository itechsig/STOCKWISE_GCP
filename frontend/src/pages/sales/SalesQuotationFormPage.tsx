import type { FieldTarget } from '@/lib/fieldError'
import { DraftRestored } from '@/components/FormDraftNote'
import { useFormDraft, useKeepDraft } from '@/lib/formDraft'
import { rowField } from '@/lib/fieldError'
import { type CSSProperties, useRef, useState } from 'react'
import { useLocation, useNavigate, useParams } from 'react-router-dom'
import { Info, ListPlus, Loader2, Paperclip, RotateCcw, Save, Send, X } from 'lucide-react'
import { api, apiErrorMessage } from '@/lib/api'
import { useQueryClient } from '@tanstack/react-query'
import { invalidTo, toast } from '@/lib/notify'
import { useAuth } from '@/auth/AuthContext'
import { offeredRates, usePpnRates } from '@/features/ppn/api'
import { useNextNumber } from '@/features/nextNumber'
import type { Customer, SalesPrefill } from '@/features/salesOrders/api'
import { uploadSqFiles, useSaveSq, useSiReference, useSq, useSqFormOptions, useSqLastPrices, type SiRow, type SqDetail, type SqLastPrice } from '@/features/salesQuotations/api'
import { AddressField, defaultDelivery, customerAddresses, defaultInvoicing, useMasterCustomer } from '@/components/sales/CustomerLocations'
import { useItemLookup, type ItemLookupResult } from '@/features/inventory/api'
import { CustomerPicker, UnitSelect } from './SalesOrderFormPage'
import { money, rupiah, typed } from '@/lib/money'
import { fmtDate } from '@/features/mrp/api'
import { BackLink } from '@/components/BackLink'
import { DetailFallback } from '@/components/DetailFallback'
import { PageHeader } from '@/components/PageHeader'
import { Button } from '@/components/ui/button'
import { Card } from '@/components/ui/card'
import { ActionBar, Cell, Field, FormSection } from '@/components/sales/FormParts'
import { AddTextRow, RowMarks, RowMenu, TextRow } from '@/components/sales/RowActions'
import { DragRow, RowList } from '@/components/sales/RowDrag'
import { ColumnPicker } from '@/components/ColumnPicker'
import { PaymentTermField } from '@/components/sales/PaymentTermField'
import { termOf, usePaymentTerms } from '@/features/salesOrders/paymentTerms'
import { useFormColumns } from '@/components/ColumnVisibility'
import { isHead, rowType, NO_FLAGS, flagsOf, groupItems, isCounted, rowNumbers, type RowType, type SalesRow } from '@/lib/salesRows'
import { Input } from '@/components/ui/input'
import { Select } from '@/components/ui/select'
import { Textarea } from '@/components/ui/textarea'
import { cn } from '@/lib/utils'

interface Line extends SalesRow {
  type: 'ITEM' | 'FREE' | 'TEXT'; item_id: number | null; code: string | null; description: string; unit: string; baseUnit: string | null
  qty: string; price: string; discount: string; note: string
  /** price and discount came from the last quotation to this delivery address: they follow the address and the unit until typed over */
  auto?: boolean
}
let seq = 0
/** "1.250,5" and "1250.5" both read as the number */
const num = (v: string) => {
  const t = v.trim().replace(/\s/g, '')
  if (/^\d{1,3}(\.\d{3})+(,\d+)?$/.test(t)) return Number(t.replace(/\./g, '').replace(',', '.'))
  return Number(t.replace(',', '.') || 0)
}
/** what was typed, as money once the field is left; not a number stays as typed */
const blankRow = (row: RowType): Line => ({ ...NO_FLAGS, key: `n${++seq}`, row, type: 'ITEM', item_id: null, code: null, description: '', unit: '', baseUnit: null, qty: row === 'ITEM' ? '1' : '', price: '', discount: '', note: '' })
/** an added row nothing was filled in on: left out when saving */
const untouched = (l: Line) => l.row === 'ITEM' && !l.item_id && !l.description.trim() && ['', '1'].includes(l.qty.trim()) && !l.price.trim()
const typedMoney = (v: string) => (v.trim() && Number.isFinite(num(v)) ? money(num(v)) : v)
const ymd = (d: Date) => `${d.getFullYear()}-${String(d.getMonth() + 1).padStart(2, '0')}-${String(d.getDate()).padStart(2, '0')}`
const inDays = (n: number) => { const d = new Date(); d.setDate(d.getDate() + n); return ymd(d) }
const lineTotal = (l: Pick<Line, 'qty' | 'price' | 'discount'>) => Math.round(num(l.qty) * num(l.price) * (1 - Math.min(Math.max(num(l.discount), 0), 100) / 100) * 100) / 100

/**
 * The name of the line: always an item of the Product Master (decided 2026-12-21). What is typed only searches the
 * items (goods, services and liquid alike, by code, name or alias); picking one binds the line to that item.
 */
function ItemSearch({ value, onType, onPick }: { value: string; onType: (text: string) => void; onPick: (it: ItemLookupResult) => void }) {
  const [open, setOpen] = useState(false)
  const lookup = useItemLookup(open ? value : '')
  const found = (lookup.data ?? []).slice(0, 10)
  return (
    <div className="relative" onBlur={(e) => { if (!e.currentTarget.contains(e.relatedTarget as Node | null)) setOpen(false) }}>
      <Input aria-label="Nama Produk" placeholder="Cari di Master Produk: kode, nama, alias…" maxLength={400} value={value}
        onFocus={() => setOpen(true)} onChange={(e) => { onType(e.target.value); setOpen(true) }} onKeyDown={(e) => { if (e.key === 'Enter' || e.key === 'Escape') setOpen(false) }} />
      {open && value.trim().length >= 2 && !lookup.isFetching && found.length === 0 && (
        <div className="absolute z-20 mt-1 w-full min-w-[20rem] rounded-md border bg-card px-3 py-2 text-xs text-muted-foreground shadow-md">Tidak ada di Master Produk. Coba kata lain, atau minta item ini ditambahkan ke master dulu.</div>
      )}
      {open && value.trim().length >= 2 && found.length > 0 && (
        <ul className="absolute z-20 mt-1 max-h-64 w-full min-w-[20rem] overflow-auto rounded-md border bg-card text-sm shadow-md">
          <li className="px-3 py-1.5 text-[11px] text-muted-foreground">Pilih dari Master Produk</li>
          {found.map((it) => (
            <li key={it.id}><button type="button" className="block w-full px-3 py-2 text-left hover:bg-muted" onClick={() => { onPick(it); setOpen(false) }}>
              <span className="text-[13px] text-muted-foreground">{it.code}</span> {it.description}{it.unit && <span className="text-xs text-muted-foreground"> · {it.unit}</span>}</button></li>
          ))}
        </ul>
      )}
    </div>
  )
}

/** Sales Information found for this customer and item: a hint the user may copy, nothing more. */
function SiHint({ rows, line, onUse }: { rows: SiRow[]; line: Pick<Line, 'item_id'>; onUse: (price: number, unit: string | null) => void }) {
  const hit = rows.find((r) => r.kind === 'PRICE' && r.item_id === line.item_id && r.price != null)
  if (!hit) return null
  return (
    <div className="mt-0.5 flex flex-wrap items-center gap-1 text-[11px] text-sky-700 dark:text-sky-300">
      <Info className="size-3" /> SI: {rupiah(hit.price)}{hit.unit ? ` / ${hit.unit}` : ''} · {hit.title}{hit.customer_name ? '' : ' (semua customer)'}
      <button type="button" className="underline" onClick={() => onUse(hit.price!, hit.unit)}>pakai</button>
    </div>
  )
}

/** Where the price came from: the last quotation to the same delivery address. In another unit it is offered, not filled in. */
function LastPrice({ hit, line, onUse }: { hit: SqLastPrice; line: Pick<Line, 'unit' | 'price'>; onUse: () => void }) {
  const same = sameUnit(hit.unit, line.unit) && num(line.price) === hit.price
  return (
    <div className="mt-0.5 flex flex-wrap items-center gap-1 text-[11px] text-sky-700 dark:text-sky-300">
      <Info className="size-3" /> Harga terakhir{same ? '' : `: ${rupiah(hit.price)}${hit.unit ? ` / ${hit.unit}` : ''}`} · {hit.label} · {fmtDate(hit.date)}
      {!same && <button type="button" className="underline" onClick={onUse}>pakai</button>}
    </div>
  )
}
const sameUnit = (a: string | null, b: string | null) => (a ?? '').trim().toUpperCase() === (b ?? '').trim().toUpperCase()
const sameAddress = (a: string | null, b: string | null) => (a ?? '').trim().replace(/\s+/g, ' ').toLowerCase() === (b ?? '').trim().replace(/\s+/g, ' ').toLowerCase()

/** A read-only field the system fills in */
function Fixed({ label, value }: { label: string; value: string }) {
  return <Field label={label}><div className="flex h-9 items-center truncate rounded-md border bg-muted/40 px-3 text-sm">{value}</div></Field>
}

type Draft = Omit<Line, keyof SalesRow>
/** a line being typed: what is typed searches the Product Master; it is added once an item is picked */
const blankDraft = (keep?: Partial<Draft>): Draft => ({
  type: 'ITEM', item_id: null, code: null, description: '', unit: '', baseUnit: null,
  qty: '1', price: '', discount: '', note: '', ...keep,
})

/** what of the form is kept when it is left */
interface SqDraft { customer: Customer | null; h: Record<string, string>; termsTouched: boolean; payment?: string | null; sendTo: { email: string | null; whatsapp: string | null }; lines: Line[]; draft: Draft }

function SqForm({ sq, from, onReset }: { sq?: SqDetail; /** the items of a Sales Order that have no price yet */ from?: SalesPrefill | null; onReset: () => void }) {
  const navigate = useNavigate()
  const save = useSaveSq()
  const qc = useQueryClient()
  const { hasPermission } = useAuth()
  const stored = useFormDraft<SqDraft>(from && !sq ? null : sq ? `sq-${sq.id}` : 'sq', sq?.lines.map((l) => l.id).join() ?? '')
  const old = stored.saved?.data
  const [customer, setCustomer] = useState<Customer | null>(old ? old.customer : sq?.customer ?? from?.customer ?? null)
  const opts = useSqFormOptions(customer?.id ?? null)
  const nextNumber = useNextNumber('sales-quotations', !sq)
  const ppnRates = usePpnRates()
  const [h, setH] = useState(() => ({
    quotation_date: sq?.quotation_date ?? ymd(new Date()), valid_until: sq?.valid_until ?? inDays(14),
    contact_person: sq?.contact_person ?? from?.contact_person ?? from?.customer.contact_person ?? '', billing_address: sq?.billing_address ?? from?.billing_address ?? from?.customer.address ?? '', delivery_address: sq?.delivery_address ?? from?.delivery_address ?? '',
    terms_conditions: sq?.terms_conditions ?? '', rfq_reference: sq?.rfq_reference ?? '',
    notes: sq?.notes ?? '', ppn_rate: sq ? String(sq.ppn_rate) : '', ...old?.h,
  }))
  const master = useMasterCustomer(customer)
  const payment = usePaymentTerms()
  // the customer's usual payment term, until the user picks another (null = not picked)
  const [typedPayment, setTypedPayment] = useState<string | null>(old?.payment !== undefined ? old.payment : (sq ? sq.payment_terms ?? '' : null))
  const paymentTerms = typedPayment ?? termOf(payment.all, master)
  const addresses = customerAddresses(master, 'delivery')
  // the customer's default (Master Customer), else the last terms used, while the user has not typed any
  const [termsTouched, setTermsTouched] = useState(old ? old.termsTouched : !!sq)
  const terms = termsTouched ? h.terms_conditions : (master?.terms_conditions || opts.data?.last_terms || '')
  /** another customer: billed at its invoicing address, shipped to its delivery address; with several the user says which */
  const pickCustomer = (c: Customer | null) => {
    // terms that are still the old customer's default do not go along to another one
    if (termsTouched && h.terms_conditions.trim() === (master?.terms_conditions ?? '').trim()) setTermsTouched(false)
    if (typedPayment !== null && typedPayment === termOf(payment.all, master)) setTypedPayment(null)
    setCustomer(c)
    setSendTo({ email: null, whatsapp: null })
    setH((x) => ({ ...x, billing_address: defaultInvoicing(c), delivery_address: defaultDelivery(c), contact_person: c?.contact_person ?? '' }))
  }
  // where it is sent once approved: what this customer used last (or Master Customer), until the user types another
  const [sendTo, setSendTo] = useState<{ email: string | null; whatsapp: string | null }>(old?.sendTo ?? { email: sq ? sq.customer_email ?? '' : null, whatsapp: sq ? sq.customer_whatsapp ?? '' : null })
  const known = customer && !opts.isPlaceholderData ? opts.data?.send_to : undefined
  const email = sendTo.email ?? known?.email ?? ''
  const whatsapp = sendTo.whatsapp ?? known?.whatsapp ?? ''
  const [lines, setLines] = useState<Line[]>(() => (old ? old.lines.map((l) => ({ ...l, key: `n${++seq}` })) : from && !sq ? from.lines.map((l): Line => ({
    ...NO_FLAGS, row: 'ITEM', key: `n${++seq}`, type: l.item_id ? 'ITEM' : 'FREE', item_id: l.item_id, code: l.code, description: l.description, unit: l.unit ?? '', baseUnit: l.baseUnit,
    qty: l.qty, price: '', discount: '', note: l.note ?? '',
  })) : (sq?.lines ?? []).map((l): Line => ({
    ...flagsOf(l), row: rowType(l),
    key: `l${l.id}`, type: l.line_type === 'FREE' || l.line_type === 'TEXT' ? l.line_type : 'ITEM', item_id: l.item_id, code: l.item_code, description: l.description ?? '', unit: l.unit ?? '', baseUnit: l.base_unit,
    qty: typed(l.qty), price: money(l.price), discount: l.discount_pct ? typed(l.discount_pct) : '', note: l.note ?? '',
  }))))
  // a discount already typed always shows: it changes the money
  const discounted = lines.some((l) => l.discount.trim() !== '' && l.discount.trim() !== '0')
  // what is still to be filled in cannot be hidden
  const unitless = lines.some((l) => l.row === 'ITEM' && !l.unit.trim())
  const empty = (v: string) => /^[0.,\s]*$/.test(v)
  const qtyless = lines.some((l) => l.row === 'ITEM' && empty(l.qty))
  const priceless = lines.some((l) => l.row === 'ITEM' && empty(l.price))
  const [hidden, toggleCol] = useFormColumns('stockwise:sq-form-hidden-columns', { qty: qtyless, unit: unitless, price: priceless, discount: discounted })
  const withNote = !hidden.has('note')
  const withQty = !hidden.has('qty')
  const withUnit = !hidden.has('unit')
  const withPrice = !hidden.has('price')
  const withDiscount = !hidden.has('discount')
  const withSubtotal = !hidden.has('subtotal')
  const [draft, setDraft] = useState<Draft>(() => old?.draft ?? blankDraft())
  const [files, setFiles] = useState<File[]>([])
  /** the lines whose note is being filled in; a line that has one shows it anyway */
  const fileInput = useRef<HTMLInputElement>(null)
  const [err, setErr] = useState<string | null>(null)
  const si = useSiReference(customer?.id ?? null, [...lines, draft].flatMap((l) => (l.item_id ? [l.item_id] : [])), hasPermission('si.view'))
  const set = (k: keyof typeof h) => (e: React.ChangeEvent<HTMLInputElement | HTMLTextAreaElement | HTMLSelectElement>) => setH((x) => ({ ...x, [k]: e.target.value }))
  const change = (key: string, patch: Partial<Line>) => setLines((ls) => ls.map((l) => (l.key === key ? { ...l, ...patch } : l)))
  const subtotal = lines.filter(isCounted).reduce((s, l) => s + lineTotal(l), 0)
  const numbers = rowNumbers(lines)
  const items = lines.filter((l) => l.row === 'ITEM' && !untouched(l))
  const lineActions = (opts.data?.line_actions ?? sq?.line_actions) === true
  const rate = h.ppn_rate === '' ? ppnRates.usual : Number(h.ppn_rate) // not chosen: the default of Master PPN
  const ppn = Math.round(subtotal * rate) / 100
  const siTerms = (si.data ?? []).filter((r) => r.kind !== 'PRICE')
  const formReady = opts.data?.form_ready ?? sq?.form_ready ?? true

  // the last price quoted to this customer at this delivery address, per item
  const lastPrices = useSqLastPrices(customer?.id ?? null, sq?.id)
  const lastFor = (itemId: number | null) => (itemId ? lastPrices.data?.find((p) => p.item_id === itemId && sameAddress(p.delivery_address, h.delivery_address)) : undefined)
  const fromLast = (hit: SqLastPrice) => ({ price: money(hit.price), discount: hit.discount_pct ? typed(hit.discount_pct) : '' })
  /** the unit, price and discount an item starts with: as on another line of it, else as last quoted to this address; what was typed stays */
  const startOf = (it: ItemLookupResult, l: Pick<Line, 'price' | 'discount'>): Partial<Line> => {
    const unit = it.unit ?? 'LOT' // a service has no unit in the master
    if (l.price.trim()) return { unit }
    const other = lines.find((x) => x.item_id === it.id && x.price.trim())
    if (other) return { unit: other.unit, price: other.price, discount: other.discount, auto: other.auto }
    const hit = lastFor(it.id)
    return hit ? { unit: hit.unit ?? unit, ...fromLast(hit), auto: true } : { unit, auto: true }
  }
  /** a line whose price nobody typed, priced again for its unit and the address chosen now */
  const reprice = <T extends Pick<Line, 'item_id' | 'unit' | 'price' | 'discount' | 'auto'>>(l: T): T => {
    if (!l.auto || !l.item_id) return l
    const hit = lastFor(l.item_id)
    const next = hit && sameUnit(hit.unit, l.unit) ? fromLast(hit) : { price: '', discount: '' }
    return next.price === l.price && next.discount === l.discount ? l : { ...l, ...next }
  }
  const pricedFor = lastPrices.data ? `${customer?.id}|${h.delivery_address}|${lastPrices.dataUpdatedAt}` : null
  const [pricedAt, setPricedAt] = useState(pricedFor)
  if (pricedFor !== null && pricedFor !== pricedAt) {
    setPricedAt(pricedFor)
    setLines((ls) => ls.map(reprice))
    setDraft(reprice)
  }

  // a master item picked: the numbers already typed stay
  const pickItem = (it: ItemLookupResult) => setDraft((d) => ({ ...d, type: 'ITEM', item_id: it.id, code: it.code, description: it.description, baseUnit: it.unit, ...startOf(it, d) }))
  const unpick = () => setDraft((d) => blankDraft({ description: d.description, qty: d.qty, ...(d.auto ? {} : { price: d.price, discount: d.discount }) }))
  const addToList = () => {
    setErr(null)
    if (!draft.item_id) return invalidTo(setErr, 'Pilih produk dari Master Produk: ketik untuk mencari, lalu klik salah satu.', 'add-item')
    if (!(num(draft.qty) > 0)) return invalidTo(setErr, 'Isi jumlah (lebih dari 0).', rowField('add', 'Jumlah'))
    if (draft.price.trim() === '' || num(draft.price) < 0) return invalidTo(setErr, 'Isi harga.', rowField('add', 'Harga'))
    // it goes under the last heading: the same item under another one is a line of its own
    const same = lines.slice(lines.reduce((at, l, i) => (isHead(l.row) ? i + 1 : at), 0)).find((l) => l.item_id === draft.item_id)
    if (same) {
      // one line per item there: the quantity is added to it
      change(same.key, { qty: typed(Math.round((num(same.qty) + num(draft.qty)) * 1e6) / 1e6) })
      toast.success(`${draft.code} sudah ada di list: jumlahnya ditambahkan.`)
    } else {
      setLines((ls) => [...ls, { ...draft, description: draft.description.trim(), unit: draft.unit.trim().toUpperCase(), price: money(num(draft.price)), ...NO_FLAGS, row: 'ITEM', key: `n${++seq}` }])
    }
    setDraft(blankDraft())
  }
  const draftLast = lastFor(draft.item_id)
  const [sending, setSending] = useState(false)
  const busy = save.isPending || sending
  /** save the draft; with `send`, then straight to the Direktur's approval */
  const problem = (): [string, FieldTarget] | null => {
    if (draft.description.trim() || draft.item_id) return ['Masih ada item di baris input yang belum dimasukkan: klik Add to list dulu, atau kosongkan.', 'add-button']
    if (!customer) return ['Pilih Nama Customer.', 'Customer']
    if (!h.valid_until) return ['Isi Tanggal Berlaku.', 'sq-valid']
    if (items.length === 0) return ['Tambahkan minimal satu item ke list.', 'add-item']
    const untitled = lines.find((l) => l.row !== 'ITEM' && !l.description.trim())
    if (untitled) return [untitled.row === 'NOTE' ? 'Isi catatannya, atau hapus barisnya.' : `Isi judul ${untitled.row === 'SECT' ? 'section' : 'subsection'}, atau hapus barisnya.`, rowField(untitled.key)]
    const loose = items.findIndex((l) => l.type !== 'ITEM' || !l.item_id)
    if (loose >= 0) return [`Baris ${loose + 1}${items[loose].description ? ` (${items[loose].description})` : ''}: pilih item-nya dari Master Produk, atau hapus barisnya.`, rowField(items[loose].key)]
    const bad = items.findIndex((l) => !(num(l.qty) > 0) || l.price.trim() === '' || num(l.price) < 0)
    if (bad >= 0) return [`Baris ${bad + 1}: isi uraian, jumlah (lebih dari 0) dan harga.`, rowField(items[bad].key, num(items[bad].qty) > 0 ? 'Harga' : 'Jumlah')]
    return null
  }
  const payload = () => ({
      id: sq?.id,
      data: {
        customer_id: customer!.id, quotation_date: h.quotation_date, valid_until: h.valid_until,
        // older quotations keep the delivery terms they had; new ones write them in Terms & Condition
        payment_terms: paymentTerms.trim() || null, delivery_terms: sq?.delivery_terms ?? null,
        // how it is shipped, and who sends it, belong to the Sales Order: older quotations keep what they had
        delivery_address: h.delivery_address.trim() || null, delivery_method: sq?.delivery_method ?? null, delivery_note: sq?.delivery_note ?? null, ppn_rate: rate, notes: h.notes.trim() || null,
        contact_person: h.contact_person.trim() || null, billing_address: h.billing_address.trim() || null,
        sender_name: sq?.sender_name ?? null, terms_conditions: terms.trim() || null, rfq_reference: h.rfq_reference.trim() || null,
        customer_email: email.trim() || null, customer_whatsapp: whatsapp.trim() || null,
        lines: lines.filter((l) => !untouched(l)).map((l) => ({ ...flagsOf(l), line_type: l.row === 'ITEM' ? l.type : l.row, item_id: l.type === 'ITEM' ? l.item_id : null, description: l.description.trim() || null, qty: String(num(l.qty)), unit: l.unit.trim() || null,
          price: String(num(l.price)), discount_pct: String(num(l.discount)), note: l.note.trim() || null, section: null })),
      },
  })
  useKeepDraft<SqDraft>(stored, { customer, h, termsTouched, payment: typedPayment, sendTo, lines, draft }, {
    title: [customer?.name, items.length && `${items.length} items`].filter(Boolean).join(' · '),
    worth: !!customer || items.length > 0 || !!draft.item_id,
    // complete enough: a real draft in the list, like Odoo; else it stays here to be finished
    onLeave: !busy && (!sq || sq.status === 'DRAFT') && !problem() ? async () => {
      const d = await save.mutateAsync(payload())
      if (files.length) await uploadSqFiles(d.id, files, 'OTHER').catch((e) => toast.error(`Dokumen gagal diunggah: ${apiErrorMessage(e)}`))
      toast.success(`${d.label} disimpan sebagai draft.`)
    } : undefined,
  })
  const submit = (send: boolean) => {
    const shown = nextNumber
    setErr(null)
    const wrong = problem()
    if (wrong) return invalidTo(setErr, ...wrong)
    stored.clear()
    save.mutate(payload(), {
      onSuccess: async (d) => {
        if (!sq && shown && shown !== d.number) toast.success(`${shown} baru saja dipakai quotation lain: yang ini menjadi ${d.number}.`)
        if (files.length) {
          try { await uploadSqFiles(d.id, files, 'OTHER') } catch (e) { toast.error(`Quotation tersimpan, tetapi dokumen gagal diunggah: ${apiErrorMessage(e)}`) }
        }
        if (send) {
          setSending(true)
          try {
            await api.post(`/api/sales-quotations/${d.id}/submit`, { note: null })
            toast.success(`${d.label} diajukan ke Direktur.`)
          } catch (e) {
            toast.error(`${d.label} tersimpan sebagai draft, tetapi gagal diajukan: ${apiErrorMessage(e)}`)
          } finally {
            setSending(false)
          }
        } else {
          toast.success(sq ? 'Draft disimpan.' : `${d.label} disimpan sebagai draft. Ajukan ke Direktur dari halaman ini.`)
        }
        void qc.invalidateQueries({ queryKey: ['sales-quotations'] })
        void qc.invalidateQueries({ queryKey: ['approvals'] })
        navigate(`/sales-quotations/${d.id}`, { replace: true })
      },
      onError: (e) => { stored.resume(); setErr(apiErrorMessage(e)) },
    })
  }
  const restart = () => { stored.clear(); onReset() }

  const kept = (sq?.attachments ?? []).filter((a) => a.kind === 'OTHER')

  return (
    <div className="space-y-4">
      <BackLink to={sq ? `/sales-quotations/${sq.id}` : '/sales-quotations'} label={sq ? sq.label : 'Sales Quotations'} />
      <PageHeader title={sq ? `Edit ${sq.label}` : 'New Sales Quotation'} />
      {from && !sq && <Card className="border-sky-300 bg-sky-50/60 p-3 text-sm dark:bg-sky-950/30">Dari Sales Order: item di bawah belum punya harga di Sales Information. Isi harganya; setelah Direktur dan customer setuju, harga terisi otomatis di Sales Order.</Card>}
      {!formReady && <Card className="border-amber-300 bg-amber-50/60 p-3 text-sm dark:bg-amber-950/30">Contact Person, Terms &amp; Condition, dan Referensi RFQ belum disimpan sampai migrasi database dijalankan.</Card>}
      {sq?.revision_reason && <Card className="border-amber-300 bg-amber-50/60 p-3 text-sm dark:bg-amber-950/30">Revisi {sq.revision}: {sq.revision_reason}</Card>}
      {sq?.decision?.value === 'REVISION' && sq.decision.note && <Card className="border-orange-300 bg-orange-50/60 p-3 text-sm dark:bg-orange-950/30">Permintaan Direktur: {sq.decision.note}</Card>}

      <DraftRestored draft={stored} onRestart={onReset} lang="id" />
      {/* the order of an ERP form, as in the Sales Order: what is required first (who, number, date, where to), the optional last */}
      <section className="grid min-w-0 gap-x-4 gap-y-4 rounded-lg border bg-card p-4 sm:grid-cols-2 lg:grid-cols-4">
          <Field label="Nama Customer *" wide>
            {sq && sq.revision > 0 ? <div className="flex h-9 items-center rounded-md border bg-muted/40 px-3 text-sm font-medium">{customer?.name}</div>
              : <CustomerPicker value={customer} onChange={pickCustomer} />}
          </Field>
          <Fixed label="No Quotation" value={sq ? sq.label : nextNumber ?? '…'} />
          <Field label="Payment Terms" htmlFor="sq-payment"><PaymentTermField id="sq-payment" value={paymentTerms} onChange={setTypedPayment} /></Field>
        <Field wide label="Alamat Penagihan" htmlFor="sq-ws">
          <Select id="sq-ws" value={h.billing_address} disabled={!customer || opts.data?.billing_ready === false} onChange={set('billing_address')}>
            <option value="">{customer ? 'Pilih Alamat Penagihan' : 'Pilih Nama Customer dulu'}</option>
            {customerAddresses(master, 'invoicing').map((a) => <option key={a.label} value={a.address}>{a.label}: {a.address}</option>)}
            {/* the address it was saved with, changed in Master Customer since: keep it shown */}
            {h.billing_address && !addresses.some((a) => a.address === h.billing_address) && <option value={h.billing_address}>{h.billing_address}</option>}
          </Select>
          {opts.data?.billing_ready === false && <p className="text-xs text-amber-700">Belum bisa diisi sampai migrasi database dijalankan.</p>}
          {customer && addresses.length === 0 && <p className="text-xs text-muted-foreground">Customer ini belum punya alamat. Tambahkan di Master Data › Customers.</p>}
        </Field>
        <Field wide label="Alamat Pengiriman" htmlFor="sq-ship">
          {customer
            ? <AddressField key={customer.id} id="sq-ship" addresses={addresses} value={h.delivery_address} onChange={(a) => setH((x) => ({ ...x, delivery_address: a }))} text={{ placeholder: 'Pilih Alamat Pengiriman', other: 'Alamat lain (ketik)…', back: 'Pilih dari daftar' }} />
            : <Input id="sq-ship" disabled placeholder="Pilih Nama Customer dulu" />}
        </Field>
          <Field label="Tanggal Berlaku *" htmlFor="sq-valid"><Input id="sq-valid" type="date" min={h.quotation_date} value={h.valid_until} onChange={set('valid_until')} /></Field>
          <Field label="Tanggal Pembuatan" htmlFor="sq-date"><Input id="sq-date" type="date" value={h.quotation_date} onChange={set('quotation_date')} /></Field>
          <Field label="Contact Person" htmlFor="sq-contact" wide={opts.data?.contact_ready === false}>
            <Input id="sq-contact" list="sq-contacts" maxLength={150} placeholder={customer ? 'Pilih / ketik Contact Person' : 'Pilih Nama Customer dulu'} disabled={!customer} value={h.contact_person} onChange={set('contact_person')} />
            <datalist id="sq-contacts">{(opts.data?.contacts ?? []).map((c) => <option key={c} value={c} />)}</datalist>
          </Field>
          {opts.data?.contact_ready !== false && <>
            <Field label="No. WA Customer" htmlFor="sq-wa">
              <Input id="sq-wa" type="tel" maxLength={40} placeholder="0812 3456 7890" disabled={!customer} value={whatsapp} onChange={(e) => setSendTo((x) => ({ ...x, whatsapp: e.target.value }))} /></Field>
          </>}
          {opts.data?.contact_ready !== false && (
            <Field label="Email Customer" htmlFor="sq-email" wide>
              <Input id="sq-email" type="email" maxLength={150} placeholder="pembelian@customer.co.id" disabled={!customer} value={email} onChange={(e) => setSendTo((x) => ({ ...x, email: e.target.value }))} />
              <p className="text-xs text-muted-foreground">{opts.data?.email_blocked ? `Belum terkirim otomatis: ${opts.data.email_blocked}` : 'Quotation terkirim otomatis ke sini setelah disetujui Direktur.'}</p></Field>
          )}
          <Field label="Referensi RFQ" htmlFor="sq-rfq" wide><Input id="sq-rfq" maxLength={100} value={h.rfq_reference} onChange={set('rfq_reference')} /></Field>
      </section>

      <FormSection title="Item Quotation" hint={`${items.length} item`} flush>
        <div className="border-b bg-muted/30 p-4">
          <div data-add-row data-row="add" className="grid grid-cols-2 gap-x-2 gap-y-3 lg:grid-cols-[minmax(0,1fr)_6rem_7rem_9rem_4.5rem_auto] lg:items-start">
            <div data-field="add-item" className="col-span-2 min-w-0 lg:col-span-1">
              <span className="mb-1 block text-xs text-muted-foreground">Produk *</span>
              {draft.item_id
                ? (
                  <div className="flex h-9 items-center justify-between gap-2 rounded-md border bg-card px-3 text-sm">
                    <span className="min-w-0 truncate" title={`${draft.code} · ${draft.description}`}><span className="text-muted-foreground">{draft.code}</span> <span className="font-medium">{draft.description}</span></span>
                    <button type="button" aria-label="Ganti item" title="Ganti item" className="shrink-0 text-muted-foreground hover:text-foreground" onClick={unpick}><X className="size-4" /></button>
                  </div>
                )
                : <ItemSearch value={draft.description} onType={(text) => setDraft((d) => ({ ...d, description: text }))} onPick={pickItem} />}
              {!draft.item_id && draft.description.trim() && <div className="mt-0.5 text-[11px] text-amber-700 dark:text-amber-400">Belum dipilih: klik item dari daftar Master Produk</div>}
              {draftLast ? <LastPrice hit={draftLast} line={draft} onUse={() => setDraft((d) => ({ ...d, unit: draftLast.unit ?? d.unit, ...fromLast(draftLast), auto: true }))} />
                : draft.item_id && <SiHint rows={si.data ?? []} line={draft} onUse={(price, unit) => setDraft((d) => ({ ...d, price: money(price), auto: false, ...(unit ? { unit } : {}) }))} />}
            </div>
            <label><span className="mb-1 block text-xs text-muted-foreground lg:text-right">Qty *</span>
              <Input className="text-right tabular-nums" inputMode="decimal" aria-label="Jumlah" placeholder="0" value={draft.qty} onChange={(e) => setDraft((d) => ({ ...d, qty: e.target.value }))} /></label>
            <div className="min-w-0"><span className="mb-1 block text-xs text-muted-foreground">Satuan</span>
              {draft.item_id ? <UnitSelect line={draft} onChange={(unit) => setDraft((d) => reprice({ ...d, unit }))} />
                : <Input aria-label="Satuan" maxLength={20} value={draft.unit} onChange={(e) => setDraft((d) => ({ ...d, unit: e.target.value }))} />}</div>
            <label><span className="mb-1 block text-xs text-muted-foreground lg:text-right">Harga *</span>
              <Input className="text-right tabular-nums" inputMode="decimal" aria-label="Harga" placeholder="0,00" value={draft.price} onChange={(e) => setDraft((d) => ({ ...d, price: e.target.value, auto: false }))} onBlur={() => setDraft((d) => ({ ...d, price: typedMoney(d.price) }))} /></label>
            <label><span className="mb-1 block text-xs text-muted-foreground lg:text-right">Disc %</span>
              <Input className="text-right tabular-nums" inputMode="decimal" aria-label="Diskon %" placeholder="0" value={draft.discount} onChange={(e) => setDraft((d) => ({ ...d, discount: e.target.value, auto: false }))} /></label>
            <Button type="button" data-field="add-button" size="sm" className="col-span-2 h-9 lg:col-span-1 lg:mt-5" onClick={addToList}><ListPlus className="size-4" /> Add to list</Button>
          </div>
        </div>

        <div style={{ '--cols': `1.5rem minmax(0,1fr) ${withNote ? 'minmax(6rem,0.45fr) ' : ''}${withQty ? '6rem ' : ''}${withUnit ? '7rem ' : ''}${withPrice ? '8.5rem ' : ''}${withDiscount ? '4.5rem ' : ''}${withSubtotal ? '8.5rem ' : ''}2.25rem` } as CSSProperties}>
            <div className="hidden lg:grid-cols-[var(--cols)] gap-2 border-b py-2 pl-6 pr-4 text-xs font-medium text-muted-foreground lg:grid">
              <span>#</span><span>Item</span>{withNote && <span>Catatan</span>}{withQty && <span className="text-right">Qty</span>}{withUnit && <span>Satuan</span>}{withPrice && <span className="text-right">Harga</span>}{withDiscount && <span className="text-right">Disc %</span>}{withSubtotal && <span className="text-right">Subtotal</span>}
              <ColumnPicker label="Kolom" className="-my-1.5 justify-self-end" hidden={hidden} onToggle={toggleCol} columns={[{ key: 'item', label: 'Item', locked: true }, { key: 'note', label: 'Catatan' }, { key: 'qty', label: 'Qty', locked: qtyless }, { key: 'unit', label: 'Satuan', locked: unitless }, { key: 'price', label: 'Harga', locked: priceless }, { key: 'discount', label: 'Disc %', locked: discounted }, { key: 'subtotal', label: 'Subtotal' }]} />
            </div>
            {lines.length === 0 && <p className="px-4 py-8 text-center text-sm text-muted-foreground">Belum ada item. Cari produk di atas lalu klik Add to list.</p>}
            <RowList rows={lines} onRows={setLines} label="Geser baris">
              {lines.map((l, i) => {
                const last = lastFor(l.item_id)
                const menu = <RowMenu rows={lines} row={l} no={numbers[i]} name={l.description.trim()} onRows={setLines} blank={blankRow} ready={lineActions} lang="id" />
                return l.row !== 'ITEM' ? (
                <TextRow key={l.key} row={l} value={l.description} onChange={(description) => change(l.key, { description })} lang="id" menu={menu}
                  total={isHead(l.row) && withSubtotal ? groupItems(lines, l.key).filter(isCounted).reduce((s, x) => s + lineTotal(x), 0) : null} />
              ) : (
                <DragRow key={l.key} row={l} className="grid grid-cols-2 gap-2 py-3 pl-6 pr-4 lg:grid-cols-[var(--cols)] lg:items-start">
                  <span className="hidden pt-2 text-sm tabular-nums text-muted-foreground lg:block">{numbers[i]}</span>
                  <div className="col-span-2 min-w-0 pr-10 lg:col-span-1 lg:pr-2">
                    {l.type === 'ITEM' && !l.item_id
                      ? <ItemSearch value={l.description} onType={(description) => change(l.key, { description })}
                          onPick={(it) => change(l.key, { item_id: it.id, code: it.code, description: it.description, baseUnit: it.unit, ...startOf(it, l) })} />
                      : <div className="text-sm font-medium leading-snug">{l.description}</div>}
                    {l.type === 'ITEM' && !l.item_id ? null : l.type !== 'ITEM' ? <div className="text-[11px] text-destructive">Tidak dari Master Produk: hapus baris ini lalu pilih item-nya dari master</div>
                      : <div className="text-xs text-muted-foreground">{l.code}</div>}
                    <RowMarks row={l} lang="id" onSelect={(selected) => change(l.key, { selected })} onClear={(off) => change(l.key, off)} />
                    {last ? <LastPrice hit={last} line={l} onUse={() => change(l.key, { unit: last.unit ?? l.unit, ...fromLast(last), auto: true })} />
                      : l.item_id && <SiHint rows={si.data ?? []} line={l} onUse={(price, unit) => change(l.key, { price: money(price), auto: false, ...(unit ? { unit } : {}) })} />}
                  </div>
                  {withNote && <Cell label="Catatan" className="col-span-2 lg:col-span-1"><Input aria-label="Catatan baris" maxLength={255} value={l.note} onChange={(e) => change(l.key, { note: e.target.value })} /></Cell>}
                  {withQty && <Cell label="Qty"><Input className="text-right tabular-nums" inputMode="decimal" aria-label="Jumlah" value={l.qty} onChange={(e) => change(l.key, { qty: e.target.value })} /></Cell>}
                  {withUnit && <Cell label="Satuan">{l.item_id ? <UnitSelect line={l} onChange={(unit) => change(l.key, reprice({ ...l, unit }))} />
                    : <Input aria-label="Satuan" maxLength={20} value={l.unit} onChange={(e) => change(l.key, { unit: e.target.value })} />}</Cell>}
                  {withPrice && <Cell label="Harga"><Input className="text-right tabular-nums" inputMode="decimal" aria-label="Harga" value={l.price} onChange={(e) => change(l.key, { price: e.target.value, auto: false })} onBlur={() => change(l.key, { price: typedMoney(l.price) })} /></Cell>}
                  {withDiscount && <Cell label="Disc %"><Input className="text-right tabular-nums" inputMode="decimal" aria-label="Diskon" placeholder="0" value={l.discount} onChange={(e) => change(l.key, { discount: e.target.value, auto: false })} /></Cell>}
                  {withSubtotal && <div className="col-span-2 flex items-center justify-between pt-1 text-sm tabular-nums lg:col-span-1 lg:block lg:pt-2 lg:text-right"><span className="text-xs text-muted-foreground lg:hidden">Subtotal</span><span className={cn('font-medium', !isCounted(l) && 'font-normal text-muted-foreground')}>{rupiah(lineTotal(l))}</span></div>}
                  <div className="absolute right-2 top-2 lg:static">{menu}</div>
                </DragRow>
              )})}
            </RowList>
          </div>
        {lineActions && <div className="flex flex-wrap gap-1 border-t px-2 py-1.5"><AddTextRow onAdd={(type) => setLines((ls) => [...ls, blankRow(type)])} /></div>}
        <div className="grid gap-x-8 gap-y-4 border-t p-4 lg:grid-cols-[minmax(0,1fr)_20rem]">
        <div className="space-y-3 max-lg:order-last">
        <Field label="Terms & Condition" htmlFor="sq-terms">
          <Textarea id="sq-terms" rows={5} maxLength={5000} placeholder="Syarat pembayaran, pengiriman, garansi…" value={terms} onChange={(e) => { setTermsTouched(true); setH((x) => ({ ...x, terms_conditions: e.target.value })) }} />
          {sq?.delivery_terms && <p className="text-xs text-muted-foreground">Tercatat sebelumnya: pengiriman {sq.delivery_terms}</p>}
        </Field>
        <Field label="Dokumen Lain-Lain">
          <div className="flex flex-wrap items-center gap-2">
            <Button type="button" variant="outline" size="sm" onClick={() => fileInput.current?.click()}><Paperclip className="size-4" /> Pilih dokumen</Button>
            <input ref={fileInput} type="file" multiple hidden accept=".pdf,.jpg,.jpeg,.png,.webp,.heic,.doc,.docx,.xls,.xlsx,.csv,.txt"
              onChange={(e) => { const picked = Array.from(e.target.files ?? []); setFiles((f) => [...f, ...picked].slice(0, 10)); e.target.value = '' }} />
            {kept.map((a) => <span key={a.id} className="rounded-full border bg-muted/40 px-2.5 py-1 text-xs">{a.name}</span>)}
            {files.map((f, i) => (
              <span key={`${f.name}${i}`} className="inline-flex items-center gap-1 rounded-full border border-sky-300 bg-sky-50 px-2.5 py-1 text-xs dark:bg-sky-950/40">{f.name}
                <button type="button" aria-label={`Hapus ${f.name}`} onClick={() => setFiles((x) => x.filter((_, j) => j !== i))}><X className="size-3" /></button></span>
            ))}
            {!kept.length && !files.length && <span className="text-xs text-muted-foreground">PDF, gambar, Word, Excel · maks. 10 MB per dokumen. Diunggah saat disimpan.</span>}
          </div>
        </Field>
        {siTerms.length > 0 && (
          <div className="space-y-1 rounded-md border border-sky-200 bg-sky-50/60 p-3 text-xs sm:col-span-2 dark:border-sky-900 dark:bg-sky-950/30">
            <div className="font-medium text-sky-800 dark:text-sky-200">Sales Information untuk {customer?.name} (referensi saja)</div>
            {siTerms.map((t) => <div key={t.id}><span className="font-medium">{t.kind_label}: {t.title}</span>{[t.item_code, t.payment_terms && `pembayaran ${t.payment_terms}`, t.delivery_terms && `pengiriman ${t.delivery_terms}`, t.content].filter(Boolean).map((x) => ` · ${x}`)}</div>)}
          </div>
        )}
        </div>
        <dl className="space-y-1.5 text-sm tabular-nums">
          <div className="flex justify-between"><dt className="text-muted-foreground">Subtotal</dt><dd>{rupiah(subtotal)}</dd></div>
          <div className="flex items-center justify-between gap-2"><dt><Select aria-label="PPN" className="h-8 w-32" value={rate} onChange={set('ppn_rate')}>{offeredRates(ppnRates.all, rate).map((r) => <option key={r.rate} value={r.rate}>{r.name}</option>)}</Select></dt><dd>{rupiah(ppn)}</dd></div>
          <div className="flex justify-between border-t pt-2 text-base font-semibold"><dt>Grand Total</dt><dd>{rupiah(subtotal + ppn)}</dd></div>
        </dl>
        </div>
      </FormSection>

      <ActionBar error={err} summary={null}>
        <Button type="button" variant="outline" disabled={busy} onClick={restart}><RotateCcw className="size-4" /> Reset</Button>
        <Button type="button" variant="outline" disabled={busy} onClick={() => submit(false)}><Save className="size-4" /> Simpan Draft</Button>
        <Button type="button" disabled={busy} onClick={() => submit(true)}>{busy ? <Loader2 className="size-4 animate-spin" /> : <Send className="size-4" />} Simpan &amp; Ajukan ke Direktur</Button>
      </ActionBar>
    </div>
  )
}

/** New Sales Quotation, or a draft / a version sent back for revision. */
export function SalesQuotationFormPage() {
  const { id } = useParams()
  const [round, setRound] = useState(0)
  const from = useLocation().state as SalesPrefill | null
  const reset = () => setRound((r) => r + 1)
  return id ? <EditForm key={round} id={Number(id)} onReset={reset} /> : <SqForm key={round} from={from?.customer ? from : null} onReset={reset} />
}

function EditForm({ id, onReset }: { id: number; onReset: () => void }) {
  const { data, isLoading } = useSq(id)
  if (isLoading || !data) return <DetailFallback loading={isLoading} />
  if (!data.can.edit) return <p className="mt-10 text-center text-sm text-muted-foreground">{data.label} tidak bisa diubah lagi. Quotation yang sudah disetujui diubah lewat revisi.</p>
  return <SqForm key={data.id} sq={data} onReset={onReset} />
}
