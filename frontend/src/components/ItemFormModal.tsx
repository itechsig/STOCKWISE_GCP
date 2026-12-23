import { useEffect, useMemo, useRef, useState, type ReactNode } from 'react'
import { Loader2, Package, Wrench } from 'lucide-react'
import { useCreateItem, useItemOptions, useSaveItemNames, useUpdateItem, useWarehouses, useWarehouseLocations } from '@/features/inventory/api'
import { useUomActions } from '@/features/uom/api'
import { apiErrorMessage } from '@/lib/api'
import { invalidTo } from '@/lib/notify'
import { Modal } from '@/components/ui/modal'
import { Button } from '@/components/ui/button'
import { Input } from '@/components/ui/input'
import { Label } from '@/components/ui/label'
import { SearchSelect } from '@/components/ui/search-select'
import { Select } from '@/components/ui/select'
import { Textarea } from '@/components/ui/textarea'
import { cn } from '@/lib/utils'
import { ItemNamesEditor, type NameRow } from '@/components/items/ItemNames'
import type { Item } from '@/types/inventory'

interface Props {
  open: boolean
  onClose: () => void
  item?: Item | null // null/undefined = mode tambah baru
  /** tambah baru: isi awal (mis. dari kata-kata peminta di Request Barang) */
  initial?: { description?: string; kind?: 'BARANG' | 'JASA' | 'LIQUID' }
  /** tambah baru: barang yang baru dibuat (Request Barang langsung memilihnya) */
  onCreated?: (item: Item) => void
}

type CatField = 'induk' | 'anak_1' | 'anak_2' | 'anak_3'
const CAT_FIELDS: [CatField, string][] = [['induk', 'Main Category'], ['anak_1', 'Sub Category 1'], ['anak_2', 'Sub Category 2'], ['anak_3', 'Sub Category 3']]
const NO_CATS: Record<CatField, string> = { induk: '', anak_1: '', anak_2: '', anak_3: '' }

/** A group of fields of the form. */
function Group({ title, hint, children, className }: { title: string; hint?: string; children: ReactNode; className?: string }) {
  return (
    <section className={cn('rounded-lg border bg-card', className)}>
      <div className="border-b px-4 py-2.5"><h3 className="text-sm font-semibold">{title}</h3>{hint && <p className="text-xs text-muted-foreground">{hint}</p>}</div>
      <div className="space-y-4 p-4">{children}</div>
    </section>
  )
}

/** A field: its label, what is wrong with it, or a hint. */
function Field({ id, label, required, error, hint, children, className }: { id?: string; label: string; required?: boolean; error?: string | null; hint?: ReactNode; children: ReactNode; className?: string }) {
  return (
    <div className={cn('min-w-0 space-y-1.5', className)}>
      <Label htmlFor={id}>{label}{required && <span className="text-destructive"> *</span>}</Label>
      {children}
      {error ? <p className="text-xs text-destructive">{error}</p> : hint ? <p className="text-xs text-muted-foreground">{hint}</p> : null}
    </div>
  )
}

/** An on / off choice with what it means. */
function Toggle({ checked, onChange, label, hint }: { checked: boolean; onChange: (v: boolean) => void; label: string; hint: string }) {
  return (
    <label className="flex cursor-pointer items-center justify-between gap-3">
      <span><span className="block text-sm font-medium">{label}</span><span className="block text-xs text-muted-foreground">{hint}</span></span>
      <input type="checkbox" role="switch" aria-label={label} className="peer sr-only" checked={checked} onChange={(e) => onChange(e.target.checked)} />
      <span aria-hidden="true" className="relative h-5 w-9 shrink-0 rounded-full bg-muted-foreground/30 transition-colors after:absolute after:left-0.5 after:top-0.5 after:size-4 after:rounded-full after:bg-white after:shadow after:transition-transform peer-checked:bg-primary peer-checked:after:translate-x-4 peer-focus-visible:ring-2 peer-focus-visible:ring-primary/30" />
    </label>
  )
}

/**
 * Form tambah/ubah Master Barang — kolomnya mengikuti DATA.xlsx DATABASE UTAMA
 * (Kode Barang, Kategori Induk/Anak 1/2/3, Deskripsi, UOM, Perlu Blueprint?,
 * LETAK GUDANG, LETAK RAK, BLUEPRINT 3D VIEW, LEAD TIME).
 */
export function ItemFormModal({ open, onClose, item, initial, onCreated }: Props) {
  const isEdit = !!item
  const create = useCreateItem()
  const update = useUpdateItem(item?.id ?? 0)
  const { data: options } = useItemOptions()
  const { data: warehouses } = useWarehouses()

  const [code, setCode] = useState('')
  const [description, setDescription] = useState('')
  // Kategori Induk / Anak 1 / 2 / 3: each picked from its own fixed list
  const [cats, setCats] = useState<Record<CatField, string>>(NO_CATS)
  const [unitId, setUnitId] = useState<number | ''>('')
  const [needsBlueprint, setNeedsBlueprint] = useState(false)
  const [leadTime, setLeadTime] = useState<number | ''>('')
  const [warehouseId, setWarehouseId] = useState<number | ''>('')
  const [locationId, setLocationId] = useState<number | ''>('')
  const [blueprint3d, setBlueprint3d] = useState('')
  const [isActive, setIsActive] = useState(true)
  const [kind, setKind] = useState<'BARANG' | 'JASA' | 'LIQUID'>('BARANG')
  const [err, setErr] = useState<string | null>(null)
  // the fields found wrong at Save, until they are changed
  const [bad, setBad] = useState<{ code?: string; description?: string; alt?: string }>({})
  const codeInput = useRef<HTMLInputElement>(null)
  // optional: one alternative unit with this item's own ratio (1 BOX = 12 PCS of this item)
  const [altUnitId, setAltUnitId] = useState<number | ''>('')
  const [altRatio, setAltRatio] = useState('')
  const uomAct = useUomActions()
  // its other names (technical, vendor, warehouse)
  const [names, setNames] = useState<NameRow[]>([])
  const saveNames = useSaveItemNames()

  // the units its Main Category allows (Master UOM › Parent Category), in that order; none set: the fixed list
  const rule = cats.induk ? options?.uom_rules?.[cats.induk] : undefined
  const allowed = useMemo(() => {
    const all = options?.uom ?? []
    if (rule) return rule.unit_ids.map((id) => all.find((u) => u.id === id)).filter((u): u is NonNullable<typeof u> => !!u)
    const fixed = options?.uom_fixed
    return fixed ? all.filter((u) => fixed.includes(u.id)) : all
  }, [options, rule])
  const altChoices = allowed.filter((u) => u.id !== unitId && u.kind === 'PER_ITEM')
  const unitCode = (id: number | '') => options?.uom?.find((u) => u.id === id)?.code ?? item?.unit?.code ?? ''

  const { data: locations } = useWarehouseLocations(warehouseId || null)

  useEffect(() => {
    if (!open) return
    setCode(item?.code ?? '')
    setDescription(item?.description ?? initial?.description ?? '')
    const b = item?.category_breakdown
    setCats({ induk: b?.induk ?? '', anak_1: b?.anak_1 ?? '', anak_2: b?.anak_2 ?? '', anak_3: b?.anak_3 ?? '' })
    setUnitId(item?.unit?.id ?? '')
    setNeedsBlueprint(item?.needs_blueprint ?? false)
    setLeadTime(item?.lead_time_days ?? '')
    setWarehouseId(item?.default_warehouse?.id ?? '')
    setLocationId(item?.default_location?.id ?? '')
    setBlueprint3d(item?.blueprint_3d_ref ?? '')
    setIsActive(item?.is_active ?? true)
    setKind(item?.product_kind ?? initial?.kind ?? 'BARANG')
    setErr(null)
    setBad({})
    setAltUnitId('')
    setAltRatio('')
    setNames((item?.names ?? []).map((n) => ({ id: n.id, kind: n.kind, name: n.name, vendor_id: n.vendor_id })))
  }, [open, item]) // eslint-disable-line react-hooks/exhaustive-deps

  // a new item starts with its category's default unit; a unit the new category does not allow is cleared
  function chooseCategory(field: CatField, value: string) {
    setCats((c) => ({ ...c, [field]: value }))
    if (field !== 'induk') return
    const next = value ? options?.uom_rules?.[value] : undefined
    if (!next) return
    if (!isEdit && (unitId === '' || !next.unit_ids.includes(unitId as number)) && next.default_unit_id) setUnitId(next.default_unit_id)
    else if (unitId !== '' && !next.unit_ids.includes(unitId as number) && unitId !== item?.unit?.id) setUnitId('')
  }

  const pending = create.isPending || update.isPending || uomAct.saveItemConversion.isPending || saveNames.isPending

  /** another: the form stays open for the next product, keeping its category, unit and place */
  function submit(another = false) {
    setErr(null)
    const ratio = Number(altRatio.trim().replace(',', '.'))
    const wrong = {
      ...(!code.trim() ? { code: 'Fill in the product code.' } : {}),
      ...(!description.trim() ? { description: 'Fill in the product name.' } : {}),
      ...(kind !== 'JASA' && altUnitId && !(ratio > 0) ? { alt: 'Fill in how many of the main unit one alternative unit holds.' } : {}),
    }
    setBad(wrong)
    const first = Object.values(wrong)[0]
    if (first) {
      invalidTo(setErr, first, wrong.code ? 'it-code' : wrong.description ? 'it-name' : 'Alternative unit ratio')
      return
    }
    const finishCreate = (made: Item) => {
      if (!another) { onCreated?.(made); onClose(); return }
      setCode(''); setDescription(''); setNames([]); setAltUnitId(''); setAltRatio(''); setBlueprint3d('')
      codeInput.current?.focus()
    }
    // after the item is saved: its own ratio for the alternative unit (validated on the server)
    const keep = names.map((n) => ({ ...n, name: n.name.trim() })).filter((n) => n.name)
    const before = JSON.stringify((item?.names ?? []).map((n) => [n.id, n.kind, n.name, n.vendor_id]))
    const withNames = (saved: Item, done: () => void) => {
      if (JSON.stringify(keep.map((n) => [n.id, n.kind, n.name, n.vendor_id])) === before) return done()
      saveNames.mutate({ itemId: saved.id, aliases: keep }, { onSuccess: done, onError: (e) => setErr(`Item saved, but its other names were not: ${apiErrorMessage(e)}`) })
    }
    const withAlt = (saved: Item, finish: () => void) => {
      const done = () => withNames(saved, finish)
      if (!altUnitId || kind === 'JASA') return done()
      uomAct.saveItemConversion.mutate({ itemId: saved.id, unit_id: altUnitId, ratio }, {
        onSuccess: done,
        onError: (e) => setErr(`Item saved, but the alternative unit was not: ${apiErrorMessage(e)}`),
      })
    }
    const payload = {
      code: code.trim(),
      description: description.trim(),
      accurate_category_induk: cats.induk || null,
      accurate_category_anak_1: cats.anak_1 || null,
      accurate_category_anak_2: cats.anak_2 || null,
      accurate_category_anak_3: cats.anak_3 || null,
      unit_id: kind === 'JASA' ? null : unitId || null,
      needs_blueprint: needsBlueprint,
      lead_time_days: leadTime === '' ? null : Number(leadTime),
      default_warehouse_id: warehouseId || null,
      default_location_id: locationId || null,
      blueprint_3d_ref: blueprint3d.trim() || null,
      is_active: isActive,
      product_kind: kind,
    }
    const mutation = isEdit ? update.mutate(payload, { onSuccess: (saved) => withAlt(saved ?? item!, onClose), onError: (e) => setErr(apiErrorMessage(e)) })
      : create.mutate(payload, { onSuccess: (made) => withAlt(made, () => finishCreate(made)), onError: (e) => setErr(apiErrorMessage(e)) })
    return mutation
  }

  const unitWarning = isEdit && item?.unit && unitId === item.unit.id && rule && !rule.unit_ids.includes(item.unit.id)
    ? `${item.unit.code} is not a unit of ${cats.induk}; it stays, but a new unit must be one of the list.` : null
  return (
    <Modal page
      form
      open={open}
      onClose={onClose}
      title={isEdit ? `Edit Product · ${item?.code}` : 'New Product'}
      footer={
        <>
          {err && <p role="alert" className="mr-auto min-w-0 text-sm text-destructive max-sm:w-full">{err}</p>}
          <Button variant="outline" size="sm" onClick={onClose}>Cancel</Button>
          {!isEdit && !onCreated && <Button variant="outline" size="sm" disabled={pending} onClick={() => submit(true)}>Save & add another</Button>}
          <Button size="sm" disabled={pending} onClick={() => submit()}>{pending && <Loader2 className="size-4 animate-spin" />} {pending ? 'Saving…' : 'Save'}</Button>
        </>
      }
    >
      <div className="mx-auto grid max-w-6xl gap-4 lg:grid-cols-[minmax(0,1fr)_21rem] lg:items-start">
        {/* what it is */}
        <div className="space-y-4">
          <Group title="Product">
            <div className="flex gap-1 rounded-lg border bg-muted/40 p-1 sm:max-w-md" role="radiogroup" aria-label="Product type">
              {([['BARANG', 'Goods', 'has stock', Package], ['LIQUID', 'Liquid', 'has stock', Package], ['JASA', 'Services', 'no stock', Wrench]] as const).map(([k, label, hint, Icon]) => (
                <button key={k} type="button" role="radio" aria-checked={kind === k} onClick={() => setKind(k)}
                  className={cn('flex min-w-0 flex-1 items-center justify-center gap-2 rounded-md px-2 py-1.5 text-sm transition-colors', kind === k ? 'bg-card font-semibold text-primary shadow-sm ring-1 ring-border' : 'text-muted-foreground hover:text-foreground')}>
                  <Icon className="size-4" />{label} <span className="text-xs font-normal text-muted-foreground">{hint}</span>
                </button>
              ))}
            </div>
            <div className="grid gap-4 sm:grid-cols-2">
              <Field id="it-code" label="Product code" required error={bad.code}>
                <Input id="it-code" ref={codeInput} autoFocus={!isEdit} value={code} aria-invalid={!!bad.code} className={cn(bad.code && 'border-destructive')} onChange={(e) => { setCode(e.target.value); setBad((b) => ({ ...b, code: undefined })) }} placeholder="e.g. PUI.0019" />
              </Field>
              {kind !== 'JASA' && <Field id="it-unit" label="Unit (UOM)" hint={unitWarning ? <span className="text-amber-700">{unitWarning}</span> : rule ? `Units of ${cats.induk}` : undefined}>
                <Select id="it-unit" value={unitId} onChange={(e) => setUnitId(e.target.value ? Number(e.target.value) : '')}>
                  <option value="">Select…</option>
                  {/* an Accurate item may have a UOM outside the list: it stays selectable for that item */}
                  {item?.unit && !allowed.some((u) => u.id === item.unit!.id) && <option value={item.unit.id}>{item.unit.code} (current)</option>}
                  {allowed.map((u) => <option key={u.id} value={u.id}>{u.code} — {u.name}</option>)}
                </Select>
              </Field>}
              <Field id="it-name" label="Product name" required error={bad.description} className="sm:col-span-2">
                <Textarea id="it-name" rows={2} value={description} aria-invalid={!!bad.description} className={cn('min-h-0', bad.description && 'border-destructive')} onChange={(e) => { setDescription(e.target.value.replace(/\n/g, ' ')); setBad((b) => ({ ...b, description: undefined })) }} />
              </Field>
            </div>
            {kind !== 'JASA' && unitId !== '' && altChoices.length > 0 && (
              <Field label="Alternative unit" error={bad.alt} hint={`Optional. What one ${altUnitId ? unitCode(altUnitId) : 'BOX / SET / ROL'} of this item holds.`}>
                <div className="flex flex-wrap items-center gap-2 text-sm">
                  <span>1</span>
                  <div className="w-32"><Select aria-label="Alternative unit" value={altUnitId} onChange={(e) => setAltUnitId(e.target.value ? Number(e.target.value) : '')}>
                    <option value="">—</option>
                    {altChoices.map((u) => <option key={u.id} value={u.id}>{u.code}</option>)}
                  </Select></div>
                  <span>=</span>
                  <Input aria-label="Alternative unit ratio" className={cn('w-24 text-right tabular-nums', bad.alt && 'border-destructive')} inputMode="decimal" disabled={!altUnitId} value={altRatio} onChange={(e) => { setAltRatio(e.target.value); setBad((b) => ({ ...b, alt: undefined })) }} placeholder="12" />
                  <span>{unitCode(unitId)}</span>
                </div>
              </Field>
            )}
          </Group>

          <Group title="Category">
            <div className="grid gap-4 sm:grid-cols-2">
              {CAT_FIELDS.map(([field, label]) => {
                const choices = options?.[field] ?? []
                const current = cats[field]
                return (
                  <Field key={field} id={`it-${field}`} label={label}>
                    <SearchSelect id={`it-${field}`} aria-label={label} value={current} onChange={(v) => chooseCategory(field, v)}
                      options={[...(current && !choices.includes(current) ? [current] : []), ...choices].map((o) => ({ value: o, label: o }))} />
                  </Field>
                )
              })}
            </div>
          </Group>

          <Group title="Other names" hint="What technicians, vendors and the warehouse call it. Every search finds it by any of these.">
            <ItemNamesEditor rows={names} onChange={setNames} />
          </Group>
        </div>

        {/* where it is and how it is handled */}
        <div className="space-y-4">
          <Group title="Status"><Toggle checked={isActive} onChange={setIsActive} label="Active" hint="Can be requested, bought and used" /></Group>
          {kind !== 'JASA' && (
            <Group title="Storage">
              <Field id="it-wh" label="Warehouse">
                <Select id="it-wh" value={warehouseId} onChange={(e) => { setWarehouseId(e.target.value ? Number(e.target.value) : ''); setLocationId('') }}>
                  <option value="">Select…</option>
                  {warehouses?.map((w) => <option key={w.id} value={w.id}>{w.code}{w.name && w.name !== w.code ? ` — ${w.name}` : ''}</option>)}
                </Select>
              </Field>
              <Field id="it-rack" label="Rack" hint={!warehouseId ? 'Select the warehouse first.' : undefined}>
                <SearchSelect id="it-rack" aria-label="Rack" value={locationId === '' ? '' : String(locationId)} disabled={!warehouseId} onChange={(v) => setLocationId(v ? Number(v) : '')}
                  options={(locations ?? []).map((l) => ({ value: String(l.id), label: l.description && l.description !== l.code ? `${l.code} — ${l.description}` : l.code }))} />
              </Field>
            </Group>
          )}
          <Group title="Planning">
            <Field id="it-lead" label="Lead time">
              <div className="flex items-center gap-2"><Input id="it-lead" type="number" min={0} className="w-28 text-right tabular-nums" value={leadTime} onChange={(e) => setLeadTime(e.target.value === '' ? '' : Number(e.target.value))} /><span className="text-sm text-muted-foreground">days</span></div>
            </Field>
          </Group>
          {kind !== 'JASA' && (
            <Group title="Blueprint">
              <Toggle checked={needsBlueprint} onChange={setNeedsBlueprint} label="Needs a blueprint" hint="A drawing is required for this product" />
              {(needsBlueprint || blueprint3d) && (
                <Field id="it-3d" label="3D view reference"><Input id="it-3d" value={blueprint3d} onChange={(e) => setBlueprint3d(e.target.value)} placeholder="Code or link" /></Field>
              )}
            </Group>
          )}
        </div>
      </div>
    </Modal>
  )
}
