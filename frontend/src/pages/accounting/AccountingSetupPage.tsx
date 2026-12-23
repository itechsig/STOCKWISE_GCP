import { useEffect, useMemo, useState } from 'react'
import { useAuth } from '@/auth/AuthContext'
import { postableOptions, useAccounts, useSaveSettings, useSettings, type CategorySetting } from '@/features/accounting/api'
import { apiErrorMessage } from '@/lib/api'
import { matchesWords } from '@/lib/search'
import { PageHeader } from '@/components/PageHeader'
import { Button } from '@/components/ui/button'
import { Input } from '@/components/ui/input'
import { SearchSelect } from '@/components/ui/search-select'
import { AccountingGate, NotStartedNote } from './common'

type CatAccounts = Pick<CategorySetting, 'inventory_account_id' | 'expense_account_id' | 'cogs_account_id'>
const CAT_FIELDS: { key: keyof CatAccounts; label: string }[] = [
  { key: 'inventory_account_id', label: 'Inventory' },
  { key: 'expense_account_id', label: 'Usage expense' },
  { key: 'cogs_account_id', label: 'Cost of sales' },
]

/**
 * Which accounts the stock movements book to: one account per role, and per item category its own inventory,
 * usage expense and cost of sales accounts (empty: the parent category's, then the role's).
 */
export function AccountingSetupPage() {
  const { hasPermission } = useAuth()
  const canEdit = hasPermission('accounting.setup')
  const { data, isLoading, isError, error } = useSettings()
  const accounts = useAccounts()
  const save = useSaveSettings()
  const [roles, setRoles] = useState<Record<string, number | null>>({})
  const [cats, setCats] = useState<Record<number, CatAccounts>>({})
  const [search, setSearch] = useState('')
  const options = useMemo(() => [{ value: '', label: '— default —' }, ...postableOptions(accounts.data)], [accounts.data])
  const roleOptions = useMemo(() => [{ value: '', label: '— none —' }, ...postableOptions(accounts.data)], [accounts.data])

  useEffect(() => {
    if (!data) return
    setRoles(Object.fromEntries(data.roles.map((r) => [r.role, r.account_id])))
    setCats(Object.fromEntries(data.categories.map((c) => [c.id, { inventory_account_id: c.inventory_account_id, expense_account_id: c.expense_account_id, cogs_account_id: c.cogs_account_id }])))
  }, [data])

  const changedCats = (data?.categories ?? []).filter((c) => CAT_FIELDS.some((f) => (cats[c.id]?.[f.key] ?? null) !== c[f.key]))
  const changedRoles = (data?.roles ?? []).some((r) => (roles[r.role] ?? null) !== r.account_id)
  const dirty = changedRoles || changedCats.length > 0
  const shown = (data?.categories ?? []).filter((c) => !search || matchesWords(`${c.path ?? ''} ${c.name}`, search))

  const submit = () => save.mutate({
    roles: changedRoles ? roles : undefined,
    categories: changedCats.map((c) => ({ category_id: c.id, ...cats[c.id] })),
  })

  return (
    <AccountingGate>
      <div className="space-y-4">
        <PageHeader title="Automatic Accounts" actions={canEdit && <Button size="sm" disabled={!dirty || save.isPending} onClick={submit}>Save changes</Button>} />
        <NotStartedNote canSetup={canEdit} />
        {(isError || save.isError) && <p role="alert" className="rounded-md bg-destructive/10 px-3 py-2 text-sm text-destructive">{apiErrorMessage(error ?? save.error)}</p>}

        <section className="rounded-lg border bg-card">
          <h2 className="border-b px-4 py-3 text-sm font-semibold">Accounts by role</h2>
          {isLoading && <p className="p-4 text-sm text-muted-foreground">Loading…</p>}
          <div className="divide-y">
            {data?.roles.map((r) => (
              <div key={r.role} className="grid gap-2 px-4 py-3 sm:grid-cols-[minmax(0,1fr)_minmax(0,22rem)] sm:items-center">
                <div><p className="text-sm font-medium">{r.label}</p><p className="text-xs text-muted-foreground">{r.hint}</p></div>
                <SearchSelect aria-label={r.label} disabled={!canEdit} value={roles[r.role] ? String(roles[r.role]) : ''} options={roleOptions}
                  onChange={(v) => setRoles((x) => ({ ...x, [r.role]: v ? Number(v) : null }))} />
              </div>
            ))}
          </div>
        </section>

        <section className="rounded-lg border bg-card">
          <div className="flex flex-wrap items-center justify-between gap-2 border-b px-4 py-3">
            <h2 className="text-sm font-semibold">Accounts by item category</h2>
            <Input className="w-full sm:max-w-xs" placeholder="Search category…" value={search} onChange={(e) => setSearch(e.target.value)} />
          </div>
          <p className="px-4 pt-3 text-xs text-muted-foreground">Empty takes the parent category's account, then the role's account above.</p>
          <div className="overflow-x-auto">
            <table className="w-full min-w-[48rem] text-sm">
              <thead className="text-left text-xs text-muted-foreground"><tr><th className="px-4 py-2">Category</th>{CAT_FIELDS.map((f) => <th key={f.key} className="px-2 py-2">{f.label}</th>)}</tr></thead>
              <tbody>
                {shown.map((c) => (
                  <tr key={c.id} className="border-t">
                    <td className="px-4 py-2"><span style={{ paddingLeft: `${Math.max(0, c.level - 1) * 1}rem` }} className={c.is_active ? '' : 'text-muted-foreground'}>{c.name}</span></td>
                    {CAT_FIELDS.map((f) => (
                      <td key={f.key} className="w-64 px-2 py-1.5">
                        <SearchSelect aria-label={`${c.name} ${f.label}`} disabled={!canEdit} value={cats[c.id]?.[f.key] ? String(cats[c.id][f.key]) : ''} options={options}
                          onChange={(v) => setCats((x) => ({ ...x, [c.id]: { ...x[c.id], [f.key]: v ? Number(v) : null } }))} />
                      </td>
                    ))}
                  </tr>
                ))}
                {data && shown.length === 0 && <tr><td colSpan={4} className="py-6 text-center text-muted-foreground">No category.</td></tr>}
              </tbody>
            </table>
          </div>
        </section>
      </div>
    </AccountingGate>
  )
}
