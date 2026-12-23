import { useState, type ReactNode } from 'react'
import { AlertTriangle, ChevronRight, Plus, Trash2 } from 'lucide-react'
import { useIntegrationStatus, type Health, type Status } from '@/features/integration/api'
import { apiErrorMessage } from '@/lib/api'
import { toast } from '@/lib/notify'
import { cn } from '@/lib/utils'
import { Badge } from '@/components/ui/badge'
import { Button } from '@/components/ui/button'
import { Input } from '@/components/ui/input'
import { Label } from '@/components/ui/label'
import { Modal } from '@/components/ui/modal'

type Variant = 'default' | 'neutral' | 'success' | 'warning' | 'danger'

/** Shown instead of a page while the module's migration has not run on this server. */
export function IntegrationGate({ children }: { children: ReactNode }) {
  const { data, isLoading, isError, error } = useIntegrationStatus()
  if (isLoading) return <Loading />
  if (isError) return <ErrorNote error={error} />
  if (!data?.ready) {
    return (
      <div className="mx-auto max-w-xl rounded-lg border bg-card p-6 text-center">
        <AlertTriangle className="mx-auto size-8 text-amber-500" />
        <h2 className="mt-3 text-lg font-semibold">API & Integration is not active yet</h2>
        <p className="mt-1 text-sm text-muted-foreground">Its migration has not been run on this server.</p>
      </div>
    )
  }
  return <>{children}</>
}

export const Loading = () => <p className="py-10 text-center text-sm text-muted-foreground">Loading…</p>
export const ErrorNote = ({ error }: { error: unknown }) => <p role="alert" className="rounded-md bg-destructive/10 px-3 py-2 text-sm text-destructive">{apiErrorMessage(error)}</p>
export const Empty = ({ children, action }: { children: ReactNode; action?: ReactNode }) => <div className="space-y-3 rounded-lg border border-dashed py-8 text-center text-sm text-muted-foreground"><p>{children}</p>{action}</div>

const STATUS: Record<Status, [string, Variant]> = { DRAFT: ['Draft', 'neutral'], ACTIVE: ['Active', 'success'], INACTIVE: ['Inactive', 'warning'] }
export const IntegrationStatus = ({ status }: { status: Status }) => <Badge variant={STATUS[status][1]}>{STATUS[status][0]}</Badge>

const HEALTH: Record<Health, [string, Variant]> = { HEALTHY: ['Healthy', 'success'], WARNING: ['Some failures', 'warning'], DOWN: ['Failing', 'danger'], OFF: ['Not active', 'neutral'], NO_TRAFFIC: ['No traffic', 'neutral'] }
export const HealthBadge = ({ health }: { health: Health }) => <Badge variant={HEALTH[health][1]}>{HEALTH[health][0]}</Badge>

const RESULTS: Record<string, [string, Variant]> = {
  RUNNING: ['Running', 'default'], SUCCESS: ['Success', 'success'], PARTIAL: ['Partly', 'warning'], FAILED: ['Failed', 'danger'],
  PENDING: ['Waiting', 'neutral'], SENDING: ['Sending', 'default'], DELIVERED: ['Delivered', 'success'], RECEIVED: ['Received', 'neutral'], PROCESSED: ['Processed', 'success'],
}
export const ResultBadge = ({ status }: { status: string }) => <Badge variant={RESULTS[status]?.[1] ?? 'neutral'}>{RESULTS[status]?.[0] ?? status}</Badge>

export const HttpStatus = ({ status, ok }: { status: number | null; ok: boolean }) => <Badge variant={ok ? 'success' : 'danger'}>{status ?? 'No answer'}</Badge>

const METHOD_COLOR: Record<string, string> = { GET: 'text-blue-700', POST: 'text-emerald-700', PUT: 'text-amber-700', PATCH: 'text-amber-700', DELETE: 'text-red-700' }
export const MethodTag = ({ method }: { method: string }) => <span className={cn('inline-block w-14 shrink-0 font-mono text-xs font-semibold', METHOD_COLOR[method])}>{method}</span>

export const when = (v: string | null | undefined) => (v ? new Date(v).toLocaleString('en-GB', { day: 'numeric', month: 'short', year: 'numeric', hour: '2-digit', minute: '2-digit' }) : '-')
export const size = (n: number) => (n < 1024 ? `${n} B` : n < 1048576 ? `${(n / 1024).toFixed(1)} KB` : `${(n / 1048576).toFixed(1)} MB`)

export function Field({ label, htmlFor, children, className }: { label: string; htmlFor?: string; children: ReactNode; className?: string }) {
  return <div className={cn('min-w-0 space-y-1.5', className)}><Label htmlFor={htmlFor}>{label}</Label>{children}</div>
}

export function Section({ title, actions, children }: { title: string; actions?: ReactNode; children: ReactNode }) {
  return (
    <section className="rounded-lg border bg-card">
      <div className="flex flex-wrap items-center justify-between gap-2 border-b px-4 py-2.5"><h2 className="text-sm font-semibold">{title}</h2>{actions}</div>
      <div className="p-4">{children}</div>
    </section>
  )
}

export function Check({ label, checked, onChange, disabled }: { label: ReactNode; checked: boolean; onChange: (v: boolean) => void; disabled?: boolean }) {
  return <label className="flex items-start gap-2 text-sm"><input type="checkbox" className="mt-0.5 size-4 shrink-0 accent-primary" checked={checked} disabled={disabled} onChange={(e) => onChange(e.target.checked)} /><span className="min-w-0">{label}</span></label>
}

/** An on/off switch: acts at once. */
export function Toggle({ label, checked, onChange, disabled }: { label: string; checked: boolean; onChange: (v: boolean) => void; disabled?: boolean }) {
  return (
    <button type="button" role="switch" aria-checked={checked} aria-label={label} disabled={disabled} onClick={(e) => { e.stopPropagation(); onChange(!checked) }}
      className={cn('relative h-5 w-9 shrink-0 rounded-full transition-colors focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-ring disabled:opacity-50', checked ? 'bg-emerald-600' : 'bg-slate-300')}>
      <span className={cn('absolute left-0.5 top-0.5 size-4 rounded-full bg-white shadow transition-transform', checked && 'translate-x-4')} />
    </button>
  )
}

export type Pair = { k: string; v: string }
export const toPairs = (o: Record<string, unknown> | unknown[] | null | undefined): Pair[] => Object.entries(o ?? {}).map(([k, v]) => ({ k, v: String(v ?? '') }))
export const fromPairs = (p: Pair[]) => Object.fromEntries(p.filter((x) => x.k.trim()).map((x) => [x.k.trim(), x.v]))

export function PairsEditor({ label, pairs, onChange, names = ['Name', 'Value'], secret }: { label: string; pairs: Pair[]; onChange: (p: Pair[]) => void; names?: [string, string]; secret?: boolean }) {
  const set = (i: number, patch: Partial<Pair>) => onChange(pairs.map((p, n) => (n === i ? { ...p, ...patch } : p)))
  return (
    <div className="space-y-2">
      {pairs.map((p, i) => (
        <div key={i} className="flex gap-2">
          <Input aria-label={`${label} ${names[0]} ${i + 1}`} placeholder={names[0]} value={p.k} onChange={(e) => set(i, { k: e.target.value })} />
          <Input aria-label={`${label} ${names[1]} ${i + 1}`} placeholder={names[1]} type={secret ? 'password' : 'text'} autoComplete="off" value={p.v} onChange={(e) => set(i, { v: e.target.value })} />
          <Button type="button" size="icon" variant="ghost" aria-label={`Remove ${label} ${i + 1}`} onClick={() => onChange(pairs.filter((_, n) => n !== i))}><Trash2 className="size-4" /></Button>
        </div>
      ))}
      <Button type="button" size="sm" variant="outline" onClick={() => onChange([...pairs, { k: '', v: '' }])}><Plus className="size-4" /> Add {label.toLowerCase()}</Button>
    </div>
  )
}

/** Collapsible JSON: objects and lists open and close, values keep their type's colour. */
export function JsonView({ value, className }: { value: unknown; className?: string }) {
  if (typeof value === 'string') return <pre className={cn('max-h-96 overflow-auto whitespace-pre-wrap break-all rounded-md bg-muted/50 p-3 font-mono text-xs', className)}>{value}</pre>
  return <div className={cn('max-h-96 overflow-auto rounded-md bg-muted/50 p-3 font-mono text-xs', className)}><JsonNode value={value} depth={0} /></div>
}
function JsonNode({ name, value, depth }: { name?: string; value: unknown; depth: number }) {
  const [open, setOpen] = useState(depth < 3)
  const key = name !== undefined && <span className="text-slate-500">{name}: </span>
  if (value === null || typeof value !== 'object') {
    return <div className="break-all pl-4">{key}<span className={typeof value === 'string' ? 'text-emerald-700' : value === null ? 'text-slate-400' : 'text-blue-700'}>{JSON.stringify(value) ?? '-'}</span></div>
  }
  const entries = Object.entries(value)
  const list = Array.isArray(value)
  if (!entries.length) return <div className="pl-4">{key}{list ? '[]' : '{}'}</div>
  return (
    <div>
      <button type="button" aria-expanded={open} onClick={() => setOpen(!open)} className="flex items-center text-left hover:text-primary">
        <ChevronRight className={cn('size-4 shrink-0 transition-transform', open && 'rotate-90')} />{key}<span className="text-slate-400">{list ? `[${entries.length}]` : `{${entries.length}}`}</span>
      </button>
      {open && <div className="ml-2 border-l pl-2">{entries.map(([k, v]) => <JsonNode key={k} name={k} value={v} depth={depth + 1} />)}</div>}
    </div>
  )
}

/** Also works on the office address without HTTPS, where the browser has no clipboard. */
export async function copy(text: string) {
  try {
    await navigator.clipboard.writeText(text)
  } catch {
    const t = document.createElement('textarea')
    t.value = text
    ;(document.querySelector('[role="dialog"]') ?? document.body).appendChild(t)
    t.select()
    const ok = document.execCommand('copy')
    t.remove()
    if (!ok) return void toast.error('Could not copy: select the text and copy it.')
  }
  toast.success('Copied.')
}

/** A key or secret at its only showing. */
export function SecretOnce({ title, value, onClose }: { title: string; value: string; onClose: () => void }) {
  return (
    <Modal open onClose={onClose} title={title} className="max-w-xl" footer={<><Button variant="outline" size="sm" onClick={() => void copy(value)}>Copy</Button><Button size="sm" onClick={onClose}>I have saved it</Button></>}>
      <p className="mb-2 text-sm">Save it now. It is not shown again.</p>
      <code className="block select-all break-all rounded-md bg-muted p-3 text-sm">{value}</code>
    </Modal>
  )
}

export const minutes = (n: number | null) => (!n ? 'Manual' : n % 1440 === 0 ? `Every ${n / 1440 === 1 ? 'day' : `${n / 1440} days`}` : n % 60 === 0 ? `Every ${n / 60 === 1 ? 'hour' : `${n / 60} hours`}` : n === 1 ? 'Every minute' : `Every ${n} minutes`)
