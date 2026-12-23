import { useEffect, useState } from 'react'
import { useNavigate } from 'react-router-dom'
import { Pencil, Plus, Warehouse as WarehouseIcon } from 'lucide-react'
import { useAuth } from '@/auth/AuthContext'
import { useSaveWarehouse, useWarehouseMaster, type WarehouseRow } from '@/features/warehouses/api'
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

/** Add / edit one warehouse. */
export function WarehouseForm({ warehouse, onClose, onSaved }: { warehouse?: WarehouseRow; onClose: () => void; onSaved?: (w: WarehouseRow) => void }) {
  const save = useSaveWarehouse()
  const [d, setD] = useState({ code: warehouse?.code ?? '', name: warehouse?.name ?? '', address: warehouse?.address ?? '', notes: warehouse?.notes ?? '', is_active: warehouse?.is_active ?? true })
  const [err, setErr] = useState<string | null>(null)
  const set = (k: 'code' | 'name' | 'address' | 'notes') => (e: React.ChangeEvent<HTMLInputElement>) => setD((x) => ({ ...x, [k]: e.target.value }))
  const submit = () => {
    setErr(null)
    if (!d.code.trim() || !d.name.trim()) return invalidTo(setErr, 'The code and the name are required.', d.code.trim() ? 'wh-name' : 'wh-code')
    save.mutate({ id: warehouse?.id, code: d.code.trim(), name: d.name.trim(), address: d.address.trim() || null, notes: d.notes.trim() || null, ...(warehouse ? { is_active: d.is_active } : {}) }, {
      onSuccess: (w) => { toast.success(warehouse ? 'Warehouse saved.' : 'Warehouse added.'); onClose(); onSaved?.(w) },
      onError: (e) => setErr(apiErrorMessage(e)),
    })
  }
  return (
    <Modal open form onClose={onClose} title={warehouse ? `Edit ${warehouse.code}` : 'New Warehouse'} className="max-w-lg"
      footer={<><Button variant="outline" size="sm" onClick={onClose}>Cancel</Button><Button size="sm" disabled={save.isPending} onClick={submit}>{save.isPending ? 'Saving…' : 'Save'}</Button></>}>
      <div className="space-y-3">
        <div className="grid grid-cols-2 gap-3">
          <div className="space-y-1.5"><Label htmlFor="wh-code">Code *</Label><Input id="wh-code" maxLength={20} value={d.code} onChange={set('code')} placeholder="e.g. GUDANG 6" /></div>
          <div className="space-y-1.5"><Label htmlFor="wh-name">Name *</Label><Input id="wh-name" maxLength={80} value={d.name} onChange={set('name')} /></div>
        </div>
        <div className="space-y-1.5"><Label htmlFor="wh-addr">Address</Label><Input id="wh-addr" maxLength={255} value={d.address} onChange={set('address')} /></div>
        <div className="space-y-1.5"><Label htmlFor="wh-notes">Notes</Label><Input id="wh-notes" maxLength={500} value={d.notes} onChange={set('notes')} /></div>
        {warehouse && <label className="flex items-center gap-2 text-sm"><input type="checkbox" className="size-4 accent-primary" checked={d.is_active} onChange={(e) => setD((x) => ({ ...x, is_active: e.target.checked }))} /> Active</label>}
        {err && <p className="text-sm text-destructive">{err}</p>}
      </div>
    </Modal>
  )
}

/** Master Warehouse: one row per warehouse; its levels and racks are set inside it. */
export function WarehousesPage() {
  const navigate = useNavigate()
  const { hasPermission } = useAuth()
  const canManage = hasPermission('master.warehouse.manage')
  const [typed, setTyped] = useState('')
  const [search, setSearch] = useState('')
  const [status, setStatus] = useState('')
  const [form, setForm] = useState<WarehouseRow | 'new' | null>(null)
  useEffect(() => { const t = setTimeout(() => setSearch(typed), 300); return () => clearTimeout(t) }, [typed])
  const { data, isLoading } = useWarehouseMaster({ search: search || undefined, is_active: status || undefined })

  const columns: Column<WarehouseRow>[] = [
    { key: 'code', header: 'Warehouse', cell: (w) => <div className="leading-tight"><div className="font-medium">{w.code}</div>{w.name !== w.code && <div className="text-xs text-muted-foreground">{w.name}</div>}</div> },
    { key: 'levels', header: 'Levels', cell: (w) => (w.location_levels.length ? w.location_levels.join(' › ') : <span className="text-muted-foreground">Not set</span>) },
    { key: 'locations', header: 'Locations', className: 'text-right', cell: (w) => <span className="tabular-nums">{w.locations_count}{w.active_locations_count !== w.locations_count && <span className="text-xs text-muted-foreground"> ({w.active_locations_count} active)</span>}</span> },
    { key: 'items', header: 'Items', className: 'text-right', cell: (w) => <span className="tabular-nums">{w.items_count}</span> },
    { key: 'address', header: 'Address', className: 'max-w-xs', cell: (w) => <span className="block truncate" title={w.address ?? undefined}>{w.address ?? ''}</span> },
    { key: 'status', header: 'Status', cell: (w) => (w.is_active ? <Badge variant="success">Active</Badge> : <Badge variant="neutral">Inactive</Badge>) },
    ...(canManage ? [{ key: 'edit', header: <span className="sr-only">Actions</span>, className: 'text-right', cell: (w: WarehouseRow) => <Button size="sm" variant="ghost" className="h-8" onClick={(e) => { e.stopPropagation(); setForm(w) }}><Pencil className="size-3.5" /> Edit</Button> }] : []),
  ]

  return (
    <div className="space-y-4">
      <PageHeader title="Warehouses" icon={<WarehouseIcon className="size-5" />} actions={canManage && <Button size="sm" onClick={() => setForm('new')}><Plus className="size-4" /> New Warehouse</Button>} />
      <FilterBar>
        <Input className="w-full sm:max-w-sm" placeholder="Search warehouse, address or rack code…" value={typed} onChange={(e) => setTyped(e.target.value)} />
        <div className="w-full sm:w-44"><Select aria-label="Status" value={status} onChange={(e) => setStatus(e.target.value)}>
          <option value="">All statuses</option><option value="1">Active</option><option value="0">Inactive</option>
        </Select></div>
      </FilterBar>
      <DataTable columns={columns} rows={data ?? []} rowKey={(w) => w.id} isLoading={isLoading} onRowClick={(w) => navigate(`/warehouses/${w.id}`)} emptyText="No warehouses for this filter." />
      {form && <WarehouseForm warehouse={form === 'new' ? undefined : form} onClose={() => setForm(null)} onSaved={(w) => form === 'new' && navigate(`/warehouses/${w.id}`)} />}
    </div>
  )
}
