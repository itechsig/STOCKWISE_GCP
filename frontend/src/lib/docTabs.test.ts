import { describe, expect, it } from 'vitest'
import { opensInTab } from './docTabs'

describe('document links', () => {
  it('open next to the page they are on', () => {
    expect(opensInTab('/item-requests/5', '/ppb/9')).toBe(true)
    expect(opensInTab('/ppb', '/item-requests/5')).toBe(true)
    expect(opensInTab('/sales-quotations/2', '/sales-quotations/1')).toBe(true)
    expect(opensInTab('/mrp', '/mrp/orders/3')).toBe(true)
  })
  it('but not from their own list, their edit page, or to another kind of page', () => {
    expect(opensInTab('/ppb', '/ppb/9')).toBe(false)
    expect(opensInTab('/important-requests/saya', '/important-requests/9')).toBe(false)
    expect(opensInTab('/sales-quotations/2/edit', '/sales-quotations/2')).toBe(false)
    expect(opensInTab('/ppb/9', '/ppb/9')).toBe(false)
    expect(opensInTab('/ppb/9', '/ppb')).toBe(false)
    expect(opensInTab('/ppb/9', '/sales-quotations/new')).toBe(false)
  })
})
