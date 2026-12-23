import { useMemo, useState } from 'react'
import { Link, useSearchParams } from 'react-router-dom'
import { Plus, Trash2, X } from 'lucide-react'
import { useAuth } from '@/auth/AuthContext'
import {
  JOURNAL_SOURCES, postableOptions, today, useAccounts, useCreateJournal, useJournal, useJournals, useReverseJournal,
  type Journal, type JournalSource,
} from '@/features/accounting/api'
import { apiErrorMessage } from '@/lib/api'
import { PageHeader } from '@/components/PageHeader'
import { FilterBar } from '@/components/FilterBar'
import { DataTable, type Column } from '@/components/DataTable'
import { useInfiniteRows } from '@/components/InfiniteRows'
import { Badge } from '@/components/ui/badge'
import { Button } from '@/components/ui/button'
import { Input } from '@/components/ui/input'
import { Label } from '@/components/ui/label'
import { Modal } from '@/components/ui/modal'
import { Select } from '@/components/ui/select'
import { SearchSelect } from '@/components/ui/search-select'
import { AccountingGate, Money, NotStartedNote } from './common'

const fmtDate = (v: string | null) => (v ? new Date(v).toLocaleDateString('en-GB', { day: 'numeric', month: 'short', year: 'numeric' }) : '-')

const columns: Column<Journal>[] = [
  { key: 'number', header: 'Journal no.', cell: (j) => <span className="whitespace-nowrap font-medium">{j.number}</span> },
  { key: 'date', header: 'Date', cell: (j) => <span className="whitespace-nowrap">{fmtDate(j.date)}</span> },
  { key: 'source', header: 'Source', cell: (j) => <Badge variant={JOURNAL_SOURCES[j.source].variant}>{JOURNAL_SOURCES[j.source].label}</Badge> },
  { key: 'description', header: 'Description', cell: (j) => <span className="line-clamp-1 max-w-[26rem]">{j.description ?? '-'}{j.reversed_by_id && <span className="ml-2 text-xs text-red-700">reversed</span>}</span> },
  { key: 'reference', header: 'Document', cell: (j) => <span className="whitespace-nowrap text-muted-foreground">{j.reference?.label ?? '-'}</span> },
  { key: 'total', header: 'Amount', className: 'text-right', cell: (j) => <Money value={j.total} /> },
]

/** Every journal, newest first: those of stock movements, the opening, revaluations, general journals and reversals. */
export function JournalsPage() {
  const { hasPermission } = useAuth()
  const canPost = hasPermission('accounting.journal')
  const [params, setParams] = useSearchParams()
  const [search, setSearch] = useState('')
  const [source, setSource] = useState('')
  const [from, setFrom] = useState('')
  const [to, setTo] = useState('')
  const [page, setPage] = useState(1)
  const [creating, setCreating] = useState(false)
  const accountId = params.get('account') ?? ''
  const { data, isLoading, isError, error } = useJournals({ search: search || undefined, source: source || undefined, from: from || undefined, to: to || undefined, account_id: accountId || undefined, page })
  const { rows, footer } = useInfiniteRows(data, page, setPage, 'accounting-journals')
  const openId = Number(params.get('journal')) || null
  const open = (id: number | null) => setParams((p) => { const n = new URLSearchParams(p); if (id) n.set('journal', String(id)); else n.delete('journal'); return n })
  const filtered = !!(search || source || from || to || accountId)
  const set = (f: (v: string) => void) => (e: { target: { value: string } }) => { f(e.target.value); setPage(1) }
  const accounts = useAccounts()
  const account = accounts.data?.find((a) => String(a.id) === accountId)

  return (
    <AccountingGate>
      <div className="space-y-4">
        <PageHeader title="Journal Entries" actions={canPost && <Button size="sm" onClick={() => setCreating(true)}><Plus className="size-4" /> New Journal</Button>} />
        <NotStartedNote canSetup={hasPermission('accounting.setup')} />
        <FilterBar>
          <Input className="w-full sm:max-w-xs" placeholder="Search number, description, item…" value={search} onChange={set(setSearch)} />
          <div className="w-full sm:w-44"><Select aria-label="Source" value={source} onChange={set(setSource)}>
            <option value="">All sources</option>
            {Object.entries(JOURNAL_SOURCES).map(([k, v]) => <option key={k} value={k}>{v.label}</option>)}
          </Select></div>
          <Input type="date" aria-label="From" className="w-40" value={from} onChange={set(setFrom)} />
          <Input type="date" aria-label="To" className="w-40" value={to} onChange={set(setTo)} />
          {account && <Badge variant="default">{account.code} {account.name}</Badge>}
          {filtered && <Button variant="ghost" size="sm" className="h-10" onClick={() => { setSearch(''); setSource(''); setFrom(''); setTo(''); setPage(1); setParams({}) }}><X className="size-4" /> Reset</Button>}
        </FilterBar>
        {isError && <p role="alert" className="rounded-md bg-destructive/10 px-3 py-2 text-sm text-destructive">{apiErrorMessage(error)}</p>}
        <DataTable columns={columns} rows={rows} footer={footer} rowKey={(j) => j.id} isLoading={isLoading} onRowClick={(j) => open(j.id)}
          emptyText={filtered ? 'No journal for this filter.' : 'No journal yet.'} />
      </div>
      {openId && <JournalModal id={openId} onClose={() => open(null)} onOpen={open} />}
      {creating && <JournalForm onClose={() => setCreating(false)} onPosted={(id) => { setCreating(false); open(id) }} />}
    </AccountingGate>
  )
}

function JournalModal({ id, onClose, onOpen }: { id: number; onClose: () => void; onOpen: (id: number) => void }) {
  const { data: j, isLoading, isError, error } = useJournal(id)
  const reverse = useReverseJournal()
  const [reason, setReason] = useState('')
  const [asking, setAsking] = useState(false)
  const debit = j?.lines.reduce((s, l) => s + l.debit, 0) ?? 0
  const credit = j?.lines.reduce((s, l) => s + l.credit, 0) ?? 0

  return (
    <Modal open onClose={onClose} title={j ? `Journal ${j.number}` : 'Journal'} className="max-w-4xl"
      footer={j?.can_reverse && (asking
        ? <><Input aria-label="Reason" placeholder="Reason for the reversal" value={reason} onChange={(e) => setReason(e.target.value)} className="w-72" />
          <Button variant="outline" size="sm" onClick={() => setAsking(false)}>Cancel</Button>
          <Button variant="destructive" size="sm" disabled={reason.trim().length < 3 || reverse.isPending} onClick={() => reverse.mutate({ id, reason }, { onSuccess: (b) => onOpen(b.id) })}>Reverse</Button></>
        : <Button variant="outline" size="sm" onClick={() => setAsking(true)}>Reverse journal</Button>)}>
      {isLoading && <p className="text-sm text-muted-foreground">Loading…</p>}
      {(isError || reverse.isError) && <p role="alert" className="text-sm text-destructive">{apiErrorMessage(error ?? reverse.error)}</p>}
      {j && <div className="space-y-3">
        <div className="flex flex-wrap gap-x-6 gap-y-1 text-sm">
          <span>{fmtDate(j.date)}</span>
          <Badge variant={JOURNAL_SOURCES[j.source as JournalSource].variant}>{JOURNAL_SOURCES[j.source as JournalSource].label}</Badge>
          {j.reference && (j.reference.to ? <Link className="text-primary underline" to={j.reference.to}>{j.reference.label}</Link> : <span>{j.reference.label}</span>)}
          {j.created_by && <span className="text-muted-foreground">by {j.created_by}</span>}
          {j.reversal_of && <button type="button" className="text-primary underline" onClick={() => j.reversal_of_id && onOpen(j.reversal_of_id)}>reverses {j.reversal_of}</button>}
          {j.reversed_by && <button type="button" className="text-red-700 underline" onClick={() => j.reversed_by_id && onOpen(j.reversed_by_id)}>reversed by {j.reversed_by}</button>}
        </div>
        {j.description && <p className="text-sm">{j.description}</p>}
        <div className="overflow-x-auto rounded-lg border">
          <table className="w-full min-w-[40rem] text-sm">
            <thead className="bg-muted/50 text-left text-xs text-muted-foreground"><tr><th className="px-3 py-2">Account</th><th className="px-3 py-2">Item · dimension · memo</th><th className="px-3 py-2 text-right">Debit</th><th className="px-3 py-2 text-right">Credit</th></tr></thead>
            <tbody>
              {j.lines.map((l) => (
                <tr key={l.id} className="border-t">
                  <td className={`px-3 py-1.5 ${l.credit ? 'pl-8' : ''}`}>{l.account}</td>
                  <td className="px-3 py-1.5 text-muted-foreground">{[l.item, l.dimension, l.memo].filter(Boolean).join(' · ') || '-'}</td>
                  <td className="px-3 py-1.5 text-right">{l.debit ? <Money value={l.debit} /> : ''}</td>
                  <td className="px-3 py-1.5 text-right">{l.credit ? <Money value={l.credit} /> : ''}</td>
                </tr>
              ))}
              <tr className="border-t font-semibold"><td className="px-3 py-1.5" colSpan={2}>Total</td><td className="px-3 py-1.5 text-right"><Money value={debit} /></td><td className="px-3 py-1.5 text-right"><Money value={credit} /></td></tr>
            </tbody>
          </table>
        </div>
      </div>}
    </Modal>
  )
}

interface DraftLine { key: number; account: string; debit: string; credit: string; memo: string }

let lineSeq = 0
const blank = (): DraftLine => ({ key: ++lineSeq, account: '', debit: '', credit: '', memo: '' })

function JournalForm({ onClose, onPosted }: { onClose: () => void; onPosted: (id: number) => void }) {
  const accounts = useAccounts()
  const options = useMemo(() => postableOptions(accounts.data), [accounts.data])
  const create = useCreateJournal()
  const [date, setDate] = useState(today())
  const [description, setDescription] = useState('')
  const [lines, setLines] = useState<DraftLine[]>([blank(), blank()])
  const num = (v: string) => (v === '' || Number.isNaN(Number(v)) ? 0 : Number(v))
  const debit = lines.reduce((s, l) => s + num(l.debit), 0)
  const credit = lines.reduce((s, l) => s + num(l.credit), 0)
  const balanced = Math.abs(debit - credit) < 0.005 && debit > 0
  const set = (key: number, patch: Partial<DraftLine>) => setLines((x) => x.map((l) => (l.key === key ? { ...l, ...patch } : l)))
  const ready = balanced && description.trim() !== '' && lines.filter((l) => l.account && (num(l.debit) || num(l.credit))).length >= 2

  const submit = () => create.mutate({
    date, description,
    lines: lines.filter((l) => l.account && (num(l.debit) || num(l.credit))).map((l) => ({ account_id: Number(l.account), debit: num(l.debit), credit: num(l.credit), memo: l.memo || null })),
  }, { onSuccess: (j) => onPosted(j.id) })

  return (
    <Modal open onClose={onClose} title="New general journal" page
      footer={<>
        <span className={`mr-auto text-sm ${balanced ? 'text-emerald-700' : 'text-red-700'}`}>Debit <Money value={debit} /> · Credit <Money value={credit} />{!balanced && debit + credit > 0 && ' · not balanced'}</span>
        <Button variant="outline" size="sm" onClick={onClose}>Cancel</Button>
        <Button size="sm" disabled={!ready || create.isPending} onClick={submit}>Post journal</Button>
      </>}>
      <div className="space-y-4">
        <div className="grid gap-3 sm:grid-cols-[12rem_minmax(0,1fr)]">
          <div className="space-y-1.5"><Label htmlFor="jr-date">Date *</Label><Input id="jr-date" type="date" max={today()} value={date} onChange={(e) => setDate(e.target.value)} /></div>
          <div className="space-y-1.5"><Label htmlFor="jr-desc">Description *</Label><Input id="jr-desc" value={description} onChange={(e) => setDescription(e.target.value)} placeholder="e.g. Setoran modal ke bank" /></div>
        </div>
        <div className="overflow-x-auto rounded-lg border bg-card">
          <table className="w-full min-w-[50rem] text-sm">
            <thead className="bg-muted/50 text-left text-xs text-muted-foreground"><tr><th className="px-3 py-2">Account</th><th className="px-3 py-2">Memo</th><th className="px-3 py-2 text-right">Debit</th><th className="px-3 py-2 text-right">Credit</th><th /></tr></thead>
            <tbody>
              {lines.map((l, i) => (
                <tr key={l.key} className="border-t">
                  <td className="w-80 px-2 py-1.5"><SearchSelect aria-label={`Account line ${i + 1}`} value={l.account} options={options} onChange={(v) => set(l.key, { account: v })} placeholder="Choose account…" /></td>
                  <td className="px-2 py-1.5"><Input aria-label={`Memo line ${i + 1}`} value={l.memo} onChange={(e) => set(l.key, { memo: e.target.value })} /></td>
                  <td className="w-40 px-2 py-1.5"><Input aria-label={`Debit line ${i + 1}`} type="number" min={0} step="any" className="text-right" value={l.debit} onChange={(e) => set(l.key, { debit: e.target.value, credit: e.target.value ? '' : l.credit })} /></td>
                  <td className="w-40 px-2 py-1.5"><Input aria-label={`Credit line ${i + 1}`} type="number" min={0} step="any" className="text-right" value={l.credit} onChange={(e) => set(l.key, { credit: e.target.value, debit: e.target.value ? '' : l.debit })} /></td>
                  <td className="px-2 py-1.5">{lines.length > 2 && <Button size="icon" variant="ghost" aria-label={`Remove line ${i + 1}`} onClick={() => setLines((x) => x.filter((y) => y.key !== l.key))}><Trash2 className="size-4" /></Button>}</td>
                </tr>
              ))}
            </tbody>
          </table>
        </div>
        <Button variant="outline" size="sm" onClick={() => setLines((x) => [...x, blank()])}><Plus className="size-4" /> Add line</Button>
        {create.isError && <p role="alert" className="text-sm text-destructive">{apiErrorMessage(create.error)}</p>}
      </div>
    </Modal>
  )
}
