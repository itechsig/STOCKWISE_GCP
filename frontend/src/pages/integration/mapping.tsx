import { useMemo, useState } from 'react'
import { useQuery, useQueryClient } from '@tanstack/react-query'
import { ArrowRight, GripVertical, Plus, SlidersHorizontal, Trash2, X } from 'lucide-react'
import { sampleKey, useCatalog, useChange, type CatalogField, type FieldMap, type Integration, type Mapping, type MappingBody, type Transform, type TryResult } from '@/features/integration/api'
import { cn } from '@/lib/utils'
import { confirmDialog } from '@/components/ui/confirm'
import { Badge } from '@/components/ui/badge'
import { Button } from '@/components/ui/button'
import { Input } from '@/components/ui/input'
import { Modal } from '@/components/ui/modal'
import { Select } from '@/components/ui/select'
import { Textarea } from '@/components/ui/textarea'
import { Check, Empty, Field, fromPairs, JsonView, PairsEditor, Section, toPairs } from './common'

export function MappingsPanel({ integration, readOnly }: { integration: Integration; readOnly?: boolean }) {
  const { data: catalog } = useCatalog()
  const [edit, setEdit] = useState<Mapping | 'new' | null>(null)
  const remove = useChange('Deleted.')
  const label = (m: Mapping) => (m.direction === 'IN' ? catalog?.in_entities : catalog?.out_entities)?.find((e) => e.key === m.entity)?.label ?? m.entity
  const add = !readOnly && <Button size="sm" onClick={() => setEdit('new')}>Add mapping</Button>
  return (
    <Section title="Field mapping" actions={integration.mappings.length > 0 && add}>
      {integration.mappings.length === 0 ? <Empty action={add}>No mapping yet: which field there is which field in STOCKWISE?</Empty> : (
        <ul className="divide-y">
          {integration.mappings.map((m) => (
            <li key={m.id} className="flex items-center gap-2 py-2 first:pt-0 last:pb-0">
              <button type="button" disabled={readOnly} className="min-w-0 flex-1 rounded px-1 py-1 text-left hover:bg-muted" onClick={() => setEdit(m)}>
                <span className="block truncate text-sm font-medium">{m.name}</span>
                <span className="block truncate text-xs text-muted-foreground">{m.direction === 'IN' ? `Into ${label(m)}` : `${label(m)} out`} · {m.fields.length} fields</span>
              </button>
              {!m.is_active && <Badge variant="neutral">Off</Badge>}
              {!readOnly && <Button size="icon" variant="ghost" aria-label={`Delete ${m.name}`} onClick={async () => { if (await confirmDialog({ message: `Delete mapping "${m.name}"?`, danger: true })) remove.mutate({ method: 'delete', path: `/${integration.id}/mappings/${m.id}` }) }}><Trash2 className="size-4" /></Button>}
            </li>
          ))}
        </ul>
      )}
      {edit && <MappingEditor integration={integration} mapping={edit === 'new' ? null : edit} onClose={() => setEdit(null)} />}
    </Section>
  )
}

const row = (f: CatalogField | null): FieldMap => ({ source_path: null, target_field: f?.path ?? '', data_type: f?.type ?? 'string', transforms: null, static_value: null, default_value: null, is_required: f?.required ?? false, condition: null })
const used = (f: FieldMap) => !!(f.source_path || f.static_value || f.default_value || f.transforms?.length)
const plain = (s: string) => s.toLowerCase().replace(/[^a-z0-9]/g, '')
// names other systems often use for our fields
const ALIAS: Record<string, string[]> = {
  external_id: ['id', 'uuid'], code: ['sku', 'productcode', 'itemcode', 'no', 'number', 'kode'], name: ['productname', 'itemname', 'description', 'title', 'nama'], unit: ['uom', 'satuan', 'unitcode'],
  category: ['kategori', 'categoryname', 'group'], phone: ['telephone', 'mobile', 'telepon', 'tlp'], address: ['alamat', 'street'], tax_no: ['npwp', 'vat', 'taxid'], is_active: ['active', 'isactive', 'enabled'],
  order_number: ['ordernumber', 'orderno', 'sonumber', 'sono', 'salesorder', 'reference', 'referenceno', 'referencenumber', 'externalref'], delivery_number: ['deliveryno', 'tripnumber', 'shipmentnumber', 'requestnumber', 'ticketnumber'],
  status: ['state', 'deliverystatus'], happened_at: ['statusupdatedat', 'statuschangedat', 'updatedat'], driver: ['drivername', 'supir', 'sopir'], vehicle: ['plate', 'platenumber', 'licenseplate', 'nopol', 'vehicleplate'],
  received_by: ['receivedby', 'receivername', 'recipient', 'penerima'], note: ['notes', 'remarks', 'keterangan', 'catatan'],
}

function MappingEditor({ integration, mapping, onClose }: { integration: Integration; mapping: Mapping | null; onClose: () => void }) {
  const { data: catalog } = useCatalog()
  const qc = useQueryClient()
  const { data: kept } = useQuery<TryResult | null>({ queryKey: sampleKey(integration.id), queryFn: () => null, enabled: false, initialData: () => qc.getQueryData<TryResult>(sampleKey(integration.id)) ?? null })
  const [head, setHead] = useState({ name: mapping?.name ?? '', direction: mapping?.direction ?? 'IN' as 'IN' | 'OUT', entity: mapping?.entity ?? 'items', is_active: mapping?.is_active ?? true })
  const entities = (head.direction === 'IN' ? catalog?.in_entities : catalog?.out_entities) ?? []
  const entity = entities.find((e) => e.key === head.entity)
  const [rows, setRows] = useState<FieldMap[]>(mapping?.fields ?? [])
  const [active, setActive] = useState<number | null>(null)
  const [options, setOptions] = useState<number | null>(null)
  const [over, setOver] = useState<number | null>(null)
  const [paste, setPaste] = useState<string | null>(null)
  const [own, setOwn] = useState<Record<string, unknown> | null>(null)
  const fetchable = integration.endpoints.filter((e) => e.method === 'GET')
  const [from, setFrom] = useState(String(fetchable[0]?.id ?? ''))
  const load = useChange<{ data: TryResult }>(false)
  const save = useChange('Mapping saved.')
  const preview = useChange<{ data: { sample: unknown; record: object; errors: Record<string, string> } }>(false)

  const incoming = head.direction === 'IN'
  const sample = incoming ? own ?? kept?.sample ?? null : null
  // into STOCKWISE every field of the master has its place; out of it the names are the other system's
  const shown = useMemo(() => (incoming ? (entity?.fields ?? []).map((f) => rows.find((r) => r.target_field === f.path) ?? row(f)) : rows), [incoming, entity, rows])
  const sources = useMemo(() => {
    if (!incoming) return entity?.fields.map((f) => f.path) ?? []
    const known = own ? pathsOf(own) : kept?.paths ?? []
    return [...new Set([...known, ...rows.map((r) => r.source_path).filter((x): x is string => !!x)])]
  }, [incoming, entity, own, kept, rows])
  const put = (i: number, patch: Partial<FieldMap>) => setRows(shown.map((r, n) => (n === i ? { ...r, ...patch } : r)))
  const connect = (path: string, i = active ?? shown.findIndex((r) => !used(r))) => {
    if (!incoming && (i < 0 || !shown[i])) return setRows([...shown, { ...row(null), source_path: path, target_field: path.replace(/\[\*\]/g, ''), data_type: entity?.fields.find((f) => f.path === path)?.type ?? 'string' }])
    if (i < 0) return
    put(i, { source_path: path, ...(shown[i].target_field ? {} : { target_field: path.replace(/\[\*\]/g, '') }) })
    setActive(null)
  }
  const auto = () => {
    if (!incoming) {
      const have = new Set(shown.map((r) => r.source_path))
      return setRows([...shown, ...(entity?.fields ?? []).filter((f) => !f.path.includes('[*]') && f.type !== 'json' && !have.has(f.path)).map((f) => ({ ...row(null), source_path: f.path, target_field: f.path, data_type: f.type }))])
    }
    setRows(shown.map((r) => (used(r) ? r : { ...r, source_path: sources.find((s) => plain(s) === plain(r.target_field)) ?? sources.find((s) => ALIAS[r.target_field]?.includes(plain(s))) ?? null })))
  }
  const fields = shown.filter(used).filter((r) => r.target_field)
  const body: MappingBody & { sample?: unknown } = { ...head, fields }
  const missing = incoming ? (entity?.fields ?? []).filter((f) => f.required && !fields.some((r) => r.target_field === f.path)).map((f) => f.path) : []
  const result = preview.data?.data

  return (
    <Modal open page onClose={onClose} title={mapping?.name ?? 'New mapping'} footer={<>
      {missing.length > 0 && fields.length > 0 && <span className="mr-auto text-sm text-amber-700">Still needed: {missing.join(', ')}</span>}
      <Button size="sm" variant="outline" onClick={onClose}>Cancel</Button>
      <Button size="sm" disabled={!head.name.trim() || !fields.length || missing.length > 0 || save.isPending} onClick={() => save.mutate({ method: mapping ? 'put' : 'post', path: `/${integration.id}/mappings${mapping ? `/${mapping.id}` : ''}`, body }, { onSuccess: onClose })}>Save mapping</Button></>}>
      <div className="mx-auto max-w-7xl space-y-4">
        <div className="grid items-end gap-4 rounded-lg border bg-card p-4 sm:grid-cols-2 lg:grid-cols-[minmax(0,1fr)_14rem_14rem_auto]">
          <Field label="Name *" htmlFor="mp-name"><Input id="mp-name" maxLength={120} value={head.name} onChange={(e) => setHead({ ...head, name: e.target.value })} placeholder="e.g. Products to items" /></Field>
          <Field label="Direction" htmlFor="mp-dir"><Select id="mp-dir" disabled={!!mapping} value={head.direction} onChange={(e) => { setHead({ ...head, direction: e.target.value as 'IN' | 'OUT', entity: 'items' }); setRows([]); setActive(null) }}><option value="IN">Into STOCKWISE</option><option value="OUT">Out of STOCKWISE</option></Select></Field>
          <Field label="Data" htmlFor="mp-ent"><Select id="mp-ent" disabled={!!mapping} value={head.entity} onChange={(e) => { setHead({ ...head, entity: e.target.value }); setRows([]); setActive(null) }}>{entities.map((e) => <option key={e.key} value={e.key}>{e.label}</option>)}</Select></Field>
          <div className="flex h-9 items-center"><Check label="Active" checked={head.is_active} onChange={(v) => setHead({ ...head, is_active: v })} /></div>
        </div>

        <div className="grid gap-4 lg:grid-cols-[20rem_minmax(0,1fr)]">
          <Section title={incoming ? integration.system_name || integration.name : 'STOCKWISE'} actions={incoming && sample && <Button size="sm" variant="ghost" onClick={() => { setOwn(null); qc.setQueryData(sampleKey(integration.id), null) }}>Other sample</Button>}>
            {incoming && !sample && (
              <div className="mb-3 space-y-2">
                {fetchable.length > 0 && <div className="flex gap-2"><div className="min-w-0 flex-1"><Select aria-label="Sample from request" value={from} onChange={(e) => setFrom(e.target.value)}>{fetchable.map((e) => <option key={e.id} value={e.id}>{e.name}</option>)}</Select></div>
                  <Button size="sm" className="h-9" disabled={load.isPending} onClick={() => { const e = fetchable.find((x) => String(x.id) === from); if (e) load.mutate({ path: `/${integration.id}/try`, body: { ...e, endpoint_id: e.id } }, { onSuccess: (r) => qc.setQueryData(sampleKey(integration.id), r.data.sample ? r.data : null) }) }}>Get sample</Button></div>}
                {load.data && !load.data.data.sample && <p role="alert" className="text-sm text-destructive">{load.data.data.error ?? 'The answer has no record.'}</p>}
                <Button size="sm" variant="outline" onClick={() => setPaste('')}>Paste a JSON sample</Button>
              </div>
            )}
            {sources.length === 0 ? !incoming && <p className="text-sm text-muted-foreground">No fields.</p> : (
              <ul className="max-h-[60vh] space-y-1 overflow-y-auto" aria-label="Source fields">
                {sources.map((p) => {
                  const taken = shown.some((r) => r.source_path === p)
                  return (
                    <li key={p}><button type="button" draggable onDragStart={(e) => e.dataTransfer.setData('text/plain', p)} onClick={() => connect(p)}
                      className={cn('flex w-full cursor-grab items-center gap-1.5 rounded-md border px-2 py-1.5 text-left font-mono text-xs hover:border-primary', taken && 'border-primary/30 bg-primary/5')}>
                      <GripVertical className="size-3.5 shrink-0 text-muted-foreground" /><span className="min-w-0 flex-1 truncate" title={p}>{p}</span>
                      {sample && <span className="max-w-24 shrink-0 truncate font-sans text-muted-foreground">{short(valueAt(sample, p))}</span>}
                    </button></li>
                  )
                })}
              </ul>
            )}
          </Section>

          <Section title={incoming ? `STOCKWISE ${entity?.label ?? ''}` : integration.system_name || integration.name}
            actions={<Button size="sm" variant="outline" disabled={sources.length === 0} onClick={auto}>{incoming ? 'Match by name' : 'Add all fields'}</Button>}>
            <ul className="space-y-2">
              {shown.map((r, i) => {
                const def = incoming ? entity?.fields[i] : null
                const extras = [r.static_value && !r.source_path && 'fixed value', r.default_value && 'default', ...(r.transforms ?? []).map((t) => catalog?.functions.find((f) => f.fn === t.fn)?.label.toLowerCase()), r.condition && 'condition'].filter(Boolean)
                return (
                  <li key={incoming ? r.target_field : i} className={cn('rounded-md border p-2', active === i && 'border-primary ring-2 ring-primary/20')}>
                    <div className="flex flex-wrap items-center gap-2 md:flex-nowrap">
                      <button type="button" aria-label={`Source of ${r.target_field || `field ${i + 1}`}`} onClick={() => setActive(active === i ? null : i)} onDragOver={(e) => { e.preventDefault(); setOver(i) }} onDragLeave={() => setOver(null)} onDrop={(e) => { e.preventDefault(); setOver(null); connect(e.dataTransfer.getData('text/plain'), i) }}
                        className={cn('flex h-9 min-w-0 flex-1 basis-40 items-center rounded-md border border-dashed px-2 text-left font-mono text-xs', r.source_path ? 'border-solid border-primary/30 bg-primary/5' : 'text-muted-foreground', over === i && 'border-primary bg-primary/10')}>
                        <span className="min-w-0 flex-1 truncate">{r.source_path ?? (r.static_value ? `"${r.static_value}"` : active === i ? 'Choose a field on the left' : 'Drop or choose a field')}</span>
                        {r.source_path && <X role="button" aria-label={`Disconnect ${r.target_field}`} className="size-4 shrink-0 text-muted-foreground hover:text-foreground" onClick={(e) => { e.stopPropagation(); put(i, { source_path: null }) }} />}
                      </button>
                      <ArrowRight className="hidden size-4 shrink-0 text-muted-foreground md:block" />
                      {incoming ? <div className="min-w-0 flex-1 basis-40"><p className="truncate text-sm font-medium">{r.target_field}{def?.required && ' *'}</p><p className="truncate text-xs text-muted-foreground" title={def?.label}>{def?.label}</p></div>
                        : <Input aria-label={`Target field ${i + 1}`} className="flex-1 basis-40 font-mono" value={r.target_field} placeholder="field.name" onChange={(e) => put(i, { target_field: e.target.value })} />}
                      {!incoming && <div className="w-28 shrink-0"><Select aria-label={`Type of ${r.target_field}`} value={r.data_type} onChange={(e) => put(i, { data_type: e.target.value })}>{catalog?.types.map((t) => <option key={t}>{t}</option>)}</Select></div>}
                      <Button type="button" size="icon" variant="ghost" aria-label={`Rules of ${r.target_field || `field ${i + 1}`}`} aria-expanded={options === i} onClick={() => setOptions(options === i ? null : i)}><SlidersHorizontal className={cn('size-4', extras.length > 0 && 'text-primary')} /></Button>
                      {!incoming && <Button type="button" size="icon" variant="ghost" aria-label={`Remove field ${i + 1}`} onClick={() => { setRows(shown.filter((_, n) => n !== i)); setOptions(null); setActive(null) }}><Trash2 className="size-4" /></Button>}
                    </div>
                    {options === i ? <FieldRules field={r} sources={sources} onChange={(p) => put(i, p)} /> : extras.length > 0 && <p className="mt-1 px-1 text-xs text-muted-foreground">{extras.join(' · ')}</p>}
                  </li>
                )
              })}
            </ul>
            {!incoming && <Button type="button" size="sm" variant="outline" className="mt-3" onClick={() => { setRows([...shown, row(null)]); setActive(shown.length) }}><Plus className="size-4" /> Add field</Button>}
          </Section>
        </div>

        <Section title="Preview" actions={<Button size="sm" variant="outline" disabled={!fields.length || !head.name.trim() || missing.length > 0 || (incoming && !sample) || preview.isPending} onClick={() => preview.mutate({ path: `/${integration.id}/mappings/preview`, body: { ...body, sample } })}>Try with {incoming ? 'the sample' : 'a real record'}</Button>}>
          {!result ? <p className="text-sm text-muted-foreground">Nothing is saved or sent by trying.</p> : (
            <div className="space-y-3">
              {Object.entries(result.errors).map(([k, v]) => <p key={k} role="alert" className="text-sm text-destructive"><span className="font-medium">{k}</span>: {v}</p>)}
              <div className="grid gap-3 md:grid-cols-2"><JsonView value={result.sample} /><JsonView value={result.record} /></div>
            </div>
          )}
        </Section>
      </div>
      {paste !== null && <PasteSample onClose={() => setPaste(null)} onUse={(v) => { setOwn(v); setPaste(null) }} />}
    </Modal>
  )
}

function PasteSample({ onUse, onClose }: { onUse: (v: Record<string, unknown>) => void; onClose: () => void }) {
  const [text, setText] = useState('')
  let value: unknown = null
  try { value = JSON.parse(text) } catch { /* shown below */ }
  if (Array.isArray(value)) value = value[0]
  const good = !!value && typeof value === 'object'
  return (
    <Modal open onClose={onClose} title="JSON sample of one record" className="max-w-2xl" footer={<><Button size="sm" variant="outline" onClick={onClose}>Cancel</Button><Button size="sm" disabled={!good} onClick={() => onUse(value as Record<string, unknown>)}>Use</Button></>}>
      <Textarea aria-label="JSON sample" autoFocus spellCheck={false} className="min-h-56 font-mono text-xs" value={text} onChange={(e) => setText(e.target.value)} placeholder='{ "product_code": "A1", "product_name": "Bolt" }' />
      {text.trim() && !good && <p role="alert" className="mt-1 text-xs text-destructive">This is not a JSON object.</p>}
    </Modal>
  )
}

const OPERATORS: Record<string, string> = { equals: 'is', not_equals: 'is not', contains: 'contains', greater: 'is more than', less: 'is less than', filled: 'is filled', empty: 'is empty', in: 'is one of (a, b)' }
const ARGS: Record<string, string> = { text: 'Text', search: 'Find', start: 'From position (0 = first)', length: 'Length', separator: 'Separator', index: 'Part number', path: 'Field', number: 'Number', from: 'From', to: 'To', otherwise: 'Any other code becomes' }

function FieldRules({ field, sources, onChange }: { field: FieldMap; sources: string[]; onChange: (p: Partial<FieldMap>) => void }) {
  const { data: catalog } = useCatalog()
  const list = field.transforms ?? []
  const set = (n: number, p: Partial<Transform>) => onChange({ transforms: list.map((t, k) => (k === n ? { ...t, ...p } : t)) })
  const c = field.condition
  const name = field.target_field
  return (
    <div className="mt-2 space-y-4 border-t p-2 pt-3">
      <div className="grid items-end gap-3 sm:grid-cols-3">
        <Field label="Fixed value"><Input aria-label={`Fixed value of ${name}`} disabled={!!field.source_path} value={field.static_value ?? ''} onChange={(e) => onChange({ static_value: e.target.value || null })} /></Field>
        <Field label="When empty, use"><Input aria-label={`Default of ${name}`} value={field.default_value ?? ''} onChange={(e) => onChange({ default_value: e.target.value || null })} /></Field>
        <div className="flex h-9 items-center"><Check label="Must be filled" checked={field.is_required} onChange={(v) => onChange({ is_required: v })} /></div>
      </div>
      <div className="space-y-2">
        {list.map((t, n) => {
          const def = catalog?.functions.find((f) => f.fn === t.fn)
          return (
            <div key={n} className="rounded-md bg-muted/40 p-2">
              <div className="flex flex-wrap items-end gap-2">
                <div className="w-52"><Select aria-label={`Change ${n + 1}`} value={t.fn} onChange={(e) => onChange({ transforms: list.map((x, k) => (k === n ? { fn: e.target.value } : x)) })}>{catalog?.functions.map((f) => <option key={f.fn} value={f.fn}>{f.label}</option>)}</Select></div>
                {def?.args.filter((a) => a !== 'map').map((a) => <div key={a} className="min-w-32 flex-1"><Input aria-label={ARGS[a] ?? a} title={ARGS[a] ?? a} list={a === 'path' ? 'mp-sources' : undefined}
                  placeholder={t.fn.startsWith('date_') ? (t.fn === 'date_format' ? 'd/m/Y' : 'Y-m-d') : t.fn === 'convert_unit' ? `${ARGS[a]} unit (e.g. ${a === 'from' ? 'KG' : 'GR'})` : ARGS[a] ?? a} value={String(t[a] ?? '')} onChange={(e) => set(n, { [a]: e.target.value })} /></div>)}
                <Button type="button" size="icon" variant="ghost" aria-label={`Remove change ${n + 1}`} onClick={() => onChange({ transforms: list.filter((_, k) => k !== n) })}><Trash2 className="size-4" /></Button>
              </div>
              {t.fn === 'code_map' && <CodeMap value={t.map as Record<string, string> | undefined} onChange={(map) => set(n, { map })} />}
            </div>
          )
        })}
        <Button type="button" size="sm" variant="outline" onClick={() => onChange({ transforms: [...list, { fn: 'trim' }] })}><Plus className="size-4" /> Add change</Button>
      </div>
      <div className="flex flex-wrap items-center gap-2">
        <Check label="Only when" checked={!!c} onChange={(v) => onChange({ condition: v ? { path: field.source_path ?? sources[0] ?? '', op: 'filled' } : null })} />
        {c && <>
          <Input aria-label="Condition field" list="mp-sources" className="w-44 font-mono" value={c.path} onChange={(e) => onChange({ condition: { ...c, path: e.target.value } })} />
          <div className="w-40"><Select aria-label="Condition" value={c.op} onChange={(e) => onChange({ condition: { ...c, op: e.target.value } })}>{catalog?.operators.map((o) => <option key={o} value={o}>{OPERATORS[o] ?? o}</option>)}</Select></div>
          {!['filled', 'empty'].includes(c.op) && <Input aria-label="Condition value" className="w-40" value={c.value ?? ''} onChange={(e) => onChange({ condition: { ...c, value: e.target.value } })} />}</>}
      </div>
      <datalist id="mp-sources">{sources.map((s) => <option key={s} value={s} />)}</datalist>
    </div>
  )
}

/** keeps half-typed rows, which an object cannot hold */
function CodeMap({ value, onChange }: { value: Record<string, string> | undefined; onChange: (v: Record<string, string>) => void }) {
  const [pairs, setPairs] = useState(() => toPairs(value))
  return <div className="mt-2"><PairsEditor label="Code" names={['Their code', 'Our code']} pairs={pairs} onChange={(p) => { setPairs(p); onChange(fromPairs(p)) }} /></div>
}

/** the same paths the server names (JsonPath::paths) */
export function pathsOf(data: unknown, prefix = '', depth = 0): string[] {
  if (data === null || typeof data !== 'object' || depth > 5) return prefix ? [prefix] : []
  const entries: [string, unknown][] = Array.isArray(data) ? (data.length ? [['*', data[0]]] : []) : Object.entries(data)
  const out = entries.flatMap(([k, v]) => pathsOf(v, Array.isArray(data) ? `${prefix}[*]` : /[.[\]]/.test(k) ? `${prefix}["${k}"]` : prefix ? `${prefix}.${k}` : k, depth + 1))
  return out.length ? out.slice(0, 300) : prefix ? [prefix] : []
}
function valueAt(data: unknown, path: string): unknown {
  return [...path.matchAll(/\[\*\]|\["([^"]*)"\]|([^.[\]]+)/g)].reduce<unknown>((v, m) => (v && typeof v === 'object' ? (m[0] === '[*]' ? (v as unknown[])[0] : (v as Record<string, unknown>)[m[1] ?? m[2]]) : undefined), data)
}
const short = (v: unknown) => (v === undefined || v === null ? '' : typeof v === 'object' ? '…' : String(v))
