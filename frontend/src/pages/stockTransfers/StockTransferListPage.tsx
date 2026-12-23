import { UnfinishedDraft } from '@/components/FormDraftNote'
import { useNavigate } from 'react-router-dom'
import { ArrowRight, Plus, X } from 'lucide-react'
import { useAuth } from '@/auth/AuthContext'
import { TRANSFER_STATUS, fmtQty, useTransfers, useTransferWarehouses, type Transfer, type TransferStatus } from '@/features/stockTransfers/api'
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

export const fmtDate = (v: string | null) => (v ? new Date(v).toLocaleDateString('en-GB', { day: 'numeric', month: 'short', year: 'numeric' }) : '-')

export function TransferStatusBadge({ status }: { status: TransferStatus }) {
  const s = TRANSFER_STATUS[status]
  return <Badge variant={s.variant}>{s.label}</Badge>
}

/** GUDANG 1 → ETALASE */
export function Route({ t }: { t: Pick<Transfer, 'from' | 'to'> }) {
  return <span className="inline-flex items-center gap-1.5 whitespace-nowrap">{t.from?.code ?? '-'}<ArrowRight className="size-3.5 text-muted-foreground" />{t.to?.code ?? '-'}</span>
}

const columns: Column<Transfer>[] = [
  { key: 'number', header: 'Transfer no.', cell: (t) => <span className="whitespace-nowrap font-medium">{t.number}</span> },
  { key: 'date', header: 'Date', cell: (t) => <span className="whitespace-nowrap">{fmtDate(t.date)}</span> },
  { key: 'route', header: 'From → To', cell: (t) => <Route t={t} /> },
  { key: 'items', header: 'Items', className: 'text-right', cell: (t) => <span className="tabular-nums">{t.lines_count ?? 0}</span> },
  { key: 'qty', header: 'Total qty', className: 'text-right', cell: (t) => <span className="tabular-nums">{fmtQty(t.total_qty)}</span> },
  { key: 'notes', header: 'Notes', cell: (t) => <span className="line-clamp-1 max-w-[18rem] text-muted-foreground">{t.notes ?? '-'}</span> },
  { key: 'by', header: 'Created by', cell: (t) => t.created_by ?? '-' },
  { key: 'status', header: 'Status', cell: (t) => <TransferStatusBadge status={t.status} /> },
]

/** Stock transfers between warehouses, newest first. */
export function StockTransferListPage() {
  const navigate = useNavigate()
  const { hasPermission } = useAuth()
  const canCreate = hasPermission('inventory.transfer')
  const [search, setSearch] = useRemembered('stock-transfers', 'search', '')
  const [status, setStatus] = useRemembered('stock-transfers', 'status', '')
  const [warehouse, setWarehouse] = useRemembered('stock-transfers', 'warehouse', '')
  const [page, setPage] = useRemembered('stock-transfers', 'page', 1)
  const warehouses = useTransferWarehouses(canCreate)
  const { data, isLoading, isError, error } = useTransfers({ search: search || undefined, status: status || undefined, warehouse_id: warehouse || undefined, page })
  const { rows, footer } = useInfiniteRows(data, page, setPage, 'stock-transfers')
  const filtered = !!(search || status || warehouse)
  const set = (f: (v: string) => void) => (e: { target: { value: string } }) => { f(e.target.value); setPage(1) }
  const empty = filtered ? 'No transfer for this filter.' : 'No stock transfer yet.'

  return (
    <div className="space-y-4">
      <PageHeader title="Stock Transfer" actions={canCreate && <Button size="sm" onClick={() => navigate('/stock-transfers/new')}><Plus className="size-4" /> New Transfer</Button>} />
      <UnfinishedDraft kind="stock-transfer" onOpen={() => navigate('/stock-transfers/new')} />

      <FilterBar>
        <Input className="w-full sm:max-w-sm" placeholder="Search number, item, notes…" value={search} onChange={set(setSearch)} />
        <div className="w-full sm:w-44"><Select aria-label="Status" value={status} onChange={set(setStatus)}>
          <option value="">All statuses</option>
          {Object.entries(TRANSFER_STATUS).map(([k, v]) => <option key={k} value={k}>{v.label}</option>)}
        </Select></div>
        {warehouses.data && <div className="w-full sm:w-44"><Select aria-label="Warehouse" value={warehouse} onChange={set(setWarehouse)}>
          <option value="">All warehouses</option>
          {warehouses.data.map((w) => <option key={w.id} value={w.id}>{w.code}</option>)}
        </Select></div>}
        {filtered && <Button variant="ghost" size="sm" className="h-10" onClick={() => { setSearch(''); setStatus(''); setWarehouse(''); setPage(1) }}><X className="size-4" /> Reset</Button>}
      </FilterBar>

      {isError && <p role="alert" className="rounded-md bg-destructive/10 px-3 py-2 text-sm text-destructive">{apiErrorMessage(error)}</p>}

      <div className="space-y-2 md:hidden">
        {isLoading && rows.length === 0 && <p className="py-6 text-center text-sm text-muted-foreground">Loading…</p>}
        {!isLoading && !isError && rows.length === 0 && <p className="py-6 text-center text-sm text-muted-foreground">{empty}</p>}
        {rows.map((t) => (
          <button key={t.id} type="button" onClick={() => navigate(`/stock-transfers/${t.id}`)} className="block w-full rounded-lg border bg-card p-3 text-left active:bg-muted/50">
            <span className="flex items-start justify-between gap-2"><span className="font-medium">{t.number}</span><TransferStatusBadge status={t.status} /></span>
            <span className="mt-1 block text-xs text-muted-foreground">{fmtDate(t.date)} · {t.created_by ?? '-'}</span>
            <span className="mt-1 block text-sm"><Route t={t} /> · {t.lines_count ?? 0} items</span>
          </button>
        ))}
        {footer}
      </div>
      <div className="hidden md:block">
        <DataTable columns={columns} rows={rows} footer={footer} scrollMemoryKey="stock-transfers" rowKey={(t) => t.id} isLoading={isLoading} onRowClick={(t) => navigate(`/stock-transfers/${t.id}`)} emptyText={empty} />
      </div>
    </div>
  )
}
