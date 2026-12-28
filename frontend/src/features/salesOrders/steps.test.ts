import { expect, test } from 'vitest'
import type { SoDetail } from './api'
import { soSteps } from './steps'

const so = (x: Partial<SoDetail>) => ({ status: 'CONFIRMED', delivery: 'NONE', delivery_method: 'DELIVERY', created_at: null, purchasing: [], deliveries: [], requests: [{ id: 1, number: 'REQ/1', status: 'DISIAPKAN' }], ...x }) as SoDetail
const read = (x: Partial<SoDetail>) => soSteps(so(x)).map((s) => `${s.label}:${s.state}${s.note ? `(${s.note})` : ''}`)
const trip = (status: string) => [{ number: 'D1', status, at: '2026-12-26T02:00:00Z', driver: 'Joko', steps: [] }] as unknown as SoDetail['deliveries']

test('in stock: no purchasing step, the warehouse works on it', () => {
  expect(read({ prepared: true })).toEqual(['Order:done', 'Director approval:done', 'Verification:done', 'Approval:done', 'Warehouse:current(ready for pickup)', 'On delivery:todo', 'Delivered:todo'])
})

test('the order by the Direktur, the item request by admin, the Manager and the Direktur, then the warehouse', () => {
  const at = (status: string) => read({ requests: [{ id: 1, number: 'REQ/1', status }] }).slice(1, 5)
  expect(read({ status: 'WAITING', requests: [] }).slice(0, 4)).toEqual(['Order:done', 'Director approval:current', 'Verification:todo', 'Approval:todo'])
  expect(at('MENUNGGU')).toEqual(['Director approval:done', 'Verification:current(REQ/1 · waiting admin)', 'Approval:todo', 'Warehouse:todo'])
  expect(at('APPROVAL_MANAGER')).toEqual(['Director approval:done', 'Verification:done', 'Approval:current(waiting Manager)', 'Warehouse:todo'])
  expect(at('APPROVAL_DIREKTUR')[2]).toBe('Approval:current(waiting Director)')
  expect(at('DITOLAK').slice(1)).toEqual(['Verification:rejected(REQ/1 · rejected)', 'Approval:todo', 'Warehouse:todo'])
  // services only: nothing to ask from the warehouse
  expect(read({ requests: [] })[4]).toBe('Warehouse:current')
})

test('not in stock: the PR, then the PO, then the warehouse', () => {
  const pr = { item: 'A', number: 'RST/1', step: 'PR' as const, stage: 'Draft PR' }
  expect(read({ purchasing: [pr] }).slice(4, 7)).toEqual(['Purchase Request:current(RST/1 · Draft PR)', 'Purchase Order:todo', 'Warehouse:todo'])
  const po = { item: 'A', number: 'PO/1', step: 'PO' as const, stage: 'Waiting for the goods' }
  expect(read({ purchasing: [po, { ...po, item: 'B' }] }).slice(4, 7)).toEqual(['Purchase Request:done', 'Purchase Order:current(PO/1 · Waiting for the goods · +1 more)', 'Warehouse:todo'])
  expect(read({ purchasing: [{ ...po, step: 'DONE' }] }).slice(4, 7)).toEqual(['Purchase Request:done', 'Purchase Order:done', 'Warehouse:current'])
  expect(read({ purchasing: [{ ...pr, step: 'REJECTED', stage: 'PR rejected' }] })[4]).toBe('Purchase Request:rejected(RST/1 · PR rejected)')
})

test('the DMS moves the last steps; other methods have none of its own', () => {
  expect(read({ delivery: 'FULL', deliveries: trip('ON_THE_WAY') }).slice(4)).toEqual(['Warehouse:done', 'On delivery:current(On the way · Joko)', 'Delivered:todo'])
  expect(read({ delivery: 'FULL', deliveries: trip('FAILED') })[5]).toBe('On delivery:rejected(Delivery failed · Joko)')
  expect(read({ delivery: 'FULL', deliveries: trip('DELIVERED') }).slice(4)).toEqual(['Warehouse:done', 'On delivery:done', 'Delivered:done'])
  expect(read({ prepared: true, deliveries: trip('PICKED_UP') })[4]).toBe('Warehouse:current(handover not recorded)')
  expect(read({ delivery: 'FULL', delivery_method: 'COURIER' }).slice(4)).toEqual(['Warehouse:done', 'Delivered:current'])
})
