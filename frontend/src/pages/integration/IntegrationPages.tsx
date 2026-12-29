import { useRef, useState } from 'react'
import { Link, useNavigate, useParams, useSearchParams } from 'react-router-dom'
import { Check as Tick } from 'lucide-react'
import { useAuth } from '@/auth/AuthContext'
import { AUTH_TYPES, exportIntegration, useChange, useIntegration, useIntegrations, useSyncs, useWebhooks, type Integration, type IntegrationRow } from '@/features/integration/api'
import { apiErrorMessage } from '@/lib/api'
import { toast } from '@/lib/notify'
import { cn } from '@/lib/utils'
import { DataTable, type Column } from '@/components/DataTable'
import { PageHeader } from '@/components/PageHeader'
import { Badge } from '@/components/ui/badge'
import { Button } from '@/components/ui/button'
import { confirmDialog } from '@/components/ui/confirm'
import { Select } from '@/components/ui/select'
import { copy, ErrorNote, Field, IntegrationGate, IntegrationStatus, Loading, Section, when } from './common'
import { AccessForm, AuthForm, ConnectionFields, connectionBody, connectionOf, EndpointsPanel, InfoFields, infoOf, KeysPanel, TryPanel } from './forms'
import { MappingsPanel } from './mapping'
import { WebhooksPanel } from './WebhooksPage'
import { SyncsPanel } from './SyncsPage'
import { QuickApi } from './QuickApi'

const columns: Column<IntegrationRow>[] = [
  { key: 'name', header: 'Integration', cell: (i) => <div><p className="font-medium">{i.name}</p>{i.system_name && <p className="text-xs text-muted-foreground">{i.system_name}</p>}</div> },
  { key: 'status', header: 'Status', cell: (i) => <IntegrationStatus status={i.status} /> },
  { key: 'url', header: 'Base URL', cell: (i) => <span className="block max-w-64 truncate text-muted-foreground">{i.base_url ?? '-'}</span> },
  { key: 'keys', header: 'API keys', className: 'text-right', cell: (i) => i.active_keys },
  { key: 'syncs', header: 'Syncs', className: 'text-right', cell: (i) => i.syncs_count },
  { key: 'hooks', header: 'Webhooks', className: 'text-right', cell: (i) => i.webhooks_count },
  { key: 'last', header: 'Last activity', cell: (i) => <span className="whitespace-nowrap">{when(i.last_activity_at)}</span> },
]

export function IntegrationsPage() {
  const nav = useNavigate()
  const { hasPermission } = useAuth()
  const { data, isLoading, isError, error } = useIntegrations()
  const file = useRef<HTMLInputElement>(null)
  const [quick, setQuick] = useState(false)
  const load = useChange<{ data: Integration }>('Imported as a draft. Fill in its credentials.')
  const pick = async (f?: File) => {
    if (!f) return
    try { load.mutate({ path: '/import', body: { file: JSON.parse(await f.text()) } }, { onSuccess: (r) => nav(`/integrations/${r.data.id}`) }) } catch { toast.error('This is not a JSON file.') }
  }
  return (
    <IntegrationGate>
      <div className="space-y-4">
        <PageHeader title="Integrations" actions={hasPermission('integration.manage') && <>
          <input ref={file} type="file" accept="application/json,.json" className="hidden" onChange={(e) => { void pick(e.target.files?.[0]); e.target.value = '' }} />
          <Button size="sm" variant="outline" disabled={load.isPending} onClick={() => file.current?.click()}>Import</Button><Button size="sm" variant="outline" onClick={() => nav('/integrations/new')}>New integration</Button>
          {hasPermission('integration.credentials') && <Button size="sm" onClick={() => setQuick(true)}>Create API key</Button>}</>} />
        {quick && <QuickApi onClose={() => setQuick(false)} onOpen={(id) => nav(`/integrations/${id}?tab=access`)} />}
        {isError && <ErrorNote error={error} />}
        <DataTable columns={columns} rows={data ?? []} rowKey={(i) => i.id} isLoading={isLoading} emptyText="No integration yet." onRowClick={(i) => nav(i.status === 'DRAFT' && hasPermission('integration.manage') ? `/integrations/${i.id}/setup` : `/integrations/${i.id}`)} />
      </div>
    </IntegrationGate>
  )
}

// --- wizard ---

const STEPS = ['Information', 'Connection', 'Authentication', 'Requests', 'Field mapping', 'Test', 'Review']

/** Every step is saved as it is left: the integration is a draft until it is activated. */
export function IntegrationSetupPage() {
  const id = Number(useParams().id) || null
  const { data: i, isLoading, isError, error } = useIntegration(id)
  return <IntegrationGate>{id && isLoading ? <Loading /> : isError ? <ErrorNote error={error} /> : <Wizard key={i?.id ?? 'new'} integration={i} />}</IntegrationGate>
}

function Wizard({ integration: i }: { integration?: Integration }) {
  const nav = useNavigate()
  const [params, setParams] = useSearchParams()
  const step = i ? Math.min(7, Math.max(1, Number(params.get('step')) || 1)) : 1
  const [info, setInfo] = useState(infoOf(i))
  const [con, setCon] = useState(connectionOf(i))
  const save = useChange<{ data: Integration }>(false)
  const status = useChange('Integration activated.')
  const go = (n: number) => setParams({ step: String(n) }, { replace: true })
  const leave = (to: number | 'close') => {
    const then = (x?: Integration) => (to === 'close' ? nav('/integrations') : i ? go(to) : nav(`/integrations/${x!.id}/setup?step=${to}`, { replace: true }))
    if (step > 2 || (step === 1 && i && JSON.stringify(info) === JSON.stringify(infoOf(i))) || (step === 2 && JSON.stringify(con) === JSON.stringify(connectionOf(i)))) return then()
    save.mutate({ method: i ? 'put' : 'post', path: i ? `/${i.id}` : '', body: step === 1 ? { ...info, system_name: info.system_name || null, description: info.description || null } : connectionBody(con) }, { onSuccess: (r) => then(r.data) })
  }
  const busy = save.isPending || (step === 1 && !info.name.trim())

  return (
    <div className="mx-auto max-w-5xl space-y-4">
      <PageHeader title={i?.name ?? 'New integration'} />
      <ol className="flex gap-1 overflow-x-auto rounded-lg border bg-card p-2">
        {STEPS.map((label, n) => {
          const at = n + 1
          return <li key={label} className="shrink-0 flex-1"><button type="button" aria-current={step === at ? 'step' : undefined} disabled={busy || (!i && at > 1)} onClick={() => at !== step && leave(at)}
            className={cn('flex w-full items-center justify-center gap-2 whitespace-nowrap rounded-md px-2 py-2 text-sm disabled:cursor-default', step === at ? 'bg-primary/10 font-medium text-primary' : 'text-muted-foreground enabled:hover:bg-muted')}>
            <span className={cn('flex size-5 items-center justify-center rounded-full border text-xs', step === at && 'border-primary', at < step && 'border-emerald-600 bg-emerald-600 text-white')}>{at < step ? <Tick className="size-3" /> : at}</span>
            <span className={cn(step !== at && 'hidden md:inline')}>{label}</span></button></li>
        })}
      </ol>
      {step === 1 && <Section title="Integration information"><InfoFields value={info} onChange={setInfo} /></Section>}
      {i && step === 2 && <Section title="Connection"><ConnectionFields value={con} onChange={setCon} /></Section>}
      {i && step === 3 && <><Section title="How STOCKWISE signs in there"><AuthForm key={i.credential?.updated_at ?? ''} integration={i} /></Section><Section title="What it may do in STOCKWISE"><AccessForm key={JSON.stringify([i.scopes, i.ip_rules])} integration={i} /></Section><KeysPanel integration={i} /></>}
      {i && step === 4 && <EndpointsPanel integration={i} />}
      {i && step === 5 && <MappingsPanel integration={i} />}
      {i && step === 6 && <TestStep integration={i} />}
      {i && step === 7 && <Review integration={i} />}
      <div className="flex flex-wrap items-center justify-end gap-2">
        {step > 1 && <Button variant="ghost" size="sm" className="mr-auto" disabled={busy} onClick={() => leave(step - 1)}>Back</Button>}
        {(!i || i.status === 'DRAFT') && <Button variant="outline" size="sm" disabled={busy} onClick={() => leave('close')}>Save as draft</Button>}
        {step < 7 ? <Button size="sm" disabled={busy} onClick={() => leave(step + 1)}>Continue</Button>
          : i && i.status !== 'ACTIVE' && <Button size="sm" disabled={status.isPending} onClick={() => status.mutate({ path: `/${i.id}/status`, body: { status: 'ACTIVE' } }, { onSuccess: () => nav(`/integrations/${i.id}`) })}>Activate</Button>}
      </div>
    </div>
  )
}

function TestStep({ integration: i }: { integration: Integration }) {
  const test = useChange<{ data: { ok: boolean; status: number | null; error: string | null; duration_ms: number } }>(false)
  const [pick, setPick] = useState(String(i.endpoints[0]?.id ?? ''))
  const endpoint = i.endpoints.find((e) => String(e.id) === pick)
  if (!i.base_url) return <Section title="Test connection"><p className="text-sm text-muted-foreground">There is no Base URL: this system calls STOCKWISE, and its key can be tried with <code>GET /api/v1/ping</code>.</p></Section>
  return (
    <>
      <Section title="Test connection" actions={<Button size="sm" disabled={test.isPending} onClick={() => test.mutate({ path: `/${i.id}/test` })}>{test.isPending ? 'Testing…' : 'Test connection'}</Button>}>
        <LastTest integration={i} />
      </Section>
      {endpoint && <><Field label="Request" htmlFor="ts-ep"><Select id="ts-ep" value={pick} onChange={(e) => setPick(e.target.value)}>{i.endpoints.map((e) => <option key={e.id} value={e.id}>{e.method} · {e.name}</option>)}</Select></Field>
        <TryPanel key={pick} integration={i} id={endpoint.id} payload={endpoint} /></>}
    </>
  )
}

function LastTest({ integration: i }: { integration: Integration }) {
  if (!i.last_test_status) return <p className="text-sm text-muted-foreground">Not tested yet.</p>
  return <div className="flex flex-wrap items-center gap-3 text-sm"><Badge variant={i.last_test_status === 'OK' ? 'success' : 'danger'}>{i.last_test_status === 'OK' ? 'Connected' : 'Failed'}</Badge><span className="min-w-0 break-words">{i.last_test_message}</span><span className="text-muted-foreground">{when(i.last_test_at)}</span></div>
}

function Review({ integration: i }: { integration: Integration }) {
  const rows: [string, string, number][] = [
    ['System', [i.system_name, i.base_url].filter(Boolean).join(' · ') || 'Only calls STOCKWISE', 1],
    ['Credentials', AUTH_TYPES[i.credential?.auth_type ?? 'NONE'], 3],
    ['Rights in STOCKWISE', i.scopes.filter((s) => !/^(hide|price):/.test(s)).map((s) => s.replace('read:', '')).join(', ') || 'None', 3],
    ['API keys', String(i.keys.filter((k) => k.state === 'ACTIVE').length), 3],
    ['Requests', i.endpoints.map((e) => e.name).join(', ') || 'None', 4],
    ['Mappings', i.mappings.map((m) => m.name).join(', ') || 'None', 5],
    ['Last test', i.last_test_status ? `${i.last_test_status === 'OK' ? 'Connected' : 'Failed'}: ${i.last_test_message}` : 'Not tested', 6],
  ]
  return (
    <Section title="Review">
      <dl className="divide-y text-sm">{rows.map(([k, v, step]) => <div key={k} className="grid gap-1 py-2.5 first:pt-0 last:pb-0 sm:grid-cols-[12rem_minmax(0,1fr)_auto]"><dt className="text-muted-foreground">{k}</dt><dd className="min-w-0 break-words">{v}</dd><dd><Link className="text-primary hover:underline" to={`?step=${step}`} replace>Edit</Link></dd></div>)}</dl>
    </Section>
  )
}

// --- detail ---

const TABS = [['connection', 'Connection'], ['access', 'Access & keys'], ['requests', 'Requests'], ['mapping', 'Field mapping'], ['webhooks', 'Webhooks'], ['syncs', 'Synchronization']] as const

export function IntegrationDetailPage() {
  const id = Number(useParams().id)
  const { data: i, isLoading, isError, error } = useIntegration(id)
  return <IntegrationGate>{isLoading ? <Loading /> : isError ? <ErrorNote error={error} /> : i && <Detail integration={i} />}</IntegrationGate>
}

function Detail({ integration: i }: { integration: Integration }) {
  const nav = useNavigate()
  const { hasPermission } = useAuth()
  const can = hasPermission('integration.manage')
  const [params, setParams] = useSearchParams()
  const tab = params.get('tab') ?? 'connection'
  const status = useChange('Status changed.')
  const remove = useChange('Integration deleted.')
  const docs = useChange<{ data: { url: string } }>(false)
  const hooks = useWebhooks(i.id)
  const syncs = useSyncs(i.id)
  const count: Record<string, number | undefined> = { access: i.keys.filter((k) => k.state === 'ACTIVE').length, requests: i.endpoints.length, mapping: i.mappings.length, webhooks: hooks.data?.length, syncs: syncs.data?.length }

  return (
    <div className="space-y-4">
      <PageHeader title={i.name} actions={<>
        <IntegrationStatus status={i.status} />
        {hasPermission('integration.logs') && <Button size="sm" variant="ghost" asChild><Link to={`/integrations/logs?integration=${i.id}`}>Logs</Link></Button>}
        {can && <>
          <Button size="sm" variant="ghost" disabled={docs.isPending} onClick={() => docs.mutate({ path: `/${i.id}/docs-link`, body: { days: 14 } }, { onSuccess: (r) => void copy(r.data.url) })} title="Copies a link for their developer, valid 14 days">Copy API docs link</Button>
          <Button size="sm" variant="ghost" onClick={() => void exportIntegration(i).catch((e) => toast.error(apiErrorMessage(e)))}>Export</Button>
          <Button size="sm" variant="ghost" className="text-destructive" onClick={async () => { if (await confirmDialog({ message: `Delete "${i.name}"? Its keys, webhooks and synchronizations stop at once.`, confirmLabel: 'Delete', danger: true })) remove.mutate({ method: 'delete', path: `/${i.id}` }, { onSuccess: () => nav('/integrations') }) }}>Delete</Button>
          <Button size="sm" variant={i.status === 'ACTIVE' ? 'outline' : 'default'} disabled={status.isPending} onClick={async () => { if (i.status !== 'ACTIVE' || await confirmDialog({ message: `Deactivate "${i.name}"? Nothing goes in or out until it is active again.`, confirmLabel: 'Deactivate', danger: true })) status.mutate({ path: `/${i.id}/status`, body: { status: i.status === 'ACTIVE' ? 'INACTIVE' : 'ACTIVE' } }) }}>{i.status === 'ACTIVE' ? 'Deactivate' : 'Activate'}</Button></>}
      </>} />
      <div role="tablist" className="flex gap-1 overflow-x-auto border-b">
        {TABS.map(([k, label]) => <button key={k} role="tab" aria-selected={tab === k} onClick={() => setParams({ tab: k }, { replace: true })}
          className={cn('-mb-px shrink-0 whitespace-nowrap border-b-2 px-3 py-2 text-sm', tab === k ? 'border-primary font-medium text-primary' : 'border-transparent text-muted-foreground hover:text-foreground')}>{label}{!!count[k] && <span className="ml-1.5 text-xs text-muted-foreground">{count[k]}</span>}</button>)}
      </div>
      {tab === 'connection' && <ConnectionTab key={JSON.stringify([infoOf(i), connectionOf(i)])} integration={i} readOnly={!can} />}
      {tab === 'access' && <><Section title="Rights in STOCKWISE"><AccessForm key={JSON.stringify([i.scopes, i.ip_rules])} integration={i} readOnly={!can} /></Section><KeysPanel integration={i} /></>}
      {tab === 'requests' && <EndpointsPanel integration={i} readOnly={!can} />}
      {tab === 'mapping' && <MappingsPanel integration={i} readOnly={!can} />}
      {tab === 'webhooks' && <WebhooksPanel integration={i} />}
      {tab === 'syncs' && <SyncsPanel integration={i} />}
    </div>
  )
}

function ConnectionTab({ integration: i, readOnly }: { integration: Integration; readOnly: boolean }) {
  const [info, setInfo] = useState(infoOf(i))
  const [con, setCon] = useState(connectionOf(i))
  const save = useChange()
  const test = useChange(false)
  const dirty = JSON.stringify([info, con]) !== JSON.stringify([infoOf(i), connectionOf(i)])
  return (
    <>
      <Section title="General">
        <fieldset disabled={readOnly} className="space-y-4"><InfoFields value={info} onChange={setInfo} /><ConnectionFields value={con} onChange={setCon} />
          {!readOnly && <div className="flex justify-end"><Button size="sm" disabled={!dirty || !info.name.trim() || save.isPending} onClick={() => save.mutate({ method: 'put', path: `/${i.id}`, body: { ...info, system_name: info.system_name || null, description: info.description || null, ...connectionBody(con) } })}>Save changes</Button></div>}</fieldset>
      </Section>
      {i.base_url && <><Section title="Credentials"><AuthForm key={i.credential?.updated_at ?? ''} integration={i} /></Section>
        <Section title="Connection test" actions={!readOnly && <Button size="sm" variant="outline" disabled={test.isPending || dirty} onClick={() => test.mutate({ path: `/${i.id}/test` })}>{test.isPending ? 'Testing…' : 'Test now'}</Button>}><LastTest integration={i} /></Section></>}
    </>
  )
}
