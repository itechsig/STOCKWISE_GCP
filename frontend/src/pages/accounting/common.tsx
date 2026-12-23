import { money } from '@/lib/money'
import type { ReactNode } from 'react'
import { Link } from 'react-router-dom'
import { AlertTriangle } from 'lucide-react'
import { useAccountingStatus } from '@/features/accounting/api'

/** Shown instead of a page while the accounting migration has not run on this server. */
export function AccountingGate({ children }: { children: ReactNode }) {
  const { data, isLoading } = useAccountingStatus()
  if (isLoading) return <p className="py-10 text-center text-sm text-muted-foreground">Loading…</p>
  if (data && !data.ready) {
    return (
      <div className="mx-auto max-w-xl rounded-lg border bg-card p-6 text-center">
        <AlertTriangle className="mx-auto size-8 text-amber-500" />
        <h2 className="mt-3 text-lg font-semibold">Accounting is not active yet</h2>
        <p className="mt-1 text-sm text-muted-foreground">The accounting migration has not been run on this server. Ask the administrator to run it.</p>
      </div>
    )
  }
  return <>{children}</>
}

/** A note under the header while valuation has not started: nothing is valued or journaled from stock yet. */
export function NotStartedNote({ canSetup }: { canSetup: boolean }) {
  const { data } = useAccountingStatus()
  if (!data?.ready || data.started_at) return null
  return (
    <p className="rounded-md border border-amber-200 bg-amber-50 px-3 py-2 text-sm text-amber-900">
      Stock valuation has not started: stock movements get no value and write no journal yet.
      {canSetup && <> Start it on <Link className="font-medium underline" to="/accounting/valuation">Inventory Valuation</Link>.</>}
    </p>
  )
}

export function Money({ value, className }: { value: number | null | undefined; className?: string }) {
  const n = value ?? 0
  return <span className={`tabular-nums ${n < 0 ? 'text-red-700' : ''} ${className ?? ''}`}>{money(n)}</span>
}
