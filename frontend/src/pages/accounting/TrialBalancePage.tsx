import { useState } from 'react'
import { Link } from 'react-router-dom'
import { useAuth } from '@/auth/AuthContext'
import { ACCOUNT_TYPES, monthStart, today, useLedger, useTrialBalance, type TrialRow } from '@/features/accounting/api'
import { apiErrorMessage } from '@/lib/api'
import { PageHeader } from '@/components/PageHeader'
import { FilterBar } from '@/components/FilterBar'
import { Input } from '@/components/ui/input'
import { Label } from '@/components/ui/label'
import { Modal } from '@/components/ui/modal'
import { AccountingGate, Money, NotStartedNote } from './common'

const fmtDate = (v: string) => new Date(v).toLocaleDateString('en-GB', { day: 'numeric', month: 'short', year: 'numeric' })

/** Per account: balance at the start of the period, its debit and credit, balance at the end. A click opens its ledger. */
export function TrialBalancePage() {
  const { hasPermission } = useAuth()
  const [from, setFrom] = useState(monthStart())
  const [to, setTo] = useState(today())
  const [ledger, setLedger] = useState<TrialRow | null>(null)
  const { data, isLoading, isError, error } = useTrialBalance(from, to)
  const balanced = data && Math.abs(data.debit - data.credit) < 0.005

  return (
    <AccountingGate>
      <div className="space-y-4">
        <PageHeader title="Trial Balance" />
        <NotStartedNote canSetup={hasPermission('accounting.setup')} />
        <FilterBar>
          <div className="flex items-center gap-2"><Label htmlFor="tb-from">From</Label><Input id="tb-from" type="date" className="w-40" value={from} max={to} onChange={(e) => setFrom(e.target.value)} /></div>
          <div className="flex items-center gap-2"><Label htmlFor="tb-to">To</Label><Input id="tb-to" type="date" className="w-40" value={to} min={from} onChange={(e) => setTo(e.target.value)} /></div>
          {data && <span className={`text-sm ${balanced ? 'text-emerald-700' : 'text-red-700'}`}>{balanced ? 'Debit = credit' : 'Debit ≠ credit'}</span>}
        </FilterBar>
        {isError && <p role="alert" className="rounded-md bg-destructive/10 px-3 py-2 text-sm text-destructive">{apiErrorMessage(error)}</p>}
        <div className="overflow-x-auto rounded-lg border bg-card">
          <table className="w-full min-w-[52rem] text-sm">
            <thead className="bg-muted/50 text-left text-xs text-muted-foreground"><tr>
              <th className="px-3 py-2">Account</th><th className="px-3 py-2">Type</th><th className="px-3 py-2 text-right">Opening</th><th className="px-3 py-2 text-right">Debit</th><th className="px-3 py-2 text-right">Credit</th><th className="px-3 py-2 text-right">Closing</th>
            </tr></thead>
            <tbody>
              {isLoading && <tr><td colSpan={6} className="py-6 text-center text-muted-foreground">Loading…</td></tr>}
              {data?.rows.map((r) => r.is_header
                ? <tr key={r.account_id} className="border-t bg-muted/30"><td colSpan={6} className="px-3 py-1.5 font-semibold">{r.code} {r.name}</td></tr>
                : (
                  <tr key={r.account_id} className="cursor-pointer border-t hover:bg-muted/40" onClick={() => setLedger(r)}>
                    <td className="px-3 py-1.5 pl-6"><span className="tabular-nums">{r.code}</span> {r.name}</td>
                    <td className="px-3 py-1.5 text-muted-foreground">{ACCOUNT_TYPES[r.type]}</td>
                    <td className="px-3 py-1.5 text-right"><Money value={r.opening} /></td>
                    <td className="px-3 py-1.5 text-right"><Money value={r.debit} /></td>
                    <td className="px-3 py-1.5 text-right"><Money value={r.credit} /></td>
                    <td className="px-3 py-1.5 text-right font-medium"><Money value={r.closing} /></td>
                  </tr>
                ))}
              {data && <tr className="border-t font-semibold"><td className="px-3 py-2" colSpan={3}>Total</td><td className="px-3 py-2 text-right"><Money value={data.debit} /></td><td className="px-3 py-2 text-right"><Money value={data.credit} /></td><td /></tr>}
            </tbody>
          </table>
        </div>
        <p className="text-xs text-muted-foreground">Balances are shown on the account's normal side: debit for assets, cost of sales and expenses; credit for liabilities, equity and income.</p>
      </div>
      {ledger && <LedgerModal row={ledger} from={from} to={to} onClose={() => setLedger(null)} />}
    </AccountingGate>
  )
}

function LedgerModal({ row, from, to, onClose }: { row: TrialRow; from: string; to: string; onClose: () => void }) {
  const { data, isLoading, isError, error } = useLedger(row.account_id, from, to)
  return (
    <Modal open onClose={onClose} title={`General ledger · ${row.code} ${row.name}`} page>
      <div className="space-y-3">
        <p className="text-sm text-muted-foreground">{fmtDate(from)} – {fmtDate(to)} · opening <Money value={data?.opening} /> · closing <Money value={data?.closing} className="font-semibold text-foreground" />
          {' · '}<Link className="text-primary underline" to={`/accounting/journals?account=${row.account_id}`}>journals of this account</Link></p>
        {isError && <p role="alert" className="text-sm text-destructive">{apiErrorMessage(error)}</p>}
        <div className="overflow-x-auto rounded-lg border bg-card">
          <table className="w-full min-w-[56rem] text-sm">
            <thead className="bg-muted/50 text-left text-xs text-muted-foreground"><tr>
              <th className="px-3 py-2">Date</th><th className="px-3 py-2">Journal</th><th className="px-3 py-2">Description</th><th className="px-3 py-2">Item · dimension</th><th className="px-3 py-2 text-right">Debit</th><th className="px-3 py-2 text-right">Credit</th><th className="px-3 py-2 text-right">Balance</th>
            </tr></thead>
            <tbody>
              {isLoading && <tr><td colSpan={7} className="py-6 text-center text-muted-foreground">Loading…</td></tr>}
              {data?.lines.map((l, i) => (
                <tr key={`${l.journal_id}-${i}`} className="border-t">
                  <td className="whitespace-nowrap px-3 py-1.5">{fmtDate(l.date)}</td>
                  <td className="whitespace-nowrap px-3 py-1.5"><Link className="text-primary underline" to={`/accounting/journals?journal=${l.journal_id}`}>{l.number}</Link></td>
                  <td className="px-3 py-1.5"><span className="line-clamp-1 max-w-[22rem]">{l.description ?? '-'}</span></td>
                  <td className="px-3 py-1.5 text-muted-foreground">{[l.item, l.dimension].filter(Boolean).join(' · ') || '-'}</td>
                  <td className="px-3 py-1.5 text-right">{l.debit ? <Money value={l.debit} /> : ''}</td>
                  <td className="px-3 py-1.5 text-right">{l.credit ? <Money value={l.credit} /> : ''}</td>
                  <td className="px-3 py-1.5 text-right font-medium"><Money value={l.balance} /></td>
                </tr>
              ))}
              {data && data.lines.length === 0 && <tr><td colSpan={7} className="py-6 text-center text-muted-foreground">No journal line in this period.</td></tr>}
            </tbody>
          </table>
        </div>
      </div>
    </Modal>
  )
}
