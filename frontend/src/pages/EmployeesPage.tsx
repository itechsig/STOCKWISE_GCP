import { useEffect, useState } from 'react'
import { Download, FileUp, Pencil, Plus, UserRound } from 'lucide-react'
import { useAuth } from '@/auth/AuthContext'
import { useAddDepartment, useEmployeeDepartments, useEmployees, useEmployeeUsers, useSaveEmployee, exportEmployees, type Employee } from '@/features/employees/api'
import { apiErrorMessage } from '@/lib/api'
import { invalidTo, toast } from '@/lib/notify'
import { PageHeader } from '@/components/PageHeader'
import { DataTable, type Column } from '@/components/DataTable'
import { EmployeeImport } from '@/components/EmployeeImport'
import { RowCards } from '@/components/RowCards'
import { FilterBar } from '@/components/FilterBar'
import { ColumnMenu, useHiddenColumns, visibleColumns } from '@/components/ColumnVisibility'
import { Modal } from '@/components/ui/modal'
import { Badge } from '@/components/ui/badge'
import { Button } from '@/components/ui/button'
import { Input } from '@/components/ui/input'
import { Label } from '@/components/ui/label'
import { Select } from '@/components/ui/select'

type Draft = { id?: number; name: string; position: string; education: string; phone_wa: string; phone_office: string; department_id: string; user_id: string; is_active: boolean }
const EMPTY: Draft = { name: '', position: '', education: '', phone_wa: '', phone_office: '', department_id: '', user_id: '', is_active: true }

/** Add / edit one worker. */
function EmployeeForm({ open, employee, onClose }: { open: boolean; employee: Employee | null; onClose: () => void }) {
  const save = useSaveEmployee()
  const { data: departments } = useEmployeeDepartments()
  const { data: users } = useEmployeeUsers(open)
  const [d, setD] = useState<Draft>(EMPTY)
  const [err, setErr] = useState<string | null>(null)
  useEffect(() => {
    if (!open) return
    setErr(null)
    setD(employee ? {
      id: employee.id, name: employee.name, position: employee.position ?? '', education: employee.education ?? '', phone_wa: employee.phone_wa ?? '', phone_office: employee.phone_office ?? '',
      department_id: employee.department_id ? String(employee.department_id) : '', user_id: employee.user_id ? String(employee.user_id) : '', is_active: employee.is_active,
    } : EMPTY)
  }, [open, employee])
  const set = (k: keyof Draft) => (e: React.ChangeEvent<HTMLInputElement | HTMLSelectElement>) => setD((x) => ({ ...x, [k]: e.target.value }))
  // a divisi not in the list yet: added here, then picked for this worker
  const addDept = useAddDepartment()
  const [addingDiv, setAddingDiv] = useState(false)
  const [newDiv, setNewDiv] = useState('')
  useEffect(() => { if (open) setAddingDiv(false) }, [open])
  const saveDiv = () => {
    setErr(null)
    if (!newDiv.trim()) return invalidTo(setErr, 'Fill in the new division name.', 'e-div')
    addDept.mutate(newDiv.trim(), {
      onSuccess: (dep) => { setD((x) => ({ ...x, department_id: String(dep.id) })); setAddingDiv(false); toast.success(`Division ${dep.name} selected.`) },
      onError: (e) => setErr(apiErrorMessage(e)),
    })
  }

  const submit = () => {
    setErr(null)
    if (!d.name.trim()) return invalidTo(setErr, 'The employee name is required.', 'e-name')
    save.mutate({
      id: d.id, name: d.name.trim(), position: d.position.trim() || null, education: d.education.trim() || null, phone_wa: d.phone_wa.trim() || null, phone_office: d.phone_office.trim() || null,
      department_id: d.department_id ? Number(d.department_id) : null, user_id: d.user_id ? Number(d.user_id) : null,
      ...(d.id ? { is_active: d.is_active } : {}),
    }, {
      onSuccess: () => { toast.success(d.id ? 'Employee data updated.' : 'Employee added.'); onClose() },
      onError: (e) => setErr(apiErrorMessage(e)),
    })
  }

  return (
    <Modal form open={open} onClose={onClose} title={employee ? `Edit ${employee.name}` : 'Add Employee'} className="max-w-lg"
      footer={<>
        <Button variant="outline" size="sm" onClick={onClose}>Cancel</Button>
        <Button size="sm" onClick={submit} disabled={save.isPending}>{save.isPending ? 'Saving…' : 'Save'}</Button>
      </>}>
      <div className="space-y-3">
        <div className="space-y-1.5"><Label htmlFor="e-name">Name *</Label><Input id="e-name" value={d.name} maxLength={150} onChange={set('name')} placeholder="Full name" /></div>
        <div className="grid grid-cols-2 gap-3">
          <div className="space-y-1.5"><Label htmlFor="e-pos">Position</Label><Input id="e-pos" value={d.position} maxLength={100} onChange={set('position')} placeholder="e.g. Driver" /></div>
          <div className="space-y-1.5"><Label htmlFor="e-edu">Education</Label><Input id="e-edu" value={d.education} maxLength={100} onChange={set('education')} placeholder="e.g. S1 MANAJEMEN" /></div>
        </div>
        <div className="grid grid-cols-2 gap-3">
          <div className="space-y-1.5"><Label htmlFor="e-phone-wa">Phone / WA</Label><Input id="e-phone-wa" value={d.phone_wa} maxLength={40} onChange={set('phone_wa')} placeholder="0812-…" /></div>
          <div className="space-y-1.5"><Label htmlFor="e-phone-office">Office phone</Label><Input id="e-phone-office" value={d.phone_office} maxLength={40} onChange={set('phone_office')} placeholder="031-…" /></div>
        </div>
        <div className="space-y-1.5">
          <div className="flex items-center justify-between">
            <Label htmlFor="e-div">Division</Label>
            {!addingDiv && <button type="button" className="text-xs font-medium text-primary hover:underline" onClick={() => { setAddingDiv(true); setNewDiv('') }}>+ New division</button>}
          </div>
          {addingDiv ? (
            <div className="flex gap-2">
              <Input id="e-div" autoFocus value={newDiv} maxLength={100} onChange={(e) => setNewDiv(e.target.value)} placeholder="e.g. DIRECTOR"
                onKeyDown={(e) => { if (e.key === 'Enter') { e.preventDefault(); saveDiv() } if (e.key === 'Escape') { e.stopPropagation(); setAddingDiv(false) } }} />
              <Button type="button" size="sm" className="h-9" onClick={saveDiv} disabled={addDept.isPending}>{addDept.isPending ? 'Saving…' : 'Add'}</Button>
              <Button type="button" size="sm" variant="ghost" className="h-9" onClick={() => setAddingDiv(false)}>Cancel</Button>
            </div>
          ) : (
            <Select id="e-div" value={d.department_id} onChange={set('department_id')}>
              <option value="">— select —</option>
              {(departments ?? []).map((x) => <option key={x.id} value={x.id}>{x.name}</option>)}
            </Select>
          )}
        </div>
        <div className="space-y-1.5"><Label htmlFor="e-user">STOCKWISE account</Label>
          <Select id="e-user" value={d.user_id} onChange={set('user_id')}>
            <option value="">No account</option>
            {(users ?? []).map((u) => <option key={u.id} value={u.id}>{u.name} ({u.username})</option>)}
          </Select>
        </div>
        {employee && (
          <label className="flex items-center gap-2 text-sm">
            <input type="checkbox" className="size-4 accent-primary" checked={d.is_active} onChange={(e) => setD((x) => ({ ...x, is_active: e.target.checked }))} /> Active (still working)
          </label>
        )}
        {err && <p className="text-sm text-destructive">{err}</p>}
      </div>
    </Modal>
  )
}

/** Master Data · Data Pekerja: the people of the company. */
export function EmployeesPage() {
  const { hasPermission } = useAuth()
  const canManage = hasPermission('master.employee.manage')
  const [typed, setTyped] = useState('')
  const [search, setSearch] = useState('')
  const [division, setDivision] = useState('')
  const [status, setStatus] = useState('')
  const [editing, setEditing] = useState<Employee | null>(null)
  const [formOpen, setFormOpen] = useState(false)
  const [importing, setImporting] = useState(false)
  const [exporting, setExporting] = useState(false)
  useEffect(() => { const t = setTimeout(() => setSearch(typed), 300); return () => clearTimeout(t) }, [typed])
  const { data: departments } = useEmployeeDepartments()
  const filter = { search: search || undefined, department_id: division || undefined, is_active: status || undefined }
  const { data, isLoading } = useEmployees(filter)
  const rows = data ?? []
  const emptyText = search || division || status ? 'No employees for this filter.' : 'No employee data yet.'

  const columns: Column<Employee>[] = [
    { key: 'name', header: 'Name', cell: (e) => <span className="font-medium">{e.name}</span>, className: 'min-w-[14rem]' },
    { key: 'department', header: 'Division', cell: (e) => <span className="whitespace-nowrap">{e.department ?? ''}</span> },
    { key: 'education', header: 'Education', cell: (e) => e.education ?? '' },
    { key: 'position', header: 'Position', cell: (e) => e.position ?? '' },
    { key: 'phone_wa', header: 'Phone / WA', cell: (e) => <span className="whitespace-nowrap">{e.phone_wa ?? ''}</span> },
    { key: 'phone_office', header: 'Office phone', cell: (e) => <span className="whitespace-nowrap">{e.phone_office ?? ''}</span> },
    { key: 'user', header: 'Account', cell: (e) => (e.user ? <span className="whitespace-nowrap">{e.user.name} <span className="text-[13px] text-muted-foreground">({e.user.username})</span></span> : '') },
    { key: 'status', header: 'Status', cell: (e) => (e.is_active ? <Badge variant="success">Active</Badge> : <Badge variant="neutral">Inactive</Badge>) },
    ...(canManage ? [{
      key: 'aksi', header: <span className="sr-only">Actions</span>, className: 'text-right',
      cell: (e: Employee) => <Button size="sm" variant="ghost" className="h-8" onClick={() => { setEditing(e); setFormOpen(true) }}><Pencil className="size-3.5" /> Edit</Button>,
    }] : []),
  ]
  const [hiddenCols, toggleCol] = useHiddenColumns('stockwise:employee-hidden-columns')

  return (
    <div className="space-y-4">
      <PageHeader title="Employees" icon={<UserRound className="size-5" />}
        actions={<>
          <Button size="sm" variant="outline" disabled={exporting || rows.length === 0} onClick={() => { setExporting(true); exportEmployees(filter).catch((e) => toast.fromError(e, apiErrorMessage(e))).finally(() => setExporting(false)) }}><Download className="size-4" /> Export</Button>
          {canManage && <Button size="sm" variant="outline" onClick={() => setImporting(true)}><FileUp className="size-4" /> Import</Button>}
          {canManage && <Button size="sm" onClick={() => { setEditing(null); setFormOpen(true) }}><Plus className="size-4" /> Add</Button>}
        </>} />

      <FilterBar end={<>
        <span className="text-xs text-muted-foreground">{rows.length.toLocaleString('id-ID')} employees</span>
        <span className="max-md:hidden"><ColumnMenu columns={columns} hiddenCols={hiddenCols} onToggle={toggleCol} alwaysVisible={['name', 'aksi']} hint="Select the columns shown in the table." /></span>
      </>}>
        <Input className="w-full sm:max-w-sm" placeholder="Search name, division, phone…" value={typed} onChange={(e) => setTyped(e.target.value)} />
        <div className="w-full sm:w-52">
          <Select aria-label="Division" value={division} onChange={(e) => setDivision(e.target.value)}>
            <option value="">All divisions</option>
            {(departments ?? []).map((x) => <option key={x.id} value={x.id}>{x.name}</option>)}
          </Select>
        </div>
        <div className="w-full sm:w-40">
          <Select aria-label="Status" value={status} onChange={(e) => setStatus(e.target.value)}>
            <option value="">All statuses</option>
            <option value="1">Active</option>
            <option value="0">Inactive</option>
          </Select>
        </div>
      </FilterBar>

      <RowCards rows={rows} rowKey={(e) => e.id} isLoading={isLoading} emptyText={emptyText} title={(e) => e.name}
        onOpen={canManage ? (e) => { setEditing(e); setFormOpen(true) } : undefined}
        badge={(e) => !e.is_active && <Badge variant="neutral">Inactive</Badge>}>
        {(e) => <>
          <div className="text-xs text-muted-foreground">{[e.department, e.position, e.education].filter(Boolean).join(' · ')}</div>
          {(e.phone_wa || e.phone_office) && <div className="text-xs tabular-nums">{[e.phone_wa, e.phone_office].filter(Boolean).join(' · ')}</div>}
        </>}
      </RowCards>
      <DataTable containerClassName="max-md:hidden" columns={visibleColumns(columns, hiddenCols, ['name', 'aksi'])} rows={rows} rowKey={(e) => e.id} isLoading={isLoading}
        emptyText={emptyText} />

      {importing && <EmployeeImport onClose={() => setImporting(false)} />}
      <EmployeeForm open={formOpen} employee={editing} onClose={() => setFormOpen(false)} />
    </div>
  )
}
