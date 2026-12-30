import { describe, expect, it } from 'vitest'
import { fieldsOn, pricesOn, tidy, withData, withField, withGroup, withPrices, type AccessGroup } from './access'

const f = (path: string, price = false) => ({ path, type: 'string', price })
const po = { key: 'purchase_orders', label: 'Purchase orders', scope: 'purchase_orders.read', names: 'number', fields: [f('vendor'), f('total', true), f('items.qty'), f('items.price', true)] }
const pr = { key: 'purchase_requests', label: 'Purchase requests', scope: 'purchase_requests.read', names: 'number', fields: [f('note')] }
const g: AccessGroup = { label: 'Purchasing', data: [po, pr], actions: [{ scope: 'purchase_requests.create', label: 'Create' }] }
const paths = (v: string[]) => fieldsOn(v, po).map((x) => x.path)

describe('rights of an integration', () => {
  it('ticks a kind of data without its prices', () => {
    const v = withData([], po, true)
    expect(v).toEqual(['purchase_orders.read'])
    expect(paths(v)).toEqual(['vendor', 'items.qty'])
  })
  it('gives one price without the others, and takes the price right back with the last one', () => {
    const v = withField(withData([], po, true), po, po.fields[3], true)
    expect(v.sort()).toEqual(['hide:purchase_orders.total', 'price:purchase_orders', 'purchase_orders.read'])
    expect(withField(v, po, po.fields[3], false)).toEqual(['purchase_orders.read'])
  })
  it('ticks a module but not the writing, and keeps the fields chosen before', () => {
    const v = withGroup(withField(withData([], po, true), po, po.fields[0], false), g, true)
    expect(v.sort()).toEqual(['hide:purchase_orders.vendor', 'purchase_orders.read', 'purchase_requests.read'])
    expect(withGroup([...v, 'purchase_requests.create', 'items.read'], g, false)).toEqual(['items.read'])
  })
  it('switches all prices, leaving hidden fields hidden', () => {
    expect(pricesOn(['purchase_requests.read'], [g])).toBeNull()
    const v = withPrices(['purchase_orders.read', 'hide:purchase_orders.vendor'], [g], true)
    expect(paths(v)).toEqual(['total', 'items.qty', 'items.price'])
    expect(pricesOn(v, [g])).toBe(true)
    expect(withPrices(v, [g], false).sort()).toEqual(['hide:purchase_orders.vendor', 'purchase_orders.read'])
  })
  it('keeps the limit of a kind of data when its fields change, not when it is taken off', () => {
    const d = { ...po, limit: { scope: 'only:purchase_orders.x', label: 'Only x' } }
    const v = withField(['purchase_orders.read', 'only:purchase_orders.x'], d, d.fields[0], false)
    expect(v.sort()).toEqual(['hide:purchase_orders.vendor', 'only:purchase_orders.x', 'purchase_orders.read'])
    expect(withData(v, d, false)).toEqual([])
  })
  it('drops what is left of a kind of data that is not ticked', () => {
    expect(tidy(['items.read', 'price:purchase_orders', 'hide:purchase_orders.vendor'], [g])).toEqual(['items.read'])
  })
})
