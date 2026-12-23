import { useState } from 'react'
import { Trash2 } from 'lucide-react'
import { useAuth } from '@/auth/AuthContext'
import { useCatalog, useChange, useDeliveries, useIntegration, useIntegrations, useSyncs, useWebhooks, type Delivery, type Integration, type Webhook } from '@/features/integration/api'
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
import { Check, copy, Empty, ErrorNote, Field, IntegrationGate, JsonView, Loading, ResultBadge, SecretOnce, Toggle, when } from './common'

export function WebhooksPage() {
  const { hasPermission } = useAuth()
  const list = useIntegrations()
  const [creating, setCreating] = useState(false)
  const [pick, setPick] = useState('')
  const chosen = useIntegration(Number(pick) || null)
  return (
    <IntegrationGate>
      <div className="space-y-4">
        <PageHeader title="Webhooks" actions={hasPermission('integration.manage') && !!list.data?.length && <Button size="sm" onClick={() => { setPick(list.data.length === 1 ? String(list.data[0].id) : ''); setCreating(true) }}>New webhook</Button>} />
        <WebhookList />
      </div>
      {creating && !chosen.data && <PickIntegration value={pick} onChange={setPick} onClose={() => setCreating(false)} />}
      {creating && chosen.data && <WebhookForm integration={chosen.data} onClose={() => { setCreating(false); setPick('') }} />}
    </IntegrationGate>
  )
}

/** Which integration a new webhook or synchronization belongs to. */
export function PickIntegration({ value, onChange, onClose }: { value: string; onChange: (v: string) => void; onClose: () => void }) {
  const { data } = useIntegrations()
  return (
    <Modal open onClose={onClose} title="For which integration?" className="max-w-md">
      {value ? <Loading /> : <ul className="space-y-1">{data?.map((i) => <li key={i.id}><button type="button" className="w-full rounded-md border px-3 py-2 text-left text-sm hover:border-primary" onClick={() => onChange(String(i.id))}>{i.name}</button></li>)}</ul>}
    </Modal>
  )
}

export function WebhooksPanel({ integration }: { integration: Integration }) {
  const { hasPermission } = useAuth()
  const [creating, setCreating] = useState(false)
  return (
    <div className="space-y-3">
      {hasPermission('integration.manage') && <div className="flex justify-end"><Button size="sm" onClick={() => setCreating(true)}>New webhook</Button></div>}
      <WebhookList integration={integration} />
      {creating && <WebhookForm integration={integration} onClose={() => setCreating(false)} />}
    </div>
  )
}

function WebhookList({ integration }: { integration?: Integration }) {
  const { data, isLoading, isError, error } = useWebhooks(integration?.id)
  const { hasPermission } = useAuth()
  const can = hasPermission('integration.manage')
  const [open, setOpen] = useState<Webhook | null>(null)
  const toggle = useChange('Saved.')
  if (isLoading) return <Loading />
  if (isError) return <ErrorNote error={error} />
  if (!data?.length) return <Empty>No webhook yet. STOCKWISE can tell a system when something happens, or take its events.</Empty>
  return (
    <ul className="divide-y rounded-lg border bg-card">
      {data.map((w) => (
        <li key={w.id} className="flex flex-wrap items-center gap-x-4 gap-y-2 px-4 py-3">
          <button type="button" className="min-w-0 flex-1 basis-60 text-left hover:text-primary" onClick={() => setOpen(w)}>
            <span className="block text-sm font-medium">{w.name}</span>
            <span className="block truncate text-xs text-muted-foreground">{!integration && `${w.integration} · `}{w.direction === 'OUT' ? `Sends ${w.events?.join(', ')}` : 'Receives events'}</span>
          </button>
          <div className="flex flex-wrap gap-2">
            {w.integration_status !== 'ACTIVE' && !integration && <Badge variant="neutral">Integration not active</Badge>}
            {w.done > 0 && <Badge variant="success">{w.done} {w.direction === 'OUT' ? 'delivered' : 'processed'}</Badge>}
            {w.waiting > 0 && <Badge variant="neutral">{w.waiting} waiting</Badge>}
            {w.failed > 0 && <Badge variant="danger">{w.failed} failed</Badge>}
          </div>
          <Toggle label={`${w.name} on`} checked={w.is_active} disabled={!can || toggle.isPending} onChange={(v) => toggle.mutate({ path: `/webhooks/${w.id}/toggle`, body: { is_active: v } })} />
        </li>
      ))}
      {open && <WebhookDetail webhook={data.find((w) => w.id === open.id) ?? open} onClose={() => setOpen(null)} />}
    </ul>
  )
}

function WebhookDetail({ webhook: w, onClose }: { webhook: Webhook; onClose: () => void }) {
  const { hasPermission } = useAuth()
  const can = hasPermission('integration.manage')
  const { data: integration } = useIntegration(w.integration_id)
  const [page, setPage] = useState(1)
  const { data, isLoading } = useDeliveries(w.id, page)
  const { rows, footer } = useInfiniteRows(data, page, setPage)
  const [row, setRow] = useState<Delivery | null>(null)
  const [editing, setEditing] = useState(false)
  const [plain, setPlain] = useState('')
  const act = useChange<{ data: Delivery; plain_secret?: string }>(false)
  const remove = useChange('Webhook deleted.')
  const out = w.direction === 'OUT'
  const told = (d: Delivery) => (d.status === 'DELIVERED' ? toast.success('Delivered.') : toast.error(d.error ?? 'Not delivered.'))
  const columns: Column<Delivery>[] = [
    { key: 'at', header: 'Time', cell: (d) => <span className="whitespace-nowrap">{when(d.created_at)}</span> },
    { key: 'ev', header: 'Event', cell: (d) => <div className="max-w-72"><p className="truncate">{d.type ?? d.event_id}</p>{d.error && <p className="truncate text-xs text-destructive">{d.error}</p>}</div> },
    { key: 'st', header: 'Status', cell: (d) => <ResultBadge status={d.status} /> },
    ...(out ? [{ key: 'tr', header: 'Attempts', className: 'text-right', cell: (d: Delivery) => d.attempts }] : []),
  ]
  return (
    <Modal open onClose={onClose} title={w.name} className="max-w-4xl" footer={can && <>
      <Button size="sm" variant="ghost" className="mr-auto text-destructive" onClick={async () => { if (await confirmDialog({ message: `Delete webhook "${w.name}"?`, danger: true })) remove.mutate({ method: 'delete', path: `/webhooks/${w.id}` }, { onSuccess: onClose }) }}><Trash2 className="size-4" /> Delete</Button>
      {hasPermission('integration.credentials') && <Button size="sm" variant="outline" onClick={async () => { if (await confirmDialog({ message: 'Make a new secret? The old one stops at once.', confirmLabel: 'New secret', danger: true })) act.mutate({ path: `/webhooks/${w.id}/secret`, body: {} }, { onSuccess: (r) => setPlain(r.plain_secret ?? '') }) }}>New secret</Button>}
      <Button size="sm" variant="outline" disabled={!integration} onClick={() => setEditing(true)}>Edit</Button>
      {out && <Button size="sm" disabled={act.isPending} onClick={() => act.mutate({ path: `/webhooks/${w.id}/test` }, { onSuccess: (r) => told(r.data) })}>Send test event</Button>}</>}>
      <div className="space-y-4">
        <div className="flex items-center gap-2 rounded-md bg-muted/50 px-3 py-2"><code className="min-w-0 flex-1 break-all text-xs">{w.url}</code><Button size="sm" variant="ghost" onClick={() => void copy(w.url)}>Copy</Button></div>
        <DataTable columns={columns} rows={rows} footer={footer} rowKey={(d) => d.id} isLoading={isLoading} emptyText="No event yet." onRowClick={setRow} />
      </div>
      {row && <Modal open onClose={() => setRow(null)} title={row.type ?? 'Event'} className="max-w-2xl" footer={can && out && row.status !== 'DELIVERED' && row.status !== 'SENDING' && <Button size="sm" disabled={act.isPending} onClick={() => act.mutate({ path: `/deliveries/${row.id}/retry` }, { onSuccess: (r) => { told(r.data); setRow(r.data) } })}>Send again</Button>}>
        <div className="space-y-3 text-sm">
          <div className="flex flex-wrap items-center gap-3"><ResultBadge status={row.status} />{row.response_status && <span>HTTP {row.response_status}</span>}{row.next_attempt_at && <span className="text-muted-foreground">Next attempt {when(row.next_attempt_at)}</span>}</div>
          {row.error && <p className="text-destructive">{row.error}</p>}
          <JsonView value={row.payload} />
        </div>
      </Modal>}
      {editing && integration && <WebhookForm integration={integration} webhook={w} onClose={() => setEditing(false)} />}
      {plain && <SecretOnce title="New webhook secret" value={plain} onClose={() => setPlain('')} />}
    </Modal>
  )
}

function WebhookForm({ integration, webhook, onClose }: { integration: Integration; webhook?: Webhook; onClose: () => void }) {
  const { data: catalog } = useCatalog()
  const syncs = useSyncs(integration.id)
  const [f, setF] = useState({ direction: webhook?.direction ?? 'OUT', name: webhook?.name ?? '', url: webhook?.direction === 'OUT' ? webhook.url : '', events: webhook?.events ?? [], mapping_id: String(webhook?.mapping_id ?? ''), secret: '' })
  const [o, setO] = useState(webhook?.options ?? {})
  const [plain, setPlain] = useState('')
  const save = useChange<{ plain_secret?: string | null }>('Webhook saved.')
  const out = f.direction === 'OUT'
  const scheme = o.scheme ?? 'STOCKWISE'
  const opt = (key: 'signature_header' | 'event_id_path' | 'records_path', label: string, placeholder: string) => <Field label={label} htmlFor={`wh-${key}`}><Input id={`wh-${key}`} value={o[key] ?? ''} placeholder={placeholder} onChange={(e) => setO({ ...o, [key]: e.target.value })} /></Field>
  const submit = () => save.mutate({
    method: webhook ? 'put' : 'post', path: `/webhooks${webhook ? `/${webhook.id}` : ''}`,
    body: { integration_id: integration.id, direction: f.direction, name: f.name, ...(webhook || out ? {} : { secret: f.secret || null }), ...(out ? { url: f.url, events: f.events } : { mapping_id: Number(f.mapping_id) || null, options: { ...o, required_fields: o.required_fields?.map((x) => x.trim()).filter(Boolean) } }) },
  }, { onSuccess: (r) => (r.plain_secret ? setPlain(r.plain_secret) : onClose()) })
  if (plain) return <SecretOnce title="Webhook secret" value={plain} onClose={onClose} />
  const allowed = catalog?.events.filter((e) => integration.scopes.includes(e.scope)) ?? []
  return (
    <Modal open onClose={onClose} title={webhook ? `Edit ${webhook.name}` : `New webhook for ${integration.name}`} className="max-w-2xl" footer={<><Button size="sm" variant="outline" onClick={onClose}>Cancel</Button>
      <Button size="sm" disabled={!f.name.trim() || (out && (!f.url || !f.events.length)) || save.isPending} onClick={submit}>Save webhook</Button></>}>
      <div className="grid gap-4 sm:grid-cols-2">
        <Field label="Name *" htmlFor="wh-name"><Input id="wh-name" maxLength={120} value={f.name} onChange={(e) => setF({ ...f, name: e.target.value })} /></Field>
        <Field label="Direction" htmlFor="wh-dir"><Select id="wh-dir" disabled={!!webhook} value={f.direction} onChange={(e) => setF({ ...f, direction: e.target.value as 'IN' | 'OUT' })}><option value="OUT">STOCKWISE sends events</option><option value="IN">STOCKWISE receives events</option></Select></Field>
        {out ? <>
          <Field label="Send to *" htmlFor="wh-url" className="sm:col-span-2"><Input id="wh-url" inputMode="url" placeholder="https://…" value={f.url} onChange={(e) => setF({ ...f, url: e.target.value })} /></Field>
          <Field label="Events *" className="sm:col-span-2">
            {allowed.length === 0 ? <p className="text-sm text-amber-700">This integration may not read anything yet. Give it rights in Access &amp; keys first.</p>
              : <div className="grid gap-2">{allowed.map((e) => <Check key={e.type} label={e.label} checked={f.events.includes(e.type)} onChange={(v) => setF({ ...f, events: v ? [...f.events, e.type] : f.events.filter((x) => x !== e.type) })} />)}</div>}
          </Field></> : <>
          <Field label="Signature" htmlFor="wh-sch"><Select id="wh-sch" value={scheme} onChange={(e) => setO({ ...o, scheme: e.target.value })}><option value="STOCKWISE">Time and body (HMAC-SHA256)</option><option value="HMAC">Body only (HMAC-SHA256)</option><option value="TOKEN">Fixed secret in a header</option></Select></Field>
          {opt('signature_header', 'Signature header', 'X-Stockwise-Signature')}
          {!webhook && <Field label="Secret (empty = a new one)" htmlFor="wh-sec" className="sm:col-span-2"><Input id="wh-sec" type="password" autoComplete="new-password" value={f.secret} onChange={(e) => setF({ ...f, secret: e.target.value })} /></Field>}
          <Field label="Save the data with mapping" htmlFor="wh-map"><Select id="wh-map" value={f.mapping_id} onChange={(e) => setF({ ...f, mapping_id: e.target.value })}><option value="">Only keep the event</option>{integration.mappings.filter((m) => m.direction === 'IN').map((m) => <option key={m.id} value={m.id}>{m.name}</option>)}</Select></Field>
          <Field label="Then run" htmlFor="wh-sync"><Select id="wh-sync" value={o.sync_id ?? ''} onChange={(e) => setO({ ...o, sync_id: Number(e.target.value) || undefined })}><option value="">Nothing</option>{syncs.data?.map((s) => <option key={s.id} value={s.id}>{s.name}</option>)}</Select></Field>
          {f.mapping_id && opt('records_path', 'Record is at', 'data')}
          {f.mapping_id && <Field label="When also changed here" htmlFor="wh-cr"><Select id="wh-cr" value={o.conflict_rule ?? 'EXTERNAL_WINS'} onChange={(e) => setO({ ...o, conflict_rule: e.target.value })}><option value="EXTERNAL_WINS">Their data wins</option><option value="STOCKWISE_WINS">STOCKWISE wins</option></Select></Field>}
          {opt('event_id_path', 'Event id is at', 'id')}
          <Field label="Fields it must have" htmlFor="wh-rf"><Input id="wh-rf" placeholder="data.code, data.name" value={(o.required_fields ?? []).join(', ')} onChange={(e) => setO({ ...o, required_fields: e.target.value === '' ? [] : e.target.value.split(',').map((x) => x.trimStart()) })} /></Field></>}
      </div>
    </Modal>
  )
}
