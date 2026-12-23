import { useEffect, useState, useSyncExternalStore } from 'react'
import { createPortal } from 'react-dom'
import { fieldNote } from '@/lib/fieldError'

/** What is wrong with the red field, right under it. It follows the field and goes when the field is changed. */
export function FieldErrorNote() {
  const note = useSyncExternalStore(fieldNote.subscribe, fieldNote.get)
  const [at, setAt] = useState<{ left: number; top: number } | null>(null)
  useEffect(() => {
    if (!note) return
    let frame = 0
    const follow = () => {
      const r = note.el.getBoundingClientRect()
      const seen = note.el.isConnected && r.bottom > 0 && r.top < window.innerHeight
      const next = seen ? { left: Math.max(8, Math.min(r.left, window.innerWidth - 296)), top: r.bottom + 4 } : null
      setAt((a) => (a?.left === next?.left && a?.top === next?.top ? a : next))
      frame = requestAnimationFrame(follow)
    }
    follow()
    return () => cancelAnimationFrame(frame)
  }, [note])
  if (!note || !at) return null
  return createPortal(
    <p role="alert" style={at} className="pointer-events-none fixed z-[70] max-w-72 rounded bg-destructive px-2 py-1 text-xs text-destructive-foreground shadow-md">{note.message}</p>,
    document.body,
  )
}
