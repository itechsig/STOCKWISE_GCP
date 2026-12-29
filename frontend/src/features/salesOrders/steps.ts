import type { TimelineStep } from '@/features/itemRequests/api'
import { TRACKING, trackingText, type SoDelivery, type SoDetail, type TrackingStatus } from './api'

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
  // the goods are asked with an Item Request: admin verifies it, the Manager and the Direktur approve it
  const asked = so.requests ?? []
  const ir = asked.findLast((r) => !['SELESAI', 'DITOLAK', 'DIBATALKAN'].includes(r.status)) ?? asked.at(-1)
  const over = shipped || closed
  const refused = !over && !!ir && ['DITOLAK', 'DIBATALKAN'].includes(ir.status)
  const verifying = !over && !!ir && ['MENUNGGU', 'DIPROSES', 'PERLU_PERBAIKAN'].includes(ir.status)
  const approving = !over && !!ir && ir.status.startsWith('APPROVAL_')
  // not asked yet, or (services only) nothing to ask
  const unasked = approved && !over && !ir && so.can_request
  const cleared = approved && !refused && !verifying && !approving && !unasked
  // a cancelled delivery is followed by another one; the latest word counts
  const trip = so.deliveries?.find((d) => d.status !== 'CANCELLED')
  // the DMS carries the goods although the warehouse has not handed them over in STOCKWISE
  const moving = !!trip && ['PICKED_UP', 'ON_THE_WAY', 'ARRIVED', 'DELIVERED'].includes(trip.status)
  const received = so.delivery === 'DELIVERED' || trip?.status === 'DELIVERED'
  const step = (key: string, label: string, state: TimelineStep['state'], at?: string | null, note?: string | null): TimelineStep => ({ key, label, state, at: at ?? null, by: null, note: note ?? null })
  return [
    step('order', 'Order', so.status === 'DRAFT' ? 'current' : 'done', so.created_at),
    step('approval', 'Director approval', approved ? 'done' : so.status === 'WAITING' ? 'current' : 'todo', approved ? so.approval?.director?.at : null, null),
    step('verify', 'Verification', refused ? 'rejected' : cleared || approving ? 'done' : verifying || unasked ? 'current' : 'todo', null,
      refused ? `${ir!.number} · ${ir!.status === 'DITOLAK' ? 'rejected' : 'cancelled'}` : verifying ? `${ir!.number} · ${ir!.status === 'PERLU_PERBAIKAN' ? 'sent back to admin' : 'waiting admin'}` : unasked ? 'not asked yet' : null),
    step('goods', 'Approval', cleared ? 'done' : approving ? 'current' : 'todo', null, approving ? `waiting ${ir!.status === 'APPROVAL_MANAGER' ? 'Manager' : 'Director'}` : null),
    // only when something had to be bought
    ...(buying.length ? [
      step('pr', 'Purchase Request', !waiting ? 'done' : inPr.length ? 'current' : rejected.length ? 'rejected' : 'done', null, waiting ? says(inPr.length ? inPr : rejected) : null),
      step('po', 'Purchase Order', !waiting ? 'done' : inPo.length ? 'current' : 'todo', null, waiting ? says(inPo) : null),
    ] : []),
    // a closed order may have shipped only a part
    step('warehouse', 'Warehouse', shipped ? 'done' : closed ? (so.delivery === 'PARTIAL' ? 'done' : 'skipped') : moving || (cleared && (!waiting || so.prepared)) ? 'current' : 'todo', null,
      closed || shipped ? null : [so.delivery === 'PARTIAL' && 'partly shipped', moving ? 'handover not recorded' : so.ready?.length ? (so.delivery_method === 'PICKUP' ? 'ready for pickup' : 'ready to ship') : so.prepared && 'being prepared'].filter(Boolean).join(' · ') || null),
    ...(so.delivery_method === 'DELIVERY' ? [step('delivery', 'On delivery', received ? 'done' : closed ? 'skipped' : trip?.status === 'FAILED' ? 'rejected' : trip || shipped ? 'current' : 'todo', null,
      received || !trip ? null : [trackingText(trip), trip.driver].filter(Boolean).join(' · '))] : []),
    step('delivered', 'Delivered', received ? 'done' : closed ? 'skipped' : shipped && so.delivery_method !== 'DELIVERY' ? 'current' : 'todo', trip?.status === 'DELIVERED' ? trip.at : null),
  ]
}

const ROAD: TrackingStatus[] = ['ACCEPTED', 'ASSIGNED', 'PICKED_UP', 'ON_THE_WAY', 'ARRIVED', 'DELIVERED']

/** How far one delivery is. The DMS may pass over a step; a failed one stops after the furthest step it reached. */
export function trackingSteps(d: SoDelivery): TimelineStep[] {
  const failed = d.status === 'FAILED'
  const at = failed ? Math.max(-1, ...d.steps.map((s) => ROAD.indexOf(s.status))) : ROAD.indexOf(d.status)
  const step = (key: string, label: string, state: TimelineStep['state']): TimelineStep => ({ key, label, state, at: null, by: null, note: null })
  if (failed) return [...ROAD.slice(0, at + 1).map((k) => step(k, TRACKING[k].label, 'done')), step('FAILED', TRACKING.FAILED.label, 'rejected')]
  return ROAD.map((k, i) => step(k, TRACKING[k].label, i < at || d.status === 'DELIVERED' ? 'done' : i === at ? 'current' : 'todo'))
}
