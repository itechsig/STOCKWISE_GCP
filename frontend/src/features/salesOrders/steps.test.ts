import { expect, test } from 'vitest'
import type { SoDetail } from './api'
import { soSteps } from './steps'

const so = (x: Partial<SoDetail>) => ({ status: 'CONFIRMED', delivery: 'NONE', delivery_method: 'DELIVERY', created_at: null, purchasing: [], deliveries: [], ...x }) as SoDetail
const read = (x: Partial<SoDetail>) => soSteps(so(x)).map((s) => `${s.label}:${s.state}${s.note ? `(${s.note})` : ''}`)
const trip = (status: string) => [{ number: 'D1', status, at: '2026-12-26T02:00:00Z', driver: 'Joko', steps: [] }] as unknown as SoDetail['deliveries']

test('in stock: no purchasing step, the warehouse works on it', () => {
  expect(read({ prepared: true })).toEqual(['Order:done', 'Approval:done', 'Warehouse:current(ready for pickup)', 'On delivery:todo', 'Delivered:todo'])
})

test('not in stock: the PR, then the PO, then the warehouse', () => {
  const pr = { item: 'A', number: 'RST/1', step: 'PR' as const, stage: 'Draft PR' }
  expect(read({ purchasing: [pr] }).slice(2, 5)).toEqual(['Purchase Request:current(RST/1 · Draft PR)', 'Purchase Order:todo', 'Warehouse:todo'])
  const po = { item: 'A', number: 'PO/1', step: 'PO' as const, stage: 'Waiting for the goods' }
  expect(read({ purchasing: [po, { ...po, item: 'B' }] }).slice(2, 5)).toEqual(['Purchase Request:done', 'Purchase Order:current(PO/1 · Waiting for the goods · +1 more)', 'Warehouse:todo'])
  expect(read({ purchasing: [{ ...po, step: 'DONE' }] }).slice(2, 5)).toEqual(['Purchase Request:done', 'Purchase Order:done', 'Warehouse:current'])
  expect(read({ purchasing: [{ ...pr, step: 'REJECTED', stage: 'PR rejected' }] })[2]).toBe('Purchase Request:rejected(RST/1 · PR rejected)')
})

test('the DMS moves the last steps; other methods have none of its own', () => {
  expect(read({ delivery: 'FULL', deliveries: trip('ON_THE_WAY') }).slice(2)).toEqual(['Warehouse:done', 'On delivery:current(On the way · Joko)', 'Delivered:todo'])
  expect(read({ delivery: 'FULL', deliveries: trip('FAILED') })[3]).toBe('On delivery:rejected(Delivery failed · Joko)')
  expect(read({ delivery: 'FULL', deliveries: trip('DELIVERED') }).slice(2)).toEqual(['Warehouse:done', 'On delivery:done', 'Delivered:done'])
  expect(read({ prepared: true, deliveries: trip('PICKED_UP') })[2]).toBe('Warehouse:current(handover not recorded)')
  expect(read({ delivery: 'FULL', delivery_method: 'COURIER' }).slice(2)).toEqual(['Warehouse:done', 'Delivered:current'])
})
