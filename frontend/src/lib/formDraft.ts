import { useEffect, useState, useSyncExternalStore } from 'react'
import { useAuth } from '@/auth/AuthContext'

/**
 * A form left without saving is not lost (like Odoo). What is filled in is kept in this browser, per user, while typing;
 * the form opens with it next time. A form that can save a real draft on the server does that when it is left (`onLeave`).
 */
export interface StoredDraft<T = unknown> { at: string; title: string; rev: string; data: T }

const keyOf = (user: number | string | undefined, kind: string | null) => (user && kind ? `stockwise_draft:${user}:${kind}` : null)
const listeners = new Set<() => void>()
const changed = () => listeners.forEach((fn) => fn())
const raw = (key: string | null) => { try { return key ? localStorage.getItem(key) : null } catch { return null } }
const parse = <T,>(text: string | null): StoredDraft<T> | null => { try { return text ? JSON.parse(text) as StoredDraft<T> : null } catch { return null } }
function write(key: string, draft: StoredDraft) {
  try { localStorage.setItem(key, JSON.stringify(draft)) } catch {
    // too big for the browser's storage: without the images
    try { localStorage.setItem(key, JSON.stringify(draft, (k, v) => (k === 'images' ? [] : v))) } catch { /* storage off or full */ }
  }
  changed()
}
const remove = (key: string) => { if (raw(key) === null) return; try { localStorage.removeItem(key) } catch { /* storage off */ } changed() }

interface Now { json: string; data: unknown; title: string; worth: boolean; onLeave?: () => Promise<unknown> }

export class FormDraft<T> {
  readonly key: string | null
  readonly rev: string
  /** what was left here before, to open the form with */
  readonly saved: StoredDraft<T> | null
  private base: string | null = null
  private now: Now | null = null
  private done = false
  constructor(key: string | null, rev: string) {
    this.key = key
    this.rev = rev
    const found = parse<T>(raw(key))
    this.saved = found && found.rev === rev ? found : null
  }
  update(now: Now) { this.base ??= now.json; this.now = now }
  private get dirty() { return !this.done && !!this.now?.worth && (!!this.saved || this.now.json !== this.base) }
  store = () => {
    if (!this.key || this.done || !this.now) return
    if (this.dirty) write(this.key, { at: new Date().toISOString(), title: this.now.title, rev: this.rev, data: this.now.data })
    else if (!this.now.worth) remove(this.key)
  }
  /** saved, being saved, or thrown away */
  clear = () => { this.done = true; if (this.key) remove(this.key) }
  /** saving failed: it is kept again */
  resume = () => { this.done = false; this.store() }
  /** the form closes */
  leave() {
    if (!this.key || !this.dirty) return
    const save = this.now?.onLeave
    if (!save) return this.store()
    this.clear()
    save().catch(() => this.resume())
  }
}

/** One form's draft. `kind` null = none; `rev` = the version of the document it changes (another version drops it). */
export function useFormDraft<T>(kind: string | null, rev = ''): FormDraft<T> {
  const { user } = useAuth()
  const [draft] = useState(() => new FormDraft<T>(keyOf(user?.id, kind), rev))
  return draft
}

/** Keeps the form's content. `worth` = there is something to keep; `onLeave` = save it as a real draft instead. */
export function useKeepDraft<T>(draft: FormDraft<T>, data: T, { title, worth, onLeave }: { title: string; worth: boolean; onLeave?: () => Promise<unknown> }) {
  const json = JSON.stringify(data)
  useEffect(() => { draft.update({ json, data, title, worth, onLeave }) })
  useEffect(() => { const t = setTimeout(draft.store, 400); return () => clearTimeout(t) }, [draft, json, worth])
  useEffect(() => {
    let open = true
    window.addEventListener('pagehide', draft.store)
    return () => {
      open = false
      window.removeEventListener('pagehide', draft.store)
      // after React's own check (it opens a form twice while developing)
      setTimeout(() => { if (!open) draft.leave() }, 0)
    }
  }, [draft])
}

/** The unfinished form of a kind, for the list it belongs to. */
export function useUnfinished(kind: string) {
  const { user } = useAuth()
  const key = keyOf(user?.id, kind)
  const text = useSyncExternalStore((fn) => { listeners.add(fn); return () => { listeners.delete(fn) } }, () => raw(key))
  return { draft: parse(text), discard: () => { if (key) remove(key) } }
}
