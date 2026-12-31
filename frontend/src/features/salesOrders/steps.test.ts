import { expect, test } from 'vitest'
import type { SoDetail } from './api'
import { deliveryOf, soSteps } from './steps'

const so = (x: Partial<SoDetail>) => ({ status: 'CONFIRMED', delivery: 'NONE', delivery_method: 'DELIVERY', created_at: null, purchasing: [], deliveries: [], requests: [{ id: 1, number: 'REQ/1', status: 'DISIAPKAN' }], ...x }) as SoDetail
const read = (x: Partial<SoDetail>) => soSteps(so(x)).map((s) => `${s.label}:${s.state}${s.note ? `(${s.note})` : ''}`)
const now = (x: Partial<SoDetail>) => soSteps(so(x)).filter((s) => s.state === 'current' || s.state === 'rejected').map((s) => `${s.owner} ${s.label}${s.note ? ` (${s.note})` : ''}`)
const trip = (status: string, number = 'TRIP-1') => ({ number, status, at: '2026-12-26T02:00:00Z', driver: 'Joko', vehicle: null, received_by: null, steps: [{ id: 1, status, at: '2026-12-26T02:00:00Z', note: null }] }) as unknown as NonNullable<SoDetail['deliveries']>[number]
const ask = (status: string) => ({ requests: [{ id: 1, number: 'REQ/1', status }] })

test('every step in one line, each with its owner', () => {
  expect(soSteps(so({ prepared: true, request_log: { ready: { at: null, by: 'Andi' } }, ready: [{ id: 1, no: 'N', at: '', by: null, photo: false }] })).map((s) => `${s.owner} ${s.label}: ${s.state}`)).toEqual([
    'SO Order made: done', 'SO Director approval: done',
    'INVENTORY Verification: done', 'INVENTORY Ready Order: done', 'INVENTORY Manager approval: done', 'INVENTORY Director approval: done', 'INVENTORY Goods prepared: done', 'INVENTORY Picked up: current',
    'DMS In the DMS: todo', 'DMS Driver assigned: todo', 'DMS On the way: todo', 'DMS Delivered: todo'])
})

test('the Director of the order, then admin, the Manager and the Director of the item request', () => {
  expect(now({ status: 'WAITING', requests: [] })).toEqual(['SO Director approval'])
  expect(now(ask('MENUNGGU'))).toEqual(['INVENTORY Verification'])
  expect(now(ask('PERLU_PERBAIKAN'))).toEqual(['INVENTORY Verification (sent back to admin)'])
  expect(now(ask('CEK_LAPANGAN'))).toEqual(['INVENTORY Ready Order'])
  expect(now(ask('APPROVAL_MANAGER'))).toEqual(['INVENTORY Manager approval'])
  expect(now(ask('APPROVAL_DIREKTUR'))).toEqual(['INVENTORY Director approval'])
  expect(now(ask('DITOLAK'))).toEqual(['INVENTORY Verification (rejected)'])
  expect(now(ask('DISIAPKAN'))).toEqual(['INVENTORY Goods prepared'])
  expect(now({ requests: [] })).toEqual(['INVENTORY Goods prepared']) // services only: nothing to ask from the warehouse
  expect(now({ prepared: true })).toEqual(['INVENTORY Goods prepared (waiting for Ready Order)']) // bought after the approvals
  expect(now({ prepared: true, ready: [{ id: 1, no: 'N', at: '', by: null, photo: false }] })).toEqual(['INVENTORY Picked up'])
})

test('who and when belong to what is done, not to a step that has to be done again', () => {
  const log = { manager: { at: '2026-12-29T01:00:00Z', by: 'Budi' } }
  const manager = (status: string) => soSteps(so({ ...ask(status), request_log: log })).find((s) => s.key === 'manager')
  expect(manager('APPROVAL_DIREKTUR')).toMatchObject({ state: 'done', by: 'Budi', at: '2026-12-29T01:00:00Z' })
  expect(manager('PERLU_PERBAIKAN')).toMatchObject({ state: 'todo', by: null, at: null })
})

test('not in stock: the PR, then the PO, then the goods', () => {
  const pr = { item: 'A', number: 'RST/1', step: 'PR' as const, stage: 'Draft PR' }
  expect(read({ purchasing: [pr] }).slice(6, 9)).toEqual(['Purchase Request:current(RST/1 · Draft PR)', 'Purchase Order:todo', 'Goods prepared:todo'])
  const po = { item: 'A', number: 'PO/1', step: 'PO' as const, stage: 'Waiting for the goods' }
  expect(read({ purchasing: [po, { ...po, item: 'B' }] }).slice(6, 9)).toEqual(['Purchase Request:done', 'Purchase Order:current(PO/1 · Waiting for the goods · +1 more)', 'Goods prepared:todo'])
  expect(now({ purchasing: [{ ...po, step: 'DONE' }] })).toEqual(['INVENTORY Goods prepared'])
  expect(now({ purchasing: [{ ...pr, step: 'REJECTED', stage: 'PR rejected' }] })).toEqual(['PURCHASE Purchase Request (RST/1 · PR rejected)'])
})

test('the DMS moves the last steps; other methods have none of its own', () => {
  const full = (status: string) => now({ delivery: 'FULL', deliveries: [trip(status)] })
  expect(now({ delivery: 'FULL' })).toEqual(['DMS In the DMS'])
  expect(full('ACCEPTED')).toEqual(['DMS Driver assigned (Accepted by DMS)'])
  expect(full('ASSIGNED')).toEqual(['DMS On the way'])
  expect(full('ON_THE_WAY')).toEqual(['DMS On the way'])
  expect(full('FAILED')).toEqual(['DMS On the way (Delivery failed)'])
  expect(full('DELIVERED')).toEqual([])
  expect(soSteps(so({ delivery: 'FULL', deliveries: [trip('ASSIGNED')] })).find((s) => s.key === 'driver')?.by).toBe('Joko')
  expect(now({ prepared: true, deliveries: [trip('PICKED_UP')] })).toContain('INVENTORY Picked up (handover not recorded)')
  expect(now({ delivery: 'FULL', delivery_method: 'COURIER' })).toEqual(['SO Delivered'])
})

test('an order taken in and the trip made for it are one delivery', () => {
  const both = so({ deliveries: [trip('ACCEPTED', 'DR-1'), trip('ASSIGNED')] })
  expect(deliveryOf(both)?.number).toBe('TRIP-1')
  expect(deliveryOf(so({ deliveries: [trip('CANCELLED'), trip('ACCEPTED', 'DR-1')] }))?.number).toBe('DR-1')
  expect(soSteps(both).filter((s) => s.key === 'driver')).toHaveLength(1)
})
