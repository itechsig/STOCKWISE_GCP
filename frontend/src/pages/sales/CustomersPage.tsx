import { useEffect, useState } from 'react'
import { CornerDownRight, MapPin, Pencil, Plus, Trash2, Users } from 'lucide-react'
import { useAuth } from '@/auth/AuthContext'
import { useAddressReady, useCustomers, useSaveCustomer, type Customer, type CustomerLocation } from '@/features/salesOrders/api'
import { apiErrorMessage } from '@/lib/api'
import { invalidTo, toast } from '@/lib/notify'
import { cn } from '@/lib/utils'
import { PageHeader } from '@/components/PageHeader'
import { DataTable, type Column } from '@/components/DataTable'
import { usePaymentTerms } from '@/features/salesOrders/paymentTerms'
import { FilterBar } from '@/components/FilterBar'
import { Badge } from '@/components/ui/badge'
import { Button } from '@/components/ui/button'
import { Input } from '@/components/ui/input'
import { Label } from '@/components/ui/label'
import { Modal } from '@/components/ui/modal'
import { Select } from '@/components/ui/select'
import { Textarea } from '@/components/ui/textarea'

const PROVINCES = ['Aceh', 'Bali', 'Banten', 'Bengkulu', 'DI Yogyakarta', 'DKI Jakarta', 'Gorontalo', 'Jambi', 'Jawa Barat', 'Jawa Tengah', 'Jawa Timur', 'Kalimantan Barat', 'Kalimantan Selatan', 'Kalimantan Tengah', 'Kalimantan Timur', 'Kalimantan Utara', 'Kepulauan Bangka Belitung', 'Kepulauan Riau', 'Lampung', 'Maluku', 'Maluku Utara', 'Nusa Tenggara Barat', 'Nusa Tenggara Timur', 'Papua', 'Papua Barat', 'Papua Barat Daya', 'Papua Pegunungan', 'Papua Selatan', 'Papua Tengah', 'Riau', 'Sulawesi Barat', 'Sulawesi Selatan', 'Sulawesi Tengah', 'Sulawesi Tenggara', 'Sulawesi Utara', 'Sumatera Barat', 'Sumatera Selatan', 'Sumatera Utara']

/** one address with its contact: the invoicing one (the customer's own), or a delivery one (a location) */
type Place = { address: string; country: string; province: string; city: string; street: string; postal_code: string; contact_person: string; phone: string; email: string; active: boolean }
type LocationDraft = Place & { key: number; id?: number; name: string }
/** a customer, or one of its locations shown as a sub-row under it */
type Row = { c: Customer; l?: CustomerLocation }
let seq = 0

/** a customer's own address says address_active; its is_active is about the customer */
const placeOf = (p?: Partial<Customer> | CustomerLocation): Place => ({
  address: p?.address ?? '', country: p?.country ?? 'Indonesia', province: p?.province ?? '', city: p?.city ?? '', street: p?.street ?? '', postal_code: p?.postal_code ?? '',
  contact_person: p?.contact_person ?? '', phone: p?.phone ?? '', email: p?.email ?? '',
  active: (p && 'address_active' in p ? p.address_active : (p as CustomerLocation | undefined)?.is_active) !== false,
})
const opt = (v: string) => v.trim() || null
/** Indonesia alone, as filled in beforehand, is not an address */
const hasColumns = (p: Place) => [p.province, p.city, p.street, p.postal_code].some((v) => v.trim())
const complete = (p: Place) => [p.country, p.province, p.city, p.street].every((v) => v.trim())
const columnsOf = (p: Place) => {
  const on = hasColumns(p)
  return { country: on ? opt(p.country) : null, province: opt(p.province), city: opt(p.city), street: opt(p.street), postal_code: opt(p.postal_code) }
}

/** An address (or payment term) switched off stays in the master but is no longer offered in SQ and SO. */
export function ActiveSwitch({ on, label, onChange }: { on: boolean; label: string; onChange: (on: boolean) => void }) {
  return (
    <button type="button" role="switch" aria-checked={on} aria-label={`${label} active`} title={on ? 'Offered in SQ and SO. Click to switch it off.' : 'Not offered in SQ and SO. Click to switch it on.'} onClick={() => onChange(!on)}
      className={cn('inline-flex h-8 items-center gap-2 rounded-md px-2 text-xs font-medium hover:bg-muted', on ? 'text-emerald-700 dark:text-emerald-400' : 'text-muted-foreground')}>
      <span className={cn('flex h-4 w-7 items-center rounded-full p-0.5 transition-colors', on ? 'bg-emerald-600' : 'bg-muted-foreground/40')}><span className={cn('size-3 rounded-full bg-white transition-transform', on && 'translate-x-3')} /></span>
      {on ? 'Active' : 'Inactive'}
    </button>
  )
}

/** the first column of an address that is still empty */
const gap = (p: Place) => (['country', 'province', 'city', 'street'] as const).find((k) => !p[k].trim()) ?? 'street'

/** The address by column, then its contact (optional). */
function PlaceFields({ id, prefix = '', value, required, ready, onChange }: { id: string; prefix?: string; value: Place; required: boolean; ready: boolean; onChange: (patch: Partial<Place>) => void }) {
  const star = required || hasColumns(value) ? ' *' : ''
  const field = (k: Exclude<keyof Place, 'active'>, label: string, max: number, more?: { className?: string; type?: string; list?: string; placeholder?: string }) => (
    <div className={cn('space-y-1.5', more?.className)}>
      <Label htmlFor={`${id}-${k}`}>{label}</Label>
      <Input id={`${id}-${k}`} aria-label={prefix ? `${prefix} ${label.replace(/ \*| \(optional\)/, '').toLowerCase()}` : undefined} maxLength={max} type={more?.type} list={more?.list} placeholder={more?.placeholder}
        value={value[k]} onChange={(e) => onChange({ [k]: e.target.value })} />
    </div>
  )
  return (
    <div className="grid grid-cols-2 gap-3 sm:grid-cols-12">
      {ready && <>
        {field('country', `Country${star}`, 80, { className: 'sm:col-span-3' })}
        {field('province', `Province${star}`, 100, { className: 'sm:col-span-3', list: 'cu-provinces', placeholder: 'e.g. Jawa Timur' })}
        {field('city', `City${star}`, 100, { className: 'sm:col-span-4', placeholder: 'e.g. Sidoarjo' })}
        {field('postal_code', 'Postal code', 20, { className: 'sm:col-span-2' })}
      </>}
      {(ready || !!prefix) && field('contact_person', 'Contact person', 150, { className: 'col-span-2 sm:col-span-4' })}
      {field('phone', 'Phone', 40, { className: 'col-span-2 sm:col-span-4', type: 'tel' })}
      {(ready || !prefix) && field('email', 'Email (optional)', 150, { className: 'col-span-2 sm:col-span-4', type: 'email' })}
      {ready ? field('street', `Address${star}`, 255, { className: 'col-span-2 sm:col-span-12', placeholder: 'e.g. Jl. Mangga Dua No. 12, Blok A' })
        : field('address', prefix ? 'Address *' : 'Address', 255, { className: 'col-span-2 sm:col-span-12' })}
      {ready && value.address && !hasColumns(value) && <p className="col-span-2 text-xs text-muted-foreground sm:col-span-12">Address on record: {value.address}. It stays in use until the fields above are filled in.</p>}
    </div>
  )
}

/** Add / edit one customer, with its invoicing address and its delivery addresses (one PT, several places). */
export function CustomerForm({ customer, name, onClose, onSaved }: { customer?: Customer; name?: string; onClose: () => void; onSaved?: (c: Customer) => void }) {
  const save = useSaveCustomer()
  const ready = useAddressReady()
  const [d, setD] = useState({ name: customer?.name ?? name ?? '', code: customer?.code ?? '', tax_no: customer?.tax_no ?? '', is_active: customer?.is_active ?? true, terms: customer?.terms_conditions ?? '', term: String(customer?.payment_term_id ?? '') })
  const payment = usePaymentTerms()
  // not sent to who may not see it: then it is left as it is
  const withTerms = ready && (!customer || customer.terms_conditions !== undefined)
  const [main, setMain] = useState<Place>(() => placeOf(customer && { ...customer, address_active: customer.address_active !== false }))
  const [locations, setLocations] = useState<LocationDraft[]>(() => (customer?.locations ?? []).map((l) => ({ ...placeOf(l), key: ++seq, id: l.id, name: l.name })))
  const change = (key: number, patch: Partial<LocationDraft>) => setLocations((ls) => ls.map((l) => (l.key === key ? { ...l, ...patch } : l)))
  const [err, setErr] = useState<string | null>(null)
  const submit = () => {
    setErr(null)
    if (!d.name.trim()) return invalidTo(setErr, 'The customer name is required.', 'cu-name')
    // a new customer needs its address; one saved before the columns may keep the text it has
    if (ready && (!customer || hasColumns(main)) && !complete(main)) return invalidTo(setErr, 'Fill in the country, province, city and address of the invoicing address.', `cu-main-${gap(main)}`)
    // a row left wholly empty is not a location
    const filled = locations.filter((l) => hasColumns(l) || [l.name, l.address, l.contact_person, l.phone, l.email].some((v) => v.trim()))
    const bad = filled.find((l) => (ready && (hasColumns(l) || !l.address) ? !complete(l) : !l.address.trim()))
    if (bad) return invalidTo(setErr, ready ? `Fill in the country, province, city and address of delivery ${filled.indexOf(bad) + 1}.` : 'Every delivery address needs its address.', `cu-l${bad.key}-${ready ? gap(bad) : 'address'}`)
    // one without a name is called after its city; two may not share a name
    const names = filled.map((l) => l.name.trim())
    names.forEach((n, i) => {
      if (n) return
      const base = filled[i].city.trim() || 'Delivery'
      let name = base
      for (let k = 2; names.some((x) => x.toLowerCase() === name.toLowerCase()); k++) name = `${base} ${k}`
      names[i] = name
    })
    save.mutate({
      id: customer?.id, name: d.name.trim(), code: opt(d.code), tax_no: opt(d.tax_no), phone: opt(main.phone), email: opt(main.email),
      // the columns emptied again: no address left
      ...(ready ? { contact_person: opt(main.contact_person), address_active: main.active, ...columnsOf(main), ...(withTerms ? { terms_conditions: opt(d.terms), ...(payment.ready ? { payment_term_id: d.term ? Number(d.term) : null } : {}) } : {}), ...(customer?.street && !hasColumns(main) ? { address: null } : {}) } : { address: opt(main.address) }),
      locations: filled.map((l, i) => ({ id: l.id, name: names[i], address: opt(l.address), contact_person: opt(l.contact_person), phone: opt(l.phone), ...(ready ? { email: opt(l.email), is_active: l.active, ...columnsOf(l) } : {}) })),
      ...(customer ? { is_active: d.is_active } : {}),
    }, {
      onSuccess: (c) => { toast.success('Customer saved.'); onSaved?.(c); onClose() }, onError: (e) => setErr(apiErrorMessage(e)),
    })
  }
  return (
    <Modal open form onClose={onClose} title={customer ? `Edit ${customer.name}` : 'New Customer'} className="max-w-4xl"
      footer={<><Button variant="outline" size="sm" onClick={onClose}>Cancel</Button><Button size="sm" disabled={save.isPending} onClick={submit}>{save.isPending ? 'Saving…' : 'Save'}</Button></>}>
      <div className="space-y-5">
        <datalist id="cu-provinces">{PROVINCES.map((p) => <option key={p} value={p} />)}</datalist>
        <div className="grid gap-3 sm:grid-cols-12">
          <div className="space-y-1.5 sm:col-span-6"><Label htmlFor="cu-name">Name *</Label><Input id="cu-name" autoFocus={!customer} maxLength={200} value={d.name} onChange={(e) => setD((x) => ({ ...x, name: e.target.value }))} /></div>
          <div className="space-y-1.5 sm:col-span-3"><Label htmlFor="cu-code">Code</Label><Input id="cu-code" maxLength={30} value={d.code} onChange={(e) => setD((x) => ({ ...x, code: e.target.value }))} /></div>
          <div className="space-y-1.5 sm:col-span-3"><Label htmlFor="cu-tax">NPWP</Label><Input id="cu-tax" maxLength={40} value={d.tax_no} onChange={(e) => setD((x) => ({ ...x, tax_no: e.target.value }))} /></div>
        </div>
        <section className="rounded-lg border">
          <div className="flex min-h-12 items-center justify-between gap-2 border-b bg-muted/40 px-4 py-2">
            <h3 className="text-sm font-semibold">Invoicing address</h3>
            {ready && <ActiveSwitch label="Invoicing address" on={main.active} onChange={(active) => setMain((x) => ({ ...x, active }))} />}
          </div>
          <div className="p-4"><PlaceFields id="cu" value={main} required={!customer} ready={ready} onChange={(p) => setMain((x) => ({ ...x, ...p }))} /></div>
        </section>
        <section className="rounded-lg border">
          <div className="flex items-center justify-between gap-2 border-b bg-muted/40 px-4 py-2">
            <h3 className="text-sm font-semibold">Delivery addresses{locations.length > 0 && <span className="ml-1.5 font-normal text-muted-foreground">{locations.length}</span>}</h3>
            <Button type="button" variant="outline" size="sm" onClick={() => setLocations((ls) => [...ls, { ...placeOf(), key: ++seq, name: '' }])}><Plus className="size-4" /> Add delivery address</Button>
          </div>
          {locations.length === 0 && <p className="px-4 py-5 text-center text-sm text-muted-foreground">No delivery address yet: goods go to the invoicing address.</p>}
          <div className="divide-y">
            {locations.map((l, i) => (
              <div key={l.key} className="space-y-3 p-4">
                <div className="flex flex-wrap items-end gap-2">
                  <div className="min-w-[12rem] flex-1 space-y-1.5"><Label htmlFor={`cu-l${l.key}-name`}>Delivery {i + 1} · name (optional)</Label>
                    <Input id={`cu-l${l.key}-name`} aria-label={`Delivery ${i + 1} name`} placeholder="e.g. Gudang Gresik" maxLength={150} value={l.name} onChange={(e) => change(l.key, { name: e.target.value })} /></div>
                  <Button type="button" variant="outline" size="sm" className="h-9" onClick={() => change(l.key, { ...main, active: l.active })}>Copy invoicing address</Button>
                  {ready && <div className="flex h-9 items-center"><ActiveSwitch label={`Delivery ${i + 1}`} on={l.active} onChange={(active) => change(l.key, { active })} /></div>}
                  <Button type="button" variant="ghost" size="sm" className="h-9" aria-label={`Remove delivery ${i + 1}`} onClick={() => setLocations((ls) => ls.filter((x) => x.key !== l.key))}><Trash2 className="size-4" /></Button>
                </div>
                <PlaceFields id={`cu-l${l.key}`} prefix={`Delivery ${i + 1}`} value={l} required={!l.address} ready={ready} onChange={(p) => change(l.key, p)} />
              </div>
            ))}
          </div>
        </section>
        {withTerms && payment.ready && <div className="space-y-1.5 sm:max-w-xs"><Label htmlFor="cu-payment">Payment terms (default)</Label>
          <Select id="cu-payment" value={d.term} onChange={(e) => setD((x) => ({ ...x, term: e.target.value }))}>
            <option value="">None</option>
            {payment.all.filter((t) => t.is_active || String(t.id) === d.term).map((t) => <option key={t.id} value={t.id}>{t.name}</option>)}
          </Select></div>}
        {withTerms && <div className="space-y-1.5">
          <Label htmlFor="cu-terms">Terms &amp; Condition (default)</Label>
          <Textarea id="cu-terms" rows={4} maxLength={5000} placeholder="Payment, delivery, warranty…" value={d.terms} onChange={(e) => setD((x) => ({ ...x, terms: e.target.value }))} />
          <p className="text-xs text-muted-foreground">Filled in on every new SQ and SO of this customer; it can still be changed there.</p>
        </div>}
        {customer && <label className="flex items-center gap-2 text-sm"><input type="checkbox" className="size-4 accent-primary" checked={d.is_active} onChange={(e) => setD((x) => ({ ...x, is_active: e.target.checked }))} /> Customer active</label>}
        {err && <p role="alert" className="text-sm text-destructive">{err}</p>}
      </div>
    </Modal>
  )
}

export function CustomersPage() {
  const { hasPermission } = useAuth()
  const canManage = hasPermission('master.customer.manage')
  const [typed, setTyped] = useState('')
  const [search, setSearch] = useState('')
  const [status, setStatus] = useState('')
  const [form, setForm] = useState<Customer | 'new' | null>(null)
  useEffect(() => { const t = setTimeout(() => setSearch(typed), 300); return () => clearTimeout(t) }, [typed])
  const { data, isLoading } = useCustomers({ search: search || undefined, is_active: status || undefined })
  const rows: Row[] = (data ?? []).flatMap((c) => [{ c }, ...(c.locations ?? []).map((l) => ({ c, l }))])
  const columns: Column<Row>[] = [
    { key: 'name', header: 'Name', cell: ({ c, l }) => l
      ? <span className="flex items-center gap-1.5 pl-4"><CornerDownRight className="size-3.5 shrink-0 text-muted-foreground" />{l.name}</span>
      : <span className="font-medium">{c.name}{!!c.locations?.length && <span className="ml-2 inline-flex items-center gap-0.5 text-xs font-normal text-muted-foreground"><MapPin className="size-3" />{c.locations.length} delivery</span>}</span> },
    { key: 'code', header: 'Code', cell: ({ c, l }) => (l ? '' : c.code ?? '') },
    { key: 'contact', header: 'Contact person', cell: ({ c, l }) => (l ?? c).contact_person ?? '' },
    { key: 'phone', header: 'Phone', cell: ({ c, l }) => <span className="whitespace-nowrap">{(l ?? c).phone ?? ''}</span> },
    { key: 'email', header: 'Email', cell: ({ c, l }) => (l ?? c).email ?? '' },
    { key: 'tax', header: 'NPWP', cell: ({ c, l }) => (l ? '' : c.tax_no ?? '') },
    { key: 'address', header: 'Address', className: 'max-w-xs', cell: ({ c, l }) => <span className="block truncate" title={(l ?? c).address ?? undefined}>{(l ?? c).address ?? ''}</span> },
    { key: 'status', header: 'Status', cell: ({ c, l }) => l ? (l.is_active === false ? <Badge variant="neutral">Inactive</Badge> : null) : (c.is_active ? <Badge variant="success">Active</Badge> : <Badge variant="neutral">Inactive</Badge>) },
    ...(canManage ? [{ key: 'edit', header: <span className="sr-only">Actions</span>, className: 'text-right', cell: ({ c, l }: Row) => !l && <Button size="sm" variant="ghost" className="h-8" onClick={() => setForm(c)}><Pencil className="size-3.5" /> Edit</Button> }] : []),
  ]
  return (
    <div className="space-y-4">
      <PageHeader title="Customers" icon={<Users className="size-5" />} actions={canManage && <Button size="sm" onClick={() => setForm('new')}><Plus className="size-4" /> New Customer</Button>} />
      <FilterBar>
        <Input className="w-full sm:max-w-sm" placeholder="Search customer or delivery address…" value={typed} onChange={(e) => setTyped(e.target.value)} />
        <div className="w-full sm:w-44"><Select aria-label="Status" value={status} onChange={(e) => setStatus(e.target.value)}><option value="">All statuses</option><option value="1">Active</option><option value="0">Inactive</option></Select></div>
      </FilterBar>
      <DataTable pickColumns="customers" columns={columns} rows={rows} rowKey={({ c, l }) => (l ? `${c.id}-${l.id}` : c.id)} isLoading={isLoading} emptyText="No customers for this filter." />
      {form && <CustomerForm customer={form === 'new' ? undefined : form} onClose={() => setForm(null)} />}
    </div>
  )
}
