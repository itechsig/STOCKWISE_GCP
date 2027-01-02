import { useState } from 'react'
import { Button } from '@/components/ui/button'
import { Modal } from '@/components/ui/modal'
import { cn } from '@/lib/utils'

/** An item received into another warehouse than the Product Master keeps it in. */
export interface OtherWarehouse { key: number; item: string; home: number; chosen: number }

/** Asks, item by item, where the goods go: nothing is picked beforehand, so nobody confirms it by habit. */
export function StoreWhere({ items, codeOf, onClose, onDone }: { items: OtherWarehouse[]; codeOf: (id: number) => string; onClose: () => void; onDone: (picked: Record<number, number>) => void }) {
  const [picked, setPicked] = useState<Record<number, number>>({})
  const option = (on: boolean, code: string, hint: string, pick: () => void, label: string) => (
    <button type="button" role="radio" aria-checked={on} aria-label={label} onClick={pick}
      className={cn('min-w-0 flex-1 rounded-md border px-3 py-2 text-left text-sm', on ? 'border-primary bg-primary/10' : 'hover:bg-muted')}>
      <span className="block truncate font-medium">{code}</span><span className="block text-xs text-muted-foreground">{hint}</span>
    </button>
  )
  return (
    <Modal open onClose={onClose} title="Store in which warehouse?" description="The item is kept in another warehouse than the one picked on this Receipt." className="max-w-lg"
      footer={<><Button variant="outline" size="sm" onClick={onClose}>Cancel</Button><Button size="sm" disabled={items.some((i) => !picked[i.key])} onClick={() => onDone(picked)}>Save Receipt</Button></>}>
      <ul className="space-y-4">
        {items.map((i) => (
          <li key={i.key} className="space-y-1.5">
            <p className="text-sm">{i.item}</p>
            <div role="radiogroup" aria-label={i.item} className="flex gap-2">
              {option(picked[i.key] === i.home, codeOf(i.home), 'Where the item is kept', () => setPicked((p) => ({ ...p, [i.key]: i.home })), `${i.item}: ${codeOf(i.home)}`)}
              {option(picked[i.key] === i.chosen, codeOf(i.chosen), 'Picked on this Receipt', () => setPicked((p) => ({ ...p, [i.key]: i.chosen })), `${i.item}: ${codeOf(i.chosen)}`)}
            </div>
          </li>
        ))}
      </ul>
    </Modal>
  )
}
