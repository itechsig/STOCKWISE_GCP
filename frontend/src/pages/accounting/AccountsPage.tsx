import { useMemo, useState } from 'react'
import { Pencil, Plus, Trash2 } from 'lucide-react'
import { useAuth } from '@/auth/AuthContext'
import { ACCOUNT_TYPES, useAccounts, useDeleteAccount, useSaveAccount, type Account, type AccountBody, type AccountType } from '@/features/accounting/api'
import { apiErrorMessage } from '@/lib/api'
import { matchesWords } from '@/lib/search'
import { PageHeader } from '@/components/PageHeader'
import { FilterBar } from '@/components/FilterBar'
import { Badge } from '@/components/ui/badge'
import { Button } from '@/components/ui/button'
import { Input } from '@/components/ui/input'
import { Label } from '@/components/ui/label'
import { Modal } from '@/components/ui/modal'
import { Select } from '@/components/ui/select'
import { confirmDialog } from '@/components/ui/confirm'
import { AccountingGate } from './common'

const EMPTY: AccountBody = { code: '', name: '', type: 'ASSET', parent_id: null, is_header: false, is_active: true, description: null }

/** The chart of accounts as a tree: headers group the accounts that take journal lines. */
export function AccountsPage() {
  const { hasPermission } = useAuth()
  const canEdit = hasPermission('accounting.setup')
  const { data, isLoading, isError, error } = useAccounts()
  const remove = useDeleteAccount()
  const [search, setSearch] = useState('')
  const [type, setType] = useState('')
  const [editing, setEditing] = useState<{ id?: number; body: AccountBody } | null>(null)

  const depth = useMemo(() => {
    const byId = new Map((data ?? []).map((a) => [a.id, a]))
    const d = new Map<number, number>()
    for (const a of data ?? []) {
      let n = 0; let p = a.parent_id; const seen = new Set<number>()
      while (p && byId.has(p) && !seen.has(p)) { seen.add(p); n++; p = byId.get(p)!.parent_id }
      d.set(a.id, n)
    }
    return d
  }, [data])
  const rows = (data ?? []).filter((a) => (!type || a.type === type) && (!search || matchesWords(`${a.code} ${a.name}`, search)))
  const headers = (data ?? []).filter((a) => a.is_header)

  const del = async (a: Account) => {
    if (await confirmDialog({ message: `Hapus akun ${a.code} ${a.name}?`, danger: true })) remove.mutate(a.id)
  }

  return (
    <AccountingGate>
      <div className="space-y-4">
        <PageHeader title="Chart of Accounts" actions={canEdit && <Button size="sm" onClick={() => setEditing({ body: { ...EMPTY } })}><Plus className="size-4" /> New Account</Button>} />
        <FilterBar>
          <Input className="w-full sm:max-w-sm" placeholder="Search code or name…" value={search} onChange={(e) => setSearch(e.target.value)} />
          <div className="w-full sm:w-48"><Select aria-label="Type" value={type} onChange={(e) => setType(e.target.value)}>
            <option value="">All types</option>
            {Object.entries(ACCOUNT_TYPES).map(([k, v]) => <option key={k} value={k}>{v}</option>)}
          </Select></div>
        </FilterBar>
        {isError && <p role="alert" className="rounded-md bg-destructive/10 px-3 py-2 text-sm text-destructive">{apiErrorMessage(error)}</p>}
        {remove.isError && <p role="alert" className="rounded-md bg-destructive/10 px-3 py-2 text-sm text-destructive">{apiErrorMessage(remove.error)}</p>}

        <div className="overflow-x-auto rounded-lg border bg-card">
          <table className="w-full text-sm">
            <thead className="bg-muted/50 text-left text-xs text-muted-foreground">
              <tr><th className="px-3 py-2">Code</th><th className="px-3 py-2">Name</th><th className="px-3 py-2">Type</th><th className="px-3 py-2 text-right">Journal lines</th><th className="px-3 py-2" /></tr>
            </thead>
            <tbody>
              {isLoading && <tr><td colSpan={5} className="py-6 text-center text-muted-foreground">Loading…</td></tr>}
              {rows.map((a) => (
                <tr key={a.id} className={`border-t ${a.is_header ? 'bg-muted/30 font-semibold' : ''} ${a.is_active ? '' : 'text-muted-foreground'}`}>
                  <td className="whitespace-nowrap px-3 py-2 tabular-nums">{a.code}</td>
                  <td className="px-3 py-2"><span style={{ paddingLeft: `${(search || type ? 0 : depth.get(a.id) ?? 0) * 1.25}rem` }}>{a.name}</span>
                    {!a.is_active && <Badge variant="neutral" className="ml-2">Inactive</Badge>}
                    {a.description && <span className="block text-xs font-normal text-muted-foreground" style={{ paddingLeft: `${(search || type ? 0 : depth.get(a.id) ?? 0) * 1.25}rem` }}>{a.description}</span>}
                  </td>
                  <td className="whitespace-nowrap px-3 py-2">{ACCOUNT_TYPES[a.type]}{a.is_header && <span className="text-xs font-normal text-muted-foreground"> · group</span>}</td>
                  <td className="px-3 py-2 text-right tabular-nums">{a.is_header ? '' : a.lines ?? 0}</td>
                  <td className="whitespace-nowrap px-3 py-2 text-right">
                    {canEdit && <>
                      <Button size="icon" variant="ghost" aria-label={`Edit ${a.code}`} onClick={() => setEditing({ id: a.id, body: { code: a.code, name: a.name, type: a.type, parent_id: a.parent_id, is_header: a.is_header, is_active: a.is_active, description: a.description } })}><Pencil className="size-4" /></Button>
                      {!a.lines && <Button size="icon" variant="ghost" aria-label={`Delete ${a.code}`} onClick={() => void del(a)}><Trash2 className="size-4" /></Button>}
                    </>}
                  </td>
                </tr>
              ))}
              {!isLoading && rows.length === 0 && <tr><td colSpan={5} className="py-6 text-center text-muted-foreground">No account.</td></tr>}
            </tbody>
          </table>
        </div>
        <p className="text-xs text-muted-foreground">The starting chart is a proposal; the final chart comes from the company's accountant.</p>
      </div>
      {editing && <AccountForm key={editing.id ?? 'new'} id={editing.id} initial={editing.body} headers={headers} onClose={() => setEditing(null)} />}
    </AccountingGate>
  )
}

function AccountForm({ id, initial, headers, onClose }: { id?: number; initial: AccountBody; headers: Account[]; onClose: () => void }) {
  const [b, setB] = useState(initial)
  const save = useSaveAccount()
  const set = <K extends keyof AccountBody>(k: K, v: AccountBody[K]) => setB((x) => ({ ...x, [k]: v }))
  const parentOf = (pid: string) => {
    const p = headers.find((h) => String(h.id) === pid)
    setB((x) => ({ ...x, parent_id: p ? p.id : null, type: p ? p.type : x.type }))
  }
  const submit = () => save.mutate({ id, body: b }, { onSuccess: onClose })

  return (
    <Modal open onClose={onClose} title={id ? `Edit account ${initial.code}` : 'New account'}
      footer={<><Button variant="outline" size="sm" onClick={onClose}>Cancel</Button><Button size="sm" disabled={save.isPending || !b.code.trim() || !b.name.trim()} onClick={submit}>Save</Button></>}>
      <form className="grid gap-3 sm:grid-cols-2" onSubmit={(e) => { e.preventDefault(); submit() }}>
        <div className="space-y-1.5"><Label htmlFor="acc-code">Code *</Label><Input id="acc-code" value={b.code} onChange={(e) => set('code', e.target.value)} /></div>
        <div className="space-y-1.5"><Label htmlFor="acc-type">Type *</Label><Select id="acc-type" value={b.type} onChange={(e) => set('type', e.target.value as AccountType)}>
          {Object.entries(ACCOUNT_TYPES).map(([k, v]) => <option key={k} value={k}>{v}</option>)}
        </Select></div>
        <div className="space-y-1.5 sm:col-span-2"><Label htmlFor="acc-name">Name *</Label><Input id="acc-name" value={b.name} onChange={(e) => set('name', e.target.value)} /></div>
        <div className="space-y-1.5 sm:col-span-2"><Label htmlFor="acc-parent">Group</Label><Select id="acc-parent" value={b.parent_id ? String(b.parent_id) : ''} onChange={(e) => parentOf(e.target.value)}>
          <option value="">— none (top level) —</option>
          {headers.filter((h) => h.id !== id).map((h) => <option key={h.id} value={h.id}>{h.code} {h.name}</option>)}
        </Select></div>
        <div className="space-y-1.5 sm:col-span-2"><Label htmlFor="acc-desc">Description</Label><Input id="acc-desc" value={b.description ?? ''} onChange={(e) => set('description', e.target.value || null)} /></div>
        <label className="flex items-center gap-2 text-sm"><input type="checkbox" checked={b.is_header} onChange={(e) => set('is_header', e.target.checked)} /> Group account (takes no journal line)</label>
        <label className="flex items-center gap-2 text-sm"><input type="checkbox" checked={b.is_active} onChange={(e) => set('is_active', e.target.checked)} /> Active</label>
        {save.isError && <p role="alert" className="text-sm text-destructive sm:col-span-2">{apiErrorMessage(save.error)}</p>}
      </form>
    </Modal>
  )
}
