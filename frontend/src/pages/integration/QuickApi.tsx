import { useState } from 'react'
import { Copy, Loader2, PlugZap } from 'lucide-react'
import { useCatalog, useChange, type Integration } from '@/features/integration/api'
import { Button } from '@/components/ui/button'
import { Input } from '@/components/ui/input'
import { Modal } from '@/components/ui/modal'
import { Select } from '@/components/ui/select'
import { cn } from '@/lib/utils'
import { Check, copy, Field } from './common'

interface Made { data: Integration; plain_key: string; example: string }
type Shown = Made & { docs?: { url: string; openapi_url: string } }

const reading = (scopes: string[]) => scopes.filter((s) => s.endsWith('.read'))
/** a choice of its own: money, and what the other system may write */
const EXTRA = [['prices.read', 'Include prices'], ['accounting.read', 'Accounting'], ['deliveries.update', 'Report deliveries (DMS)']] as const

/** An API key for another system in one step: its name and what it may read. The details can be changed later under Access & keys. */
export function QuickApi({ onClose, onOpen }: { onClose: () => void; onOpen: (id: number) => void }) {
  const { data: catalog } = useCatalog()
  const make = useChange<Made>(false)
  const docs = useChange<{ data: { url: string; openapi_url: string } }>(false)
  const [name, setName] = useState('')
  const [days, setDays] = useState('365')
  const [groups, setGroups] = useState<string[]>(['Master data', 'Inventory'])
  const [extra, setExtra] = useState<string[]>([])
  const [made, setMade] = useState<Shown | null>(null)
  const offered = (catalog?.scope_groups ?? []).filter((g) => !g.scopes.includes('prices.read'))
  const all = offered.length > 0 && offered.every((g) => groups.includes(g.label))
  const scopes = [...offered.filter((g) => groups.includes(g.label)).flatMap((g) => reading(g.scopes)), ...extra]
  const flip = (list: string[], v: string, on: boolean) => (on ? [...list, v] : list.filter((x) => x !== v))

  const create = () => make.mutate({ path: '/quick', body: { name: name.trim(), scopes, expires_in_days: days ? Number(days) : null } }, {
    onSuccess: (r) => {
      setMade(r)
      // the key is what counts: without the documentation link the rest still works
      docs.mutate({ path: `/${r.data.id}/docs-link`, body: { days: 90 } }, { onSuccess: (d) => setMade({ ...r, docs: d.data }) })
    },
  })
  if (made) return <Ready made={made} onClose={onClose} onOpen={() => onOpen(made.data.id)} />
  return (
    <Modal open onClose={onClose} title="Create API key" className="max-w-lg" footer={<><Button size="sm" variant="outline" onClick={onClose}>Cancel</Button>
      <Button size="sm" disabled={!name.trim() || scopes.length === 0 || make.isPending} onClick={create}>{make.isPending && <Loader2 className="size-4 animate-spin" />} Create</Button></>}>
      <div className="space-y-5">
        <div className="grid gap-4 sm:grid-cols-[minmax(0,1fr)_9rem]">
          <Field label="For which system *" htmlFor="q-name"><Input id="q-name" autoFocus maxLength={120} placeholder="e.g. Website, POS, ERP" value={name} onChange={(e) => setName(e.target.value)} /></Field>
          <Field label="Valid for" htmlFor="q-days"><Select id="q-days" value={days} onChange={(e) => setDays(e.target.value)}><option value="30">30 days</option><option value="90">90 days</option><option value="365">1 year</option><option value="">No end</option></Select></Field>
        </div>
        <fieldset>
          <legend className="mb-2 flex w-full items-center justify-between text-sm font-medium">Data it may read
            <button type="button" className="text-xs font-normal text-primary hover:underline" onClick={() => setGroups(all ? [] : offered.map((g) => g.label))}>{all ? 'Clear' : 'Select all'}</button></legend>
          <div className="grid gap-x-6 gap-y-2.5 sm:grid-cols-2">
            {offered.map((g) => <Check key={g.label} label={g.label} checked={groups.includes(g.label)} onChange={(on) => setGroups(flip(groups, g.label, on))} />)}
          </div>
          <div className="mt-3 grid gap-x-6 gap-y-2.5 border-t pt-3 sm:grid-cols-2">
            {EXTRA.map(([k, label]) => <Check key={k} label={label} checked={extra.includes(k)} onChange={(on) => setExtra(flip(extra, k, on))} />)}
          </div>
        </fieldset>
      </div>
    </Modal>
  )
}

function Row({ label, value }: { label: string; value: string }) {
  return (
    <div>
      <p className="mb-1 text-sm font-medium">{label}</p>
      <div className="flex items-start gap-2 rounded-md bg-muted py-1.5 pl-3 pr-1.5">
        <code className="min-w-0 flex-1 select-all break-all py-1 text-sm">{value}</code>
        <Button size="icon" variant="ghost" className="size-7 shrink-0" aria-label={`Copy ${label}`} onClick={() => void copy(value)}><Copy className="size-4" /></Button>
      </div>
    </div>
  )
}

/** The key at its only showing, with all the other system needs, and a real call with it. */
function Ready({ made, onClose, onOpen }: { made: Shown; onClose: () => void; onOpen: () => void }) {
  const [test, setTest] = useState<{ busy?: boolean; ok?: boolean; text: string } | null>(null)
  const base = `${window.location.origin}/api/v1`
  const message = [`API STOCKWISE untuk ${made.data.name}`, '', `Alamat: ${base}`, `API key: ${made.plain_key}`, `Header: Authorization: Bearer <API key>`, '',
    'Contoh:', `curl -H "Authorization: Bearer ${made.plain_key}" -H "Accept: application/json" "${base}${made.example}"`, ...(made.docs ? ['', 'Dokumentasi (berlaku 90 hari):', made.docs.url, `openapi.json: ${made.docs.openapi_url}`] : [])].join('\n')
  const run = async () => {
    setTest({ busy: true, text: 'Testing…' })
    try {
      const r = await fetch(`${base}${made.example}`, { headers: { Authorization: `Bearer ${made.plain_key}`, Accept: 'application/json' }, credentials: 'omit' })
      const body = await r.json() as { meta?: { total: number }; error?: { message: string } }
      setTest(r.ok ? { ok: true, text: `It works: ${made.example} gives ${(body.meta?.total ?? 0).toLocaleString('id-ID')} records.` } : { ok: false, text: body.error?.message ?? `HTTP ${r.status}` })
    } catch { setTest({ ok: false, text: 'STOCKWISE could not be reached.' }) }
  }
  return (
    <Modal open onClose={onClose} title={`API key for ${made.data.name}`} className="max-w-xl" footer={<>
      <Button size="sm" variant="ghost" onClick={onOpen}>Settings</Button>
      <Button size="sm" variant="outline" disabled={test?.busy} onClick={() => void run()}><PlugZap className="size-4" /> Test</Button>
      <Button size="sm" variant="outline" onClick={() => void copy(message)}><Copy className="size-4" /> Copy all</Button>
      <Button size="sm" onClick={onClose}>I have saved it</Button></>}>
      <div className="space-y-4">
        <Row label="Address" value={base} />
        <Row label="API key" value={made.plain_key} />
        <p className="text-sm text-muted-foreground">Save the key now. It is not shown again.</p>
        {test && <p role="status" className={cn('text-sm font-medium', test.ok ? 'text-emerald-700 dark:text-emerald-400' : test.ok === false && 'text-destructive')}>{test.text}</p>}
      </div>
    </Modal>
  )
}
