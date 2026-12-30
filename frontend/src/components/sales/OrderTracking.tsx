import type { CSSProperties } from 'react'
import { Check, TrendingUp, Truck, Warehouse, X, type LucideIcon } from 'lucide-react'
import type { SoDetail } from '@/features/salesOrders/api'
import { useReadDms } from '@/features/salesOrders/api'
import { deliveryOf, soSteps, type SoStep, type StepOwner } from '@/features/salesOrders/steps'
import { fmtDateTime } from '@/features/mrp/api'
import { cn } from '@/lib/utils'

/** Whose step it is: one colour each, for the circle, the name and the line. */
const OWNER: Record<StepOwner, { label: string; icon: LucideIcon; color: string; text: string }> = {
  SO: { label: 'Sales Order', icon: TrendingUp, color: '#f97316', text: 'text-orange-700 dark:text-orange-300' },
  INVENTORY: { label: 'Inventory', icon: Warehouse, color: '#ec4899', text: 'text-pink-700 dark:text-pink-300' },
  DMS: { label: 'DMS', icon: Truck, color: '#3b82f6', text: 'text-blue-700 dark:text-blue-300' },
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

/** The whole way of an order in one line: Sales Order → Inventory → DMS, every step with when and by whom. */
export function OrderTracking({ so }: { so: SoDetail }) {
  useReadDms(so)
  if (so.status === 'CANCELLED') return null
  const steps = soSteps(so)
  const groups = steps.reduce<{ owner: StepOwner; steps: SoStep[] }[]>((g, s) => {
    if (g.at(-1)?.owner === s.owner) g.at(-1)!.steps.push(s)
    else g.push({ owner: s.owner, steps: [s] })
    return g
  }, [])
  const trip = deliveryOf(so)
  const says = (owner: StepOwner) => owner !== 'DMS' ? null
    : so.dms && !so.dms.ok && so.status === 'CONFIRMED' ? <span className="font-normal text-red-700 dark:text-red-400">cannot be reached</span>
    : trip && <span className="font-normal text-muted-foreground" title={`Last update ${fmtDateTime(trip.at)}`}>{trip.number}</span>
  const name = (owner: StepOwner) => {
    const { icon: Icon, label, text } = OWNER[owner]
    return <div className={cn('flex flex-wrap items-center gap-x-1.5 text-xs font-semibold', text)}><Icon className="size-4 shrink-0" />{label}{says(owner)}</div>
  }
  return (
    <section aria-label="Order tracking" className="rounded-lg border bg-card">
      {/* wide: one line */}
      <div className="hidden overflow-x-auto px-3 pb-4 pt-3 md:block">
        <div className="flex">
          {groups.map((g, n) => (
            <div key={n} className="min-w-0" style={{ flex: `${g.steps.length} 1 0%`, minWidth: `${g.steps.length * 4.75}rem` }}>
              <div className="mb-3 px-1.5">{name(g.owner)}</div>
              <ol className="flex">
                {g.steps.map((s) => {
                  const i = steps.indexOf(s)
                  return (
                    <li key={s.key} className="relative flex min-w-0 flex-1 flex-col items-center px-1 text-center">
                      {i > 0 && <span aria-hidden className="absolute right-1/2 top-3.5 h-[3px] w-full -translate-y-1/2" style={line(steps[i - 1], s, 'right')} />}
                      <Dot step={s} />
                      <Words step={s} className="mt-1.5 w-full" />
                    </li>
                  )
                })}
              </ol>
            </div>
          ))}
        </div>
      </div>
      {/* phone: one under the other */}
      <div className="space-y-3 p-4 md:hidden">
        {groups.map((g, n) => (
          <div key={n}>
            <div className="mb-2">{name(g.owner)}</div>
            <ol>
              {g.steps.map((s, k) => (
                <li key={s.key} className="relative flex gap-3 pb-3 last:pb-0">
                  {k < g.steps.length - 1 && <span aria-hidden className="absolute bottom-0 left-[12.5px] top-7 w-[3px]" style={line(s, g.steps[k + 1], 'bottom')} />}
                  <Dot step={s} />
                  <Words step={s} className="flex-1 pt-1.5" />
                </li>
              ))}
            </ol>
          </div>
        ))}
      </div>
    </section>
  )
}
