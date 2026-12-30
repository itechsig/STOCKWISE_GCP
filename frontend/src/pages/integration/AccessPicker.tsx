import { useEffect, useRef, useState } from 'react'
import { ChevronDown, ChevronRight, Search } from 'lucide-react'
import { fieldLabel, fieldOn, fieldsOn, pricesOn, rightsOf, withData, withField, withFields, withGroup, withPrices, type AccessData, type AccessGroup } from '@/features/integration/access'
import { SHOW_ACCOUNTING } from '@/lib/navigation'
import { Input } from '@/components/ui/input'
import { Check } from './common'

interface Props { groups: AccessGroup[]; value: string[]; onChange: (v: string[]) => void; readOnly?: boolean }

/** A tick that can also be half: some, not all. */
function Tick({ label, state, onChange, disabled }: { label: string; state: 'all' | 'some' | 'none'; onChange: (on: boolean) => void; disabled?: boolean }) {
  const ref = useRef<HTMLInputElement>(null)
  useEffect(() => { if (ref.current) ref.current.indeterminate = state === 'some' }, [state])
  return <input ref={ref} type="checkbox" aria-label={label} className="size-4 shrink-0 accent-primary" checked={state === 'all'} disabled={disabled} onChange={() => onChange(state !== 'all')} />
}

/** What another system may read and write: per module, per kind of data, per field. */
export function AccessPicker({ groups: every, value, onChange, readOnly }: Props) {
  // a hidden module is not offered; what a key already has stays in sight
  const groups = every.filter((g) => SHOW_ACCOUNTING || g.label !== 'Accounting' || rightsOf(g).some((s) => value.includes(s)))
  const [search, setSearch] = useState('')
  const [open, setOpen] = useState<string[]>([])
  const flip = (k: string) => setOpen(open.includes(k) ? open.filter((x) => x !== k) : [...open, k])
  const words = search.trim().toLowerCase()
  const hit = (s: string) => s.toLowerCase().includes(words)
  const shown = groups.map((g) => (!words || hit(g.label) ? g : {
    ...g, data: g.data.filter((d) => hit(d.label) || d.fields.some((f) => hit(fieldLabel(f.path)))), actions: g.actions.filter((a) => hit(a.label)),
  })).filter((g) => g.data.length + g.actions.length > 0)
  const all = groups.every((g) => g.data.every((d) => value.includes(d.scope)))
  const prices = pricesOn(value, groups)

  return (
    <div className="space-y-3">
      <div className="flex flex-wrap items-center gap-x-4 gap-y-2">
        <div className="relative min-w-0 flex-1 basis-52">
          <Search className="pointer-events-none absolute left-2.5 top-1/2 size-4 -translate-y-1/2 text-muted-foreground" />
          <Input aria-label="Search data or field" placeholder="Search data or field" className="pl-8" value={search} onChange={(e) => setSearch(e.target.value)} />
        </div>
        {prices !== null && <Check label="With prices" disabled={readOnly} checked={prices} onChange={(on) => onChange(withPrices(value, groups, on))} />}
        {!readOnly && <button type="button" className="text-xs text-primary hover:underline" onClick={() => onChange(all ? [] : groups.reduce((v, g) => withGroup(v, g, true), value))}>{all ? 'Clear' : 'Select all'}</button>}
      </div>
      <div className="divide-y rounded-md border">
        {shown.map((g) => {
          const full = groups.find((x) => x.label === g.label)!
          const rights = rightsOf(full)
          const n = rights.filter((s) => value.includes(s)).length
          const read = full.data.every((d) => value.includes(d.scope))
          const wide = !!words || open.includes(g.label)
          return (
            <div key={g.label} role="group" aria-label={g.label}>
              <div className="flex items-center gap-2.5 px-3">
                <Tick label={`All of ${g.label}`} disabled={readOnly} state={read ? 'all' : n ? 'some' : 'none'} onChange={(on) => onChange(withGroup(value, full, on))} />
                <button type="button" aria-expanded={wide} className="flex min-w-0 flex-1 items-center justify-between gap-2 py-2.5 text-left text-sm font-medium" onClick={() => flip(g.label)}>
                  <span className="min-w-0 truncate">{g.label}</span>
                  <span className="flex shrink-0 items-center gap-2 text-xs font-normal text-muted-foreground">{n} of {rights.length}{wide ? <ChevronDown className="size-4" /> : <ChevronRight className="size-4" />}</span>
                </button>
              </div>
              {wide && (
                <div className="space-y-1 pb-3 pl-9 pr-3">
                  {g.data.map((d) => <DataRow key={d.key} d={d} value={value} onChange={onChange} readOnly={readOnly} open={open.includes(d.key)} onFlip={() => flip(d.key)} />)}
                  {g.actions.map((a) => <div key={a.scope} className="py-1"><Check label={a.label} disabled={readOnly} checked={value.includes(a.scope)} onChange={(on) => onChange(on ? [...value, a.scope] : value.filter((s) => s !== a.scope))} /></div>)}
                </div>
              )}
            </div>
          )
        })}
        {shown.length === 0 && <p className="px-3 py-4 text-sm text-muted-foreground">Nothing found.</p>}
      </div>
    </div>
  )
}

function DataRow({ d, value, onChange, readOnly, open, onFlip }: { d: AccessData; open: boolean; onFlip: () => void } & Omit<Props, 'groups'>) {
  const on = value.includes(d.scope)
  const n = fieldsOn(value, d).length
  const box = (f: AccessData['fields'][number]) => <Check key={f.path} label={fieldLabel(f.path)} disabled={readOnly} checked={fieldOn(value, d, f)} onChange={(v) => onChange(withField(value, d, f, v))} />
  const head = d.fields.filter((f) => !f.path.includes('.'))
  const lists = [...new Set(d.fields.filter((f) => f.path.includes('.')).map((f) => f.path.split('.')[0]))]
  const grid = 'grid grid-cols-2 gap-x-4 gap-y-2 sm:grid-cols-3'
  return (
    <div>
      <div className="flex items-center justify-between gap-3 py-1">
        <Check label={d.label} disabled={readOnly} checked={on} onChange={(v) => onChange(withData(value, d, v))} />
        {on && <button type="button" aria-expanded={open} aria-label={`Fields of ${d.label}`} className="shrink-0 text-xs text-primary hover:underline" onClick={onFlip}>{n === d.fields.length ? 'All fields' : `${n} of ${d.fields.length} fields`}</button>}
      </div>
      {on && d.limit && <div className="py-1 pl-6"><Check label={d.limit.label} disabled={readOnly} checked={value.includes(d.limit.scope)} onChange={(v) => onChange(v ? [...value, d.limit!.scope] : value.filter((s) => s !== d.limit!.scope))} /></div>}
      {on && open && (
        <div role="group" aria-label={`${d.label} fields`} className="mb-2 space-y-3 rounded-md bg-muted/50 p-3">
          <div className={grid}><Check label={fieldLabel(d.names)} disabled checked onChange={() => {}} />{head.map(box)}</div>
          {lists.map((l) => <div key={l}><p className="mb-2 text-xs font-medium text-muted-foreground">{l === 'items' ? 'In each line' : fieldLabel(l)}</p><div className={grid}>{d.fields.filter((f) => f.path.startsWith(`${l}.`)).map(box)}</div></div>)}
          {!readOnly && <button type="button" className="text-xs text-primary hover:underline" onClick={() => onChange(withFields(value, d, n === d.fields.length ? [] : d.fields))}>{n === d.fields.length ? 'Clear fields' : 'Select all fields'}</button>}
        </div>
      )}
    </div>
  )
}
