import { useState } from 'react'
import { useQueryClient } from '@tanstack/react-query'
import { Plus, Trash2 } from 'lucide-react'
import { useAuth } from '@/auth/AuthContext'
import { AUTH_TYPES, METHODS, sampleKey, useCatalog, useChange, type AuthType, type Endpoint, type EndpointBody, type EndpointOptions, type Integration, type IpRule, type Method, type TryResult } from '@/features/integration/api'
import { confirmDialog } from '@/components/ui/confirm'
import { Badge } from '@/components/ui/badge'
import { Button } from '@/components/ui/button'
import { Input } from '@/components/ui/input'
import { Modal } from '@/components/ui/modal'
import { Select } from '@/components/ui/select'
import { Textarea } from '@/components/ui/textarea'
import { Check, Empty, Field, fromPairs, HttpStatus, JsonView, MethodTag, PairsEditor, SecretOnce, Section, toPairs, when, type Pair } from './common'

export interface InfoValues { name: string; system_name: string; connector: string; description: string }
export interface ConnectionValues { base_url: string; timeout: string; verify_ssl: boolean; rate_limit: string }

export const infoOf = (i?: Integration): InfoValues => ({ name: i?.name ?? '', system_name: i?.system_name ?? '', connector: i?.connector ?? 'rest', description: i?.description ?? '' })
export const connectionOf = (i?: Integration): ConnectionValues => ({ base_url: i?.base_url ?? '', timeout: String(i?.settings.timeout ?? ''), verify_ssl: i?.settings.verify_ssl ?? true, rate_limit: String(i?.settings.rate_limit ?? '') })
const num = (v: string) => (v.trim() === '' ? null : Number(v))
export const connectionBody = (v: ConnectionValues) => ({ base_url: v.base_url.trim() || null, settings: { timeout: num(v.timeout), verify_ssl: v.verify_ssl, rate_limit: num(v.rate_limit) } })

export function InfoFields({ value, onChange }: { value: InfoValues; onChange: (v: InfoValues) => void }) {
  const { data: catalog } = useCatalog()
  const set = (p: Partial<InfoValues>) => onChange({ ...value, ...p })
  return (
    <div className="grid gap-4 sm:grid-cols-2">
      <Field label="Integration name *" htmlFor="in-name"><Input id="in-name" maxLength={120} value={value.name} onChange={(e) => set({ name: e.target.value })} placeholder="e.g. ERP Accounting" /></Field>
      <Field label="System" htmlFor="in-sys"><Input id="in-sys" maxLength={120} value={value.system_name} onChange={(e) => set({ system_name: e.target.value })} placeholder="e.g. Odoo 17" /></Field>
      <Field label="Connector" htmlFor="in-con"><Select id="in-con" value={value.connector} onChange={(e) => set({ connector: e.target.value })}>{Object.entries(catalog?.connectors ?? { rest: 'REST / JSON' }).map(([k, v]) => <option key={k} value={k}>{v}</option>)}</Select></Field>
      <Field label="Description" htmlFor="in-desc" className="sm:col-span-2"><Textarea id="in-desc" maxLength={500} value={value.description} onChange={(e) => set({ description: e.target.value })} /></Field>
    </div>
  )
}

export function ConnectionFields({ value, onChange }: { value: ConnectionValues; onChange: (v: ConnectionValues) => void }) {
  const set = (p: Partial<ConnectionValues>) => onChange({ ...value, ...p })
  return (
    <div className="grid gap-4 sm:grid-cols-2">
      <Field label="Base URL" htmlFor="in-url" className="sm:col-span-2"><Input id="in-url" inputMode="url" value={value.base_url} onChange={(e) => set({ base_url: e.target.value })} placeholder="https://api.example.com/v1 (empty = the system only calls STOCKWISE)" /></Field>
      <Field label="Timeout (seconds)" htmlFor="in-to"><Input id="in-to" type="number" min={1} max={60} value={value.timeout} onChange={(e) => set({ timeout: e.target.value })} placeholder="15" /></Field>
      <Field label="Incoming limit (requests / minute)" htmlFor="in-rl"><Input id="in-rl" type="number" min={1} value={value.rate_limit} onChange={(e) => set({ rate_limit: e.target.value })} placeholder="120" /></Field>
      <Check label="Verify the SSL certificate" checked={value.verify_ssl} onChange={(v) => set({ verify_ssl: v })} />
    </div>
  )
}

/** How STOCKWISE signs in there. What is stored is only hinted at; saving replaces it. */
export function AuthForm({ integration }: { integration: Integration }) {
  const { hasPermission } = useAuth()
  const can = hasPermission('integration.credentials')
  const now = integration.credential
  const [editing, setEditing] = useState(false)
  const [type, setType] = useState<AuthType>(now?.auth_type ?? 'NONE')
  const [s, setS] = useState<Record<string, string>>({ in: 'header', name: 'X-Api-Key', client_auth: 'body' })
  const [headers, setHeaders] = useState<Pair[]>([{ k: '', v: '' }])
  const change = useChange('Credentials saved.')
  const input = (key: string, label: string, secret = false, placeholder = '') => (
    <Field label={label} htmlFor={`au-${key}`}><Input id={`au-${key}`} type={secret ? 'password' : 'text'} autoComplete={secret ? 'new-password' : 'off'} placeholder={placeholder} value={s[key] ?? ''} onChange={(e) => setS({ ...s, [key]: e.target.value })} /></Field>
  )
  const keys: Record<AuthType, string[]> = { NONE: [], API_KEY: ['in', 'name', 'value'], BEARER: ['token'], BASIC: ['username', 'password'], OAUTH2: ['token_url', 'client_id', 'client_secret', 'scope', 'client_auth'], CUSTOM: [] }
  const save = () => change.mutate({ method: 'put', path: `/${integration.id}/credentials`, body: { auth_type: type, secret: type === 'CUSTOM' ? { headers: fromPairs(headers) } : Object.fromEntries(keys[type].map((k) => [k, s[k] ?? ''])) } }, {
    onSuccess: () => { setEditing(false); setS({ in: 'header', name: 'X-Api-Key', client_auth: 'body' }); setHeaders([{ k: '', v: '' }]) },
  })

  if (!editing) {
    return (
      <div className="flex flex-wrap items-center justify-between gap-3">
        <div className="text-sm">
          <p className="font-medium">{AUTH_TYPES[now?.auth_type ?? 'NONE']}</p>
          {now && <p className="mt-1 break-all font-mono text-xs text-muted-foreground">{Object.entries(now.hint).filter(([k, v]) => v && !['in', 'client_auth'].includes(k)).map(([k, v]) => `${k}: ${typeof v === 'object' ? Object.entries(v as object).map(([n, x]) => `${n} ${(x as { v?: string }).v ?? ''}`).join(', ') : v}`).join('  ·  ')}</p>}
        </div>
        {can && <Button size="sm" variant="outline" onClick={() => setEditing(true)}>{now ? 'Replace' : 'Set credentials'}</Button>}
      </div>
    )
  }
  return (
    <form className="space-y-4" onSubmit={(e) => { e.preventDefault(); save() }}>
      <div className="grid gap-4 sm:grid-cols-2">
        <Field label="Type" htmlFor="au-type"><Select id="au-type" value={type} onChange={(e) => setType(e.target.value as AuthType)}>{Object.entries(AUTH_TYPES).map(([k, v]) => <option key={k} value={k}>{v}</option>)}</Select></Field>
        {type === 'API_KEY' && <>
          <Field label="Sent in" htmlFor="au-in"><Select id="au-in" value={s.in} onChange={(e) => setS({ ...s, in: e.target.value })}><option value="header">Header</option><option value="query">Query parameter</option></Select></Field>
          {input('name', 'Name')}{input('value', 'API key', true)}</>}
        {type === 'BEARER' && input('token', 'Token', true)}
        {type === 'BASIC' && <>{input('username', 'Username')}{input('password', 'Password', true)}</>}
        {type === 'OAUTH2' && <>
          {input('token_url', 'Token URL', false, 'https://…/oauth/token')}{input('client_id', 'Client ID')}{input('client_secret', 'Client secret', true)}{input('scope', 'Scope')}
          <Field label="Client sent as" htmlFor="au-ca"><Select id="au-ca" value={s.client_auth} onChange={(e) => setS({ ...s, client_auth: e.target.value })}><option value="body">Form fields</option><option value="basic">Basic header</option></Select></Field></>}
      </div>
      {type === 'CUSTOM' && <PairsEditor label="Header" pairs={headers} onChange={setHeaders} secret />}
      <div className="flex justify-end gap-2"><Button type="button" variant="outline" size="sm" onClick={() => setEditing(false)}>Cancel</Button><Button size="sm" disabled={change.isPending}>Save credentials</Button></div>
    </form>
  )
}

/** What the system may do in STOCKWISE: rights and addresses. */
export function AccessForm({ integration, readOnly }: { integration: Integration; readOnly?: boolean }) {
  const { data: catalog } = useCatalog()
  const [scopes, setScopes] = useState<string[]>(integration.scopes)
  const [rules, setRules] = useState<IpRule[]>(integration.ip_rules)
  const change = useChange('Access saved.')
  const dirty = JSON.stringify([[...scopes].sort(), rules]) !== JSON.stringify([[...integration.scopes].sort(), integration.ip_rules])
  const rule = (i: number, p: Partial<IpRule>) => setRules(rules.map((r, n) => (n === i ? { ...r, ...p } : r)))
  return (
    <div className="space-y-5">
      {(catalog?.scope_groups ?? []).map((g) => {
        const all = g.scopes.every((k) => scopes.includes(k))
        return (
          <fieldset key={g.label} className="min-w-0">
            <legend className="mb-2 flex w-full items-center justify-between gap-2 text-sm font-medium">{g.label}
              {!readOnly && <button type="button" className="text-xs font-normal text-primary hover:underline" aria-label={`${all ? 'Clear' : 'Select all'} ${g.label}`}
                onClick={() => setScopes([...scopes.filter((k) => !g.scopes.includes(k)), ...(all ? [] : g.scopes)])}>{all ? 'Clear' : 'Select all'}</button>}</legend>
            <div className="grid gap-x-6 gap-y-2.5 sm:grid-cols-2">
              {g.scopes.map((k) => <Check key={k} label={catalog!.scopes[k]} disabled={readOnly} checked={scopes.includes(k)} onChange={(v) => setScopes(v ? [...scopes, k] : scopes.filter((x) => x !== k))} />)}
            </div>
          </fieldset>
        )
      })}
      <div className="space-y-2">
        <h3 className="text-sm font-medium">IP addresses {rules.length === 0 && <span className="font-normal text-muted-foreground">· any address</span>}</h3>
        {rules.map((r, i) => (
          <div key={i} className="flex flex-wrap gap-2 sm:flex-nowrap">
            <div className="w-28"><Select aria-label={`IP rule ${i + 1}`} disabled={readOnly} value={r.action} onChange={(e) => rule(i, { action: e.target.value as IpRule['action'] })}><option value="ALLOW">Allow</option><option value="DENY">Block</option></Select></div>
            <Input aria-label={`IP address ${i + 1}`} className="flex-1" disabled={readOnly} placeholder="10.10.20.5 or 10.10.20.0/24" value={r.cidr} onChange={(e) => rule(i, { cidr: e.target.value.trim() })} />
            <Input aria-label={`IP note ${i + 1}`} className="flex-1" disabled={readOnly} placeholder="Note" value={r.note ?? ''} onChange={(e) => rule(i, { note: e.target.value })} />
            {!readOnly && <Button type="button" size="icon" variant="ghost" aria-label={`Remove IP ${i + 1}`} onClick={() => setRules(rules.filter((_, n) => n !== i))}><Trash2 className="size-4" /></Button>}
          </div>
        ))}
        {!readOnly && <Button type="button" size="sm" variant="outline" onClick={() => setRules([...rules, { cidr: '', action: 'ALLOW', note: '' }])}><Plus className="size-4" /> Add address</Button>}
      </div>
      {!readOnly && <div className="flex justify-end"><Button size="sm" disabled={!dirty || change.isPending} onClick={() => change.mutate({ method: 'put', path: `/${integration.id}/access`, body: { scopes, ip_rules: rules.filter((r) => r.cidr) } })}>Save access</Button></div>}
    </div>
  )
}

export function KeysPanel({ integration }: { integration: Integration }) {
  const { hasPermission } = useAuth()
  const can = hasPermission('integration.credentials')
  const [plain, setPlain] = useState('')
  const [form, setForm] = useState<{ name: string; days: string } | null>(null)
  const [rotate, setRotate] = useState<{ id: number; hours: string } | null>(null)
  const issue = useChange<{ plain_key: string }>(false)
  const revoke = useChange('Key revoked.')
  const variant = { ACTIVE: 'success', EXPIRED: 'neutral', REVOKED: 'danger' } as const
  return (
    <Section title="API keys" actions={can && <Button size="sm" onClick={() => setForm({ name: '', days: '365' })}>Create key</Button>}>
      {integration.keys.length === 0 ? <p className="text-sm text-muted-foreground">No key yet. The system needs one to call STOCKWISE.</p> : (
        <ul className="divide-y">
          {integration.keys.map((k) => (
            <li key={k.id} className="flex flex-wrap items-center gap-x-4 gap-y-2 py-2.5 first:pt-0 last:pb-0">
              <div className="min-w-0 flex-1 basis-56"><p className="text-sm font-medium">{k.name}</p><p className="font-mono text-xs text-muted-foreground">{k.prefix}…</p></div>
              <div className="text-xs text-muted-foreground"><p>{k.last_used_at ? `Last used ${when(k.last_used_at)} from ${k.last_used_ip}` : 'Never used'}</p>{k.expires_at && k.state === 'ACTIVE' && <p>Valid until {when(k.expires_at)}</p>}</div>
              <Badge variant={variant[k.state]}>{k.state === 'ACTIVE' ? (k.rotated ? 'Being replaced' : 'Active') : k.state === 'EXPIRED' ? 'Expired' : 'Revoked'}</Badge>
              {can && k.state === 'ACTIVE' && <div className="flex gap-1">
                {!k.rotated && <Button size="sm" variant="ghost" onClick={() => setRotate({ id: k.id, hours: '24' })}>Rotate</Button>}
                <Button size="sm" variant="ghost" className="text-destructive" onClick={async () => { if (await confirmDialog({ message: `Revoke key "${k.name}"? The system using it is refused at once.`, confirmLabel: 'Revoke', danger: true })) revoke.mutate({ path: `/${integration.id}/keys/${k.id}/revoke` }) }}>Revoke</Button></div>}
            </li>
          ))}
        </ul>
      )}
      {form && <Modal open onClose={() => setForm(null)} title="Create API key" className="max-w-md" footer={<><Button size="sm" variant="outline" onClick={() => setForm(null)}>Cancel</Button>
        <Button size="sm" disabled={!form.name.trim() || issue.isPending} onClick={() => issue.mutate({ path: `/${integration.id}/keys`, body: { name: form.name.trim(), expires_in_days: num(form.days) } }, { onSuccess: (r) => { setForm(null); setPlain(r.plain_key) } })}>Create</Button></>}>
        <div className="space-y-4"><Field label="Name *" htmlFor="k-name"><Input id="k-name" autoFocus maxLength={80} value={form.name} onChange={(e) => setForm({ ...form, name: e.target.value })} placeholder="e.g. Production server" /></Field>
          <Field label="Valid for" htmlFor="k-days"><Select id="k-days" value={form.days} onChange={(e) => setForm({ ...form, days: e.target.value })}><option value="30">30 days</option><option value="90">90 days</option><option value="365">1 year</option><option value="">No end</option></Select></Field></div>
      </Modal>}
      {rotate && <Modal open onClose={() => setRotate(null)} title="Rotate API key" className="max-w-md" footer={<><Button size="sm" variant="outline" onClick={() => setRotate(null)}>Cancel</Button>
        <Button size="sm" disabled={issue.isPending} onClick={() => issue.mutate({ path: `/${integration.id}/keys/${rotate.id}/rotate`, body: { grace_hours: Number(rotate.hours) } }, { onSuccess: (r) => { setRotate(null); setPlain(r.plain_key) } })}>Rotate</Button></>}>
        <Field label="The old key keeps working for" htmlFor="k-grace"><Select id="k-grace" value={rotate.hours} onChange={(e) => setRotate({ ...rotate, hours: e.target.value })}><option value="0">Stop at once</option><option value="1">1 hour</option><option value="24">1 day</option><option value="168">7 days</option></Select></Field>
      </Modal>}
      {plain && <SecretOnce title="New API key" value={plain} onClose={() => setPlain('')} />}
    </Section>
  )
}

// --- requests (endpoints of the other system) ---

const emptyEndpoint: EndpointBody = { name: '', method: 'GET', path: '', headers: null, query: null, body: null, options: null }

export function EndpointsPanel({ integration, readOnly }: { integration: Integration; readOnly?: boolean }) {
  const [edit, setEdit] = useState<Endpoint | EndpointBody | null>(null)
  const remove = useChange('Deleted.')
  const add = !readOnly && <Button size="sm" disabled={!integration.base_url} onClick={() => setEdit(emptyEndpoint)}>Add request</Button>
  return (
    <Section title="Requests" actions={integration.endpoints.length > 0 && add}>
      {integration.endpoints.length === 0 ? <Empty action={add}>{integration.base_url ? 'No request yet: what does STOCKWISE fetch from or send to this system?' : 'Fill in the Base URL first. Not needed when the system only calls STOCKWISE.'}</Empty> : (
        <ul className="divide-y">
          {integration.endpoints.map((e) => (
            <li key={e.id} className="flex items-center gap-2 py-2 first:pt-0 last:pb-0">
              <button type="button" disabled={readOnly} className="flex min-w-0 flex-1 items-center gap-2 rounded px-1 py-1 text-left hover:bg-muted" onClick={() => setEdit(e)}>
                <MethodTag method={e.method} /><span className="min-w-0"><span className="block truncate text-sm font-medium">{e.name}</span><span className="block truncate font-mono text-xs text-muted-foreground">{e.path || '/'}</span></span>
              </button>
              {!readOnly && <Button size="icon" variant="ghost" aria-label={`Delete ${e.name}`} onClick={async () => { if (await confirmDialog({ message: `Delete request "${e.name}"?`, danger: true })) remove.mutate({ method: 'delete', path: `/${integration.id}/endpoints/${e.id}` }) }}><Trash2 className="size-4" /></Button>}
            </li>
          ))}
        </ul>
      )}
      {edit && <EndpointEditor integration={integration} endpoint={edit} onClose={() => setEdit(null)} />}
    </Section>
  )
}

function EndpointEditor({ integration, endpoint, onClose }: { integration: Integration; endpoint: Endpoint | EndpointBody; onClose: () => void }) {
  const id = 'id' in endpoint ? endpoint.id : null
  const [f, setF] = useState({ name: endpoint.name, method: endpoint.method, path: endpoint.path })
  const [query, setQuery] = useState(toPairs(endpoint.query))
  const [headers, setHeaders] = useState(toPairs(endpoint.headers))
  const [body, setBody] = useState(endpoint.body && Object.keys(endpoint.body).length ? JSON.stringify(endpoint.body, null, 2) : '')
  const [o, setO] = useState<EndpointOptions>(Array.isArray(endpoint.options) ? {} : endpoint.options ?? {})
  const save = useChange(id ? 'Request saved.' : 'Request added.')
  const pg = o.pagination ?? {}
  const read = f.method === 'GET'
  let parsed: unknown = null
  let badBody = false
  try { parsed = body.trim() ? JSON.parse(body) : null; badBody = parsed !== null && typeof parsed !== 'object' } catch { badBody = true }
  const payload = { ...f, query: fromPairs(query), headers: fromPairs(headers), body: read ? null : parsed, options: { ...o, required_fields: o.required_fields?.map((x) => x.trim()).filter(Boolean) } }
  const text = (key: 'records_path' | 'since_param' | 'id_path' | 'batch_path', label: string, placeholder: string) => <Field label={label} htmlFor={`ep-${key}`}><Input id={`ep-${key}`} value={o[key] ?? ''} placeholder={placeholder} onChange={(e) => setO({ ...o, [key]: e.target.value })} /></Field>
  const number = (key: 'timeout' | 'retries', label: string, placeholder: string, max: number) => <Field label={label} htmlFor={`ep-${key}`}><Input id={`ep-${key}`} type="number" min={0} max={max} value={o[key] ?? ''} placeholder={placeholder} onChange={(e) => setO({ ...o, [key]: e.target.value === '' ? undefined : Number(e.target.value) })} /></Field>

  return (
    <Modal open page onClose={onClose} title={id ? endpoint.name : 'New request'} footer={<><Button size="sm" variant="outline" onClick={onClose}>Cancel</Button>
      <Button size="sm" disabled={!f.name.trim() || badBody || save.isPending} onClick={() => save.mutate({ method: id ? 'put' : 'post', path: `/${integration.id}/endpoints${id ? `/${id}` : ''}`, body: payload }, { onSuccess: onClose })}>Save request</Button></>}>
      <div className="mx-auto grid max-w-7xl gap-4 xl:grid-cols-2">
        <div className="space-y-4">
          <Section title="Request">
            <div className="space-y-4">
              <Field label="Name *" htmlFor="ep-name"><Input id="ep-name" maxLength={120} value={f.name} onChange={(e) => setF({ ...f, name: e.target.value })} placeholder="e.g. Get products" /></Field>
              <Field label="Address" htmlFor="ep-path">
                <div className="flex gap-2"><div className="w-28 shrink-0"><Select aria-label="Method" value={f.method} onChange={(e) => setF({ ...f, method: e.target.value as Method })}>{METHODS.map((m) => <option key={m}>{m}</option>)}</Select></div>
                  <Input id="ep-path" className="font-mono" value={f.path} onChange={(e) => setF({ ...f, path: e.target.value })} placeholder="/products" /></div>
                <p className="truncate font-mono text-xs text-muted-foreground">{integration.base_url?.replace(/\/$/, '')}/{f.path.replace(/^\//, '')}</p>
              </Field>
              <Field label="Query parameters"><PairsEditor label="Parameter" pairs={query} onChange={setQuery} /></Field>
              <Field label="Headers"><PairsEditor label="Header" pairs={headers} onChange={setHeaders} /></Field>
              {!read && <Field label="Body (JSON), when no mapping fills it" htmlFor="ep-body"><Textarea id="ep-body" className="min-h-28 font-mono text-xs" spellCheck={false} value={body} onChange={(e) => setBody(e.target.value)} />{badBody && <p role="alert" className="text-xs text-destructive">This is not valid JSON.</p>}</Field>}
            </div>
          </Section>
          <Section title="Answer & paging">
            <div className="grid gap-4 sm:grid-cols-2">
              {read || f.method === 'POST' ? text('records_path', 'Records are at', 'data.items') : null}
              {!read && text('id_path', 'New id is at', 'data.id')}
              {!read && <Field label="Send" htmlFor="ep-as"><Select id="ep-as" value={o.send_as ?? 'RECORD'} onChange={(e) => setO({ ...o, send_as: e.target.value as 'RECORD' | 'BATCH' })}><option value="RECORD">One request per record</option><option value="BATCH">Many records together</option></Select></Field>}
              {!read && o.send_as === 'BATCH' && text('batch_path', 'List goes in', 'items')}
              {(read || f.method === 'POST') && <>
                {text('since_param', 'Parameter "changed since"', 'updated_since')}
                <Field label="Pages" htmlFor="ep-pg"><Select id="ep-pg" value={pg.type ?? 'NONE'} onChange={(e) => setO({ ...o, pagination: { ...pg, type: e.target.value as 'NONE' } })}><option value="NONE">Everything in one answer</option><option value="PAGE">Page number</option><option value="OFFSET">Offset</option><option value="CURSOR">Next cursor</option></Select></Field>
                {(pg.type ?? 'NONE') !== 'NONE' && <>
                  <Field label={`${pg.type === 'PAGE' ? 'Page' : pg.type === 'OFFSET' ? 'Offset' : 'Cursor'} parameter`} htmlFor="ep-pp"><Input id="ep-pp" value={pg.param ?? ''} placeholder={pg.type?.toLowerCase()} onChange={(e) => setO({ ...o, pagination: { ...pg, param: e.target.value } })} /></Field>
                  <Field label="Page size parameter" htmlFor="ep-ps"><Input id="ep-ps" value={pg.size_param ?? ''} placeholder="per_page" onChange={(e) => setO({ ...o, pagination: { ...pg, size_param: e.target.value } })} /></Field></>}
                {pg.type === 'CURSOR' && <Field label="Next cursor is at *" htmlFor="ep-pn"><Input id="ep-pn" value={pg.next_path ?? ''} placeholder="meta.next_cursor" onChange={(e) => setO({ ...o, pagination: { ...pg, next_path: e.target.value } })} /></Field>}
                <Field label="Fields every record must have" htmlFor="ep-rf"><Input id="ep-rf" value={(o.required_fields ?? []).join(', ')} placeholder="id, name" onChange={(e) => setO({ ...o, required_fields: e.target.value === '' ? [] : e.target.value.split(',').map((x) => x.trimStart()) })} /></Field></>}
              {number('timeout', 'Timeout (seconds)', String(integration.settings.timeout ?? 15), 60)}
              {number('retries', 'Retries after a failure', '0', 5)}
            </div>
          </Section>
        </div>
        <TryPanel integration={integration} id={id} payload={payload} disabled={badBody} />
      </div>
    </Modal>
  )
}

/** Sends the request as it is typed and shows the real answer. */
export function TryPanel({ integration, id, payload, disabled }: { integration: Integration; id: number | null; payload: object & { method: Method }; disabled?: boolean }) {
  const qc = useQueryClient()
  const send = useChange<{ data: TryResult }>(false)
  const r = send.data?.data
  const go = async () => {
    const writes = payload.method !== 'GET'
    if (writes && !(await confirmDialog({ message: `${payload.method} may change data in ${integration.system_name || integration.name}. Send it?`, confirmLabel: 'Send', danger: true }))) return
    send.mutate({ path: `/${integration.id}/try`, body: { ...payload, endpoint_id: id, confirmed: writes } }, { onSuccess: (x) => { if (x.data.sample) qc.setQueryData(sampleKey(integration.id), x.data) } })
  }
  return (
    <Section title="Test" actions={<Button size="sm" variant="outline" disabled={disabled || send.isPending} onClick={() => void go()}>{send.isPending ? 'Sending…' : 'Send test request'}</Button>}>
      {!r ? <p className="text-sm text-muted-foreground">The answer appears here.</p> : (
        <div className="space-y-3">
          <div className="flex flex-wrap items-center gap-3 text-sm"><HttpStatus status={r.status} ok={r.ok} /><span className="text-muted-foreground">{r.duration_ms} ms</span>{r.records !== null && r.ok && <span className="text-muted-foreground">{r.records} records</span>}</div>
          {r.error && <p role="alert" className="text-sm text-destructive">{r.error}</p>}
          {r.ok && !r.records_path_found && <p role="alert" className="text-sm text-amber-700">There is nothing at the place "Records are at" names.</p>}
          {r.missing_fields.length > 0 && <p role="alert" className="text-sm text-amber-700">Missing in the record: {r.missing_fields.join(', ')}</p>}
          {(r.body !== '' && r.body !== null) && <JsonView value={r.body} className="max-h-[60vh]" />}
        </div>
      )}
    </Section>
  )
}
