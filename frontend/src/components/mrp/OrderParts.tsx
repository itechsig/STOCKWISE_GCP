import { invalidTo } from '@/lib/notify'
import { useState, type ReactNode } from 'react'
import { BadgeCheck, Loader2, Trash2, Undo2 } from 'lucide-react'
import { fmtDateTime, fmtQty, type OrderApproval } from '@/features/mrp/api'
import { Button } from '@/components/ui/button'
import { Input } from '@/components/ui/input'
import { Modal } from '@/components/ui/modal'
import { Textarea } from '@/components/ui/textarea'
import { cn } from '@/lib/utils'

/** Shared by the Manufacturing and the Disassembly Order: materials typed in by hand, and the approval. */
export interface MaterialItem { id: number; code: string | null; description: string | null; unit: string | null }
export interface MaterialRow extends MaterialItem { qty: string; /** estimated leftover back to the warehouse ('' = not filled in yet, 0 = none) */ left?: string }
export type MaterialPicker = (onPick: (it: MaterialItem) => void, exclude: number[]) => ReactNode

export const toNumber = (v: string) => Number(v.replace(',', '.'))
/** the rows as the server takes them, or the error of the first wrong one */
export function materialLines(rows: MaterialRow[]): { lines: { item_id: number; qty: string }[]; error: string | null } {
  const bad = rows.find((r) => !(toNumber(r.qty) > 0))
  return { lines: rows.map((r) => ({ item_id: r.id, qty: r.qty.replace(',', '.').trim() })), error: bad ? `Fill in the quantity of ${bad.code}.` : null }
}

/** the leftovers estimated on the rows (0 = none), or the error of the first not filled in */
export function leftoverLines(rows: MaterialRow[]): { lines: { item_id: number; qty: string }[]; error: string | null } {
  const missing = rows.find((r) => (r.left ?? '').trim() === '' || !(toNumber(r.left!) >= 0))
  return {
    lines: rows.filter((r) => toNumber(r.left ?? '') > 0).map((r) => ({ item_id: r.id, qty: r.left!.replace(',', '.').trim() })),
    error: missing ? `Fill in the estimated leftover of ${missing.code} (0 when nothing is left over).` : null,
  }
}

export type OrderSource = 'BOM' | 'NONE'

/** The first choice of a new order: from a BoM, or without one. */
export function SourceChoice({ value, onChange }: { value: OrderSource; onChange: (v: OrderSource) => void }) {
  return (
    <div role="radiogroup" aria-label="BoM" className="mb-4 grid grid-cols-2 gap-2">
      {([['BOM', 'From BoM', 'Materials follow the active BoM; more can be added.'], ['NONE', 'Without BoM', 'Pick the product and type the materials in.']] as const).map(([k, label, hint]) => (
        <button key={k} type="button" role="radio" aria-checked={value === k} onClick={() => onChange(k)}
          className={cn('rounded-lg border px-3 py-2 text-left transition-colors', value === k ? 'border-primary bg-primary/5 ring-1 ring-primary' : 'hover:bg-muted/50')}>
          <span className={cn('block text-sm font-medium', value === k && 'text-primary')}>{label}</span>
          <span className="block text-xs text-muted-foreground">{hint}</span>
        </button>
      ))}
    </div>
  )
}

/** The materials of a new order: pick an item, type the total needed (its Base UOM). */
export function MaterialRows({ rows, onChange, title, hint, picker, productId, leftover }: {
  rows: MaterialRow[]; onChange: (rows: MaterialRow[]) => void; title: string; hint: string; picker: MaterialPicker; productId: number
  /** ask the estimated leftover of each material too (back to the warehouse) */
  leftover?: boolean
}) {
  return (
    <div className="mt-4 space-y-2">
      <div><div className="text-sm font-medium">{title}</div><p className="text-xs text-muted-foreground">{hint}</p></div>
      {rows.length > 0 && (
        <ul className="divide-y rounded-md border text-[13px]">
          {rows.map((r) => (
            <li key={r.id} className="flex items-center gap-2 px-3 py-2">
              <div className="min-w-0 flex-1"><div className="truncate">{r.description}</div><div className="text-xs text-muted-foreground">{r.code}</div></div>
              <Input className="h-8 w-24 text-right tabular-nums" inputMode="decimal" aria-label={`Quantity of ${r.code}`} placeholder="Qty" value={r.qty}
                onChange={(e) => onChange(rows.map((x) => (x.id === r.id ? { ...x, qty: e.target.value } : x)))} />
              <span className="w-10 text-xs text-muted-foreground">{r.unit}</span>
              {leftover && <>
                <Input className="h-8 w-24 text-right tabular-nums" inputMode="decimal" aria-label={`Estimated leftover of ${r.code}`} placeholder="Leftover" title="Estimated leftover back to the warehouse (0 when none)"
                  value={r.left ?? ''} onChange={(e) => onChange(rows.map((x) => (x.id === r.id ? { ...x, left: e.target.value } : x)))} />
                <span className="w-16 text-[11px] leading-tight text-muted-foreground">left over {r.unit}</span>
              </>}
              <Button variant="ghost" size="sm" aria-label={`Remove ${r.code}`} onClick={() => onChange(rows.filter((x) => x.id !== r.id))}><Trash2 className="size-4" /></Button>
            </li>
          ))}
        </ul>
      )}
      {picker((it) => onChange([...rows, { ...it, qty: '' }]), [productId, ...rows.map((r) => r.id)])}
    </div>
  )
}

/** Add one material to an order, or change the total of one added by hand. */
export function MaterialModal({ title, item, qty: startQty, picker, exclude, pending, onSubmit, onClose }: {
  title: string
  /** given: its quantity changes; else an item is picked */
  item?: MaterialItem
  qty?: number
  picker: MaterialPicker
  exclude: number[]
  pending: boolean
  onSubmit: (data: { item_id: number; qty: string; note: string | null }, onError: (message: string) => void) => void
  onClose: () => void
}) {
  const [picked, setPicked] = useState<MaterialItem | null>(item ?? null)
  const [qty, setQty] = useState(startQty ? String(startQty) : '')
  const [note, setNote] = useState('')
  const [err, setErr] = useState<string | null>(null)
  const submit = () => {
    setErr(null)
    if (!picked) return invalidTo(setErr, 'Select the item.', 'Search')
    if (!(toNumber(qty) > 0)) return invalidTo(setErr, 'Quantity must be more than 0.', 'Total for this order')
    onSubmit({ item_id: picked.id, qty: qty.replace(',', '.').trim(), note: note.trim() || null }, setErr)
  }
  return (
    <Modal open onClose={onClose} form className="max-w-6xl" title={title}
      footer={<><Button variant="outline" size="sm" onClick={onClose}>Cancel</Button><Button size="sm" disabled={pending} onClick={submit}>{pending && <Loader2 className="size-4 animate-spin" />} Save</Button></>}>
      <div className="space-y-3">
        {picked ? (
          <div className="flex items-center justify-between gap-2 rounded-md border px-3 py-2">
            <div><div className="font-medium">{picked.description}</div><div className="text-xs text-muted-foreground">{picked.code} · {picked.unit}</div></div>
            {!item && <Button variant="ghost" size="sm" onClick={() => setPicked(null)}>Change</Button>}
          </div>
        ) : picker(setPicked, exclude)}
        <label className="block space-y-1"><span className="text-xs text-muted-foreground">Total for this order {picked?.unit ? `(${picked.unit})` : ''}</span>
          <Input inputMode="decimal" value={qty} onChange={(e) => setQty(e.target.value)} /></label>
        <label className="block space-y-1"><span className="text-xs text-muted-foreground">Note (optional, kept in the activity)</span>
          <Input value={note} maxLength={255} onChange={(e) => setNote(e.target.value)} /></label>
      </div>
      {err && <p className="mt-3 text-sm text-destructive">{err}</p>}
    </Modal>
  )
}

/** Asks for a note (optional, or required) before a step of the approval. */
export function NoteModal({ title, description, label, required, confirmLabel, pending, onSubmit, onClose }: {
  title: string; description?: string; label: string; required?: boolean; confirmLabel: string; pending: boolean; onSubmit: (note: string | null) => void; onClose: () => void
}) {
  const [note, setNote] = useState('')
  return (
    <Modal open onClose={onClose} title={title} description={description} className="max-w-md"
      footer={<><Button variant="outline" size="sm" onClick={onClose}>Cancel</Button>
        <Button size="sm" disabled={pending || (required && !note.trim())} onClick={() => onSubmit(note.trim() || null)}>{pending && <Loader2 className="size-4 animate-spin" />} {confirmLabel}</Button></>}>
      <label className="block space-y-1"><span className="text-xs text-muted-foreground">{label}</span>
        <Textarea rows={3} maxLength={500} autoFocus value={note} onChange={(e) => setNote(e.target.value)} /></label>
      <p className="mt-1 text-xs text-muted-foreground">Everybody who opens this document sees it.</p>
    </Modal>
  )
}

export const approvalStage = (a: OrderApproval) => (a.stage === 'DIREKTUR' ? 'Director Approval' : a.skips_manager ? 'Director Approval (skips Manager)' : 'Manager Approval')

/** Where the approval stands, with the decision for whoever may take it; a returned draft shows why. */
export function ApprovalPanel({ approval, pending, onDecide }: { approval: OrderApproval | null | undefined; pending: boolean; onDecide: (action: 'APPROVE' | 'RETURN', note: string | null, done: () => void) => void }) {
  const [ask, setAsk] = useState<'APPROVE' | 'RETURN' | null>(null)
  if (!approval) return null
  if (approval.return_note) {
    return <p className="rounded-lg border border-amber-300 bg-amber-50 px-3 py-2 text-sm text-amber-900 dark:border-amber-800 dark:bg-amber-950/40 dark:text-amber-200"><b>Returned to draft:</b> {approval.return_note}</p>
  }
  if (!approval.stage) return null
  return (
    <div className="flex flex-wrap items-center justify-between gap-3 rounded-lg border border-amber-200 bg-amber-50 px-3 py-2 text-sm text-amber-900 dark:border-amber-900 dark:bg-amber-950/40 dark:text-amber-200">
      <div>
        <b>Waiting for {approval.stage === 'MANAGER' ? 'the Manager' : 'the Direktur'}</b>
        <div className="text-xs">Sent by {approval.submitted.by ?? '-'} · {fmtDateTime(approval.submitted.at)}{approval.manager.at ? ` · Manager ${approval.manager.by ?? ''} ${fmtDateTime(approval.manager.at)}` : ''}</div>
      </div>
      {approval.can_decide && (
        <div className="flex gap-2">
          <Button size="sm" variant="outline" disabled={pending} onClick={() => setAsk('RETURN')}><Undo2 className="size-4" /> Return</Button>
          <Button size="sm" disabled={pending} onClick={() => setAsk('APPROVE')}><BadgeCheck className="size-4" /> Approve</Button>
        </div>
      )}
      {ask && <NoteModal title={ask === 'APPROVE' ? 'Approve?' : 'Return to draft?'} label={ask === 'APPROVE' ? 'Note (optional)' : 'What needs to change'} required={ask === 'RETURN'}
        confirmLabel={ask === 'APPROVE' ? 'Approve' : 'Return'} pending={pending} onClose={() => setAsk(null)} onSubmit={(n) => onDecide(ask, n, () => setAsk(null))} />}
    </div>
  )
}

/** "12 MTR" */
export const qtyText = (n: number, unit: string | null) => `${fmtQty(n)} ${unit ?? ''}`.trim()
