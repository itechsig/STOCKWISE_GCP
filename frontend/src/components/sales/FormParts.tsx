import type { ReactNode } from 'react'
import { cn } from '@/lib/utils'
import { Label } from '@/components/ui/label'

/** A titled card of a sales form. Its body may overflow: the pickers inside open over what is below. */
export function FormSection({ title, hint, children, className, flush }: { title: string; hint?: ReactNode; children: ReactNode; className?: string; /** the body has no padding or grid of its own (the item list) */ flush?: boolean }) {
  return (
    <section className={cn('min-w-0 rounded-lg border bg-card', className)}>
      <div className="flex flex-wrap items-center justify-between gap-x-3 gap-y-0.5 border-b px-4 py-2.5">
        <h2 className="text-sm font-semibold">{title}</h2>
        {hint && <span className="text-xs text-muted-foreground">{hint}</span>}
      </div>
      {flush ? children : <div className="grid gap-x-4 gap-y-3 p-4 sm:grid-cols-2">{children}</div>}
    </section>
  )
}

/** A label over its field; `wide` takes the whole row of the section. */
export function Field({ label, htmlFor, wide, children }: { label: ReactNode; htmlFor?: string; wide?: boolean; children: ReactNode }) {
  return <div className={cn('min-w-0 space-y-1.5', wide && 'sm:col-span-2')}><Label htmlFor={htmlFor}>{label}</Label>{children}</div>
}

/** One cell of an item line: on a phone, where the column headers are gone, it carries its own label. */
export function Cell({ label, className, children }: { label: string; className?: string; children: ReactNode }) {
  return <div className={cn('min-w-0', className)}><span className="mb-1 block text-xs text-muted-foreground lg:hidden">{label}</span>{children}</div>
}

/** The bar at the bottom of the form (it stays in view, except on a phone): the total (or what is wrong) and the buttons. */
export function ActionBar({ error, summary, children }: { error?: string | null; summary: ReactNode; children: ReactNode }) {
  return (
    <div className="z-10 flex flex-col gap-3 rounded-lg border bg-card px-4 py-3 shadow-sm sm:sticky sm:bottom-0 sm:flex-row sm:items-center sm:justify-between">
      <div className="min-w-0 text-sm">{error ? <p role="alert" className="text-destructive">{error}</p> : summary}</div>
      <div className="flex shrink-0 flex-wrap gap-2 [&>button]:flex-1 sm:[&>button]:flex-none">{children}</div>
    </div>
  )
}
