import type { TimelineStep } from '@/features/itemRequests/api'
import { trackingText, type SoDelivery, type SoDetail } from './api'

/** who has the order at a step: Sales, the warehouse (its request, approvals, goods), Purchase or the DMS */
export type StepOwner = 'SO' | 'INVENTORY' | 'PURCHASE' | 'DMS'
export type SoStep = TimelineStep & { owner: StepOwner }

/**
 * The delivery that counts. The DMS gives an order it took in and the trip made for it as two: the trip says more. A
 * cancelled one is followed by another; the latest word counts.
 */
export function deliveryOf(so: SoDetail): SoDelivery | undefined {
  const live = (so.deliveries ?? []).filter((d) => d.status !== 'CANCELLED')
  return live.find((d) => d.status !== 'ACCEPTED') ?? live[0]
}

/**
 * Where the order is, from the order to the customer: made → approved by the Director → its Item Request verified and
 * checked by the field warehouse (Ready Order), approved by the Manager and the Director → (bought, when it was not in
 * stock: PR → PO) → prepared, picked up →
 * the DMS (delivered by us) → delivered.
 */
export function soSteps(so: SoDetail): SoStep[] {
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
  const log = so.request_log ?? {}
  const over = shipped || closed
  const refused = !over && !!ir && ['DITOLAK', 'DIBATALKAN'].includes(ir.status)
  const verifying = !over && !!ir && ['MENUNGGU', 'DIPROSES', 'PERLU_PERBAIKAN'].includes(ir.status)
  const checking = !over && ir?.status === 'CEK_LAPANGAN'
  const atManager = !over && ir?.status === 'APPROVAL_MANAGER'
  const atDirector = !over && ir?.status === 'APPROVAL_DIREKTUR'
  // not asked yet, or (services only) nothing to ask
  const unasked = approved && !over && !ir && so.can_request
  const cleared = approved && !refused && !verifying && !checking && !atManager && !atDirector && !unasked

  const trip = deliveryOf(so)
  const road = trip ? ['ACCEPTED', 'ASSIGNED', 'PICKED_UP', 'ON_THE_WAY', 'ARRIVED', 'DELIVERED'].indexOf(trip.status) : -1
  const failed = trip?.status === 'FAILED'
  // the DMS carries the goods although the warehouse has not handed them over in STOCKWISE
  const moving = road >= 2
  const received = so.delivery === 'DELIVERED' || trip?.status === 'DELIVERED'
  const partly = so.delivery === 'PARTIAL'
  const ready = !!so.ready?.length

  let owner: StepOwner = 'SO'
  // when and by whom belong to what is done; a step still to come may carry those of an earlier round
  const step = (key: string, label: string, state: TimelineStep['state'], done?: { at?: string | null; by?: string | null } | null, note?: string | null): SoStep =>
    ({ key, label, state, owner, at: state === 'done' ? done?.at ?? null : null, by: state === 'done' ? done?.by ?? null : null, note: note ?? null })
  const own = (o: StepOwner, ...make: (() => SoStep)[]) => { owner = o; return make.map((m) => m()) }
  /** a step of the goods in the warehouse; a closed order may have shipped only a part */
  const goods = (done: boolean, now: boolean): TimelineStep['state'] => (shipped || done ? 'done' : closed ? (partly ? 'done' : 'skipped') : now ? 'current' : 'todo')
  const told = (...status: string[]) => {
    const all = [trip, ...(so.deliveries ?? [])].flatMap((d) => (d && d.status !== 'CANCELLED' ? d.steps ?? [] : []))
    return all.findLast((s) => status.includes(s.status))?.at ?? null
  }
  const arrival = so.shipments?.findLast((s) => s.delivered)?.delivered
  const customer = { at: arrival?.at ?? told('DELIVERED'), by: arrival?.to ?? trip?.received_by }

  return [
    ...own('SO',
      () => step('order', 'Order made', so.status === 'DRAFT' ? 'current' : 'done', { at: so.created_at, by: so.created_by_name }),
      () => step('approval', 'Director approval', approved ? 'done' : so.status === 'WAITING' ? 'current' : 'todo', so.approval?.director)),
    ...own('INVENTORY',
      () => step('verify', 'Verification', refused ? 'rejected' : cleared || checking || atManager || atDirector ? 'done' : verifying || unasked ? 'current' : 'todo', log.verified,
        refused ? (ir!.status === 'DITOLAK' ? 'rejected' : 'cancelled') : verifying && ir!.status === 'PERLU_PERBAIKAN' ? 'sent back to admin' : unasked ? 'not asked yet' : null),
      // the field warehouse looks at the goods; orders from before 2026-12-31, or with nothing in stock, went on without
      () => step('ready', 'Ready Order', checking ? 'current' : cleared || atManager || atDirector ? (log.ready || ready ? 'done' : 'skipped') : 'todo', log.ready),
      () => step('manager', 'Manager approval', cleared || atDirector ? 'done' : atManager ? 'current' : 'todo', log.manager),
      () => step('director', 'Director approval', cleared ? 'done' : atDirector ? 'current' : 'todo', log.director)),
    // only when something had to be bought
    ...(buying.length ? own('PURCHASE',
      () => step('pr', 'Purchase Request', !waiting ? 'done' : inPr.length ? 'current' : rejected.length ? 'rejected' : 'done', null, waiting ? says(inPr.length ? inPr : rejected) : null),
      () => step('po', 'Purchase Order', !waiting ? 'done' : inPo.length ? 'current' : 'todo', null, waiting ? says(inPo) : null)) : []),
    ...own('INVENTORY',
      () => step('prepared', 'Goods prepared', goods(ready, cleared && (!waiting || !!so.prepared)), log.prepared, !ready && so.prepared && !over ? 'waiting for Ready Order' : partly && !closed && !so.prepared ? 'partly shipped' : null),
      () => step('pickup', 'Picked up', goods(false, ready || moving), log.picked_up, !over && moving ? 'handover not recorded' : null)),
    ...(so.delivery_method === 'DELIVERY' ? own('DMS',
      () => step('dms', 'In the DMS', trip || received ? 'done' : closed ? 'skipped' : shipped ? 'current' : 'todo', { at: told('ACCEPTED'), by: trip?.number }),
      () => step('driver', 'Driver assigned', road >= 1 || failed || received ? 'done' : closed ? 'skipped' : trip && (ready || shipped) ? 'current' : 'todo',
        { at: told('ASSIGNED'), by: [trip?.driver, trip?.vehicle].filter(Boolean).join(' · ') || null }, trip && road < 1 && !failed && !received ? trackingText(trip) : null),
      () => step('road', 'On the way', failed ? 'rejected' : received ? 'done' : closed ? 'skipped' : road >= 2 || (road === 1 && shipped) ? 'current' : 'todo', { at: told('ON_THE_WAY') },
        trip && (failed || (road >= 2 && !received && trackingText(trip) !== 'On the way')) ? trackingText(trip) : null),
      () => step('delivered', 'Delivered', received ? 'done' : closed ? 'skipped' : 'todo', customer, null)) : own('SO',
      () => step('delivered', 'Delivered', received ? 'done' : closed ? 'skipped' : shipped ? 'current' : 'todo', customer))),
  ]
}
