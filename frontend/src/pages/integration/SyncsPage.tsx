import { useState } from 'react'
import { Trash2 } from 'lucide-react'
import { useAuth } from '@/auth/AuthContext'
import { useCatalog, useChange, useIntegration, useIntegrationDashboard, useIntegrations, useSyncErrors, useSyncRuns, useSyncs, type Integration, type Sync, type SyncBody, type SyncError, type SyncRun } from '@/features/integration/api'
import { toast } from '@/lib/notify'
import { DataTable, type Column } from '@/components/DataTable'
import { useInfiniteRows } from '@/components/InfiniteRows'
import { PageHeader } from '@/components/PageHeader'
import { Badge } from '@/components/ui/badge'
import { Button } from '@/components/ui/button'
import { confirmDialog } from '@/components/ui/confirm'
import { Input } from '@/components/ui/input'
import { Modal } from '@/components/ui/modal'
import { Select } from '@/components/ui/select'
import { Check, Empty, ErrorNote, Field, IntegrationGate, JsonView, Loading, minutes, ResultBadge, Toggle, when } from './common'
import { PickIntegration } from './WebhooksPage'

export function SyncsPage() {
  const { hasPermission } = useAuth()
  const list = useIntegrations()
  const [creating, setCreating] = useState(false)
  const [pick, setPick] = useState('')
  const chosen = useIntegration(Number(pick) || null)
  return (
    <IntegrationGate>
      <div className="space-y-4">
        <PageHeader title="Synchronization" actions={hasPermission('integration.manage') && !!list.data?.length && <Button size="sm" onClick={() => { setPick(list.data.length === 1 ? String(list.data[0].id) : ''); setCreating(true) }}>New synchronization</Button>} />
        <WorkerNote />
        <SyncList />
      </div>
      {creating && !chosen.data && <PickIntegration value={pick} onChange={setPick} onClose={() => setCreating(false)} />}
      {creating && chosen.data && <SyncForm integration={chosen.data} onClose={() => { setCreating(false); setPick('') }} />}
    </IntegrationGate>
  )
}

/** Schedules and webhooks need the worker; says so only when it is missing. */
export function WorkerNote() {
  const { data } = useIntegrationDashboard(7)
  if (!data?.worker.needed || data.worker.alive) return null
  return <p role="alert" className="rounded-md border border-amber-200 bg-amber-50 px-3 py-2 text-sm text-amber-900">The background worker {data.worker.seen_at ? `last ran ${when(data.worker.seen_at)}` : 'has not run on this server'}. Schedules and webhooks wait for it.</p>
}

export function SyncsPanel({ integration }: { integration: Integration }) {
  const { hasPermission } = useAuth()
  const [creating, setCreating] = useState(false)
  return (
    <div className="space-y-3">
      {hasPermission('integration.manage') && <div className="flex justify-end"><Button size="sm" onClick={() => setCreating(true)}>New synchronization</Button></div>}
      <SyncList integration={integration} />
      {creating && <SyncForm integration={integration} onClose={() => setCreating(false)} />}
    </div>
  )
}

export const runText = (r: SyncRun) => [r.created && `${r.created} new`, r.updated && `${r.updated} updated`, r.skipped && `${r.skipped} unchanged`, r.conflicts && `${r.conflicts} conflicts`, r.failed && `${r.failed} failed`].filter(Boolean).join(' · ') || (r.status === 'RUNNING' ? `Page ${r.page}` : r.message ? '' : 'Nothing to do')

function SyncList({ integration }: { integration?: Integration }) {
  const { hasPermission } = useAuth()
  const can = hasPermission('integration.manage')
  const { data, isLoading, isError, error } = useSyncs(integration?.id)
  const [open, setOpen] = useState<number | null>(null)
  const toggle = useChange('Saved.')
  const run = useChange<{ data: SyncRun }>(false)
  if (isLoading) return <Loading />
  if (isError) return <ErrorNote error={error} />
  if (!data?.length) return <Empty>No synchronization yet. It needs a request and a field mapping.</Empty>
  const current = data.find((s) => s.id === open)
  return (
    <ul className="divide-y rounded-lg border bg-card">
      {data.map((s) => (
        <li key={s.id} className="flex flex-wrap items-center gap-x-4 gap-y-2 px-4 py-3">
          <button type="button" className="min-w-0 flex-1 basis-60 text-left hover:text-primary" onClick={() => setOpen(s.id)}>
            <span className="block text-sm font-medium">{s.name}</span>
            <span className="block truncate text-xs text-muted-foreground">{!integration && `${s.integration} · `}{s.mapping} · {[s.every_minutes || !s.events ? minutes(s.every_minutes) : '', s.events?.length ? 'After events' : ''].filter(Boolean).join(' & ')}</span>
          </button>
          {s.last_run && <div className="min-w-0 basis-60 text-xs text-muted-foreground"><div className="flex items-center gap-2"><ResultBadge status={s.last_run.status} /><span className="whitespace-nowrap">{when(s.last_run.started_at)}</span></div><p className="mt-1 truncate" title={s.last_run.message ?? ''}>{[runText(s.last_run), s.last_run.message].filter(Boolean).join(' · ')}</p></div>}
          {can && <Button size="sm" variant="outline" disabled={run.isPending || s.integration_status !== 'ACTIVE'} title={s.integration_status !== 'ACTIVE' ? 'Activate the integration first' : undefined}
            onClick={() => run.mutate(s.last_run?.status === 'RUNNING' ? { path: `/runs/${s.last_run.id}/continue` } : { path: `/syncs/${s.id}/run`, body: {} }, { onSuccess: (r) => (r.data.status === 'FAILED' ? toast.error(r.data.message ?? 'Failed.') : toast.success([r.data.status === 'RUNNING' ? 'Still running' : 'Done', runText(r.data)].join(': '))) })}>{run.isPending && run.variables?.path.includes(`/${s.last_run?.status === 'RUNNING' ? s.last_run.id : s.id}/`) ? 'Running…' : s.last_run?.status === 'RUNNING' ? 'Continue' : 'Run now'}</Button>}
          <Toggle label={`${s.name} on`} checked={s.is_active} disabled={!can || toggle.isPending} onChange={(v) => toggle.mutate({ path: `/syncs/${s.id}/toggle`, body: { is_active: v } })} />
        </li>
      ))}
      {current && <SyncDetail sync={current} onClose={() => setOpen(null)} />}
    </ul>
  )
}

function SyncDetail({ sync: s, onClose }: { sync: Sync; onClose: () => void }) {
  const { hasPermission } = useAuth()
  const can = hasPermission('integration.manage')
  const { data: integration } = useIntegration(s.integration_id)
  const [page, setPage] = useState(1)
  const { data, isLoading } = useSyncRuns(s.id, page)
  const { rows, footer } = useInfiniteRows(data, page, setPage)
  const [run, setRun] = useState<SyncRun | null>(null)
  const [editing, setEditing] = useState(false)
  const act = useChange('Saved.')
  const full = useChange<{ data: SyncRun }>('Full synchronization started.')
  const columns: Column<SyncRun>[] = [
    { key: 'at', header: 'Started', cell: (r) => <span className="whitespace-nowrap">{when(r.started_at)}</span> },
    { key: 'by', header: 'By', cell: (r) => ({ MANUAL: 'Hand', SCHEDULE: 'Schedule', EVENT: 'Event' })[r.trigger] },
    { key: 'mode', header: 'Mode', cell: (r) => (r.mode === 'FULL' ? 'Full' : 'Changes') },
    { key: 'st', header: 'Status', cell: (r) => <ResultBadge status={r.status} /> },
    { key: 'res', header: 'Result', cell: (r) => <div className="max-w-80"><p>{runText(r)}</p>{r.message && <p className="truncate text-xs text-destructive" title={r.message}>{r.message}</p>}</div> },
  ]
  return (
    <Modal open onClose={onClose} title={s.name} className="max-w-5xl" footer={can && <>
      <Button size="sm" variant="ghost" className="mr-auto text-destructive" onClick={async () => { if (await confirmDialog({ message: `Delete synchronization "${s.name}"? The data already taken stays.`, danger: true })) act.mutate({ method: 'delete', path: `/syncs/${s.id}` }, { onSuccess: onClose }) }}><Trash2 className="size-4" /> Delete</Button>
      {s.last_run?.status === 'RUNNING' && <Button size="sm" variant="outline" onClick={() => act.mutate({ path: `/runs/${s.last_run!.id}/stop` })}>Stop</Button>}
      {s.mode === 'INCREMENTAL' && s.last_run?.status !== 'RUNNING' && <Button size="sm" variant="outline" disabled={full.isPending || s.integration_status !== 'ACTIVE'} onClick={() => full.mutate({ path: `/syncs/${s.id}/run`, body: { mode: 'FULL' } })}>Run full</Button>}
      <Button size="sm" disabled={!integration} onClick={() => setEditing(true)}>Edit</Button></>}>
      <div className="space-y-4">
        {s.next_run_at && <p className="text-sm">Next run {when(s.next_run_at)}</p>}
        <DataTable columns={columns} rows={rows} footer={footer} rowKey={(r) => r.id} isLoading={isLoading} emptyText="It has not run yet." onRowClick={(r) => (r.failed || r.conflicts) && setRun(r)} />
      </div>
      {run && <RunErrors run={run} canResolve={can} onClose={() => setRun(null)} />}
      {editing && integration && <SyncForm integration={integration} sync={s} onClose={() => setEditing(false)} />}
    </Modal>
  )
}

function RunErrors({ run, canResolve, onClose }: { run: SyncRun; canResolve: boolean; onClose: () => void }) {
  const { data, isLoading } = useSyncErrors(run.id)
  const [open, setOpen] = useState<number | null>(null)
  const act = useChange('Resolved.')
  const resolve = (e: SyncError, keep: string) => act.mutate({ path: `/sync-errors/${e.id}/resolve`, body: { keep } })
  return (
    <Modal open onClose={onClose} title={`Run of ${when(run.started_at)}`} className="max-w-3xl">
      {isLoading ? <Loading /> : (
        <ul className="divide-y">
          {data?.map((e) => (
            <li key={e.id} className="space-y-2 py-2.5">
              <div className="flex flex-wrap items-center gap-2">
                <button type="button" className="min-w-0 flex-1 basis-60 text-left hover:text-primary" onClick={() => setOpen(open === e.id ? null : e.id)}><span className="text-sm font-medium">{e.external_id ?? 'Record without id'}</span><span className="block text-xs text-muted-foreground">{e.message}</span></button>
                {e.kind === 'RESOLVED' && <Badge variant="success">Resolved</Badge>}
                {e.kind === 'CONFLICT' && canResolve && <><Button size="sm" variant="outline" disabled={act.isPending} onClick={() => resolve(e, 'STOCKWISE')}>Keep STOCKWISE</Button><Button size="sm" variant="outline" disabled={act.isPending} onClick={() => resolve(e, 'EXTERNAL')}>Take theirs</Button></>}
              </div>
              {open === e.id && <JsonView value={e.payload} />}
            </li>
          ))}
        </ul>
      )}
    </Modal>
  )
}

const INTERVALS = [5, 15, 30, 60, 180, 360, 720, 1440]

function SyncForm({ integration, sync, onClose }: { integration: Integration; sync?: Sync; onClose: () => void }) {
  const { data: catalog } = useCatalog()
  const [f, setF] = useState<Omit<SyncBody, 'integration_id' | 'endpoint_id' | 'mapping_id'> & { endpoint_id: string; mapping_id: string }>({
    name: sync?.name ?? '', endpoint_id: String(sync?.endpoint_id ?? ''), mapping_id: String(sync?.mapping_id ?? ''), mode: sync?.mode ?? 'INCREMENTAL', every_minutes: sync?.every_minutes ?? null, events: sync?.events ?? null,
    batch_size: sync?.batch_size ?? 100, retry_minutes: sync?.retry_minutes ?? 5, conflict_rule: sync?.conflict_rule ?? 'EXTERNAL_WINS', is_active: sync?.is_active ?? true,
  })
  const save = useChange('Synchronization saved.')
  const mapping = integration.mappings.find((m) => String(m.id) === f.mapping_id)
  const out = mapping?.direction === 'OUT'
  const endpoints = integration.endpoints.filter((e) => !mapping || (out ? e.method !== 'GET' : ['GET', 'POST'].includes(e.method)))
  const number = (key: 'batch_size' | 'retry_minutes', label: string, max: number) => <Field label={label} htmlFor={`sy-${key}`}><Input id={`sy-${key}`} type="number" min={1} max={max} value={f[key]} onChange={(e) => setF({ ...f, [key]: Number(e.target.value) })} /></Field>
  const intervals = f.every_minutes && !INTERVALS.includes(f.every_minutes) ? [...INTERVALS, f.every_minutes].sort((a, b) => a - b) : INTERVALS
  const nothing = integration.mappings.length === 0 || integration.endpoints.length === 0
  return (
    <Modal open onClose={onClose} title={sync ? `Edit ${sync.name}` : `New synchronization for ${integration.name}`} className="max-w-2xl" footer={!nothing && <><Button size="sm" variant="outline" onClick={onClose}>Cancel</Button>
      <Button size="sm" disabled={!f.name.trim() || !f.endpoint_id || !f.mapping_id || save.isPending} onClick={() => save.mutate({ method: sync ? 'put' : 'post', path: `/syncs${sync ? `/${sync.id}` : ''}`, body: { ...f, events: out ? f.events : null, integration_id: integration.id, endpoint_id: Number(f.endpoint_id), mapping_id: Number(f.mapping_id) } }, { onSuccess: onClose })}>Save</Button></>}>
      {nothing ? <p className="text-sm">Add a request and a field mapping to {integration.name} first.</p> : (
        <div className="grid gap-4 sm:grid-cols-2">
          <Field label="Name *" htmlFor="sy-name" className="sm:col-span-2"><Input id="sy-name" maxLength={120} value={f.name} onChange={(e) => setF({ ...f, name: e.target.value })} placeholder="e.g. Products every hour" /></Field>
          <Field label="Field mapping *" htmlFor="sy-map"><Select id="sy-map" value={f.mapping_id} onChange={(e) => setF({ ...f, mapping_id: e.target.value, endpoint_id: '' })}><option value="">Choose…</option>{integration.mappings.map((m) => <option key={m.id} value={m.id}>{m.name} ({m.direction === 'IN' ? 'in' : 'out'})</option>)}</Select></Field>
          <Field label="Request *" htmlFor="sy-ep"><Select id="sy-ep" disabled={!mapping} value={f.endpoint_id} onChange={(e) => setF({ ...f, endpoint_id: e.target.value })}><option value="">{mapping && !endpoints.length ? `No ${out ? 'POST or PUT' : 'GET'} request yet` : 'Choose…'}</option>{endpoints.map((e) => <option key={e.id} value={e.id}>{e.method} · {e.name}</option>)}</Select></Field>
          <Field label="Take" htmlFor="sy-mode"><Select id="sy-mode" value={f.mode} onChange={(e) => setF({ ...f, mode: e.target.value as SyncBody['mode'] })}><option value="INCREMENTAL">Only what changed</option><option value="FULL">Everything, every time</option></Select></Field>
          <Field label="Schedule" htmlFor="sy-every"><Select id="sy-every" value={f.every_minutes ?? ''} onChange={(e) => setF({ ...f, every_minutes: Number(e.target.value) || null })}><option value="">Only by hand</option>{intervals.map((n) => <option key={n} value={n}>{minutes(n)}</option>)}</Select></Field>
          {!out && mapping && <Field label="When also changed here" htmlFor="sy-cr"><Select id="sy-cr" value={f.conflict_rule} onChange={(e) => setF({ ...f, conflict_rule: e.target.value })}><option value="EXTERNAL_WINS">Their data wins</option><option value="STOCKWISE_WINS">STOCKWISE wins</option><option value="MANUAL">Ask me</option></Select></Field>}
          {number('batch_size', 'Records per page', 1000)}{number('retry_minutes', 'Retry after (minutes)', 1440)}
          {out && <Field label="Also right after" className="sm:col-span-2"><div className="grid gap-2">{catalog?.events.filter((e) => integration.scopes.includes(e.scope)).map((e) => <Check key={e.type} label={e.label} checked={!!f.events?.includes(e.type)} onChange={(v) => setF({ ...f, events: v ? [...(f.events ?? []), e.type] : (f.events ?? []).filter((x) => x !== e.type) })} />)}</div></Field>}
          <Check label="Active" checked={f.is_active} onChange={(v) => setF({ ...f, is_active: v })} />
        </div>
      )}
    </Modal>
  )
}
