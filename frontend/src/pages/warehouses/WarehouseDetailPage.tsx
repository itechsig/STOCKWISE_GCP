import { useMemo, useState } from 'react'
import { useParams } from 'react-router-dom'
import { Grid3x3, Layers, Loader2, Package, Pencil, Plus, Trash2, X } from 'lucide-react'
import { useAuth } from '@/auth/AuthContext'
import { useLocationItems, useWarehouseDetail, useWarehouseLocationsActions, type LocationRow, type WarehouseDetail } from '@/features/warehouses/api'
import { apiErrorMessage } from '@/lib/api'
import { invalidTo, toast } from '@/lib/notify'
import { cn } from '@/lib/utils'
import { matchesWords } from '@/lib/search'
import { WarehouseForm } from './WarehousesPage'
import { BackLink } from '@/components/BackLink'
import { DetailFallback } from '@/components/DetailFallback'
import { ItemPicker } from '@/components/ItemPicker'
import { PageHeader } from '@/components/PageHeader'
import { Badge } from '@/components/ui/badge'
import { Button } from '@/components/ui/button'
import { confirmDialog } from '@/components/ui/confirm'
import { Input } from '@/components/ui/input'
import { Label } from '@/components/ui/label'
import { Modal } from '@/components/ui/modal'
import { Select } from '@/components/ui/select'

const fmt = (n: number) => n.toLocaleString('id-ID', { maximumFractionDigits: 2 })
const fail = (e: unknown) => toast.fromError(e, apiErrorMessage(e))
const DEFAULT_LEVELS = ['Rak', 'Baris', 'Kolom']

/** Make many locations at once: name the levels (one to five), give each its values, every combination is one location. */
function GenerateModal({ w, onClose }: { w: WarehouseDetail; onClose: () => void }) {
  const act = useWarehouseLocationsActions(w.id)
  const [levels, setLevels] = useState((w.location_levels.length ? w.location_levels : DEFAULT_LEVELS).map((name) => ({ name, values: '' })))
  const [separator, setSeparator] = useState(w.location_separator)
  const [err, setErr] = useState<string | null>(null)
  const result = act.preview.data
  const change = (i: number, k: 'name' | 'values', v: string) => { setLevels((l) => l.map((x, j) => (j === i ? { ...x, [k]: v } : x))); act.preview.reset() }
  const input = () => ({ levels: levels.map((l) => ({ name: l.name.trim(), values: l.values.trim() })), separator })
  const valid = levels.every((l) => l.name.trim() && l.values.trim())
  const check = () => { setErr(null); act.preview.mutate(input(), { onError: (e) => setErr(apiErrorMessage(e)) }) }
  const make = () => act.generate.mutate(input(), { onSuccess: (r) => { toast.success(`${r.new} locations added.`); onClose() }, onError: (e) => setErr(apiErrorMessage(e)) })
  return (
    <Modal open onClose={onClose} title={`Make locations · ${w.code}`} className="max-w-xl"
      description="Name the levels of this warehouse as you like and give each its values: a range (A-D, 1-12, 01-12), a list (A, B, KANAN), or both. Existing locations are kept."
      footer={<><Button variant="outline" size="sm" onClick={onClose}>Cancel</Button>
        <Button variant="outline" size="sm" disabled={!valid || act.preview.isPending} onClick={check}>{act.preview.isPending && <Loader2 className="size-4 animate-spin" />} Preview</Button>
        <Button size="sm" disabled={!result || result.new === 0 || act.generate.isPending} onClick={make}>{act.generate.isPending && <Loader2 className="size-4 animate-spin" />} {result ? `Add ${result.new} locations` : 'Add locations'}</Button></>}>
      <div className="space-y-2">
        {levels.map((l, i) => (
          <div key={i} className="flex items-center gap-2">
            <span className="w-5 text-right text-xs text-muted-foreground">{i + 1}</span>
            <Input className="w-36" maxLength={30} aria-label={`Level ${i + 1} name`} placeholder="Level, e.g. Rak" value={l.name} onChange={(e) => change(i, 'name', e.target.value)} />
            <Input className="flex-1" aria-label={`Level ${i + 1} values`} placeholder="e.g. A-D or 1-12 or A, B, KANAN" value={l.values} onChange={(e) => change(i, 'values', e.target.value)} />
            <Button variant="ghost" size="sm" aria-label={`Remove level ${i + 1}`} disabled={levels.length === 1} onClick={() => { setLevels((x) => x.filter((_, j) => j !== i)); act.preview.reset() }}><Trash2 className="size-4" /></Button>
          </div>
        ))}
        <div className="flex flex-wrap items-center justify-between gap-3 pt-1">
          <Button variant="outline" size="sm" disabled={levels.length >= 5} onClick={() => { setLevels((l) => [...l, { name: '', values: '' }]); act.preview.reset() }}><Plus className="size-4" /> Add level</Button>
          <label className="flex items-center gap-2 text-sm">Between levels <Input className="w-16 text-center" maxLength={3} aria-label="Separator" value={separator} onChange={(e) => { setSeparator(e.target.value); act.preview.reset() }} /></label>
        </div>
        {result && (
          <div className="rounded-md border bg-muted/30 px-3 py-2 text-sm">
            <b>{result.new}</b> new{result.existing > 0 && <>, {result.existing} already there</>}
            {result.sample.length > 0 && <div className="mt-1 flex flex-wrap gap-1">{result.sample.map((c) => <span key={c} className="rounded border bg-card px-1.5 py-0.5 text-xs tabular-nums">{c}</span>)}{result.new > result.sample.length && <span className="text-xs text-muted-foreground">…</span>}</div>}
          </div>
        )}
        {err && <p className="text-sm text-destructive">{err}</p>}
      </div>
    </Modal>
  )
}

/** One location: its code, description, capacity, and the items kept on it. */
function LocationModal({ w, location, canManage, onClose }: { w: WarehouseDetail; location?: LocationRow; canManage: boolean; onClose: () => void }) {
  const act = useWarehouseLocationsActions(w.id)
  const [d, setD] = useState({ code: location?.code ?? '', description: location?.description ?? '', capacity: location?.capacity != null ? String(location.capacity) : '', capacity_unit: location?.capacity_unit ?? '', is_active: location?.is_active ?? true })
  const [err, setErr] = useState<string | null>(null)
  const submit = () => {
    setErr(null)
    if (!d.code.trim()) return invalidTo(setErr, 'The code is required.', 'loc-code')
    const cap = d.capacity.trim().replace(',', '.')
    act.save.mutate({ locationId: location?.id, code: d.code.trim(), description: d.description.trim() || null, capacity: cap === '' ? null : Number(cap), capacity_unit: d.capacity_unit.trim() || null, ...(location ? { is_active: d.is_active } : {}) }, {
      onSuccess: () => { toast.success('Location saved.'); onClose() }, onError: (e) => setErr(apiErrorMessage(e)),
    })
  }
  return (
    <Modal open onClose={onClose} form={canManage} title={location ? `${w.code} · ${location.code}` : `New location · ${w.code}`} className="max-w-xl"
      footer={<><Button variant="outline" size="sm" onClick={onClose}>{canManage ? 'Cancel' : 'Close'}</Button>{canManage && <Button size="sm" disabled={act.save.isPending} onClick={submit}>{act.save.isPending ? 'Saving…' : 'Save'}</Button>}</>}>
      <fieldset disabled={!canManage} className="space-y-3">
        <div className="grid gap-3 sm:grid-cols-2">
          <div className="space-y-1.5"><Label htmlFor="loc-code">Code *</Label><Input id="loc-code" maxLength={30} value={d.code} onChange={(e) => setD((x) => ({ ...x, code: e.target.value }))} placeholder="e.g. B.7.1" /></div>
          <div className="space-y-1.5"><Label htmlFor="loc-desc">Description</Label><Input id="loc-desc" maxLength={255} value={d.description} onChange={(e) => setD((x) => ({ ...x, description: e.target.value }))} /></div>
          <div className="space-y-1.5"><Label htmlFor="loc-cap">Capacity</Label><Input id="loc-cap" inputMode="decimal" value={d.capacity} onChange={(e) => setD((x) => ({ ...x, capacity: e.target.value }))} placeholder="optional" /></div>
          <div className="space-y-1.5"><Label htmlFor="loc-unit">Capacity unit</Label><Input id="loc-unit" maxLength={20} value={d.capacity_unit} onChange={(e) => setD((x) => ({ ...x, capacity_unit: e.target.value }))} placeholder="e.g. PCS, KG, PALLET" /></div>
        </div>
        {location && <label className="flex items-center gap-2 text-sm"><input type="checkbox" className="size-4 accent-primary" checked={d.is_active} onChange={(e) => setD((x) => ({ ...x, is_active: e.target.checked }))} /> Active</label>}
      </fieldset>
      {err && <p className="mt-2 text-sm text-destructive">{err}</p>}
      {location && <LocationItems w={w} location={location} canManage={canManage} />}
    </Modal>
  )
}

function LocationItems({ w, location, canManage }: { w: WarehouseDetail; location: LocationRow; canManage: boolean }) {
  const act = useWarehouseLocationsActions(w.id)
  const { data, isLoading } = useLocationItems(w.id, location.id)
  return (
    <div className="mt-4 space-y-2 border-t pt-3">
      <div className="text-sm font-medium">Items on this location {data && <span className="font-normal text-muted-foreground">({data.length})</span>}</div>
      {canManage && location.is_active && <ItemPicker onPick={(it) => act.assign.mutate({ locationId: location.id, item_ids: [it.id] }, { onSuccess: () => toast.success(`${it.code} placed here.`), onError: fail })} />}
      {isLoading ? <Loader2 className="size-4 animate-spin text-muted-foreground" /> : (data ?? []).length === 0 ? <p className="text-sm text-muted-foreground">No items here yet.</p> : (
        <ul className="max-h-64 divide-y overflow-auto rounded-md border text-[13px]">
          {data!.map((i) => (
            <li key={i.id} className="flex items-center gap-2 px-3 py-1.5">
              <div className="min-w-0 flex-1"><div className="truncate">{i.description}</div><div className="text-xs text-muted-foreground">{i.code}</div></div>
              <span className="tabular-nums">{fmt(i.qty)} <span className="text-muted-foreground">{i.unit}</span></span>
              {canManage && <button type="button" aria-label={`Take ${i.code} off this location`} className="text-muted-foreground hover:text-destructive" onClick={() => act.assign.mutate({ locationId: location.id, item_ids: [i.id], remove: true }, { onError: fail })}><X className="size-4" /></button>}
            </li>
          ))}
        </ul>
      )}
    </div>
  )
}

/** One warehouse: its locations grouped by the first level, made in bulk or one by one. */
export function WarehouseDetailPage() {
  const id = Number(useParams().id)
  const { hasPermission } = useAuth()
  const { data: w, isLoading } = useWarehouseDetail(id)
  const act = useWarehouseLocationsActions(id)
  const [search, setSearch] = useState('')
  const [show, setShow] = useState<'' | 'used' | 'empty' | 'inactive'>('')
  const [picked, setPicked] = useState<Set<number>>(new Set())
  const [modal, setModal] = useState<'generate' | 'edit' | 'new' | LocationRow | null>(null)
  const canManage = hasPermission('master.location.manage')

  const rows = useMemo(() => (w?.locations ?? []).filter((l) => matchesWords(`${l.code} ${l.description ?? ''} ${Object.values(l.parts ?? {}).join(' ')}`, search)
    && (show === '' || (show === 'used' ? l.items_count > 0 : show === 'empty' ? l.items_count === 0 : !l.is_active))), [w, search, show])
  const sep = w?.location_separator || '.'
  const groups = useMemo(() => {
    const m = new Map<string, LocationRow[]>()
    for (const l of rows) {
      const g = (l.parts ? Object.values(l.parts)[0] : l.code.split(sep)[0]) ?? l.code
      m.set(g, [...(m.get(g) ?? []), l])
    }
    return [...m.entries()]
  }, [rows, sep])

  if (isLoading || !w) return <div className="space-y-4"><BackLink to="/warehouses" label="Warehouses" /><DetailFallback loading={isLoading} /></div>

  const toggle = (ids: number[], on: boolean) => setPicked((p) => { const n = new Set(p); ids.forEach((i) => (on ? n.add(i) : n.delete(i))); return n })
  const bulk = async (action: 'activate' | 'deactivate' | 'delete') => {
    if (action === 'delete' && !(await confirmDialog({ message: `Delete ${picked.size} location(s)? The ones in use are kept.`, danger: true, confirmLabel: 'Delete' }))) return
    act.bulk.mutate({ ids: [...picked], action }, { onSuccess: (r) => { toast.success(`${r.done} done${r.kept ? `, ${r.kept} kept (in use)` : ''}.`); setPicked(new Set()) }, onError: fail })
  }
  const level = w.location_levels[0] ?? 'Rack'

  return (
    <div className="space-y-4">
      <BackLink to="/warehouses" label="Warehouses" />
      <PageHeader title={w.code} subtitle={[w.name !== w.code ? w.name : null, w.location_levels.length ? w.location_levels.join(' › ') : null, w.address].filter(Boolean).join(' · ')} actions={<>
        {hasPermission('master.warehouse.manage') && <Button size="sm" variant="outline" onClick={() => setModal('edit')}><Pencil className="size-4" /> Edit</Button>}
        {canManage && <Button size="sm" variant="outline" onClick={() => setModal('new')}><Plus className="size-4" /> One location</Button>}
        {canManage && <Button size="sm" onClick={() => setModal('generate')}><Grid3x3 className="size-4" /> Make locations</Button>}
      </>} />
      <div className="flex flex-wrap items-center gap-2">
        <Input className="w-full sm:max-w-xs" placeholder="Search location…" value={search} onChange={(e) => setSearch(e.target.value)} />
        <Select className="w-44" aria-label="Show" value={show} onChange={(e) => setShow(e.target.value as typeof show)}>
          <option value="">All locations</option><option value="used">With items</option><option value="empty">Empty</option><option value="inactive">Inactive</option>
        </Select>
        <span className="text-xs text-muted-foreground">{rows.length} of {w.locations.length} locations</span>
        {picked.size > 0 && canManage && (
          <div className="ml-auto flex items-center gap-2 rounded-md border bg-card px-2 py-1 text-sm">
            {picked.size} selected
            <Button size="sm" variant="ghost" onClick={() => void bulk('activate')}>Activate</Button>
            <Button size="sm" variant="ghost" onClick={() => void bulk('deactivate')}>Deactivate</Button>
            <Button size="sm" variant="ghost" className="text-destructive" onClick={() => void bulk('delete')}>Delete</Button>
            <Button size="sm" variant="ghost" aria-label="Clear selection" onClick={() => setPicked(new Set())}><X className="size-4" /></Button>
          </div>
        )}
      </div>

      {groups.length === 0 && <p className="rounded-lg border border-dashed px-4 py-12 text-center text-sm text-muted-foreground">{w.locations.length === 0 ? 'No locations yet: use Make locations to set how many racks, rows and columns this warehouse has.' : 'No locations for this filter.'}</p>}
      <div className="grid items-start gap-4 lg:grid-cols-2 2xl:grid-cols-3">
        {groups.map(([g, list]) => {
          const all = list.every((l) => picked.has(l.id))
          return (
            <section key={g} className="overflow-hidden rounded-lg border bg-card">
              <header className="flex items-center justify-between gap-2 border-b bg-muted/40 px-3 py-2">
                <label className="flex items-center gap-2 text-sm font-semibold">
                  {canManage && <input type="checkbox" aria-label={`Select all of ${g}`} checked={all} onChange={(e) => toggle(list.map((l) => l.id), e.target.checked)} />}
                  <Layers className="size-4 text-muted-foreground" /> {level} {g}
                </label>
                <span className="text-xs text-muted-foreground">{list.length} locations · {list.reduce((n, l) => n + l.items_count, 0)} items</span>
              </header>
              <div className="grid max-h-80 grid-cols-2 gap-1.5 overflow-auto p-2 sm:grid-cols-3">
                {list.map((l) => (
                  <div key={l.id} className={cn('flex items-start gap-1.5 rounded-md border px-2 py-1.5 text-[13px]', !l.is_active ? 'border-dashed opacity-60' : l.items_count > 0 ? 'border-emerald-200 bg-emerald-50/60 dark:border-emerald-900 dark:bg-emerald-950/30' : 'bg-card', picked.has(l.id) && 'ring-1 ring-primary')}>
                    {canManage && <input type="checkbox" className="mt-0.5" aria-label={`Select ${l.code}`} checked={picked.has(l.id)} onChange={(e) => toggle([l.id], e.target.checked)} />}
                    <button type="button" className="min-w-0 flex-1 text-left" onClick={() => setModal(l)}>
                      <span className="block truncate font-medium tabular-nums">{l.code}</span>
                      <span className="flex items-center gap-1 text-[11px] text-muted-foreground"><Package className="size-3" /> {l.items_count}{l.capacity != null ? ` · cap. ${fmt(l.capacity)} ${l.capacity_unit ?? ''}` : ''}</span>
                      {l.description && <span className="block truncate text-[11px] text-muted-foreground" title={l.description}>{l.description}</span>}
                      {!l.is_active && <Badge variant="neutral">Inactive</Badge>}
                    </button>
                  </div>
                ))}
              </div>
            </section>
          )
        })}
      </div>

      {modal === 'generate' && <GenerateModal w={w} onClose={() => setModal(null)} />}
      {modal === 'edit' && <WarehouseForm warehouse={w} onClose={() => setModal(null)} />}
      {modal === 'new' && <LocationModal w={w} canManage onClose={() => setModal(null)} />}
      {modal && typeof modal === 'object' && <LocationModal w={w} location={modal} canManage={canManage} onClose={() => setModal(null)} />}
    </div>
  )
}
