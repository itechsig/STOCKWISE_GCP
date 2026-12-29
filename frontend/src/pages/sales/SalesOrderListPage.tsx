import { UnfinishedDraft } from '@/components/FormDraftNote'
import { rupiah } from '@/lib/money'
import { useNavigate } from 'react-router-dom'
import { Plus, TrendingUp, X } from 'lucide-react'
import { useAuth } from '@/auth/AuthContext'
import { DELIVERY, SO_STATUS, TRACKING, trackingText, useSos, type So } from '@/features/salesOrders/api'
import { fmtDate, fmtDateTime } from '@/features/mrp/api'
import { Tabs } from '@/components/mrp/MrpParts'
import { PageHeader } from '@/components/PageHeader'
import { DataTable, type Column } from '@/components/DataTable'
import { useInfiniteRows } from '@/components/InfiniteRows'
import { FilterBar } from '@/components/FilterBar'
import { useRemembered } from '@/lib/listMemory'
import { SalesConnections } from '@/components/sales/SalesConnections'
import { Badge } from '@/components/ui/badge'
import { Button } from '@/components/ui/button'
import { Input } from '@/components/ui/input'
import { Select } from '@/components/ui/select'
import { usePrices } from '@/auth/prices'

type Scope = 'open' | 'done' | 'all'
const SCOPE: Record<Scope, string | undefined> = { open: 'DRAFT,WAITING,CONFIRMED', done: 'DONE,CANCELLED', all: undefined }

const allColumns: Column<So>[] = [
  { key: 'number', header: 'Sales Order', cell: (o) => <span className="whitespace-nowrap font-medium">{o.number}</span> },
  { key: 'customer', header: 'Customer', cell: (o) => <div className="leading-tight"><div>{o.customer_name}</div>{o.customer_po && <div className="text-xs text-muted-foreground">PO {o.customer_po}</div>}</div> },
  { key: 'date', header: 'Order date', cell: (o) => <span className="whitespace-nowrap">{fmtDate(o.order_date)}</span> },
  { key: 'delivery', header: 'Delivery', cell: (o) => <span className="whitespace-nowrap">{fmtDate(o.delivery_date)}</span> },
  { key: 'lines', header: 'Items', className: 'text-right', cell: (o) => <span className="tabular-nums">{o.lines_count}</span> },
  { key: 'total', header: 'Total', className: 'text-right', cell: (o) => <span className="whitespace-nowrap font-medium tabular-nums">{o.total ? rupiah(o.total) : ''}</span> },
  { key: 'sales', header: 'Sales', cell: (o) => <span className="text-muted-foreground">{o.responsible_name ?? '-'}</span> },
  { key: 'status', header: 'Status', cell: (o) => <div className="flex flex-wrap gap-1"><Badge variant={SO_STATUS[o.status].variant}>{SO_STATUS[o.status].label}</Badge>{o.delivery && <Badge variant={DELIVERY[o.delivery].variant}>{DELIVERY[o.delivery].label}</Badge>}</div> },
  // where the DMS says the delivery is
  { key: 'tracking', header: 'Delivery tracking', cell: (o) => o.tracking && (
    <div className="leading-tight">
      <Badge variant={TRACKING[o.tracking].variant}>{trackingText({ status: o.tracking, label: o.tracking_label })}</Badge>
      {o.tracking_info && <div className="mt-0.5 whitespace-nowrap text-xs text-muted-foreground">{[o.tracking_info.driver, o.tracking_info.vehicle, fmtDateTime(o.tracking_info.at)].filter(Boolean).join(' · ')}</div>}
    </div>
  ) },
]

export function SalesOrderListPage() {
  const navigate = useNavigate()
  const { hasPermission } = useAuth()
  const { sale } = usePrices()
  const columns = sale ? allColumns : allColumns.filter((c) => c.key !== 'total')
  const [scope, setScope] = useRemembered<Scope>('sos', 'scope', 'open')
  const [search, setSearch] = useRemembered('sos', 'search', '')
  const [status, setStatus] = useRemembered('sos', 'status', '')
  const [from, setFrom] = useRemembered('sos', 'from', '')
  const [to, setTo] = useRemembered('sos', 'to', '')
  const [page, setPage] = useRemembered('sos', 'page', 1)
  const { data, isLoading } = useSos({ search: search || undefined, status: status || SCOPE[scope], from: from || undefined, to: to || undefined, page })
  const { rows, footer } = useInfiniteRows(data, page, setPage, 'sos')
  const filtered = !!(search || status || from || to)
  return (
    <div className="space-y-4">
      <PageHeader title="Sales Orders" icon={<TrendingUp className="size-5" />} actions={<><SalesConnections />{hasPermission('sq.create') && <Button size="sm" variant="outline" onClick={() => navigate('/sales-quotations/new')}><Plus className="size-4" /> New Quotation</Button>}
        {hasPermission('so.create') && <Button size="sm" onClick={() => navigate('/sales-orders/new')}><Plus className="size-4" /> New Sales Order</Button>}</>} />
      <UnfinishedDraft kind="so" onOpen={() => navigate('/sales-orders/new')} />
      <Tabs<Scope> value={scope} onChange={(v) => { setScope(v); setStatus(''); setPage(1) }} tabs={[{ key: 'open', label: 'Not yet' }, { key: 'done', label: 'Done' }, { key: 'all', label: 'All' }]} />
      <FilterBar>
        <Input className="w-full sm:max-w-sm" placeholder="Search SO, customer, PO no., item…" value={search} onChange={(e) => { setSearch(e.target.value); setPage(1) }} />
        <div className="w-full sm:w-44"><Select aria-label="Status" value={status} onChange={(e) => { setStatus(e.target.value); setPage(1) }}>
          <option value="">All in this tab</option>{Object.entries(SO_STATUS).map(([k, v]) => <option key={k} value={k}>{v.label}</option>)}
        </Select></div>
        <Input type="date" aria-label="From" className="w-full sm:w-40" value={from} onChange={(e) => { setFrom(e.target.value); setPage(1) }} />
        <Input type="date" aria-label="To" className="w-full sm:w-40" value={to} onChange={(e) => { setTo(e.target.value); setPage(1) }} />
        {filtered && <Button variant="ghost" size="sm" className="h-10" onClick={() => { setSearch(''); setStatus(''); setFrom(''); setTo(''); setPage(1) }}><X className="size-4" /> Reset</Button>}
      </FilterBar>
      <DataTable columns={columns} rows={rows} footer={footer} rowKey={(o) => o.id} isLoading={isLoading} scrollMemoryKey="sos" pickColumns="so-list" onRowClick={(o) => navigate(`/sales-orders/${o.id}`)}
        emptyText={filtered ? 'No Sales Orders for this filter.' : 'No Sales Orders yet.'} />
    </div>
  )
}
