import { useEffect, useState } from 'react'
import { CornerDownRight, MapPin, Pencil, Plus, Trash2, Users } from 'lucide-react'
import { useAuth } from '@/auth/AuthContext'
import { useCustomers, useSaveCustomer, type Customer, type CustomerLocation } from '@/features/salesOrders/api'
import { apiErrorMessage } from '@/lib/api'
import { invalidTo, toast } from '@/lib/notify'
import { PageHeader } from '@/components/PageHeader'
import { DataTable, type Column } from '@/components/DataTable'
import { FilterBar } from '@/components/FilterBar'
import { Badge } from '@/components/ui/badge'
import { Button } from '@/components/ui/button'
import { Input } from '@/components/ui/input'
import { Label } from '@/components/ui/label'
import { Modal } from '@/components/ui/modal'
import { Select } from '@/components/ui/select'

const FIELDS = [['code', 'Code', 30], ['phone', 'Phone', 40], ['email', 'Email', 150], ['tax_no', 'NPWP', 40]] as const

type LocationDraft = { key: number; id?: number; name: string; address: string; contact_person: string; phone: string }
/** a customer, or one of its locations shown as a sub-row under it */
type Row = { c: Customer; l?: CustomerLocation }
let seq = 0

/** Add / edit one customer, with its locations (one PT, several places). */
export function CustomerForm({ customer, name, onClose, onSaved }: { customer?: Customer; name?: string; onClose: () => void; onSaved?: (c: Customer) => void }) {
  const save = useSaveCustomer()
  const [d, setD] = useState({ name: customer?.name ?? name ?? '', code: customer?.code ?? '', phone: customer?.phone ?? '', email: customer?.email ?? '', tax_no: customer?.tax_no ?? '', address: customer?.address ?? '', is_active: customer?.is_active ?? true })
  const [locations, setLocations] = useState<LocationDraft[]>(() => (customer?.locations ?? []).map((l) => ({ key: ++seq, id: l.id, name: l.name, address: l.address, contact_person: l.contact_person ?? '', phone: l.phone ?? '' })))
  const change = (key: number, patch: Partial<LocationDraft>) => setLocations((ls) => ls.map((l) => (l.key === key ? { ...l, ...patch } : l)))
  const [err, setErr] = useState<string | null>(null)
  const submit = () => {
    setErr(null)
    if (!d.name.trim()) return invalidTo(setErr, 'The customer name is required.')
    const opt = (v: string) => v.trim() || null
    // a row left wholly empty is not a location
    const filled = locations.filter((l) => [l.name, l.address, l.contact_person, l.phone].some((v) => v.trim()))
    if (filled.some((l) => !l.name.trim() || !l.address.trim())) return invalidTo(setErr, 'Every location needs a name and an address.')
    save.mutate({ id: customer?.id, name: d.name.trim(), code: opt(d.code), phone: opt(d.phone), email: opt(d.email), tax_no: opt(d.tax_no), address: opt(d.address),
      locations: filled.map((l) => ({ id: l.id, name: l.name.trim(), address: l.address.trim(), contact_person: opt(l.contact_person), phone: opt(l.phone) })), ...(customer ? { is_active: d.is_active } : {}) }, {
      onSuccess: (c) => { toast.success('Customer saved.'); onSaved?.(c); onClose() }, onError: (e) => setErr(apiErrorMessage(e)),
    })
  }
  return (
    <Modal open form onClose={onClose} title={customer ? `Edit ${customer.name}` : 'New Customer'} className="max-w-2xl"
      footer={<><Button variant="outline" size="sm" onClick={onClose}>Cancel</Button><Button size="sm" disabled={save.isPending} onClick={submit}>{save.isPending ? 'Saving…' : 'Save'}</Button></>}>
      <div className="space-y-3">
        <div className="space-y-1.5"><Label htmlFor="cu-name">Name *</Label><Input id="cu-name" maxLength={200} value={d.name} onChange={(e) => setD((x) => ({ ...x, name: e.target.value }))} /></div>
        <div className="grid grid-cols-2 gap-3">
          {FIELDS.map(([k, label, max]) => <div key={k} className="space-y-1.5"><Label htmlFor={`cu-${k}`}>{label}</Label><Input id={`cu-${k}`} maxLength={max} value={d[k]} onChange={(e) => setD((x) => ({ ...x, [k]: e.target.value }))} /></div>)}
        </div>
        <div className="space-y-1.5"><Label htmlFor="cu-addr">Main address</Label><Input id="cu-addr" maxLength={255} value={d.address} onChange={(e) => setD((x) => ({ ...x, address: e.target.value }))} /></div>
        <div className="space-y-2">
          <div className="flex items-center justify-between gap-2">
            <Label>Other locations{locations.length > 0 && ` (${locations.length})`}</Label>
            <Button type="button" variant="outline" size="sm" onClick={() => setLocations((ls) => [...ls, { key: ++seq, name: '', address: '', contact_person: '', phone: '' }])}>Add location</Button>
          </div>
          {locations.length === 0 && <p className="text-xs text-muted-foreground">Branches, plants or warehouses of this customer. They can be chosen as billing or delivery address.</p>}
          {locations.map((l, i) => (
            <div key={l.key} className="flex items-start gap-2 rounded-md border p-2.5">
              <div className="grid min-w-0 flex-1 gap-2 sm:grid-cols-3">
                <Input aria-label={`Location ${i + 1} name`} placeholder="Location name *" maxLength={150} value={l.name} onChange={(e) => change(l.key, { name: e.target.value })} />
                <Input aria-label={`Location ${i + 1} contact person`} placeholder="Contact person" maxLength={150} value={l.contact_person} onChange={(e) => change(l.key, { contact_person: e.target.value })} />
                <Input aria-label={`Location ${i + 1} phone`} placeholder="Phone" maxLength={40} value={l.phone} onChange={(e) => change(l.key, { phone: e.target.value })} />
                <Input className="sm:col-span-3" aria-label={`Location ${i + 1} address`} placeholder="Address *" maxLength={255} value={l.address} onChange={(e) => change(l.key, { address: e.target.value })} />
              </div>
              <Button type="button" variant="ghost" size="sm" aria-label={`Remove location ${i + 1}`} onClick={() => setLocations((ls) => ls.filter((x) => x.key !== l.key))}><Trash2 className="size-4" /></Button>
            </div>
          ))}
        </div>
        {customer && <label className="flex items-center gap-2 text-sm"><input type="checkbox" className="size-4 accent-primary" checked={d.is_active} onChange={(e) => setD((x) => ({ ...x, is_active: e.target.checked }))} /> Active</label>}
        {err && <p className="text-sm text-destructive">{err}</p>}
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
      ? <span className="flex items-center gap-1.5 pl-4"><CornerDownRight className="size-3.5 shrink-0 text-muted-foreground" />{l.name}{l.contact_person && <span className="text-xs text-muted-foreground">{l.contact_person}</span>}</span>
      : <span className="font-medium">{c.name}{!!c.locations?.length && <span className="ml-2 inline-flex items-center gap-0.5 text-xs font-normal text-muted-foreground"><MapPin className="size-3" />{c.locations.length} {c.locations.length === 1 ? 'location' : 'locations'}</span>}</span> },
    { key: 'code', header: 'Code', cell: ({ c, l }) => (l ? '' : c.code ?? '') },
    { key: 'phone', header: 'Phone', cell: ({ c, l }) => <span className="whitespace-nowrap">{(l ?? c).phone ?? ''}</span> },
    { key: 'email', header: 'Email', cell: ({ c, l }) => (l ? '' : c.email ?? '') },
    { key: 'tax', header: 'NPWP', cell: ({ c, l }) => (l ? '' : c.tax_no ?? '') },
    { key: 'address', header: 'Address', className: 'max-w-xs', cell: ({ c, l }) => <span className="block truncate" title={(l ?? c).address ?? undefined}>{(l ?? c).address ?? ''}</span> },
    { key: 'status', header: 'Status', cell: ({ c, l }) => l ? null : (c.is_active ? <Badge variant="success">Active</Badge> : <Badge variant="neutral">Inactive</Badge>) },
    ...(canManage ? [{ key: 'edit', header: <span className="sr-only">Actions</span>, className: 'text-right', cell: ({ c, l }: Row) => !l && <Button size="sm" variant="ghost" className="h-8" onClick={() => setForm(c)}><Pencil className="size-3.5" /> Edit</Button> }] : []),
  ]
  return (
    <div className="space-y-4">
      <PageHeader title="Customers" icon={<Users className="size-5" />} actions={canManage && <Button size="sm" onClick={() => setForm('new')}><Plus className="size-4" /> New Customer</Button>} />
      <FilterBar>
        <Input className="w-full sm:max-w-sm" placeholder="Search customer or location…" value={typed} onChange={(e) => setTyped(e.target.value)} />
        <div className="w-full sm:w-44"><Select aria-label="Status" value={status} onChange={(e) => setStatus(e.target.value)}><option value="">All statuses</option><option value="1">Active</option><option value="0">Inactive</option></Select></div>
      </FilterBar>
      <DataTable columns={columns} rows={rows} rowKey={({ c, l }) => (l ? `${c.id}-${l.id}` : c.id)} isLoading={isLoading} emptyText="No customers for this filter." />
      {form && <CustomerForm customer={form === 'new' ? undefined : form} onClose={() => setForm(null)} />}
    </div>
  )
}
