import type { TimelineStep } from '@/features/itemRequests/api'
import { TRACKING, type SoDetail } from './api'

/**
 * Where the order is: made → approved → (bought, when it was not in stock: PR → PO) → at the warehouse → on delivery
 * (delivered by us: the DMS) → received by the customer.
 */
export function soSteps(so: SoDetail): TimelineStep[] {
  const approved = so.status === 'CONFIRMED' || so.status === 'DONE'
  const closed = so.status === 'DONE'
  const shipped = so.delivery === 'FULL' || so.delivery === 'DELIVERED'
  const buying = so.purchasing ?? []
  const inPr = buying.filter((b) => b.step === 'PR')
  const inPo = buying.filter((b) => b.step === 'PO')
  const rejected = buying.filter((b) => b.step === 'REJECTED')
  const says = (rows: typeof buying) => (rows.length ? `${rows[0].number} · ${rows[0].stage}${rows.length > 1 ? ` · +${rows.length - 1} more` : ''}` : null)
  const waiting = approved && !closed && !shipped && (inPr.length > 0 || inPo.length > 0 || rejected.length > 0)
  // a cancelled delivery is followed by another one; the latest word counts
  const trip = so.deliveries?.find((d) => d.status !== 'CANCELLED')
  // the DMS carries the goods although the warehouse has not handed them over in STOCKWISE
  const moving = !!trip && ['PICKED_UP', 'ON_THE_WAY', 'ARRIVED', 'DELIVERED'].includes(trip.status)
  const received = so.delivery === 'DELIVERED' || trip?.status === 'DELIVERED'
  const step = (key: string, label: string, state: TimelineStep['state'], at?: string | null, note?: string | null): TimelineStep => ({ key, label, state, at: at ?? null, by: null, note: note ?? null })
  return [
    step('order', 'Order', so.status === 'DRAFT' ? 'current' : 'done', so.created_at),
    step('approval', 'Approval', approved ? 'done' : so.status === 'WAITING' ? 'current' : 'todo', approved ? so.approval?.director?.at : null,
      so.status === 'WAITING' && so.approval?.stage ? `waiting ${so.approval.stage === 'MANAGER' ? 'Manager' : 'Direktur'}` : null),
    // only when something had to be bought
    ...(buying.length ? [
      step('pr', 'Purchase Request', !waiting ? 'done' : inPr.length ? 'current' : rejected.length ? 'rejected' : 'done', null, waiting ? says(inPr.length ? inPr : rejected) : null),
      step('po', 'Purchase Order', !waiting ? 'done' : inPo.length ? 'current' : 'todo', null, waiting ? says(inPo) : null),
    ] : []),
    // a closed order may have shipped only a part
    step('warehouse', 'Warehouse', shipped ? 'done' : closed ? (so.delivery === 'PARTIAL' ? 'done' : 'skipped') : approved && (!waiting || so.prepared) ? 'current' : 'todo', null,
      closed || shipped ? null : [so.delivery === 'PARTIAL' && 'partly shipped', moving ? 'handover not recorded' : so.prepared && 'ready for pickup'].filter(Boolean).join(' · ') || null),
    ...(so.delivery_method === 'DELIVERY' ? [step('delivery', 'On delivery', received ? 'done' : closed ? 'skipped' : trip?.status === 'FAILED' ? 'rejected' : trip || shipped ? 'current' : 'todo', null,
      received || !trip ? null : [TRACKING[trip.status].label, trip.driver].filter(Boolean).join(' · '))] : []),
    step('delivered', 'Delivered', received ? 'done' : closed ? 'skipped' : shipped && so.delivery_method !== 'DELIVERY' ? 'current' : 'todo', trip?.status === 'DELIVERED' ? trip.at : null),
  ]
}
