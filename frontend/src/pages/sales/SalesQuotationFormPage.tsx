import { useRef, useState } from 'react'
import { useLocation, useNavigate, useParams } from 'react-router-dom'
import { Info, ListPlus, Loader2, Paperclip, RotateCcw, Save, Send, Trash2, X } from 'lucide-react'
import { api, apiErrorMessage } from '@/lib/api'
import { useQueryClient } from '@tanstack/react-query'
import { toast } from '@/lib/notify'
import { useAuth } from '@/auth/AuthContext'
import type { Customer, SalesPrefill } from '@/features/salesOrders/api'
import { SQ_STATUS, uploadSqFiles, useSaveSq, useSiReference, useSq, useSqFormOptions, type SiRow, type SqDetail } from '@/features/salesQuotations/api'
import { AddressField, customerAddresses, useCustomerAddresses } from '@/components/sales/CustomerLocations'
import { DeliveryMethodSelect, type DeliveryMethod } from '@/components/sales/DeliveryMethod'
import { useItemLookup, type ItemLookupResult } from '@/features/inventory/api'
import { CustomerPicker, UnitSelect } from './SalesOrderFormPage'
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
import { cn } from '@/lib/utils'

type Kind = 'BARANG' | 'JASA' | 'LIQUID'
const TABS: { kind: Kind; label: string }[] = [{ kind: 'BARANG', label: 'Barang' }, { kind: 'JASA', label: 'Jasa' }, { kind: 'LIQUID', label: 'Liquid' }]

interface Line {
  key: string; type: 'ITEM' | 'FREE' | 'TEXT'; kind: string; item_id: number | null; code: string | null; description: string; unit: string; baseUnit: string | null
  qty: string; price: string; discount: string; note: string
}
let seq = 0
/** "1.250,5" and "1250.5" both read as the number */
const num = (v: string) => {
  const t = v.trim().replace(/\s/g, '')
  if (/^\d{1,3}(\.\d{3})+(,\d+)?$/.test(t)) return Number(t.replace(/\./g, '').replace(',', '.'))
  return Number(t.replace(',', '.') || 0)
}
const ymd = (d: Date) => `${d.getFullYear()}-${String(d.getMonth() + 1).padStart(2, '0')}-${String(d.getDate()).padStart(2, '0')}`
const inDays = (n: number) => { const d = new Date(); d.setDate(d.getDate() + n); return ymd(d) }
const lineTotal = (l: Pick<Line, 'qty' | 'price' | 'discount'>) => Math.round(num(l.qty) * num(l.price) * (1 - Math.min(Math.max(num(l.discount), 0), 100) / 100) * 100) / 100
const KIND_LABEL: Record<string, string> = { BARANG: 'Barang', JASA: 'Jasa', LIQUID: 'Liquid', TEXT: 'Jasa · teks', FREE: 'Barang · nama bebas' }

/**
 * The name of the line: typed freely (it is used as typed), with the Product Master's items of the tab's kind
 * suggested below it; picking one binds the line to that item.
 */
function ItemSearch({ kind, value, onType, onPick }: { kind: Kind; value: string; onType: (text: string) => void; onPick: (it: ItemLookupResult) => void }) {
  const [open, setOpen] = useState(false)
  const lookup = useItemLookup(open ? value : '', kind)
  const found = (lookup.data ?? []).slice(0, 10)
  const label = TABS.find((t) => t.kind === kind)?.label ?? ''
  return (
    <div className="relative" onBlur={(e) => { if (!e.currentTarget.contains(e.relatedTarget as Node | null)) setOpen(false) }}>
      <Input aria-label={`Nama ${label}`} placeholder={`Ketik nama ${label.toLowerCase()}, atau pilih dari Master Produk…`} maxLength={400} value={value}
        onFocus={() => setOpen(true)} onChange={(e) => { onType(e.target.value); setOpen(true) }} onKeyDown={(e) => { if (e.key === 'Enter' || e.key === 'Escape') setOpen(false) }} />
      {open && value.trim().length >= 2 && found.length > 0 && (
        <ul className="absolute z-20 mt-1 max-h-64 w-full min-w-[20rem] overflow-auto rounded-md border bg-card text-sm shadow-md">
          <li className="px-3 py-1.5 text-[11px] text-muted-foreground">Dari Master Produk (opsional), atau lanjut isi qty, satuan dan harga dengan nama yang diketik</li>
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

/** A read-only field the system fills in */
function Fixed({ label, value, muted }: { label: string; value: string; muted?: boolean }) {
  return (
    <div className="space-y-1.5"><Label>{label}</Label>
      <div className={cn('flex h-10 items-center rounded-md border bg-muted/40 px-3 text-sm', muted && 'italic text-muted-foreground')}>{value}</div>
    </div>
  )
}

type Draft = Omit<Line, 'key'>
/** a line being typed: goods named freely (admin gudang picks the item later), or in the Jasa tab a service text line */
const blankDraft = (tab: Kind, keep?: Partial<Draft>): Draft => ({
  type: tab === 'JASA' ? 'TEXT' : 'FREE', kind: tab === 'JASA' ? 'TEXT' : 'FREE', item_id: null, code: null, description: '', unit: tab === 'JASA' ? 'LOT' : '', baseUnit: null,
  qty: '', price: '', discount: '', note: '', ...keep,
})

function SqForm({ sq, from, onReset }: { sq?: SqDetail; /** the items of a Sales Order that have no price yet */ from?: SalesPrefill | null; onReset: () => void }) {
  const navigate = useNavigate()
  const save = useSaveSq()
  const qc = useQueryClient()
  const { user, hasPermission } = useAuth()
  const [customer, setCustomer] = useState<Customer | null>(sq?.customer ?? from?.customer ?? null)
  const opts = useSqFormOptions(customer?.id ?? null)
  const [h, setH] = useState({
    quotation_date: sq?.quotation_date ?? ymd(new Date()), valid_until: sq?.valid_until ?? inDays(14),
    business_unit: sq?.business_unit ?? 'Surya Inti Gas', contact_person: sq?.contact_person ?? '', billing_address: sq?.billing_address ?? from?.customer.address ?? '',
    sender_name: sq?.sender_name ?? (sq ? '' : user?.name ?? ''), terms_conditions: sq?.terms_conditions ?? '', rfq_reference: sq?.rfq_reference ?? '',
    delivery_address: sq?.delivery_address ?? from?.delivery_address ?? '', delivery_note: sq?.delivery_note ?? from?.delivery_note ?? '', notes: sq?.notes ?? '', ppn_rate: String(sq?.ppn_rate ?? 11),
  })
  const addresses = useCustomerAddresses(customer)
  /** another customer: its main address; an address typed by hand stays, one of the customer before does not */
  const pickCustomer = (c: Customer | null) => {
    const before = addresses.map((a) => a.address)
    const main = c ? customerAddresses(c)[0]?.address ?? '' : ''
    setCustomer(c)
    setSendTo({ email: null, whatsapp: null })
    setH((x) => ({ ...x, billing_address: main, delivery_address: !x.delivery_address || before.includes(x.delivery_address) ? main : x.delivery_address }))
  }
  // filled once from the last terms used, while the user has not typed any
  const [termsTouched, setTermsTouched] = useState(!!sq)
  const terms = termsTouched ? h.terms_conditions : (h.terms_conditions || opts.data?.last_terms || '')
  // where it is sent once approved: what this customer used last (or Master Customer), until the user types another
  const [sendTo, setSendTo] = useState<{ email: string | null; whatsapp: string | null }>({ email: sq ? sq.customer_email ?? '' : null, whatsapp: sq ? sq.customer_whatsapp ?? '' : null })
  const known = customer && !opts.isPlaceholderData ? opts.data?.send_to : undefined
  const email = sendTo.email ?? known?.email ?? ''
  const whatsapp = sendTo.whatsapp ?? known?.whatsapp ?? ''
  const [method, setMethod] = useState<DeliveryMethod | ''>(sq?.delivery_method ?? from?.delivery_method ?? '')
  const [lines, setLines] = useState<Line[]>(() => (from && !sq ? from.lines.map((l): Line => ({
    key: `n${++seq}`, type: l.item_id ? 'ITEM' : 'FREE', kind: l.item_id ? 'BARANG' : 'FREE', item_id: l.item_id, code: l.code, description: l.description, unit: l.unit ?? '', baseUnit: l.baseUnit,
    qty: l.qty, price: '', discount: '', note: l.note ?? '',
  })) : (sq?.lines ?? []).map((l) => ({
    key: `l${l.id}`, type: l.line_type, kind: l.line_type === 'TEXT' ? 'TEXT' : l.kind, item_id: l.item_id, code: l.item_code, description: l.description ?? '', unit: l.unit ?? '', baseUnit: l.base_unit,
    qty: String(l.qty), price: String(l.price), discount: l.discount_pct ? String(l.discount_pct) : '', note: l.note ?? '',
  }))))
  const [tab, setTab] = useState<Kind>('BARANG')
  const [draft, setDraft] = useState<Draft>(() => blankDraft('BARANG'))
  const [files, setFiles] = useState<File[]>([])
  const fileInput = useRef<HTMLInputElement>(null)
  const [err, setErr] = useState<string | null>(null)
  const si = useSiReference(customer?.id ?? null, [...lines, draft].flatMap((l) => (l.item_id ? [l.item_id] : [])), hasPermission('si.view'))
  const set = (k: keyof typeof h) => (e: React.ChangeEvent<HTMLInputElement | HTMLTextAreaElement | HTMLSelectElement>) => setH((x) => ({ ...x, [k]: e.target.value }))
  const change = (key: string, patch: Partial<Line>) => setLines((ls) => ls.map((l) => (l.key === key ? { ...l, ...patch } : l)))
  const subtotal = lines.reduce((s, l) => s + lineTotal(l), 0)
  const ppn = Math.round(subtotal * Number(h.ppn_rate)) / 100
  const siTerms = (si.data ?? []).filter((r) => r.kind !== 'PRICE')
  const formReady = opts.data?.form_ready ?? sq?.form_ready ?? true
  const status = sq ? SQ_STATUS[sq.status]?.label ?? sq.status : 'Draft'
  const quotationNo = sq && !['DRAFT', 'WAITING', 'REVISION'].includes(sq.status) ? sq.label : 'Auto Generate By System'

  // a master item picked: the numbers already typed stay
  const pickItem = (it: ItemLookupResult) => setDraft((d) => ({ ...d, type: 'ITEM', kind: tab, item_id: it.id, code: it.code, description: it.description, unit: tab === 'JASA' ? d.unit || 'LOT' : it.unit ?? '', baseUnit: it.unit }))
  const unpick = () => setDraft((d) => blankDraft(tab, { description: d.description, qty: d.qty, price: d.price, discount: d.discount }))
  const addToList = () => {
    setErr(null)
    if (!draft.description.trim()) return setErr(`Isi nama ${TABS.find((t) => t.kind === tab)?.label.toLowerCase()}.`)
    if (!(num(draft.qty) > 0)) return setErr('Isi jumlah (lebih dari 0).')
    if (draft.price.trim() === '' || num(draft.price) < 0) return setErr('Isi harga.')
    const same = draft.item_id ? lines.find((l) => l.item_id === draft.item_id) : undefined
    if (same) {
      // one line per item: the quantity is added to it
      change(same.key, { qty: String(num(same.qty) + num(draft.qty)) })
      toast.success(`${draft.code} sudah ada di list: jumlahnya ditambahkan.`)
    } else {
      setLines((ls) => [...ls, { ...draft, description: draft.description.trim(), unit: draft.unit.trim().toUpperCase(), key: `n${++seq}` }])
    }
    setDraft(blankDraft(tab))
  }
  const [sending, setSending] = useState(false)
  const busy = save.isPending || sending
  /** save the draft; with `send`, then straight to the Direktur's approval */
  const submit = (send: boolean) => {
    setErr(null)
    if (draft.description.trim() || draft.item_id) return setErr('Masih ada item di baris input yang belum dimasukkan: klik Add to list dulu, atau kosongkan.')
    if (!h.business_unit) return setErr('Pilih Business Unit.')
    if (!customer) return setErr('Pilih Nama Customer.')
    if (!h.valid_until) return setErr('Isi Tanggal Berlaku.')
    if (lines.length === 0) return setErr('Tambahkan minimal satu barang / jasa / liquid ke list.')
    const bad = lines.findIndex((l) => (l.type !== 'ITEM' && !l.description.trim()) || !(num(l.qty) > 0) || l.price.trim() === '' || num(l.price) < 0)
    if (bad >= 0) return setErr(`Baris ${bad + 1}: isi uraian, jumlah (lebih dari 0) dan harga.`)
    save.mutate({
      id: sq?.id,
      data: {
        customer_id: customer.id, quotation_date: h.quotation_date, valid_until: h.valid_until,
        // older quotations keep the terms they had; new ones write them in Terms & Condition
        payment_terms: sq?.payment_terms ?? null, delivery_terms: sq?.delivery_terms ?? null,
        delivery_address: h.delivery_address.trim() || null, delivery_method: method || null, delivery_note: h.delivery_note.trim() || null, ppn_rate: Number(h.ppn_rate), notes: h.notes.trim() || null,
        business_unit: h.business_unit, contact_person: h.contact_person.trim() || null, billing_address: h.billing_address.trim() || null,
        sender_name: h.sender_name.trim() || null, terms_conditions: terms.trim() || null, rfq_reference: h.rfq_reference.trim() || null,
        customer_email: email.trim() || null, customer_whatsapp: whatsapp.trim() || null,
        lines: lines.map((l) => ({ line_type: l.type, item_id: l.type === 'ITEM' ? l.item_id : null, description: l.description.trim() || null, qty: String(num(l.qty)), unit: l.unit.trim() || null,
          price: String(num(l.price)), discount_pct: String(num(l.discount)), note: l.note.trim() || null, section: null })),
      },
    }, {
      onSuccess: async (d) => {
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
      onError: (e) => setErr(apiErrorMessage(e)),
    })
  }

  const kept = (sq?.attachments ?? []).filter((a) => a.kind === 'OTHER')

  return (
    <div className="space-y-4">
      <BackLink to={sq ? `/sales-quotations/${sq.id}` : '/sales-quotations'} label={sq ? sq.label : 'Sales Quotations'} />
      <PageHeader title="Sales Quotation" subtitle={sq ? `Edit ${sq.label}` : 'New Data'} />
      {from && !sq && <Card className="border-sky-300 bg-sky-50/60 p-3 text-sm dark:bg-sky-950/30">Dari Sales Order: item di bawah belum punya harga di Sales Information. Isi harganya; setelah Direktur dan customer setuju, harga terisi otomatis di Sales Order.</Card>}
      {!formReady && <Card className="border-amber-300 bg-amber-50/60 p-3 text-sm dark:bg-amber-950/30">Business Unit, Contact Person, Pengirim, Terms &amp; Condition, dan Referensi RFQ belum disimpan sampai migrasi database dijalankan.</Card>}
      {sq?.revision_reason && <Card className="border-amber-300 bg-amber-50/60 p-3 text-sm dark:bg-amber-950/30">Revisi {sq.revision}: {sq.revision_reason}</Card>}
      {sq?.decision?.value === 'REVISION' && sq.decision.note && <Card className="border-orange-300 bg-orange-50/60 p-3 text-sm dark:bg-orange-950/30">Permintaan Direktur: {sq.decision.note}</Card>}

      <Card className="grid gap-x-6 gap-y-3 p-4 md:grid-cols-2">
        <Fixed label="No Draft" value={sq ? sq.label : 'Auto Generate By System'} muted={!sq} />
        <Fixed label="Status" value={status} />
        <Fixed label="No Quotation" value={quotationNo} muted={quotationNo === 'Auto Generate By System'} />
        <div className="space-y-1.5"><Label htmlFor="sq-date">Tanggal Pembuatan</Label><Input id="sq-date" type="date" value={h.quotation_date} onChange={set('quotation_date')} /></div>
        <div className="space-y-1.5"><Label htmlFor="sq-bu">Business Unit *</Label>
          <Select id="sq-bu" value={h.business_unit} onChange={set('business_unit')}>
            {(opts.data?.business_units ?? ['Surya Inti Gas']).map((b) => <option key={b} value={b}>{b}</option>)}
          </Select>
        </div>
        <div className="space-y-1.5"><Label htmlFor="sq-valid">Tanggal Berlaku</Label><Input id="sq-valid" type="date" min={h.quotation_date} value={h.valid_until} onChange={set('valid_until')} /></div>
        <div className="space-y-1.5"><Label>Nama Customer *</Label>
          {sq && sq.revision > 0 ? <div className="rounded-md border px-3 py-2 text-sm font-medium">{customer?.name}</div>
            : <CustomerPicker value={customer} onChange={pickCustomer} />}
        </div>
        <div className="space-y-1.5"><Label htmlFor="sq-contact">Contact Person</Label>
          <Input id="sq-contact" list="sq-contacts" maxLength={150} placeholder={customer ? 'Pilih / ketik Contact Person' : 'Pilih Nama Customer dulu'} disabled={!customer} value={h.contact_person} onChange={set('contact_person')} />
          <datalist id="sq-contacts">{(opts.data?.contacts ?? []).map((c) => <option key={c} value={c} />)}</datalist>
        </div>
        {opts.data?.contact_ready && <>
          <div className="space-y-1.5"><Label htmlFor="sq-email">Email Customer</Label>
            <Input id="sq-email" type="email" maxLength={150} placeholder="pembelian@customer.co.id" disabled={!customer} value={email} onChange={(e) => setSendTo((x) => ({ ...x, email: e.target.value }))} />
            <p className="text-xs text-muted-foreground">{opts.data.email_blocked ? `Belum terkirim otomatis: ${opts.data.email_blocked}` : 'Quotation terkirim otomatis ke sini setelah disetujui Direktur.'}</p></div>
          <div className="space-y-1.5"><Label htmlFor="sq-wa">No. WA Customer</Label>
            <Input id="sq-wa" type="tel" maxLength={40} placeholder="0812 3456 7890" disabled={!customer} value={whatsapp} onChange={(e) => setSendTo((x) => ({ ...x, whatsapp: e.target.value }))} /></div>
        </>}
        <div className="space-y-1.5"><Label htmlFor="sq-ws">Alamat Penagihan</Label>
          <Select id="sq-ws" value={h.billing_address} disabled={!customer || opts.data?.billing_ready === false} onChange={set('billing_address')}>
            <option value="">{customer ? 'Pilih Alamat Penagihan' : 'Pilih Nama Customer dulu'}</option>
            {addresses.map((a) => <option key={a.label} value={a.address}>{a.label}: {a.address}</option>)}
            {/* the address it was saved with, changed in Master Customer since: keep it shown */}
            {h.billing_address && !addresses.some((a) => a.address === h.billing_address) && <option value={h.billing_address}>{h.billing_address}</option>}
          </Select>
          {opts.data?.billing_ready === false && <p className="text-xs text-amber-700">Belum bisa diisi sampai migrasi database dijalankan.</p>}
          {customer && addresses.length === 0 && <p className="text-xs text-muted-foreground">Customer ini belum punya alamat. Tambahkan di Master Data › Customers.</p>}
        </div>
        <div className="space-y-1.5"><Label htmlFor="sq-sender">Pengirim</Label><Input id="sq-sender" maxLength={150} value={h.sender_name} onChange={set('sender_name')} /></div>
        <div className="space-y-1.5 md:col-span-2"><Label htmlFor="sq-terms">Terms &amp; Condition</Label>
          <Textarea id="sq-terms" rows={4} maxLength={5000} placeholder="Syarat pembayaran, pengiriman, garansi…" value={terms} onChange={(e) => { setTermsTouched(true); setH((x) => ({ ...x, terms_conditions: e.target.value })) }} />
          {sq && (sq.payment_terms || sq.delivery_terms) && <p className="text-xs text-muted-foreground">Tercatat sebelumnya: {[sq.payment_terms && `pembayaran ${sq.payment_terms}`, sq.delivery_terms && `pengiriman ${sq.delivery_terms}`].filter(Boolean).join(' · ')}</p>}
        </div>
        <div className="space-y-1.5 md:col-span-2"><Label>Dokumen Lain-Lain</Label>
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
        </div>
        <div className="space-y-1.5"><Label htmlFor="sq-rfq">Referensi RFQ</Label><Input id="sq-rfq" maxLength={100} value={h.rfq_reference} onChange={set('rfq_reference')} /></div>
        <div className="space-y-1.5"><Label htmlFor="sq-notes">Catatan</Label><Textarea id="sq-notes" rows={2} maxLength={2000} value={h.notes} onChange={set('notes')} /></div>
        <div className="space-y-1.5 md:col-span-2"><Label htmlFor="sq-addr">Alamat kirim</Label>
          <AddressField key={customer?.id ?? 0} id="sq-addr" addresses={addresses} value={h.delivery_address} onChange={(a) => setH((x) => ({ ...x, delivery_address: a }))} text={{ placeholder: 'Pilih Alamat Kirim', other: 'Alamat lain (ketik sendiri)…', back: 'Pilih dari daftar' }} /></div>
        <div className="space-y-1.5 md:col-span-2"><Label>Pengiriman</Label>
          <DeliveryMethodSelect value={method} note={h.delivery_note} onChange={setMethod} onNote={(n) => setH((x) => ({ ...x, delivery_note: n }))} /></div>
        {siTerms.length > 0 && (
          <div className="space-y-1 rounded-md border border-sky-200 bg-sky-50/60 p-3 text-xs md:col-span-2 dark:border-sky-900 dark:bg-sky-950/30">
            <div className="font-medium text-sky-800 dark:text-sky-200">Sales Information untuk {customer?.name} (referensi saja)</div>
            {siTerms.map((t) => <div key={t.id}><span className="font-medium">{t.kind_label}: {t.title}</span>{[t.item_code, t.payment_terms && `pembayaran ${t.payment_terms}`, t.delivery_terms && `pengiriman ${t.delivery_terms}`, t.content].filter(Boolean).map((x) => ` · ${x}`)}</div>)}
          </div>
        )}
      </Card>

      <div className="overflow-visible rounded-lg border bg-card">
        <div className="border-b bg-muted/40 px-4 py-2.5 text-sm font-semibold">Quotation Customer Detail</div>
        <div className="flex gap-1 border-b px-4 pt-2">
          {TABS.map((t) => (
            <button key={t.kind} type="button" onClick={() => { setTab(t.kind); setDraft(blankDraft(t.kind)) }}
              className={cn('-mb-px rounded-t-md border border-b-0 px-4 py-1.5 text-sm', tab === t.kind ? 'border-border bg-card font-medium' : 'border-transparent text-muted-foreground hover:text-foreground')}>{t.label}</button>
          ))}
        </div>

        <div className="space-y-2 border-b p-4">
          <div className="grid gap-2 lg:grid-cols-[minmax(0,2fr)_6rem_7rem_8rem_5rem_auto] lg:items-start">
            <div>
              {draft.item_id
                ? (
                  <div className="flex items-start justify-between gap-2 rounded-md border px-2.5 py-1.5 text-sm">
                    <div className="min-w-0"><div className="font-medium">{draft.description}</div><div className="text-[11px] text-muted-foreground">{draft.code} · Master Produk</div></div>
                    <button type="button" aria-label="Lepas dari Master Produk" title="Pakai nama bebas" className="text-muted-foreground hover:text-foreground" onClick={unpick}><X className="size-4" /></button>
                  </div>
                )
                : <ItemSearch key={tab} kind={tab} value={draft.description} onType={(text) => setDraft((d) => ({ ...d, description: text }))} onPick={pickItem} />}
              {!draft.item_id && draft.description.trim() && <div className="mt-0.5 text-[11px] text-muted-foreground">{draft.type === 'TEXT' ? 'Jasa teks · tanpa stok' : 'Nama bebas · item dipilih admin gudang nanti'}</div>}
              {draft.item_id && <SiHint rows={si.data ?? []} line={draft} onUse={(price, unit) => setDraft((d) => ({ ...d, price: String(price), ...(unit ? { unit } : {}) }))} />}
            </div>
            <Input className="text-right tabular-nums" inputMode="decimal" aria-label="Jumlah" placeholder="Qty" value={draft.qty} onChange={(e) => setDraft((d) => ({ ...d, qty: e.target.value }))} />
            {draft.item_id ? <UnitSelect line={draft} onChange={(unit) => setDraft((d) => ({ ...d, unit }))} />
              : <Input aria-label="Satuan" placeholder="Satuan" maxLength={20} value={draft.unit} onChange={(e) => setDraft((d) => ({ ...d, unit: e.target.value }))} />}
            <Input className="text-right tabular-nums" inputMode="decimal" aria-label="Harga" placeholder="Harga" value={draft.price} onChange={(e) => setDraft((d) => ({ ...d, price: e.target.value }))} />
            <Input className="text-right tabular-nums" inputMode="decimal" aria-label="Diskon %" placeholder="Disc %" value={draft.discount} onChange={(e) => setDraft((d) => ({ ...d, discount: e.target.value }))} />
            <Button type="button" size="sm" className="h-10" onClick={addToList}><ListPlus className="size-4" /> Add to list</Button>
          </div>
        </div>

        {lines.length === 0
          ? <p className="px-4 py-8 text-center text-sm text-muted-foreground">Belum ada item. Cari barang, jasa atau liquid di atas lalu klik Add to list.</p>
          : (
            <div>
              <div className="hidden grid-cols-[2rem_minmax(0,1.8fr)_5.5rem_6rem_7rem_7.5rem_4.5rem_8rem_2.25rem] gap-2 border-b px-4 py-2 text-xs font-medium text-muted-foreground lg:grid">
                <span>#</span><span>Item / uraian</span><span>Jenis</span><span className="text-right">Qty</span><span>Satuan</span><span className="text-right">Harga</span><span className="text-right">Disc %</span><span className="text-right">Subtotal</span><span />
              </div>
                  <ul className="divide-y border-b">
                    {lines.map((l, i) => (
                      <li key={l.key} className="grid grid-cols-2 gap-2 px-4 py-2.5 lg:grid-cols-[2rem_minmax(0,1.8fr)_5.5rem_6rem_7rem_7.5rem_4.5rem_8rem_2.25rem] lg:items-start">
                        <span className="hidden pt-2 text-sm tabular-nums text-muted-foreground lg:block">{i + 1}</span>
                        <div className="col-span-2 lg:col-span-1">
                          {l.type !== 'ITEM'
                            ? <Input aria-label="Uraian" maxLength={400} value={l.description} onChange={(e) => change(l.key, { description: e.target.value })} />
                            : <div className="pt-1 text-sm"><div className="font-medium">{l.description}</div><div className="text-[11px] text-muted-foreground">{l.code}</div></div>}
                          {l.item_id && <SiHint rows={si.data ?? []} line={l} onUse={(price, unit) => change(l.key, { price: String(price), ...(unit ? { unit } : {}) })} />}
                          <Input className="mt-1 h-8 text-xs" aria-label="Catatan baris" placeholder="Catatan baris (opsional)" maxLength={255} value={l.note} onChange={(e) => change(l.key, { note: e.target.value })} />
                        </div>
                        <span className="pt-2 text-xs text-muted-foreground">{KIND_LABEL[l.kind] ?? l.kind}</span>
                        <Input className="text-right tabular-nums" inputMode="decimal" aria-label="Jumlah" value={l.qty} onChange={(e) => change(l.key, { qty: e.target.value })} />
                        {l.item_id ? <UnitSelect line={l} onChange={(unit) => change(l.key, { unit })} />
                          : <Input aria-label="Satuan" maxLength={20} value={l.unit} onChange={(e) => change(l.key, { unit: e.target.value })} />}
                        <Input className="text-right tabular-nums" inputMode="decimal" aria-label="Harga" value={l.price} onChange={(e) => change(l.key, { price: e.target.value })} />
                        <Input className="text-right tabular-nums" inputMode="decimal" aria-label="Diskon" placeholder="0" value={l.discount} onChange={(e) => change(l.key, { discount: e.target.value })} />
                        <div className="pt-2 text-right text-sm font-medium tabular-nums">{rupiah(lineTotal(l))}</div>
                        <Button variant="ghost" size="sm" aria-label="Hapus baris" onClick={() => setLines((ls) => ls.filter((x) => x.key !== l.key))}><Trash2 className="size-4" /></Button>
                      </li>
                    ))}
                  </ul>
            </div>
          )}
        <div className="flex flex-wrap items-end justify-between gap-4 px-4 py-3 text-sm">
          <span className="text-muted-foreground">{lines.length} item</span>
          <dl className="w-full max-w-[18rem] space-y-1">
          <div className="flex justify-between"><dt className="text-muted-foreground">Subtotal</dt><dd className="tabular-nums">{rupiah(subtotal)}</dd></div>
          <div className="flex items-center justify-between gap-2"><dt><Select aria-label="PPN" className="h-8 w-28" value={h.ppn_rate} onChange={set('ppn_rate')}><option value="0">Tanpa PPN</option><option value="11">PPN 11%</option><option value="12">PPN 12%</option></Select></dt><dd className="tabular-nums">{rupiah(ppn)}</dd></div>
          <div className="flex justify-between border-t pt-1 font-semibold"><dt>Grand Total</dt><dd className="tabular-nums">{rupiah(subtotal + ppn)}</dd></div>
          </dl>
        </div>
      </div>

      <div className="sticky bottom-0 z-10 flex flex-wrap items-center justify-between gap-3 rounded-lg border bg-card/95 px-4 py-3 shadow-sm backdrop-blur">
        <div>
          <p className="text-sm text-muted-foreground">Pastikan data terisi dengan benar!</p>
          {err && <p role="alert" className="text-sm text-destructive">{err}</p>}
        </div>
        <div className="flex gap-2">
          <Button type="button" variant="outline" disabled={busy} onClick={onReset}><RotateCcw className="size-4" /> Reset</Button>
          <Button type="button" variant="outline" disabled={busy} onClick={() => submit(false)}><Save className="size-4" /> Simpan Draft</Button>
          <Button type="button" disabled={busy} onClick={() => submit(true)}>{busy ? <Loader2 className="size-4 animate-spin" /> : <Send className="size-4" />} Simpan &amp; Ajukan ke Direktur</Button>
        </div>
      </div>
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
