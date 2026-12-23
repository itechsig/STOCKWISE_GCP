import { useMemo, useRef, useState } from 'react'
import { Link, useNavigate } from 'react-router-dom'
import { History, Loader2, Lock, MessageSquare, MessagesSquare, Paperclip, Pencil, Send, Trash2, X } from 'lucide-react'
import { useIrByDocument } from '@/features/importantRequests/api'
import { useAuth } from '@/auth/AuthContext'
import { apiErrorMessage } from '@/lib/api'
import { toast } from '@/lib/notify'
import {
  DOC_PATH, EVENT_LABEL, FIELD_LABEL, downloadAttachment, fmtWhen, showValue, useAudit, useDocMutations, useFeed,
  type DocType, type FeedItem,
} from '@/features/documents/api'
import { Badge } from '@/components/ui/badge'
import { Button } from '@/components/ui/button'
import { Modal } from '@/components/ui/modal'
import { Textarea } from '@/components/ui/textarea'
import { confirmDialog } from '@/components/ui/confirm'
import { cn } from '@/lib/utils'

type Filter = 'all' | 'messages' | 'notes' | 'changes'

/** a small text tab: Message / Note and the timeline filters */
const tab = (active: boolean) => cn('rounded px-2 py-1 text-xs transition-colors', active ? 'bg-muted font-medium text-foreground' : 'text-muted-foreground hover:text-foreground')

/** The message box, always open at the top of the panel. Ctrl+Enter sends. */
function Composer({ type, id, mode }: { type: DocType; id: number; mode: 'MESSAGE' | 'NOTE' }) {
  const m = useDocMutations(type, id)
  const [body, setBody] = useState('')
  const [files, setFiles] = useState<File[]>([])
  const input = useRef<HTMLInputElement>(null)
  const note = mode === 'NOTE'
  const submit = () => {
    if (!body.trim() && files.length === 0) return
    m.post.mutate({ kind: mode, body: body.trim(), files }, {
      onSuccess: () => { toast.success(note ? 'Note logged.' : 'Message sent.'); setBody(''); setFiles([]) },
      onError: (e) => toast.fromError(e, apiErrorMessage(e)),
    })
  }
  return (
    <div className={cn('rounded-md border focus-within:ring-1 focus-within:ring-ring', note ? 'border-amber-200 bg-amber-50/40' : 'bg-background')}>
      <Textarea rows={2} maxLength={5000} value={body} onChange={(e) => setBody(e.target.value)}
        onKeyDown={(e) => { if (e.key === 'Enter' && (e.ctrlKey || e.metaKey)) { e.preventDefault(); submit() } }}
        aria-label={note ? 'Internal note' : 'Message'}
        className="min-h-[3.5rem] resize-y border-0 bg-transparent shadow-none focus-visible:ring-0 focus-visible:ring-offset-0"
        placeholder={note ? 'Log an internal note (staff only)…' : 'Write a message…'} />
      {files.length > 0 && (
        <div className="flex flex-wrap gap-1 px-2">{files.map((f, i) => (
          <Badge key={i} variant="neutral" className="max-w-full gap-1"><span className="truncate">{f.name}</span><button type="button" aria-label={`Remove ${f.name}`} onClick={() => setFiles((x) => x.filter((_, j) => j !== i))}><X className="size-3" /></button></Badge>
        ))}</div>
      )}
      <div className="flex items-center justify-between gap-2 px-1.5 pb-1.5">
        <input ref={input} type="file" multiple hidden onChange={(e) => { setFiles((x) => [...x, ...Array.from(e.target.files ?? [])].slice(0, 5)); e.target.value = '' }} />
        <Button size="sm" variant="ghost" className="h-7 px-2 text-muted-foreground" title="Attach files (up to 5, 10 MB each)" aria-label="Attach files"
          onClick={() => input.current?.click()} disabled={files.length >= 5}><Paperclip className="size-4" /></Button>
        <Button size="sm" className="h-7" disabled={m.post.isPending || (!body.trim() && files.length === 0)} onClick={submit}>
          {m.post.isPending ? <Loader2 className="size-3.5 animate-spin" /> : <Send className="size-3.5" />} {note ? 'Log' : 'Send'}
        </Button>
      </div>
    </div>
  )
}

function AuditModal({ type, id, onClose }: { type: DocType; id: number; onClose: () => void }) {
  const { data, isLoading } = useAudit(type, id, true)
  return (
    <Modal open onClose={onClose} title="Audit trail" page>
      {isLoading ? <p className="py-6 text-center text-sm text-muted-foreground">Loading…</p> : (data ?? []).length === 0 ? <p className="py-6 text-center text-sm text-muted-foreground">No recorded changes yet.</p> : (
        <div className="overflow-x-auto">
          <table className="w-full text-[13px]">
            <thead className="bg-slate-100 text-left text-xs text-slate-600"><tr>
              <th className="px-3 py-2">Time</th><th className="px-3 py-2">User</th><th className="px-3 py-2">Event</th><th className="px-3 py-2">Field</th><th className="px-3 py-2">Before</th><th className="px-3 py-2">After</th><th className="px-3 py-2">Reason</th><th className="px-3 py-2">IP</th>
            </tr></thead>
            <tbody>
              {(data ?? []).flatMap((r) => {
                const fields = Object.entries(r.changes ?? {})
                const rows = fields.length ? fields : [['', [null, null]] as [string, [unknown, unknown]]]
                return rows.map(([f, [b, a]], i) => (
                  <tr key={`${r.id}-${f}`} className={cn(i === 0 && 'border-t')}>
                    <td className="whitespace-nowrap px-3 py-1.5">{i === 0 ? fmtWhen(r.at) : ''}</td>
                    <td className="px-3 py-1.5">{i === 0 ? r.user_name ?? '-' : ''}</td>
                    <td className="px-3 py-1.5">{i === 0 ? `${EVENT_LABEL[r.event] ?? r.event} · ${r.model}` : ''}</td>
                    <td className="px-3 py-1.5 text-muted-foreground">{FIELD_LABEL[f] ?? f}</td>
                    <td className="px-3 py-1.5 text-red-700">{f ? showValue(b) : ''}</td>
                    <td className="px-3 py-1.5 text-emerald-700">{f ? showValue(a) : ''}</td>
                    <td className="px-3 py-1.5">{i === 0 ? r.reason ?? '' : ''}</td>
                    <td className="px-3 py-1.5 text-muted-foreground">{i === 0 ? r.ip ?? '' : ''}</td>
                  </tr>
                ))
              })}
            </tbody>
          </table>
        </div>
      )}
    </Modal>
  )
}

/** Tracked changes show at most 3 fields; the rest is behind "Details" (the Audit trail). */
const SHOWN_FIELDS = 3
type Tracking = FeedItem & { kind: 'TRACKING' }
/** what a reader understands: fields with a name of their own, not ids and technical columns */
const readable = (i: Tracking) => (i.event === 'CREATED' ? [] : Object.entries(i.changes ?? {}).filter(([f, [b, a]]) => f in FIELD_LABEL && !f.endsWith('_id') && showValue(b) !== showValue(a)))

/** One save touches several records: the changes one person made in the same minute are one entry. */
function grouped(items: FeedItem[]): (FeedItem | { group: Tracking[] })[] {
  const out: (FeedItem | { group: Tracking[] })[] = []
  for (const i of items) {
    if (i.kind !== 'TRACKING') { out.push(i); continue }
    const last = out[out.length - 1]
    if (last && 'group' in last && last.group[0].user_name === i.user_name && last.group[0].event === i.event && fmtWhen(last.group[0].at) === fmtWhen(i.at)) last.group.push(i as Tracking)
    else out.push({ group: [i as Tracking] })
  }
  return out
}

function TrackingEntry({ group, onAudit }: { group: Tracking[]; onAudit: () => void }) {
  const first = group[0]
  const lines = [...new Map(group.flatMap(readable).map(([f, [b, a]]) => [`${f}|${showValue(b)}|${showValue(a)}`, [f, b, a] as const])).values()]
  const reasons = [...new Set(group.map((g) => g.reason).filter(Boolean))]
  return (
    <li className="flex gap-2.5">
      <History className="mt-0.5 size-3.5 shrink-0 text-muted-foreground" />
      <div className="min-w-0 flex-1">
        <div className="text-xs text-muted-foreground"><span className="text-foreground">{first.user_name ?? 'System'}</span> · {EVENT_LABEL[first.event] ?? first.event} · {fmtWhen(first.at)}</div>
        {lines.length > 0 && (
          <ul className="mt-0.5 space-y-0.5 text-[13px]">
            {lines.slice(0, SHOWN_FIELDS).map(([f, b, a], i) => (
              <li key={i} className="break-words"><span className="text-muted-foreground">{FIELD_LABEL[f]}:</span> <span className="text-muted-foreground line-through">{showValue(b)}</span> → <span>{showValue(a)}</span></li>
            ))}
          </ul>
        )}
        {reasons.map((r) => <div key={r} className="text-xs text-muted-foreground">Reason: {r}</div>)}
        {lines.length > SHOWN_FIELDS && <button type="button" className="mt-0.5 text-xs text-primary hover:underline" onClick={onAudit}>+{lines.length - SHOWN_FIELDS} more</button>}
      </div>
    </li>
  )
}

function FeedEntry({ type, id, item }: { type: DocType; id: number; item: FeedItem }) {
  const m = useDocMutations(type, id)
  const [editing, setEditing] = useState(false)
  const [text, setText] = useState(item.kind !== 'TRACKING' ? item.body ?? '' : '')
  if (item.kind === 'TRACKING') return null
  const note = item.kind === 'NOTE'
  return (
    <li className="group flex gap-2.5">
      {note ? <Lock className="mt-0.5 size-3.5 shrink-0 text-amber-600" /> : <MessageSquare className="mt-0.5 size-3.5 shrink-0 text-primary" />}
      <div className={cn('min-w-0 flex-1', note && 'border-l-2 border-amber-300 pl-2')}>
        <div className="flex items-start justify-between gap-2">
          <div className="text-xs text-muted-foreground"><span className="font-medium text-foreground">{item.user_name ?? '-'}</span> · {fmtWhen(item.at)}{note && ' · internal note'}{item.edited && ' · edited'}</div>
          {item.can_edit && !editing && !item.deleted && (
            <div className="flex shrink-0 gap-1.5 opacity-60 group-hover:opacity-100">
              <button type="button" aria-label="Edit message" className="text-muted-foreground hover:text-foreground" onClick={() => setEditing(true)}><Pencil className="size-3.5" /></button>
              <button type="button" aria-label="Delete message" className="text-muted-foreground hover:text-destructive" onClick={async () => {
                if (await confirmDialog({ message: 'Delete this message? It is shown as deleted and kept in the audit trail.', danger: true }))
                  m.remove.mutate(item.message_id, { onError: (e) => toast.fromError(e, apiErrorMessage(e)) })
              }}><Trash2 className="size-3.5" /></button>
            </div>
          )}
        </div>
        {item.deleted ? <div className="text-[13px] italic text-muted-foreground">This message was deleted.</div> : editing ? (
          <div className="mt-1 space-y-1.5">
            <Textarea rows={3} maxLength={5000} value={text} onChange={(e) => setText(e.target.value)} autoFocus />
            <div className="flex justify-end gap-1.5">
              <Button size="sm" variant="ghost" className="h-7" onClick={() => { setEditing(false); setText(item.body ?? '') }}>Cancel</Button>
              <Button size="sm" className="h-7" disabled={!text.trim() || m.edit.isPending} onClick={() => m.edit.mutate({ messageId: item.message_id, body: text.trim() }, { onSuccess: () => setEditing(false), onError: (e) => toast.fromError(e, apiErrorMessage(e)) })}>Save</Button>
            </div>
          </div>
        ) : (
          <div className="whitespace-pre-wrap break-words text-[13px] leading-relaxed">{item.body}</div>
        )}
        {!item.deleted && item.attachments.length > 0 && (
          <div className="mt-1 flex flex-wrap gap-1">{item.attachments.map((a) => (
            <button key={a.id} type="button" className="inline-flex max-w-full items-center gap-1 rounded border px-1.5 py-0.5 text-xs text-primary hover:bg-muted"
              onClick={() => downloadAttachment(type, id, a).catch((e) => toast.fromError(e, apiErrorMessage(e)))}><Paperclip className="size-3 shrink-0" /><span className="truncate">{a.name}</span></button>
          ))}</div>
        )}
      </div>
    </li>
  )
}

/**
 * Odoo-style Chatter as a narrow panel beside the document: write (Message / Note), then one timeline of messages, internal notes (staff only) and tracked changes, newest first.
 * The full Audit Trail opens from the history icon.
 */
/**
 * "Discuss": take this transaction to Important Request, the place to talk about anything. Opens a new topic
 * pointing at the document; the topics already about it are listed under the same button.
 */
export function DiscussButton({ type, id, number }: { type: DocType; id: number; number: string | null }) {
  const { hasPermission } = useAuth()
  const navigate = useNavigate()
  const [open, setOpen] = useState(false)
  const topics = useIrByDocument(type, id, hasPermission('important_request.access'))
  if (!hasPermission('important_request.access')) return null
  const n = topics.data?.length ?? 0
  const start = () => {
    const q = new URLSearchParams({ ref_type: type, ref_id: String(id), ref_label: DOC_LABEL[type] ?? 'Document', ref_path: DOC_PATH[type](id), ...(number ? { ref_number: number } : {}) })
    navigate(`/important-requests/baru?${q}`)
  }
  return (
    <div className="relative">
      <button type="button" className={tab(open)} aria-expanded={open} title="Discuss this document in Important Request"
        onClick={() => (n === 0 && hasPermission('important_request.create') ? start() : setOpen((v) => !v))}>
        <MessagesSquare className="mr-1 inline size-3.5" />Discuss{n > 0 && <span className="ml-1 rounded-full bg-primary/15 px-1.5 text-[10.5px] tabular-nums text-primary">{n}</span>}
      </button>
      {open && (
        <div role="menu" className="absolute right-0 top-full z-30 mt-1 w-72 rounded-md border bg-card p-1 text-sm shadow-lg" onMouseLeave={() => setOpen(false)}>
          {(topics.data ?? []).map((t) => (
            <Link key={t.id} role="menuitem" to={`/important-requests/${t.id}`} className="block rounded px-2.5 py-2 hover:bg-muted">
              <span className="block truncate font-medium">{t.title}</span>
              <span className="text-xs text-muted-foreground">{t.number} · {t.status_label}</span>
            </Link>
          ))}
          {n === 0 && <p className="px-2.5 py-2 text-xs text-muted-foreground">No discussion yet.</p>}
          {hasPermission('important_request.create') && (
            <>
              <div className="my-1 border-t" />
              <button type="button" role="menuitem" onClick={start} className="w-full rounded px-2.5 py-2 text-left font-medium text-primary hover:bg-muted">+ New discussion</button>
            </>
          )}
        </div>
      )}
    </div>
  )
}

/** the documents' names, as their pages call them */
const DOC_LABEL: Partial<Record<DocType, string>> = {
  item_request: 'Item Request', delivery_order: 'Delivery Order', ppb_draft: 'Draft Purchase Request', purchase_request: 'Purchase Request',
  purchase_order: 'Purchase Order', receipt: 'Receipt', purchase_return: 'Return', price_list_draft: 'Draft Purchase Information',
  stock_adjustment: 'Stock Adjustment', stock_opname: 'Stock Opname', mrp_order: 'Manufacturing Order', disassembly_order: 'Disassembly Order', sales_order: 'Sales Order',
}

export function Chatter({ type, id, className }: { type: DocType; id: number; className?: string }) {
  const feed = useFeed(type, id)
  const [mode, setMode] = useState<'MESSAGE' | 'NOTE'>('MESSAGE')
  const [filter, setFilter] = useState<Filter>('all')
  const [auditOpen, setAuditOpen] = useState(false)
  const staff = feed.data?.meta?.staff ?? false
  const items = useMemo(() => (feed.data?.data ?? []).filter((i) =>
    filter === 'all' ? true : filter === 'messages' ? i.kind === 'MESSAGE' : filter === 'notes' ? i.kind === 'NOTE' : i.kind === 'TRACKING'), [feed.data, filter])
  const writeMode = staff ? mode : 'MESSAGE'

  return (
    <section aria-label="Chatter" className={cn('flex flex-col rounded-lg border bg-card text-sm lg:max-h-[calc(100vh-6rem)]', className)}>
      <div className="flex items-center justify-between gap-2 border-b px-3 py-2">
        <h2 className="text-sm font-semibold">Chatter</h2>
        <div className="flex items-center gap-0.5">
          <DiscussButton type={type} id={id} number={feed.data?.meta?.document?.number ?? null} />
          <button type="button" aria-pressed={writeMode === 'MESSAGE'} className={tab(writeMode === 'MESSAGE')} onClick={() => setMode('MESSAGE')}>Message</button>
          {staff && <button type="button" aria-pressed={writeMode === 'NOTE'} className={tab(writeMode === 'NOTE')} onClick={() => setMode('NOTE')}>Note</button>}
        </div>
      </div>

      <div className="border-b p-3">
        <Composer key={writeMode} type={type} id={id} mode={writeMode} />
      </div>

      <div className="flex items-center justify-between gap-1 border-b px-2 py-1.5">
        <div className="flex flex-wrap gap-0.5">
          {(['all', 'messages', ...(staff ? ['notes'] : []), 'changes'] as Filter[]).map((f) => (
            <button key={f} type="button" aria-pressed={filter === f} onClick={() => setFilter(f)} className={tab(filter === f)}>
              {{ all: 'All', messages: 'Messages', notes: 'Notes', changes: 'Changes' }[f]}
            </button>
          ))}
        </div>
        <button type="button" title="Audit trail" aria-label="Audit trail" className="rounded p-1 text-muted-foreground hover:bg-muted hover:text-foreground" onClick={() => setAuditOpen(true)}><History className="size-3.5" /></button>
      </div>

      <div className="min-h-0 flex-1 overflow-y-auto p-3">
        {feed.isLoading ? <p className="py-4 text-center text-xs text-muted-foreground">Loading…</p> : items.length === 0 ? <p className="py-4 text-center text-xs text-muted-foreground">Nothing here yet.</p> : (
          <ul className="space-y-3">{grouped(items).map((i) => ('group' in i
            ? <TrackingEntry key={i.group[0].id} group={i.group} onAudit={() => setAuditOpen(true)} />
            : <FeedEntry key={i.id} type={type} id={id} item={i} />))}</ul>
        )}
      </div>
      {auditOpen && <AuditModal type={type} id={id} onClose={() => setAuditOpen(false)} />}
    </section>
  )
}
