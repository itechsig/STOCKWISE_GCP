import { UnfinishedDraft } from '@/components/FormDraftNote'
import { useNavigate } from 'react-router-dom'
import { Plus, X } from 'lucide-react'
import { useAuth } from '@/auth/AuthContext'
import { ADJ_STATUS, diffTone, fmtQty, signed, useAdjOptions, useAdjustments, type Adjustment, type AdjStatus } from '@/features/stockAdjustments/api'
import { apiErrorMessage } from '@/lib/api'
import { PageHeader } from '@/components/PageHeader'
import { DataTable, type Column } from '@/components/DataTable'
import { useInfiniteRows } from '@/components/InfiniteRows'
import { useRemembered } from '@/lib/listMemory'
import { FilterBar } from '@/components/FilterBar'
import { Badge } from '@/components/ui/badge'
import { Button } from '@/components/ui/button'
import { Input } from '@/components/ui/input'
import { Select } from '@/components/ui/select'
import { cn } from '@/lib/utils'

const fmtDate = (v: string | null) => (v ? new Date(v).toLocaleDateString('en-GB', { day: 'numeric', month: 'short', year: 'numeric' }) : '-')

export function AdjStatusBadge({ status }: { status: AdjStatus }) {
  const s = ADJ_STATUS[status]
  return <Badge variant={s.variant}>{s.label}</Badge>
}

/** +5 / −10 = −5: what comes in, what goes out and the net of it */
export function DiffTotals({ a, className }: { a: Pick<Adjustment, 'plus_qty' | 'minus_qty' | 'net_qty'>; className?: string }) {
  return (
    <span className={cn('whitespace-nowrap tabular-nums', className)}>
      <b className={diffTone(a.net_qty)}>{signed(a.net_qty)}</b>
      {a.plus_qty > 0 && a.minus_qty < 0 && <span className="ml-1.5 text-xs text-muted-foreground">(+{fmtQty(a.plus_qty)} / {fmtQty(a.minus_qty)})</span>}
    </span>
  )
}

const columns: Column<Adjustment>[] = [
  { key: 'number', header: 'Adjustment no.', cell: (a) => <><span className="whitespace-nowrap font-medium">{a.number}</span>{a.reversal_of && <div className="text-xs text-muted-foreground">Reversal of {a.reversal_of.number}</div>}</> },
  { key: 'date', header: 'Date', cell: (a) => <span className="whitespace-nowrap">{fmtDate(a.date)}</span> },
  { key: 'wh', header: 'Warehouse', cell: (a) => a.warehouse?.code ?? '-' },
  { key: 'items', header: 'Items', className: 'text-right', cell: (a) => <span className="tabular-nums">{a.lines_count}</span> },
  { key: 'diff', header: 'Difference', className: 'text-right', cell: (a) => <DiffTotals a={a} /> },
  { key: 'reason', header: 'Reason', cell: (a) => a.reason_label },
  { key: 'by', header: 'Created by', cell: (a) => a.created_by ?? '-' },
  { key: 'appr', header: 'Approved by', cell: (a) => a.approved_by ?? '-' },
  { key: 'status', header: 'Status', cell: (a) => <AdjStatusBadge status={a.status} /> },
]

/** Stock Adjustments, newest first. */
export function StockAdjustmentListPage() {
  const navigate = useNavigate()
  const { hasPermission } = useAuth()
  const [search, setSearch] = useRemembered('stock-adjustments', 'search', '')
  const [status, setStatus] = useRemembered('stock-adjustments', 'status', '')
  const [warehouse, setWarehouse] = useRemembered('stock-adjustments', 'warehouse', '')
  const [reason, setReason] = useRemembered('stock-adjustments', 'reason', '')
  const [from, setFrom] = useRemembered('stock-adjustments', 'from', '')
  const [to, setTo] = useRemembered('stock-adjustments', 'to', '')
  const [page, setPage] = useRemembered('stock-adjustments', 'page', 1)
  const options = useAdjOptions()
  const { data, isLoading, isError, error } = useAdjustments({
    search: search || undefined, status: status || undefined, warehouse_id: warehouse || undefined, reason: reason || undefined,
    date_from: from || undefined, date_to: to || undefined, page,
  })
  const { rows, footer } = useInfiniteRows(data, page, setPage, 'stock-adjustments')
  const filtered = !!(search || status || warehouse || reason || from || to)
  const set = (f: (v: string) => void) => (e: { target: { value: string } }) => { f(e.target.value); setPage(1) }
  const empty = filtered ? 'No adjustment for this filter.' : 'No stock adjustment yet.'

  return (
    <div className="space-y-4">
      <PageHeader title="Stock Adjustment" actions={hasPermission('adjustment.create') && <Button size="sm" onClick={() => navigate('/stock-adjustments/new')}><Plus className="size-4" /> New Adjustment</Button>} />
      <UnfinishedDraft kind="stock-adjustment" onOpen={() => navigate('/stock-adjustments/new')} />

      <FilterBar>
        <Input className="w-full sm:max-w-sm" placeholder="Search number, item, notes, creator…" value={search} onChange={set(setSearch)} />
        <div className="w-full sm:w-48"><Select aria-label="Status" value={status} onChange={set(setStatus)}>
          <option value="">All statuses</option>
          {Object.entries(ADJ_STATUS).map(([k, v]) => <option key={k} value={k}>{v.label}</option>)}
        </Select></div>
        <div className="w-full sm:w-44"><Select aria-label="Warehouse" value={warehouse} onChange={set(setWarehouse)}>
          <option value="">All warehouses</option>
          {options.data?.warehouses.map((w) => <option key={w.id} value={w.id}>{w.code}</option>)}
        </Select></div>
        <div className="flex w-full items-center gap-1.5 sm:w-auto">
          <Input type="date" aria-label="From date" className="sm:w-40" value={from} max={to || undefined} onChange={set(setFrom)} />
          <span className="text-muted-foreground">–</span>
          <Input type="date" aria-label="To date" className="sm:w-40" value={to} min={from || undefined} onChange={set(setTo)} />
        </div>
        <div className="w-full sm:w-52"><Select aria-label="Reason" value={reason} onChange={set(setReason)}>
          <option value="">All reasons</option>
          {options.data?.reasons.map((r) => <option key={r.key} value={r.key}>{r.label}</option>)}
        </Select></div>
        {filtered && <Button variant="ghost" size="sm" className="h-10" onClick={() => { setSearch(''); setStatus(''); setWarehouse(''); setReason(''); setFrom(''); setTo(''); setPage(1) }}><X className="size-4" /> Reset</Button>}
      </FilterBar>

      {isError && <p role="alert" className="rounded-md bg-destructive/10 px-3 py-2 text-sm text-destructive">{apiErrorMessage(error)}</p>}

      {/* phone: a card per adjustment */}
      <div className="space-y-2 md:hidden">
        {isLoading && rows.length === 0 && <p className="py-6 text-center text-sm text-muted-foreground">Loading…</p>}
        {!isLoading && !isError && rows.length === 0 && <p className="py-6 text-center text-sm text-muted-foreground">{empty}</p>}
        {rows.map((a) => (
          <button key={a.id} type="button" onClick={() => navigate(`/stock-adjustments/${a.id}`)} className="block w-full rounded-lg border bg-card p-3 text-left active:bg-muted/50">
            <span className="flex items-start justify-between gap-2"><span className="font-medium">{a.number}</span><AdjStatusBadge status={a.status} /></span>
            <span className="mt-1 block text-xs text-muted-foreground">{fmtDate(a.date)} · {a.warehouse?.code ?? '-'} · {a.reason_label} · {a.created_by ?? '-'}</span>
            <span className="mt-1 block text-sm">{a.lines_count} items · <DiffTotals a={a} /></span>
          </button>
        ))}
        {footer}
      </div>
      <div className="hidden md:block">
        <DataTable columns={columns} rows={rows} footer={footer} scrollMemoryKey="stock-adjustments" rowKey={(a) => a.id} isLoading={isLoading} onRowClick={(a) => navigate(`/stock-adjustments/${a.id}`)} emptyText={empty} />
      </div>
    </div>
  )
}
