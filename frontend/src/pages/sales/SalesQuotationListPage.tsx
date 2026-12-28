import { UnfinishedDraft } from '@/components/FormDraftNote'
import { rupiah } from '@/lib/money'
import { useNavigate } from 'react-router-dom'
import { FileSignature, Plus, X } from 'lucide-react'
import { useAuth } from '@/auth/AuthContext'
import { RESPONSE, SQ_STATUS, useSqs, type Sq } from '@/features/salesQuotations/api'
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
import { Select } from '@/components/ui/select'

type Scope = 'open' | 'done' | 'all'
const SCOPE: Record<Scope, string | undefined> = { open: 'DRAFT,WAITING,REVISION,APPROVED,EXPIRED', done: 'CLOSED,CONFIRMED,REJECTED,CANCELLED,SUPERSEDED', all: undefined }

const columns: Column<Sq>[] = [
  { key: 'number', header: 'Quotation', cell: (q) => <span className="whitespace-nowrap font-medium">{q.label}</span> },
  { key: 'customer', header: 'Customer', cell: (q) => <div className="leading-tight"><div>{q.customer_name}</div>{q.po_number && <div className="text-xs text-muted-foreground">PO {q.po_number}</div>}</div> },
  { key: 'date', header: 'Date', cell: (q) => <span className="whitespace-nowrap">{fmtDate(q.quotation_date)}</span> },
  { key: 'valid', header: 'Valid until', cell: (q) => <span className="whitespace-nowrap">{fmtDate(q.valid_until)}</span> },
  { key: 'total', header: 'Total', className: 'text-right', cell: (q) => <span className="whitespace-nowrap font-medium tabular-nums">{rupiah(q.total)}</span> },
  { key: 'sales', header: 'Sales', cell: (q) => <span className="text-muted-foreground">{q.responsible_name ?? '-'}</span> },
  { key: 'status', header: 'Status', cell: (q) => <div className="flex flex-wrap gap-1">
    <Badge variant={SQ_STATUS[q.status].variant}>{SQ_STATUS[q.status].label}</Badge>
    {q.customer_answer && q.status === 'APPROVED' && <Badge variant={RESPONSE[q.customer_answer].variant}>{RESPONSE[q.customer_answer].label}</Badge>}
    {q.order_number && <Badge variant="neutral">{q.order_number}</Badge>}
  </div> },
]

/** Sales Quotations: one row per quotation (its latest version). */
export function SalesQuotationListPage() {
  const navigate = useNavigate()
  const { hasPermission } = useAuth()
  const [scope, setScope] = useRemembered<Scope>('sqs', 'scope', 'open')
  const [search, setSearch] = useRemembered('sqs', 'search', '')
  const [status, setStatus] = useRemembered('sqs', 'status', '')
  const [page, setPage] = useRemembered('sqs', 'page', 1)
  const { data, isLoading } = useSqs({ search: search || undefined, status: status || SCOPE[scope], page })
  const { rows, footer } = useInfiniteRows(data, page, setPage, 'sqs')
  const filtered = !!(search || status)
  return (
    <div className="space-y-4">
      <PageHeader title="Sales Quotations" icon={<FileSignature className="size-5" />} actions={hasPermission('sq.create') && <Button size="sm" onClick={() => navigate('/sales-quotations/new')}><Plus className="size-4" /> New Quotation</Button>} />
      <UnfinishedDraft kind="sq" onOpen={() => navigate('/sales-quotations/new')} />
      <Tabs<Scope> value={scope} onChange={(v) => { setScope(v); setStatus(''); setPage(1) }} tabs={[{ key: 'open', label: 'In progress' }, { key: 'done', label: 'Closed' }, { key: 'all', label: 'All' }]} />
      <FilterBar>
        <Input className="w-full sm:max-w-sm" placeholder="Search quotation, customer, item…" value={search} onChange={(e) => { setSearch(e.target.value); setPage(1) }} />
        <div className="w-full sm:w-52"><Select aria-label="Status" value={status} onChange={(e) => { setStatus(e.target.value); setPage(1) }}>
          <option value="">All in this tab</option>{Object.entries(SQ_STATUS).map(([k, v]) => <option key={k} value={k}>{v.label}</option>)}
        </Select></div>
        {filtered && <Button variant="ghost" size="sm" className="h-10" onClick={() => { setSearch(''); setStatus(''); setPage(1) }}><X className="size-4" /> Reset</Button>}
      </FilterBar>
      <DataTable columns={columns} rows={rows} footer={footer} rowKey={(q) => q.id} isLoading={isLoading} scrollMemoryKey="sqs" pickColumns="sq-list" onRowClick={(q) => navigate(`/sales-quotations/${q.id}`)}
        emptyText={filtered ? 'No quotations for this filter.' : 'No quotations yet.'} />
    </div>
  )
}
