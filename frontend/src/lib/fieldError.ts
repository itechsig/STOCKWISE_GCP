/**
 * A form rule not met is shown at its field: the field turns red, the page scrolls to it and the cursor goes in.
 * What is wrong is written under it only when the field is filled in; an empty red field speaks for itself.
 */
export type FieldTarget = string | HTMLElement | null | undefined

export interface FieldNote { el: HTMLElement; message: string }
let note: FieldNote | null = null
const listeners = new Set<() => void>()
export const fieldNote = { get: () => note, subscribe: (fn: () => void) => { listeners.add(fn); return () => { listeners.delete(fn) } } }
const setNote = (next: FieldNote | null) => { if (note !== next) { note = next; listeners.forEach((fn) => fn()) } }

const TYPED = 'input:not([type=checkbox]):not([type=radio]):not([type=hidden]):not([type=file]):not([hidden]), select, textarea'
const CONTROL = `${TYPED}, button[aria-haspopup]`

/** the form on top: the last dialog open, else the page */
const formRoot = () => { const open = document.querySelectorAll<HTMLElement>('[role=dialog]'); return open[open.length - 1] ?? document.body }
const plain = (s: string | null | undefined) => (s ?? '').replace(/\*/g, '').replace(/\s+/g, ' ').trim().toLowerCase()
const byAttr = (root: HTMLElement, name: string, value: string) => [...root.querySelectorAll<HTMLElement>(`[${name}]`)].find((e) => e.getAttribute(name) === value) ?? null

/** a field of one row of a table or list (`data-row`), by the start of its aria-label; without one the first field */
export function rowField(key: string | number, label?: string): HTMLElement | null {
  const row = byAttr(formRoot(), 'data-row', String(key))
  if (!row || !label) return row
  return [...row.querySelectorAll<HTMLElement>('[aria-label]')].find((e) => e.getAttribute('aria-label')!.startsWith(label)) ?? row
}

/** by id, data-field, aria-label, the text of its label, or its placeholder */
function find(root: HTMLElement, target: FieldTarget): HTMLElement | null {
  if (!target) return null
  if (typeof target !== 'string') return target
  const exact = byAttr(root, 'id', target) ?? byAttr(root, 'data-field', target) ?? byAttr(root, 'aria-label', target)
  if (exact) return exact
  const want = plain(target)
  const label = [...root.querySelectorAll<HTMLElement>('label')].find((l) => plain(l.textContent).startsWith(want))
  if (label) return (label as HTMLLabelElement).control ?? (label.querySelector(CONTROL) ? label : label.parentElement)
  return [...root.querySelectorAll<HTMLInputElement>('[placeholder]')].find((e) => plain(e.placeholder).startsWith(want)) ?? null
}

/** the control to colour in what was found: a group of buttons is coloured as a whole */
const controlOf = (el: HTMLElement) => (el.matches(CONTROL) ? el : el.querySelector<HTMLElement>(CONTROL) ?? el)
const isEmpty = (el: HTMLElement) => !(el as HTMLInputElement).value?.trim?.()

export function clearFieldErrors() {
  document.querySelectorAll('[data-field-error]').forEach(unmark)
  setNote(null)
}
function unmark(el: Element) {
  el.removeAttribute('data-field-error')
  el.removeAttribute('aria-invalid')
  if (note?.el === el) setNote(null)
}
function mark(el: HTMLElement) {
  el.setAttribute('data-field-error', '')
  el.setAttribute('aria-invalid', 'true')
}

let watching = false
/** a field being filled in is not wrong any more */
function watch() {
  if (watching) return
  watching = true
  const fixed = (e: Event) => {
    const marked = (e.target as Element | null)?.closest?.('[data-field-error]')
    if (marked) unmark(marked)
  }
  document.addEventListener('input', fixed, true)
  document.addEventListener('change', fixed, true)
  document.addEventListener('click', (e) => { const m = (e.target as Element | null)?.closest?.('[data-field-error]'); if (m && !m.matches(TYPED)) unmark(m) }, true)
}

/** the other required fields (their label has a *) still empty turn red too */
function markRequired(root: HTMLElement, at: HTMLElement) {
  if (at.closest('[data-add-row]')) return
  root.querySelectorAll<HTMLLabelElement>('label').forEach((label) => {
    if (!label.textContent?.includes('*') || label.closest('[data-add-row]')) return
    const el = label.control ?? label.parentElement?.querySelector<HTMLElement>(TYPED)
    if (el instanceof HTMLElement && el.matches(TYPED) && !(el as HTMLInputElement).disabled && isEmpty(el)) mark(el)
  })
}

/** Colours the field and goes to it. False when it is not on the screen. */
export function showFieldError(target: FieldTarget, message: string): boolean {
  const root = formRoot()
  const found = find(root, target)
  if (!found) return false
  watch()
  clearFieldErrors()
  const el = controlOf(found)
  mark(el)
  markRequired(root, el)
  el.scrollIntoView?.({ block: 'center', behavior: 'smooth' })
  const focus = el.matches(CONTROL) ? el : el.querySelector<HTMLElement>('button, input, [tabindex]')
  focus?.focus({ preventScroll: true })
  // an empty field needs no words; one that is filled in, or a group of choices, does
  if (!el.matches(TYPED) || !isEmpty(el)) setNote({ el, message })
  return true
}
