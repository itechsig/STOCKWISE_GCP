import { rowField } from '@/lib/fieldError'
import { useRef, useState } from 'react'
import { DeliveryMethodField, type DeliveryMethod } from '@/components/sales/DeliveryMethod'
import { useMutation, useQuery } from '@tanstack/react-query'
import { CheckCircle2, Loader2, LogOut, Plus, Send, Trash2, X } from 'lucide-react'
import { isAxiosError } from 'axios'
import { api, apiErrorMessage } from '@/lib/api'
import { invalidTo } from '@/lib/notify'
import { matchesWords } from '@/lib/search'
import type { PublicRequester } from '@/features/itemRequests/api'
import { Button } from '@/components/ui/button'
import { Input } from '@/components/ui/input'
import { Label } from '@/components/ui/label'
import { Textarea } from '@/components/ui/textarea'

interface Customer { id: number; name: string; code: string | null; address: string | null }
interface Suggestion { id: number; code: string; description: string; unit: string | null }
interface Line { key: string; item_id: number | null; code: string | null; description: string; qty: string; unit: string; note: string; alias: string }

let seq = 0
const emptyLine = (): Line => ({ key: `s${++seq}`, item_id: null, code: null, description: '', qty: '', unit: '', note: '', alias: '' })
const UNITS = ['PCS', 'UNIT', 'SET', 'BOX', 'PACK', 'ROLL', 'LEMBAR', 'BOTOL', 'KALENG', 'METER', 'LITER', 'KG', 'PASANG', 'LUSIN']
const num = (v: string) => Number(v.trim().replace(',', '.'))

/** The item: always one of the Product Master (decided 2026-12-21); what is typed searches it. */
function NameInput({ token, session, line, onType, onPick }: { token: string; session: string; line: Line; onType: (v: string) => void; onPick: (s: Suggestion) => void }) {
  const [open, setOpen] = useState(false)
  const search = open && !line.item_id ? line.description.trim() : ''
  const { data } = useQuery({
    queryKey: ['public-so-items', token, search],
    enabled: search.length >= 2,
    staleTime: 60_000,
    queryFn: async () => (await api.post<{ data: Suggestion[] }>(`/api/public/item-request/${token}/items`, { session, search })).data.data,
  })
  const found = search.length >= 2 ? data ?? [] : []
  return (
    <div className="relative" onBlur={(e) => { if (!e.currentTarget.contains(e.relatedTarget as Node | null)) setOpen(false) }}>
      <Input data-name aria-label={`Item name ${line.key}`} placeholder="Search the Product Master: code, name, alias…" maxLength={400} value={line.description}
        onFocus={() => setOpen(true)} onChange={(e) => { onType(e.target.value); setOpen(true) }} />
      {line.item_id ? <div className="mt-0.5 text-[11px] text-emerald-700">{line.code} · from the Product Master</div>
        : line.description.trim() ? <div className="mt-0.5 text-[11px] text-amber-700">Not picked yet: click an item of the Product Master</div> : null}
      {open && !line.item_id && found.length > 0 && (
        <ul className="absolute z-20 mt-1 max-h-64 w-full overflow-auto rounded-md border bg-card text-sm shadow-md">
          <li className="px-3 py-1.5 text-[11px] text-muted-foreground">From the Product Master</li>
          {found.map((s) => <li key={s.id}><button type="button" className="block w-full px-3 py-2 text-left hover:bg-muted" onClick={() => { onPick(s); setOpen(false) }}><span className="text-[13px] text-muted-foreground">{s.code}</span> {s.description}</button></li>)}
        </ul>
      )}
    </div>
  )
}

/**
 * The Sales Order form of a share link: whoever signed in (an account that may make Sales Orders) picks the customer
 * and types the items as the customer says them, without prices. Sent, it goes to the Manager's approval.
 */
export function PublicSoForm({ token, session, me, onSignOut, onExpired }: { token: string; session: string; me: PublicRequester; onSignOut: () => void; onExpired: () => void }) {
  const customers = useQuery({
    queryKey: ['public-so-customers', token],
    staleTime: 5 * 60_000,
    queryFn: async () => (await api.post<{ data: Customer[] }>(`/api/public/item-request/${token}/customers`, { session })).data.data,
  })
  const send = useMutation({
    mutationFn: async (body: Record<string, unknown>) => (await api.post<{ data: { number: string } }>(`/api/public/item-request/${token}/sales-order`, body)).data.data,
    meta: { successMessage: false },
  })
  const [customer, setCustomer] = useState<Customer | null>(null)
  const [q, setQ] = useState('')
  const [open, setOpen] = useState(false)
  const [h, setH] = useState({ customer_po: '', delivery_date: '', delivery_address: '', notes: '' })
  const [lines, setLines] = useState<Line[]>([emptyLine()])
  const [website, setWebsite] = useState('') // honeypot
  // how the goods reach the customer: always asked
  const [method, setMethod] = useState<DeliveryMethod | ''>('')
  const [methodNote, setMethodNote] = useState('')
  const [err, setErr] = useState<string | null>(null)
  const [sent, setSent] = useState<string | null>(null)
  const root = useRef<HTMLDivElement>(null)
  const change = (key: string, patch: Partial<Line>) => setLines((ls) => ls.map((l) => (l.key === key ? { ...l, ...patch } : l)))
  const filled = lines.filter((l) => l.description.trim() || l.qty.trim())
  const add = () => { setLines((ls) => [...ls, emptyLine()]); setTimeout(() => { const all = root.current?.querySelectorAll<HTMLInputElement>('[data-name]'); all?.[all.length - 1]?.focus() }, 0) }
  const choices = (customers.data ?? []).filter((c) => matchesWords(`${c.name} ${c.code ?? ''} ${c.address ?? ''}`, q)).slice(0, 30)

  const submit = () => {
    setErr(null)
    if (!customer) return invalidTo(setErr, 'Select the customer.', 'Customer')
    if (filled.length === 0) return invalidTo(setErr, 'Fill in at least one item.', root.current?.querySelector<HTMLElement>('[data-name]'))
    if (!method) return invalidTo(setErr, 'Choose how the goods reach the customer (delivered by us, picked up, or parcel).', 'delivery-method')
    const loose = filled.findIndex((l) => !l.item_id)
    if (loose >= 0) return invalidTo(setErr, `Item ${loose + 1}${filled[loose].description.trim() ? ` (${filled[loose].description.trim()})` : ''}: pick it from the Product Master.`, rowField(filled[loose].key))
    const bad = filled.findIndex((l) => !(num(l.qty) > 0))
    if (bad >= 0) return invalidTo(setErr, `Item ${bad + 1}: fill in the quantity (more than 0).`, rowField(filled[bad].key, 'Quantity'))
    send.mutate({
      session, website, customer_id: customer.id, customer_po: h.customer_po.trim() || null, delivery_date: h.delivery_date || null,
      delivery_address: h.delivery_address.trim() || null, notes: h.notes.trim() || null, delivery_method: method, delivery_note: method === 'DELIVERY' ? null : methodNote.trim() || null,
      lines: filled.map((l) => ({ item_id: l.item_id, description: l.description.trim(), qty: String(num(l.qty)), unit: l.unit.trim() || null, note: l.note.trim() || null, alias: l.alias.trim() || null })),
    }, {
      onSuccess: (d) => setSent(d.number),
      onError: (e) => (isAxiosError(e) && e.response?.status === 419 ? onExpired() : setErr(apiErrorMessage(e))),
    })
  }

  if (sent) {
    return (
      <div className="flex flex-col items-center gap-3 rounded-lg border bg-card px-6 py-10 text-center">
        <CheckCircle2 className="size-12 text-emerald-600" />
        <h1 className="text-xl font-semibold tracking-tight">Sales Order sent</h1>
        <p className="text-xl font-semibold">{sent}</p>
        <p className="max-w-sm text-sm text-muted-foreground">It goes to the Manager, then the Director for approval. After that the warehouse matches the items and ships them. Follow it in STOCKWISE, Sales Orders.</p>
        <div className="flex w-full max-w-xs flex-col gap-2">
          <Button size="lg" onClick={() => { setSent(null); setCustomer(null); setLines([emptyLine()]); setH({ customer_po: '', delivery_date: '', delivery_address: '', notes: '' }) }}>Send another Sales Order</Button>
          <Button variant="ghost" onClick={onSignOut}><LogOut className="size-4" /> Out</Button>
        </div>
      </div>
    )
  }

  return (
    <div className="space-y-4">
      <h1 className="text-xl font-semibold tracking-tight">Sales Order</h1>
      <div className="grid gap-3 rounded-lg border bg-card p-4 sm:grid-cols-2">
        <div className="flex items-center gap-2 sm:col-span-2">
          <span className="flex-1 text-sm"><span className="font-semibold">{me.name}</span>{me.position && <span className="text-muted-foreground"> · {me.position}</span>}</span>
          <Button type="button" variant="ghost" size="sm" className="h-7 text-muted-foreground" onClick={onSignOut}><LogOut className="size-4" /> Not you?</Button>
        </div>
        <div className="space-y-1.5 sm:col-span-2">
          <Label htmlFor="pso-customer">Customer *</Label>
          {customer ? (
            <div className="flex items-center justify-between gap-2 rounded-md border px-3 py-2 text-sm">
              <div className="min-w-0"><div className="font-medium">{customer.name}</div>{customer.address && <div className="truncate text-xs text-muted-foreground">{customer.address}</div>}</div>
              <Button variant="ghost" size="sm" aria-label="Change customer" onClick={() => setCustomer(null)}><X className="size-4" /></Button>
            </div>
          ) : (
            <div className="relative" onBlur={(e) => { if (!e.currentTarget.contains(e.relatedTarget as Node | null)) setOpen(false) }}>
              <Input id="pso-customer" placeholder={customers.isLoading ? 'Loading…' : 'Search customer…'} value={q} onFocus={() => setOpen(true)} onChange={(e) => { setQ(e.target.value); setOpen(true) }} />
              {open && (
                <ul className="absolute z-20 mt-1 max-h-64 w-full overflow-auto rounded-md border bg-card shadow-md">
                  {choices.length === 0 && <li className="px-3 py-2 text-sm text-muted-foreground">No customers. A new customer is added by admin sales in STOCKWISE.</li>}
                  {choices.map((c) => <li key={c.id}><button type="button" className="block w-full px-3 py-2 text-left text-sm hover:bg-muted" onClick={() => { setCustomer(c); setOpen(false); setQ(''); if (c.address) setH((x) => ({ ...x, delivery_address: x.delivery_address || (c.address ?? '') })) }}>{c.name}{c.address && <span className="block truncate text-xs text-muted-foreground">{c.address}</span>}</button></li>)}
                </ul>
              )}
            </div>
          )}
        </div>
        <div className="space-y-1.5"><Label htmlFor="pso-po">Customer PO no.</Label><Input id="pso-po" maxLength={60} value={h.customer_po} onChange={(e) => setH((x) => ({ ...x, customer_po: e.target.value }))} /></div>
        <div className="space-y-1.5"><Label htmlFor="pso-date">Delivery date</Label><Input id="pso-date" type="date" value={h.delivery_date} onChange={(e) => setH((x) => ({ ...x, delivery_date: e.target.value }))} /></div>
        <div className="space-y-1.5 sm:col-span-2"><Label htmlFor="pso-addr">Delivery address</Label><Input id="pso-addr" maxLength={255} value={h.delivery_address} onChange={(e) => setH((x) => ({ ...x, delivery_address: e.target.value }))} /></div>
        <div className="space-y-1.5 sm:col-span-2"><Label>Delivery *</Label>
          <DeliveryMethodField value={method} note={methodNote} onChange={setMethod} onNote={setMethodNote} /></div>
        <input type="text" name="website" value={website} onChange={(e) => setWebsite(e.target.value)} tabIndex={-1} autoComplete="off" aria-hidden="true" className="hidden" />
      </div>

      <div ref={root} className="rounded-lg border bg-card">
        <div className="flex items-center justify-between border-b bg-muted/40 px-3 py-2">
          <span className="text-sm font-semibold">Ordered items</span>
          <span className="text-xs text-muted-foreground">{filled.length} items</span>
        </div>
        <datalist id="pso-units">{UNITS.map((u) => <option key={u} value={u} />)}</datalist>
        <ul className="divide-y">
          {lines.map((l, i) => (
            <li key={l.key} data-row={l.key} className="grid grid-cols-[minmax(0,1fr)_minmax(0,1fr)_2.25rem] gap-2 px-3 py-2.5 sm:grid-cols-[2rem_minmax(0,1.6fr)_6rem_7rem_minmax(0,1fr)_2.25rem] sm:items-start">
              <span className="hidden pt-2 text-sm tabular-nums text-muted-foreground sm:block">{i + 1}</span>
              <div className="col-span-3 sm:col-span-1">
                <NameInput token={token} session={session} line={l} onType={(v) => change(l.key, { description: v, ...(l.item_id ? { item_id: null, code: null } : {}) })}
                  onPick={(s) => change(l.key, { item_id: s.id, code: s.code, description: s.description, unit: s.unit ?? l.unit })} />
                <Input className="mt-1 h-8 text-xs" aria-label={`Alias ${i + 1}`} placeholder="Alias name (optional)" maxLength={400} value={l.alias} onChange={(e) => change(l.key, { alias: e.target.value })} />
              </div>
              <Input className="text-right tabular-nums" inputMode="decimal" aria-label={`Quantity ${i + 1}`} placeholder="Qty" value={l.qty} onChange={(e) => change(l.key, { qty: e.target.value })} />
              <Input list="pso-units" aria-label={`Unit ${i + 1}`} placeholder="PCS" maxLength={20} value={l.unit} onChange={(e) => change(l.key, { unit: e.target.value })} />
              <Input className="col-span-2 sm:col-span-1" aria-label={`Notes ${i + 1}`} placeholder="Notes (optional)" maxLength={255} value={l.note} onChange={(e) => change(l.key, { note: e.target.value })} />
              <Button variant="ghost" size="sm" aria-label={`Remove item ${i + 1}`} onClick={() => setLines((ls) => (ls.length > 1 ? ls.filter((x) => x.key !== l.key) : [emptyLine()]))}><Trash2 className="size-4" /></Button>
            </li>
          ))}
        </ul>
        <div className="border-t px-3 py-2"><Button variant="outline" size="sm" onClick={add}><Plus className="size-4" /> Add item</Button></div>
        <div className="space-y-1.5 border-t p-4"><Label htmlFor="pso-notes">Notes</Label><Textarea id="pso-notes" rows={2} maxLength={2000} value={h.notes} onChange={(e) => setH((x) => ({ ...x, notes: e.target.value }))} /></div>
      </div>
      {err && <p className="rounded-md bg-destructive/10 px-3 py-2 text-sm text-destructive">{err}</p>}
      <div className="sticky bottom-0 -mx-4 border-t bg-background/95 px-4 py-3 backdrop-blur">
        <Button className="w-full" size="lg" onClick={submit} disabled={send.isPending}>
          {send.isPending ? <Loader2 className="size-4 animate-spin" /> : <Send className="size-4" />} Send Sales Order ({filled.length} items)
        </Button>
      </div>
    </div>
  )
}
