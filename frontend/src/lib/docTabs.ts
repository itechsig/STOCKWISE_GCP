import type { MouseEvent } from 'react'

/** a document's own page: its number, clicked anywhere else, opens it in a new tab */
const DOCUMENT = /^\/(item-requests|ppb|ppb\/drafts|npbg|ri|purchase-orders|purchase-returns|price-list\/drafts|sales-orders|sales-deliveries|sales-quotations|mrp\/orders|mrp\/boms|disassembly\/orders|stock-transfers|stock-adjustments|stock-opnames|important-requests)\/\d+$/

/**
 * Whether a link from page `at` to `to` opens a document next to what the user is looking at. Not for a document opened
 * from its own list, and not for the way back from its edit page.
 */
export function opensInTab(at: string, to: string): boolean {
  const module = DOCUMENT.exec(to)?.[1]
  if (!module || at === to || at.startsWith(`${to}/`)) return false
  const ownList = (at === `/${module}` || at.startsWith(`/${module}/`)) && !/\/\d+(\/|$)/.test(at)
  return !ownList
}

/** On the page as a whole (onClickCapture): every document number in it, in dialogs too, whoever drew the link. */
export function openDocumentTab(e: MouseEvent<HTMLElement>) {
  if (e.button !== 0 || e.metaKey || e.ctrlKey || e.shiftKey || e.altKey) return
  const a = (e.target as Element).closest?.('a[href]') as HTMLAnchorElement | null
  if (!a || a.target === '_blank' || a.origin !== window.location.origin || !opensInTab(window.location.pathname, a.pathname)) return
  e.preventDefault()
  e.stopPropagation()
  window.open(a.href, '_blank', 'noopener')
}
