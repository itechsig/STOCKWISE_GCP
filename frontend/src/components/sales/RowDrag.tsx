import { createContext, useContext, useState, type ReactNode } from 'react'
import { DndContext, DragOverlay, KeyboardSensor, PointerSensor, closestCenter, useSensor, useSensors, type DragEndEvent, type DragOverEvent } from '@dnd-kit/core'
import { SortableContext, sortableKeyboardCoordinates, useSortable } from '@dnd-kit/sortable'
import { GripVertical } from 'lucide-react'
import { cn } from '@/lib/utils'
import { dropAt, dropRow, movedWith, type SalesRow } from '@/lib/salesRows'

/** what is being dragged (a heading takes along what is in it), and the row it would be put before ('' = at the end) */
const Drag = createContext<{ moving: string[]; before: string | null; label: string; many: boolean }>({ moving: [], before: null, label: '', many: false })
const still = () => null

/** The rows of an SQ or SO, dragged by their handle as in Odoo: a line shows where the row lands. */
export function RowList<T extends SalesRow & { description: string }>({ rows, onRows, label, children }: {
  rows: T[]; onRows: (next: (rows: T[]) => T[]) => void; /** of the handle */ label: string; children: ReactNode
}) {
  const [drag, setDrag] = useState<{ key: string; over: string } | null>(null)
  const sensors = useSensors(
    useSensor(PointerSensor, { activationConstraint: { distance: 4 } }),
    useSensor(KeyboardSensor, { coordinateGetter: sortableKeyboardCoordinates }),
  )
  const moving = drag ? movedWith(rows, drag.key, drag.over) : []
  const to = drag ? dropAt(rows, drag.key, drag.over) : null
  const end = ({ active, over }: DragEndEvent) => {
    setDrag(null)
    if (over) onRows((rs) => dropRow(rs, String(active.id), String(over.id)))
  }
  return (
    <DndContext sensors={sensors} collisionDetection={closestCenter} onDragCancel={() => setDrag(null)} onDragEnd={end}
      onDragStart={({ active }) => setDrag({ key: String(active.id), over: String(active.id) })}
      onDragOver={({ active, over }: DragOverEvent) => setDrag({ key: String(active.id), over: String(over?.id ?? active.id) })}>
      <SortableContext items={rows.map((r) => r.key)} strategy={still}>
        <Drag.Provider value={{ moving: moving.map((r) => r.key), before: to === null ? null : rows[to]?.key ?? '', label, many: rows.length > 1 }}>
          <ul className="relative divide-y">
            {children}
            {to === rows.length && <li aria-hidden data-drop-line className="absolute inset-x-0 bottom-0 z-10 h-1 rounded bg-primary" />}
          </ul>
        </Drag.Provider>
      </SortableContext>
      <DragOverlay dropAnimation={null}>
        {drag && moving[0] && (
          <div className="inline-flex max-w-xs items-center gap-2 rounded-md border bg-card px-3 py-2 text-sm shadow-lg">
            <GripVertical className="size-4 shrink-0 text-muted-foreground" /><span className="truncate">{moving[0].description.trim() || '…'}</span>
            {moving.length > 1 && <span className="shrink-0 text-xs text-muted-foreground">+{moving.length - 1}</span>}
          </div>
        )}
      </DragOverlay>
    </DndContext>
  )
}

/** One row of the list, with its handle at the left. */
export function DragRow({ row, className, children }: { row: SalesRow; className?: string; children: ReactNode }) {
  const { moving, before, label, many } = useContext(Drag)
  const { attributes, listeners, setNodeRef, setActivatorNodeRef } = useSortable({ id: row.key })
  return (
    <li ref={setNodeRef} data-row={row.key} className={cn('relative', className, moving.includes(row.key) && 'opacity-40')}>
      {before === row.key && <span aria-hidden data-drop-line className="absolute inset-x-0 -top-0.5 z-10 h-1 rounded bg-primary" />}
      {many && (
        <button ref={setActivatorNodeRef} type="button" {...attributes} {...listeners} aria-label={label}
          className="absolute bottom-0 left-0 top-0 flex max-h-14 w-6 touch-none cursor-grab items-center justify-center text-muted-foreground/60 hover:text-foreground active:cursor-grabbing">
          <GripVertical className="size-4" />
        </button>
      )}
      {children}
    </li>
  )
}
