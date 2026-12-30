import type { CSSProperties } from 'react'
import { Check, X } from 'lucide-react'
import type { SoDetail } from '@/features/salesOrders/api'
import { useReadDms } from '@/features/salesOrders/api'
import { soSteps, type SoStep, type StepOwner } from '@/features/salesOrders/steps'
import { cn } from '@/lib/utils'

/** Whose step it is: the colour of its app in the launcher, for the circle, the name and the line. */
const OWNER: Record<StepOwner, { label: string; color: string; text: string }> = {
  SO: { label: 'Sales Order', color: '#f97316', text: 'text-orange-700 dark:text-orange-300' },
  INVENTORY: { label: 'Inventory', color: '#0d9488', text: 'text-teal-700 dark:text-teal-300' },
  PURCHASE: { label: 'Purchase', color: '#db2777', text: 'text-pink-700 dark:text-pink-300' },
  DMS: { label: 'DMS', color: '#3b82f6', text: 'text-blue-700 dark:text-blue-300' },
}

const when = (v: string | null) => (v ? new Date(v).toLocaleString('en-GB', { day: 'numeric', month: 'short', hour: '2-digit', minute: '2-digit' }) : null)
const reached = (s: SoStep) => s.state !== 'todo' && s.state !== 'skipped'
/** the line into a step: from the colour of the one before to its own, pale while it is not reached */
const line = (from: SoStep, to: SoStep, way: 'right' | 'bottom'): CSSProperties => ({
  background: `linear-gradient(to ${way}, ${OWNER[from.owner].color}, ${OWNER[to.owner].color})`, opacity: reached(to) ? 1 : 0.2,
})

function Dot({ step }: { step: SoStep }) {
  const { color } = OWNER[step.owner]
  const base = 'relative z-10 flex size-7 shrink-0 items-center justify-center rounded-full'
  if (step.state === 'rejected') return <span className={cn(base, 'bg-red-600 text-white')}><X className="size-4" /></span>
  if (step.state === 'done') return <span className={cn(base, 'text-white')} style={{ background: color }}><Check className="size-4" strokeWidth={3} /></span>
  if (step.state === 'current') return <span className={cn(base, 'border-[3px] bg-card')} style={{ borderColor: color, boxShadow: `0 0 0 4px ${color}33` }}><span className="size-2.5 rounded-full motion-safe:animate-pulse" style={{ background: color }} /></span>
  return <span className={cn(base, 'border-2 bg-card', step.state === 'skipped' && 'border-dashed')} style={{ borderColor: `${color}59` }} />
}

function Words({ step, className }: { step: SoStep; className?: string }) {
  const waits = !reached(step)
  return (
    <div className={cn('min-w-0 text-[11px] leading-tight text-muted-foreground', className)}>
      <div className={cn('text-xs font-medium', step.state === 'rejected' ? 'text-red-700 dark:text-red-400' : step.state === 'current' ? OWNER[step.owner].text : !waits && 'text-foreground')}>
        {step.label}<span className="sr-only"> ({OWNER[step.owner].label}, {step.state === 'todo' ? 'not yet' : step.state})</span>
      </div>
      {step.at && <div className="mt-0.5 whitespace-nowrap tabular-nums">{when(step.at)}</div>}
      {step.by && <div className="mt-0.5 break-words">{step.by}</div>}
      {step.note && <div className={cn('mt-0.5 break-words', step.state === 'rejected' && 'text-red-700 dark:text-red-400')}>{step.note}</div>}
    </div>
  )
}

/** The whole way of an order in one line, every step with when and by whom; the colour says whose it is. */
export function OrderTracking({ so }: { so: SoDetail }) {
  useReadDms(so)
  if (so.status === 'CANCELLED') return null
  const steps = soSteps(so)
  return (
    <section aria-label="Order tracking" className="rounded-lg border bg-card">
      {/* wide: one line */}
      <div className="hidden overflow-x-auto px-3 py-4 md:block">
        <ol className="flex" style={{ minWidth: `${steps.length * 4.75}rem` }}>
          {steps.map((s, i) => (
            <li key={s.key} title={OWNER[s.owner].label} className="relative flex min-w-0 flex-1 flex-col items-center px-1 text-center">
              {i > 0 && <span aria-hidden className="absolute right-1/2 top-3.5 h-[3px] w-full -translate-y-1/2" style={line(steps[i - 1], s, 'right')} />}
              <Dot step={s} />
              <Words step={s} className="mt-1.5 w-full" />
            </li>
          ))}
        </ol>
      </div>
      {/* phone: one under the other */}
      <ol className="p-4 md:hidden">
        {steps.map((s, i) => (
          <li key={s.key} className="relative flex gap-3 pb-3 last:pb-0">
            {i < steps.length - 1 && <span aria-hidden className="absolute bottom-0 left-[12.5px] top-7 w-[3px]" style={line(s, steps[i + 1], 'bottom')} />}
            <Dot step={s} />
            <Words step={s} className="flex-1 pt-1.5" />
          </li>
        ))}
      </ol>
    </section>
  )
}
