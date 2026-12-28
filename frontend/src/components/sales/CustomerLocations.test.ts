import { expect, it } from 'vitest'
import type { Customer } from '@/features/salesOrders/api'
import { customerAddresses } from './CustomerLocations'

it('names every address by what it is for, those of the field first', () => {
  const c = { id: 1, name: 'PT A', address: 'Jl. 1', locations: [{ id: 1, name: 'KCP1', address: 'Jl. 1' }, { id: 2, name: 'KC 2', address: 'Jl. 2', is_active: false }, { id: 3, name: 'KC 3', address: 'Jl. 3' }] } as unknown as Customer
  const read = (f: 'invoicing' | 'delivery') => customerAddresses(c, f).map((a) => `${a.label}: ${a.address}`)
  expect(read('invoicing')).toEqual(['Invoicing: Jl. 1', 'Delivery (KCP1): Jl. 1', 'Delivery (KC 3): Jl. 3'])
  expect(read('delivery')).toEqual(['Delivery (KCP1): Jl. 1', 'Delivery (KC 3): Jl. 3', 'Invoicing: Jl. 1'])
})
