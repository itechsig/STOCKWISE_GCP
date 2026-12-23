import { useEffect, useRef, useState } from 'react'
import { Link, useNavigate, useParams, useSearchParams } from 'react-router-dom'
import { X } from 'lucide-react'
import axios from 'axios'
import { useAuth } from '@/auth/AuthContext'
import { downloadLogs, useChange, useIntegrationDashboard, useIntegrations, useLog, useLogs, useOpenApi, usePublished, type Dashboard, type LogRow, type PublishedEndpoint } from '@/features/integration/api'
import { apiErrorMessage } from '@/lib/api'
import { toast } from '@/lib/notify'
import { cn } from '@/lib/utils'
import { Trend } from '@/components/analytics/charts'
import { DataTable, type Column } from '@/components/DataTable'
import { FilterBar } from '@/components/FilterBar'
import { useInfiniteRows } from '@/components/InfiniteRows'
import { PageHeader } from '@/components/PageHeader'
import { Button } from '@/components/ui/button'
import { Input } from '@/components/ui/input'
import { Modal } from '@/components/ui/modal'
import { Select } from '@/components/ui/select'
import { Empty, ErrorNote, HealthBadge, HttpStatus, IntegrationGate, JsonView, Loading, MethodTag, Section, size, Toggle, when } from './common'
import { WorkerNote } from './SyncsPage'

const n = (v: number) => v.toLocaleString('id-ID')

export function IntegrationDashboardPage() {
  const [days, setDays] = useState(7)
  const { data, isLoading, isError, error } = useIntegrationDashboard(days)
  return (
    <IntegrationGate>
      <div className="space-y-4">
        <PageHeader title="API & Integration" actions={<div className="w-32"><Select aria-label="Period" value={days} onChange={(e) => setDays(Number(e.target.value))}><option value={7}>7 days</option><option value={30}>30 days</option><option value={90}>90 days</option></Select></div>} />
        {isError && <ErrorNote error={error} />}
        {isLoading && <Loading />}
        {data && <DashboardBody d={data} />}
      </div>
    </IntegrationGate>
  )
}

function DashboardBody({ d }: { d: Dashboard }) {
  const nav = useNavigate()
  const tiles: [string, string, string?, string?][] = [
    ['Integrations active', `${d.active} of ${d.connections}`, '/integrations'], ['With failures today', n(d.failing), undefined, d.failing ? 'text-red-700' : ''],
    ['Requests', n(d.requests), '/integrations/logs'], ['Successful', n(d.successful), '/integrations/logs?result=ok'], ['Failed', n(d.failed), '/integrations/logs?result=failed', d.failed ? 'text-red-700' : ''],
    ['Average response', d.avg_ms === null ? '-' : `${n(d.avg_ms)} ms`], ['Last synchronization', when(d.last_sync_at), '/integrations/syncs'], ['Webhooks waiting', n(d.waiting_deliveries), '/integrations/webhooks'],
  ]
  const columns: Column<Dashboard['integrations'][number]>[] = [
    { key: 'name', header: 'Integration', cell: (i) => <span className="font-medium">{i.name}</span> },
    { key: 'health', header: 'Health', cell: (i) => <HealthBadge health={i.health} /> },
    { key: 'req', header: 'Requests', className: 'text-right', cell: (i) => n(i.requests) },
    { key: 'bad', header: 'Failed', className: 'text-right', cell: (i) => <span className={i.failed ? 'text-red-700' : ''}>{n(i.failed)}</span> },
    { key: 'ms', header: 'Average', className: 'text-right', cell: (i) => (i.avg_ms === null ? '-' : `${n(i.avg_ms)} ms`) },
    { key: 'sync', header: 'Last sync', cell: (i) => <span className="whitespace-nowrap">{when(i.last_sync_at)}</span> },
  ]
  return (
    <>
      <WorkerNote />
      <div className="grid grid-cols-2 gap-3 lg:grid-cols-4">
        {tiles.map(([label, value, to, tone]) => {
          const inner = <><p className="text-xs text-muted-foreground">{label}</p><p className={cn('mt-1 text-lg font-semibold tabular-nums', tone)}>{value}</p></>
          return to ? <Link key={label} to={to} className="rounded-lg border bg-card p-3 hover:border-primary">{inner}</Link> : <div key={label} className="rounded-lg border bg-card p-3">{inner}</div>
        })}
      </div>
      {d.requests > 0 && <Section title="Traffic"><Trend name="day" data={d.trend.map((t) => ({ ...t, day: new Date(`${t.date}T00:00:00`).toLocaleDateString('en-GB', { day: 'numeric', month: 'short' }) }))} series={[{ key: 'ok', label: 'Successful', color: '#2563eb' }, { key: 'failed', label: 'Failed', color: '#dc2626' }]} /></Section>}
      {d.integrations.length === 0 ? <Empty action={<Button size="sm" onClick={() => nav('/integrations/new')}>New integration</Button>}>No integration yet.</Empty>
        : <DataTable columns={columns} rows={d.integrations} rowKey={(i) => i.id} onRowClick={(i) => nav(`/integrations/${i.id}`)} />}
    </>
  )
}

export function PublishedApiPage() {
  const { hasPermission } = useAuth()
  const can = hasPermission('integration.manage')
  const { data, isLoading, isError, error } = usePublished()
  const save = useChange('Saved.')
  const put = (e: PublishedEndpoint, p: Partial<PublishedEndpoint>) => save.mutate({ method: 'put', path: `/published/${e.endpoint}`, body: { is_enabled: e.is_enabled, rate_limit: e.rate_limit, ...p } })
  const columns: Column<PublishedEndpoint>[] = [
    { key: 'ep', header: 'Endpoint', cell: (e) => <div><div className="flex items-center"><MethodTag method={e.method} /><code className="whitespace-nowrap text-xs">{e.path}</code></div><p className="mt-0.5 text-xs text-muted-foreground">{e.summary}</p></div> },
    { key: 'scope', header: 'Right', cell: (e) => <code className="text-xs">{e.scope}</code> },
    { key: 'req', header: 'Requests, 30 days', className: 'text-right', cell: (e) => <span>{n(e.requests)}{e.failed > 0 && <span className="ml-1 text-xs text-red-700">({n(e.failed)} failed)</span>}</span> },
    { key: 'rl', header: 'Limit / minute', cell: (e) => <Input key={e.rate_limit} aria-label={`Limit of ${e.endpoint}`} type="number" min={1} className="w-24" disabled={!can} defaultValue={e.rate_limit ?? ''} placeholder={String(data?.meta.default_rate_limit ?? '')}
      onBlur={(x) => { const v = x.target.value === '' ? null : Number(x.target.value); if (v !== e.rate_limit) put(e, { rate_limit: v }) }} /> },
    { key: 'on', header: 'On', cell: (e) => <Toggle label={`${e.endpoint} on`} checked={e.is_enabled} disabled={!can || save.isPending} onChange={(v) => put(e, { is_enabled: v })} /> },
  ]
  return (
    <IntegrationGate>
      <div className="space-y-4">
        <PageHeader title="Published API" actions={<Button size="sm" variant="outline" asChild><Link to="/integrations/docs">Documentation</Link></Button>} />
        {isError && <ErrorNote error={error} />}
        <DataTable columns={columns} rows={data?.data ?? []} rowKey={(e) => e.endpoint} isLoading={isLoading} />
      </div>
    </IntegrationGate>
  )
}

const KINDS: Record<string, string> = { API: 'API', WEBHOOK: 'Webhook', SYNC: 'Synchronization', TEST: 'Test', TOKEN: 'OAuth token' }

export function ApiLogsPage() {
  const [params, setParams] = useSearchParams()
  const integrations = useIntegrations()
  const [page, setPage] = useState(1)
  const [open, setOpen] = useState<number | null>(null)
  const [busy, setBusy] = useState(false)
  const v = (k: string) => params.get(k) ?? ''
  const set = (k: string, value: string) => { setPage(1); setParams((p) => { const x = new URLSearchParams(p); if (value) x.set(k, value); else x.delete(k); return x }, { replace: true }) }
  const filter = { integration_id: v('integration') || undefined, direction: v('direction') || undefined, kind: v('kind') || undefined, result: v('result') || undefined, date_from: v('from') || undefined, date_to: v('to') || undefined, search: v('search') || undefined }
  const { data, isLoading, isError, error } = useLogs({ ...filter, page })
  const { rows, footer } = useInfiniteRows(data, page, setPage)
  const columns: Column<LogRow>[] = [
    { key: 'at', header: 'Time', cell: (l) => <span className="whitespace-nowrap">{new Date(l.created_at).toLocaleString('en-GB', { day: 'numeric', month: 'short', hour: '2-digit', minute: '2-digit', second: '2-digit' })}</span> },
    { key: 'int', header: 'Integration', cell: (l) => <span className="whitespace-nowrap">{l.integration ?? 'Unknown'}</span> },
    { key: 'dir', header: 'Direction', cell: (l) => (l.direction === 'IN' ? 'In' : 'Out') },
    { key: 'req', header: 'Request', cell: (l) => <div className="max-w-md"><div className="flex items-center"><MethodTag method={l.method} /><code className="truncate text-xs">{l.path}</code></div>{l.error && <p className="truncate text-xs text-destructive">{l.error}</p>}</div> },
    { key: 'st', header: 'Status', cell: (l) => <HttpStatus status={l.status} ok={l.ok} /> },
    { key: 'ms', header: 'Time taken', className: 'text-right', cell: (l) => <span className="whitespace-nowrap">{n(l.duration_ms)} ms</span> },
  ]
  return (
    <IntegrationGate>
      <div className="space-y-4">
        <PageHeader title="API Logs" actions={<Button size="sm" variant="outline" disabled={busy || !rows.length} onClick={() => { setBusy(true); downloadLogs(filter).catch((e) => toast.error(apiErrorMessage(e))).finally(() => setBusy(false)) }}>{busy ? 'Exporting…' : 'Export CSV'}</Button>} />
        <FilterBar>
          <Input className="w-full sm:max-w-xs" placeholder="Search path, error, IP, request ID…" value={v('search')} onChange={(e) => set('search', e.target.value)} />
          <div className="w-full sm:w-48"><Select aria-label="Integration" value={v('integration')} onChange={(e) => set('integration', e.target.value)}><option value="">All integrations</option>{integrations.data?.map((i) => <option key={i.id} value={i.id}>{i.name}</option>)}</Select></div>
          <div className="w-36"><Select aria-label="Result" value={v('result')} onChange={(e) => set('result', e.target.value)}><option value="">All results</option><option value="ok">Successful</option><option value="failed">Failed</option></Select></div>
          <div className="w-36"><Select aria-label="Direction" value={v('direction')} onChange={(e) => set('direction', e.target.value)}><option value="">In and out</option><option value="IN">In</option><option value="OUT">Out</option></Select></div>
          <div className="w-40"><Select aria-label="Kind" value={v('kind')} onChange={(e) => set('kind', e.target.value)}><option value="">All kinds</option>{Object.entries(KINDS).map(([k, l]) => <option key={k} value={k}>{l}</option>)}</Select></div>
          <Input type="date" aria-label="From" className="w-40" value={v('from')} onChange={(e) => set('from', e.target.value)} />
          <Input type="date" aria-label="To" className="w-40" value={v('to')} onChange={(e) => set('to', e.target.value)} />
          {params.size > 0 && <Button variant="ghost" size="sm" className="h-10" onClick={() => { setPage(1); setParams({}, { replace: true }) }}><X className="size-4" /> Reset</Button>}
        </FilterBar>
        {isError && <ErrorNote error={error} />}
        <DataTable columns={columns} rows={rows} footer={footer} rowKey={(l) => l.id} isLoading={isLoading} emptyText={params.size ? 'No request for this filter.' : 'No request yet.'} onRowClick={(l) => setOpen(l.id)} />
      </div>
      {open && <LogModal id={open} onClose={() => setOpen(null)} />}
    </IntegrationGate>
  )
}

function LogModal({ id, onClose }: { id: number; onClose: () => void }) {
  const { data: l, isLoading, isError, error } = useLog(id)
  const retry = useChange<{ data: { ok: boolean; message: string | null } }>(false)
  const facts: [string, string | null][] = l ? [['Integration', l.integration], ['Kind', KINDS[l.kind] ?? l.kind], ['Time', when(l.created_at)], ['Time taken', `${n(l.duration_ms)} ms`], ['IP address', l.ip], ['Sent', size(l.request_size)], ['Received', size(l.response_size)], ['Retries', l.retry_count ? String(l.retry_count) : null], ['Request ID', l.request_id]] : []
  return (
    <Modal open onClose={onClose} title={l ? `${l.method} ${l.endpoint ?? ''}` : 'Request'} className="max-w-4xl" footer={l?.can_retry && <Button size="sm" disabled={retry.isPending} onClick={() => retry.mutate({ path: `/logs/${id}/retry` }, { onSuccess: (r) => (r.data.ok ? toast.success('It worked this time.') : toast.error(r.data.message ?? 'It failed again.')) })}>{retry.isPending ? 'Trying…' : 'Try again'}</Button>}>
      {isLoading && <Loading />}
      {isError && <ErrorNote error={error} />}
      {l && <div className="space-y-4">
        <div className="flex items-center gap-3"><HttpStatus status={l.status} ok={l.ok} /><code className="min-w-0 break-all text-xs">{l.path}</code></div>
        {!l.ok && <div role="alert" className="rounded-md bg-destructive/10 px-3 py-2 text-sm"><p className="text-destructive">{l.error}</p>{l.diagnosis && <p className="mt-1">{l.diagnosis}</p>}</div>}
        <dl className="grid grid-cols-2 gap-x-6 gap-y-3 text-sm sm:grid-cols-3">{facts.filter(([, v]) => v).map(([k, v]) => <div key={k} className="min-w-0"><dt className="text-xs text-muted-foreground">{k}</dt><dd className="break-all">{v}</dd></div>)}</dl>
        {l.request_body != null && l.request_body !== '' && <div><h3 className="mb-1 text-sm font-medium">Request</h3><JsonView value={l.request_body} /></div>}
        {l.response_body != null && l.response_body !== '' && <div><h3 className="mb-1 text-sm font-medium">Response</h3><JsonView value={l.response_body} /></div>}
      </div>}
    </Modal>
  )
}

/** Swagger UI, loaded only on this page. Reading can be tried with a real key; creating is left to the caller's own program. */
function Swagger({ spec }: { spec: object }) {
  const box = useRef<HTMLDivElement>(null)
  const [failed, setFailed] = useState(false)
  useEffect(() => {
    let gone = false
    void Promise.all([import('swagger-ui-dist/swagger-ui-es-bundle.js'), import('swagger-ui-dist/swagger-ui.css')]).then(([m]) => {
      if (!gone && box.current) m.default({ spec: { ...spec, servers: [{ url: `${window.location.origin}/api/v1` }] }, domNode: box.current, supportedSubmitMethods: ['get'], docExpansion: 'list', defaultModelsExpandDepth: 0, persistAuthorization: false, validatorUrl: null })
    }).catch(() => setFailed(true))
    return () => { gone = true }
  }, [spec])
  return failed ? <p role="alert" className="text-sm text-destructive">The documentation could not be loaded. Refresh the page.</p> : <div className="overflow-x-auto rounded-lg border bg-white" ref={box} />
}

export function ApiDocsPage() {
  const { data, isLoading, isError, error } = useOpenApi()
  const save = () => {
    const a = document.createElement('a')
    a.href = URL.createObjectURL(new Blob([JSON.stringify(data, null, 2)], { type: 'application/json' }))
    a.download = 'stockwise-openapi.json'
    a.click()
    setTimeout(() => URL.revokeObjectURL(a.href), 1000)
  }
  return (
    <IntegrationGate>
      <div className="space-y-4">
        <PageHeader title="API Documentation" actions={<Button size="sm" variant="outline" disabled={!data} onClick={save}>Download OpenAPI</Button>} />
        {isLoading && <Loading />}
        {isError && <ErrorNote error={error} />}
        {data && <Swagger spec={data} />}
      </div>
    </IntegrationGate>
  )
}

/** The same, for a developer outside: opened with a signed link that ends. */
export function SharedApiDocsPage() {
  const { uuid } = useParams()
  const [state, setState] = useState<{ spec?: object; bad?: boolean }>({})
  useEffect(() => {
    // no login token goes along
    axios.get<object>(`${import.meta.env.VITE_API_URL ?? ''}/api/public/api-docs/${uuid}${window.location.search}`, { headers: { Accept: 'application/json' } }).then((r) => setState({ spec: r.data })).catch(() => setState({ bad: true }))
  }, [uuid])
  return (
    <main className="mx-auto min-h-screen max-w-6xl p-3 sm:p-6">
      {state.bad ? <p role="alert" className="py-20 text-center">This link is not valid any more. Ask for a new one.</p> : state.spec ? <Swagger spec={state.spec} /> : <Loading />}
    </main>
  )
}
