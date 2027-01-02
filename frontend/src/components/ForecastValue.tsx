import { useState, type ReactNode } from 'react'
import { Link } from 'react-router-dom'
import { Loader2 } from 'lucide-react'
import { useQuery } from '@tanstack/react-query'
import { api, apiErrorMessage } from '@/lib/api'
import { cn } from '@/lib/utils'
import { Modal } from '@/components/ui/modal'
import { REQUEST_STATUS, type ItemRequestStatus } from '@/features/itemRequests/api'

interface Doc { id: number; number: string; status: string | null; qty: number }
interface ForecastDetail {
  item: { id: number; code: string; description: string; unit: string | null }
  stock: number; asked: number; ppb: number; po: number; draft: number; forecast: number; after: number
  requests: (Doc & { requester: string | null; origin: { type: 'SO' | 'MO' | 'DSA'; id: number; number: string } | null; needed_date: string | null })[]
  purchase_requests: Doc[]; purchase_orders: Doc[]; drafts: Doc[]
}

const num = (n: number) => n.toLocaleString('id-ID', { maximumFractionDigits: 2 })
const signed = (n: number) => (n > 0 ? `+${num(n)}` : num(n))
const ORIGIN = { SO: '/sales-orders', MO: '/mrp/orders', DSA: '/disassembly/orders' }

/** stock − what Item Requests still ask + what is being bought; clicked, the documents it comes from */
export function ForecastValue({ itemId, value, className }: { itemId: number | null; value: number | null | undefined; className?: string }) {
  const [open, setOpen] = useState(false)
  if (itemId == null || value == null) return <span className="text-muted-foreground">—</span>
  return (
    <>
      <button type="button" aria-label={`Forecast ${num(value)}: show where it comes from`} onClick={(e) => { e.stopPropagation(); setOpen(true) }}
        className={cn('tabular-nums underline decoration-dotted underline-offset-4 hover:decoration-solid', value < 0 ? 'font-medium text-red-700 dark:text-red-400' : 'text-foreground', className)}>{num(value)}</button>
      {/* in a table row that opens on a click: what is clicked in here stays in here */}
      {open && <span onClick={(e) => e.stopPropagation()}><ForecastModal itemId={itemId} onClose={() => setOpen(false)} /></span>}
    </>
  )
}

function ForecastModal({ itemId, onClose }: { itemId: number; onClose: () => void }) {
  const { data: d, error } = useQuery({ queryKey: ['ppb-drafts', 'forecast', itemId], staleTime: 0, queryFn: async () => (await api.get<{ data: ForecastDetail }>(`/api/items/${itemId}/forecast`)).data.data })
  return (
    <Modal open onClose={onClose} title="Forecast" description={d && `${d.item.code} · ${d.item.description}`} className="max-w-lg">
      {!d ? (error ? <p className="text-sm text-destructive">{apiErrorMessage(error)}</p> : <Loader2 className="mx-auto my-6 size-5 animate-spin text-muted-foreground" />) : (
        <div className="divide-y text-sm">
          <Part label="Stock" qty={num(d.stock)} />
          {d.requests.length > 0 && <Part label="Item Requests" qty={num(-d.asked)}>
            {d.requests.map((r) => <Row key={r.id} to={`/item-requests/${r.id}`} number={r.number} qty={num(-r.qty)}
              more={<>{r.origin && <><Link className="text-primary hover:underline" to={`${ORIGIN[r.origin.type]}/${r.origin.id}`}>{r.origin.number}</Link> · </>}{[r.requester, REQUEST_STATUS[r.status as ItemRequestStatus]?.label].filter(Boolean).join(' · ')}</>} />)}
          </Part>}
          {d.purchase_requests.length > 0 && <Part label="Purchase Requests" qty={signed(d.ppb)}>
            {d.purchase_requests.map((r) => <Row key={r.number} to={`/ppb/${r.id}`} number={r.number} qty={signed(r.qty)} more={r.status === 'APPROVED' ? 'Approved' : 'Waiting for approval'} />)}
          </Part>}
          {d.purchase_orders.length > 0 && <Part label="Purchase Orders" qty={signed(d.po)}>
            {d.purchase_orders.map((r) => <Row key={r.number} to={`/purchase-orders/${r.id}`} number={r.number} qty={signed(r.qty)} more="Not received yet" />)}
          </Part>}
          <Part strong label="Forecast" qty={<span className={d.forecast < 0 ? 'text-red-700 dark:text-red-400' : undefined}>{num(d.forecast)} <span className="text-xs font-normal text-muted-foreground">{d.item.unit}</span></span>} />
          {d.drafts.length > 0 && <>
            <Part label="Draft Purchase Requests" qty={signed(d.draft)}>
              {d.drafts.map((r) => <Row key={r.number} number={r.number} qty={signed(r.qty)} />)}
            </Part>
            <Part strong label="After these drafts" qty={<span className={d.after < 0 ? 'text-red-700 dark:text-red-400' : undefined}>{num(d.after)}</span>} />
          </>}
        </div>
      )}
    </Modal>
  )
}

function Part({ label, qty, strong, children }: { label: string; qty: ReactNode; strong?: boolean; children?: ReactNode }) {
  return (
    <section className="py-2.5" aria-label={label}>
      <div className={cn('flex justify-between gap-4', strong ? 'font-semibold' : 'font-medium')}><span>{label}</span><span className="tabular-nums">{qty}</span></div>
      {children && <ul className="mt-1.5 space-y-1.5">{children}</ul>}
    </section>
  )
}

function Row({ to, number, qty, more }: { to?: string; number: string; qty: string; more?: ReactNode }) {
  return (
    <li className="flex justify-between gap-4 pl-3 text-[13px]">
      <div className="min-w-0 leading-tight">{to ? <Link className="text-primary hover:underline" to={to}>{number}</Link> : number}{more && <div className="text-xs text-muted-foreground">{more}</div>}</div>
      <span className="shrink-0 tabular-nums text-muted-foreground">{qty}</span>
    </li>
  )
}
