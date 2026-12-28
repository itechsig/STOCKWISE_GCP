import type { ReactNode } from 'react'
import { ArrowDown, ArrowUp, CircleDashed, Copy, Eye, EyeOff, Heading, Heading2, Layers, MoreVertical, Plus, StickyNote, Trash2, X } from 'lucide-react'
import { cn } from '@/lib/utils'
import { rupiah } from '@/lib/money'
import { duplicateRow, groupItems, insertAfter, isHead, moveRow, removeRow, toggleOptional, type RowFlags, type RowType, type SalesRow, type TextType } from '@/lib/salesRows'
import { confirmDialog } from '@/components/ui/confirm'
import { DropdownMenu } from '@/components/ui/dropdown'
import { Button } from '@/components/ui/button'
import { Input } from '@/components/ui/input'
import { DragRow } from './RowDrag'

type Lang = 'id' | 'en'
const TEXT = {
  id: { optional: 'Opsional', include: 'Masuk total', noPrice: 'Harga tidak dicetak', noDetail: 'Komposisi tidak dicetak', title: { SECT: 'Judul section', GROUP: 'Judul subsection', NOTE: 'Isi catatan' },
    remove: 'Hapus', cancel: 'Batal', ask: (what: string) => `Hapus ${what}?`, group: (kind: string, t: string, n: number) => `${kind} "${t}"${n ? ` beserta ${n} item di dalamnya` : ''}`, aNote: 'catatan ini', off: 'Batalkan', line: (n: number | null) => `baris ${n ?? ''}`.trim(), row: (n: number | null) => `Aksi baris ${n ?? ''}`.trim() },
  en: { optional: 'Optional', include: 'In the total', noPrice: 'Prices not printed', noDetail: 'Composition not printed', title: { SECT: 'Section title', GROUP: 'Subsection title', NOTE: 'Note' },
    remove: 'Delete', cancel: 'Cancel', ask: (what: string) => `Delete ${what}?`, group: (kind: string, t: string, n: number) => `${kind} "${t}"${n ? ` and the ${n} items in it` : ''}`, aNote: 'this note', off: 'Undo', line: (n: number | null) => `row ${n ?? ''}`.trim(), row: (n: number | null) => `Row actions ${n ?? ''}`.trim() },
}

/** The end of a row of an SQ or SO, as in Odoo: a bin on an item or a note, the ⋮ menu on a section or subsection. `blank` makes a new row; an untouched row is deleted without asking. */
export function RowMenu<T extends SalesRow>({ rows, row, no, name, onRows, blank, ready, lang = 'en' }: {
  rows: T[]; row: T; no: number | null; /** what it is, for the question before deleting; empty = nothing filled in yet */ name: string
  onRows: (next: (rows: T[]) => T[]) => void; blank: (type: RowType) => T
  /** false until migration 2026_12_23_140000 has run: only items can be added */ ready: boolean; lang?: Lang
}) {
  const t = TEXT[lang]
  const head = isHead(row.row)
  const at = rows.findIndex((r) => r.key === row.key)
  const inside = head ? groupItems(rows, row.key) : []
  const optional = inside.length > 0 && inside.every((r) => r.optional)
  const add = (type: RowType) => onRows((rs) => insertAfter(rs, row.key, blank(type)))
  const flip = (k: 'hide_prices' | 'hide_composition') => onRows((rs) => rs.map((r) => (r.key === row.key ? { ...r, [k]: !r[k] } : r)))
  const remove = async () => {
    const what = head ? t.group(row.row === 'SECT' ? 'section' : 'subsection', name, inside.length) : row.row === 'NOTE' ? t.aNote : name
    if ((name || inside.length) && !(await confirmDialog({ title: t.remove, message: t.ask(what), confirmLabel: t.remove, cancelLabel: t.cancel, danger: true }))) return
    onRows((rs) => removeRow(rs, row.key))
  }
  if (!head) {
    const label = `${t.remove} ${row.row === 'NOTE' ? t.aNote : t.line(no)}`
    return <button type="button" aria-label={label} title={t.remove} onClick={() => void remove()} className="inline-flex size-8 items-center justify-center rounded text-muted-foreground hover:bg-destructive/10 hover:text-destructive"><Trash2 className="size-4" /></button>
  }
  return (
    <DropdownMenu label="" icon={MoreVertical} chevron={false} variant="ghost" ariaLabel={t.row(no)} items={[
      { label: 'Add a Line', icon: Plus, onSelect: () => add('ITEM') },
      { label: 'Add a Section', icon: Heading, hidden: !ready, onSelect: () => add('SECT') },
      { label: 'Add a Subsection', icon: Heading2, hidden: !ready, onSelect: () => add('GROUP') },
      { label: row.hide_prices ? 'Show Prices' : 'Hide Prices', icon: row.hide_prices ? Eye : EyeOff, hidden: !ready, onSelect: () => flip('hide_prices') },
      { label: row.hide_composition ? 'Show Composition' : 'Hide Composition', icon: Layers, hidden: !ready, onSelect: () => flip('hide_composition') },
      { label: optional ? 'Unset Optional' : 'Set Optional', icon: CircleDashed, hidden: !ready, disabled: inside.length === 0, onSelect: () => onRows((rs) => toggleOptional(rs, row.key)) },
      { label: 'Add a Note', icon: StickyNote, hidden: !ready, onSelect: () => add('NOTE') },
      { label: 'Move Up', icon: ArrowUp, hidden: at <= 0, onSelect: () => onRows((rs) => moveRow(rs, row.key, -1)) },
      { label: 'Move Down', icon: ArrowDown, hidden: at >= rows.length - 1, onSelect: () => onRows((rs) => moveRow(rs, row.key, 1)) },
      { label: 'Duplicate', icon: Copy, hidden: !ready, onSelect: () => onRows((rs) => duplicateRow(rs, row.key, () => blank('ITEM').key)) },
      { label: 'Delete', icon: Trash2, danger: true, onSelect: () => void remove() },
    ]} />
  )
}

const chip = 'inline-flex items-center gap-1 rounded-full border px-2 py-0.5 text-[11px] text-muted-foreground'

/** What is switched on for a row: option, and what the customer's document leaves out. With `onSelect` an option can be taken in, with `onClear` each is switched off again (an item has no menu). */
export function RowMarks({ row, lang = 'en', onSelect, onClear }: { row: Partial<RowFlags>; lang?: Lang; onSelect?: (on: boolean) => void; onClear?: (off: Partial<RowFlags>) => void }) {
  const t = TEXT[lang]
  const undo = (what: string, off: Partial<RowFlags>) => onClear && <button type="button" aria-label={`${t.off}: ${what}`} title={t.off} className="-mr-1 rounded-full p-0.5 hover:bg-muted hover:text-foreground" onClick={() => onClear(off)}><X className="size-3" /></button>
  if (!row.optional && !row.hide_prices && !row.hide_composition) return null
  return (
    <div className="mt-1 flex flex-wrap items-center gap-1.5">
      {row.optional && (onSelect
        ? <label className={cn(chip, 'cursor-pointer', row.selected && 'border-primary/40 text-foreground')}><input type="checkbox" className="size-3 accent-primary" checked={!!row.selected} onChange={(e) => onSelect(e.target.checked)} />{t.optional} · {t.include}{undo(t.optional, { optional: false, selected: false })}</label>
        : <span className={chip}><CircleDashed className="size-3" />{t.optional}{row.selected ? ` · ${t.include}` : ''}</span>)}
      {row.hide_prices && <span className={chip}><EyeOff className="size-3" />{t.noPrice}{undo(t.noPrice, { hide_prices: false })}</span>}
      {row.hide_composition && <span className={chip}><Layers className="size-3" />{t.noDetail}{undo(t.noDetail, { hide_composition: false })}</span>}
    </div>
  )
}

/** Under the item list, as in Odoo: a section or a note at the end. */
export function AddTextRow({ onAdd }: { onAdd: (type: 'SECT' | 'NOTE') => void }) {
  return (
    <>
      <Button type="button" variant="ghost" size="sm" onClick={() => onAdd('SECT')}><Heading className="size-4" /> Add a section</Button>
      <Button type="button" variant="ghost" size="sm" onClick={() => onAdd('NOTE')}><StickyNote className="size-4" /> Add a note</Button>
    </>
  )
}

/** A section, a subsection or a note in the form: its text, the total under a heading, and the menu. */
export function TextRow({ row, value, onChange, total, menu, lang = 'en' }: { row: SalesRow; value: string; onChange: (v: string) => void; total: number | null; menu: ReactNode; lang?: Lang }) {
  const t = TEXT[lang]
  const group = isHead(row.row)
  const label = t.title[row.row as TextType]
  return (
    <DragRow row={row} className={cn('flex items-start gap-2 py-2 pl-6 pr-2 lg:pr-4', row.row === 'SECT' ? 'bg-muted' : group ? 'bg-muted/40 lg:pl-10' : 'lg:pl-14')}>
      <div className="min-w-0 flex-1">
        <Input autoFocus={!value} aria-label={label} placeholder={label} maxLength={400} value={value} onChange={(e) => onChange(e.target.value)}
          className={cn('border-transparent bg-transparent px-2 hover:border-input focus-visible:bg-card', group ? 'font-semibold' : 'italic')} />
        <div className="px-2"><RowMarks row={row} lang={lang} /></div>
      </div>
      {group && total != null && <span className="hidden shrink-0 pt-2 text-sm font-semibold tabular-nums sm:block lg:mr-1">{rupiah(total)}</span>}
      {menu}
    </DragRow>
  )
}
