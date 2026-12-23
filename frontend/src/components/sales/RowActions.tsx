import type { ReactNode } from 'react'
import { CircleDashed, Copy, Eye, EyeOff, Heading, Layers, MoreVertical, Plus, StickyNote, Trash2 } from 'lucide-react'
import { cn } from '@/lib/utils'
import { rupiah } from '@/lib/money'
import { duplicateRow, groupItems, insertAfter, removeRow, toggleOptional, type RowFlags, type RowType, type SalesRow } from '@/lib/salesRows'
import { confirmDialog } from '@/components/ui/confirm'
import { DropdownMenu } from '@/components/ui/dropdown'
import { Input } from '@/components/ui/input'

type Lang = 'id' | 'en'
const TEXT = {
  id: { optional: 'Opsional', include: 'Masuk total', noPrice: 'Harga tidak dicetak', noDetail: 'Komposisi tidak dicetak', title: 'Judul subsection', note: 'Isi catatan',
    remove: 'Hapus', cancel: 'Batal', ask: (what: string) => `Hapus ${what}?`, group: (t: string, n: number) => `subsection "${t}"${n ? ` beserta ${n} item di dalamnya` : ''}`, aNote: 'catatan ini', row: (n: number | null) => `Aksi baris ${n ?? ''}`.trim() },
  en: { optional: 'Optional', include: 'In the total', noPrice: 'Prices not printed', noDetail: 'Composition not printed', title: 'Subsection title', note: 'Note',
    remove: 'Delete', cancel: 'Cancel', ask: (what: string) => `Delete ${what}?`, group: (t: string, n: number) => `subsection "${t}"${n ? ` and the ${n} items in it` : ''}`, aNote: 'this note', row: (n: number | null) => `Row actions ${n ?? ''}`.trim() },
}

/** The ⋮ menu of a row of an SQ or SO, as in Odoo. `blank` makes a new row; an untouched row is deleted without asking. */
export function RowMenu<T extends SalesRow>({ rows, row, no, name, onRows, blank, ready, lang = 'en' }: {
  rows: T[]; row: T; no: number | null; /** what it is, for the question before deleting; empty = nothing filled in yet */ name: string
  onRows: (next: (rows: T[]) => T[]) => void; blank: (type: RowType) => T
  /** false until migration 2026_12_23_140000 has run: only items can be added */ ready: boolean; lang?: Lang
}) {
  const t = TEXT[lang]
  const text = row.row === 'NOTE'
  const inside = row.row === 'GROUP' ? groupItems(rows, row.key) : []
  const optional = row.row === 'GROUP' ? inside.length > 0 && inside.every((r) => r.optional) : row.optional
  const add = (type: RowType) => onRows((rs) => insertAfter(rs, row.key, blank(type)))
  const flip = (k: 'hide_prices' | 'hide_composition') => onRows((rs) => rs.map((r) => (r.key === row.key ? { ...r, [k]: !r[k] } : r)))
  const remove = async () => {
    const what = row.row === 'GROUP' ? t.group(name, inside.length) : text ? t.aNote : name
    if ((name || inside.length) && !(await confirmDialog({ title: t.remove, message: t.ask(what), confirmLabel: t.remove, cancelLabel: t.cancel, danger: true }))) return
    onRows((rs) => removeRow(rs, row.key))
  }
  return (
    <DropdownMenu label="" icon={MoreVertical} chevron={false} variant="ghost" ariaLabel={t.row(no)} items={[
      { label: 'Add a Line', icon: Plus, onSelect: () => add('ITEM') },
      { label: 'Add a Subsection', icon: Heading, hidden: !ready, onSelect: () => add('GROUP') },
      { label: row.hide_prices ? 'Show Prices' : 'Hide Prices', icon: row.hide_prices ? Eye : EyeOff, hidden: !ready || text, onSelect: () => flip('hide_prices') },
      { label: row.hide_composition ? 'Show Composition' : 'Hide Composition', icon: Layers, hidden: !ready || text, onSelect: () => flip('hide_composition') },
      { label: optional ? 'Unset Optional' : 'Set Optional', icon: CircleDashed, hidden: !ready || text, disabled: row.row === 'GROUP' && inside.length === 0, onSelect: () => onRows((rs) => toggleOptional(rs, row.key)) },
      { label: 'Add a Note', icon: StickyNote, hidden: !ready, onSelect: () => add('NOTE') },
      { label: 'Duplicate', icon: Copy, hidden: !ready, onSelect: () => onRows((rs) => duplicateRow(rs, row.key, () => blank('ITEM').key)) },
      { label: 'Delete', icon: Trash2, danger: true, onSelect: () => void remove() },
    ]} />
  )
}

const chip = 'inline-flex items-center gap-1 rounded-full border px-2 py-0.5 text-[11px] text-muted-foreground'

/** What is switched on for a row: option, and what the customer's document leaves out. With `onSelect` an option can be taken in. */
export function RowMarks({ row, lang = 'en', onSelect }: { row: Partial<RowFlags>; lang?: Lang; onSelect?: (on: boolean) => void }) {
  const t = TEXT[lang]
  if (!row.optional && !row.hide_prices && !row.hide_composition) return null
  return (
    <div className="mt-1 flex flex-wrap items-center gap-1.5">
      {row.optional && (onSelect
        ? <label className={cn(chip, 'cursor-pointer', row.selected && 'border-primary/40 text-foreground')}><input type="checkbox" className="size-3 accent-primary" checked={!!row.selected} onChange={(e) => onSelect(e.target.checked)} />{t.optional} · {t.include}</label>
        : <span className={chip}><CircleDashed className="size-3" />{t.optional}{row.selected ? ` · ${t.include}` : ''}</span>)}
      {row.hide_prices && <span className={chip}><EyeOff className="size-3" />{t.noPrice}</span>}
      {row.hide_composition && <span className={chip}><Layers className="size-3" />{t.noDetail}</span>}
    </div>
  )
}

/** A subsection or a note in the form: its text, a subsection's total, and the menu. */
export function TextRow({ row, value, onChange, total, menu, lang = 'en' }: { row: SalesRow; value: string; onChange: (v: string) => void; total: number | null; menu: ReactNode; lang?: Lang }) {
  const t = TEXT[lang]
  const group = row.row === 'GROUP'
  return (
    <li data-row={row.key} className={cn('flex items-start gap-2 py-2 pl-4 pr-2 lg:pr-4', group ? 'bg-muted/50' : 'lg:pl-12')}>
      <div className="min-w-0 flex-1">
        <Input autoFocus={!value} aria-label={group ? t.title : t.note} placeholder={group ? t.title : t.note} maxLength={400} value={value} onChange={(e) => onChange(e.target.value)}
          className={cn('border-transparent bg-transparent px-2 hover:border-input focus-visible:bg-card', group ? 'font-semibold' : 'italic')} />
        <div className="px-2"><RowMarks row={row} lang={lang} /></div>
      </div>
      {group && total != null && <span className="hidden shrink-0 pt-2 text-sm font-semibold tabular-nums sm:block lg:mr-1">{rupiah(total)}</span>}
      {menu}
    </li>
  )
}
