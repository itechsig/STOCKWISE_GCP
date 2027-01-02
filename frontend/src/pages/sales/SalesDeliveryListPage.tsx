import { useNavigate } from 'react-router-dom'
import { Truck, X } from 'lucide-react'
import { SD_STATUS, useSds, type Sd } from '@/features/salesDeliveries/api'
import { fmtDate } from '@/features/mrp/api'
import { Tabs } from '@/components/mrp/MrpParts'
import { PageHeader } from '@/components/PageHeader'
import { DataTable, type Column } from '@/components/DataTable'
import { useInfiniteRows } from '@/components/InfiniteRows'
import { FilterBar } from '@/components/FilterBar'
import { useRemembered } from '@/lib/listMemory'
import { Badge } from '@/components/ui/badge'
import { Button } from '@/components/ui/button'
import { Input } from '@/components/ui/input'

type Scope = 'OPEN' | 'SHIPPED' | 'DELIVERED' | 'ALL'

const columns: Column<Sd>[] = [
  { key: 'number', header: 'Sales Delivery', cell: (d) => <span className="whitespace-nowrap font-medium">{d.number}</span> },
  { key: 'so', header: 'Sales Order', cell: (d) => <span className="whitespace-nowrap">{d.sales_order.number}</span> },
  { key: 'customer', header: 'Customer', cell: (d) => <div className="leading-tight"><div>{d.customer_name}</div>{d.delivery_address && <div className="max-w-md truncate text-xs text-muted-foreground">{d.delivery_address}</div>}</div> },
  { key: 'date', header: 'Date', cell: (d) => <span className="whitespace-nowrap">{fmtDate(d.date)}</span> },
  { key: 'driver', header: 'Driver', cell: (d) => <span className="whitespace-nowrap">{[d.driver ?? d.taken_by, d.vehicle].filter(Boolean).join(' · ')}</span> },
  { key: 'status', header: 'Status', cell: (d) => <Badge variant={SD_STATUS[d.status].variant}>{SD_STATUS[d.status].label}</Badge> },
]

/** The delivery notes of the Sales Orders, newest first. They make themselves: nothing to add here. */
export function SalesDeliveryListPage() {
  const navigate = useNavigate()
  const [scope, setScope] = useRemembered<Scope>('sds', 'scope', 'ALL')
  const [search, setSearch] = useRemembered('sds', 'search', '')
  const [from, setFrom] = useRemembered('sds', 'from', '')
  const [to, setTo] = useRemembered('sds', 'to', '')
  const [page, setPage] = useRemembered('sds', 'page', 1)
  const { data, isLoading } = useSds({ search: search || undefined, status: scope === 'ALL' ? undefined : scope, from: from || undefined, to: to || undefined, page })
  const { rows, footer } = useInfiniteRows(data, page, setPage, 'sds')
  const filtered = !!(search || from || to)
  return (
    <div className="space-y-4">
      <PageHeader title="Sales Deliveries" icon={<Truck className="size-5" />} />
      <Tabs<Scope> value={scope} onChange={(v) => { setScope(v); setPage(1) }} tabs={[{ key: 'ALL', label: 'All' }, { key: 'OPEN', label: 'In the warehouse' }, { key: 'SHIPPED', label: 'Picked up' }, { key: 'DELIVERED', label: 'Delivered' }]} />
      <FilterBar>
        <Input className="w-full sm:max-w-sm" placeholder="Search SD, SO, customer, PO no.…" value={search} onChange={(e) => { setSearch(e.target.value); setPage(1) }} />
        <Input type="date" aria-label="From" className="w-full sm:w-40" value={from} onChange={(e) => { setFrom(e.target.value); setPage(1) }} />
        <Input type="date" aria-label="To" className="w-full sm:w-40" value={to} onChange={(e) => { setTo(e.target.value); setPage(1) }} />
        {filtered && <Button variant="ghost" size="sm" className="h-10" onClick={() => { setSearch(''); setFrom(''); setTo(''); setPage(1) }}><X className="size-4" /> Reset</Button>}
      </FilterBar>
      <DataTable columns={columns} rows={rows} footer={footer} rowKey={(d) => d.id} isLoading={isLoading} scrollMemoryKey="sds" onRowClick={(d) => navigate(`/sales-deliveries/${d.id}`)}
        emptyText={filtered || scope !== 'ALL' ? 'No Sales Deliveries here.' : 'None yet. One is made when the Director has approved the goods of a Sales Order.'} />
    </div>
  )
}
