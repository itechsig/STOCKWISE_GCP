import { useState } from 'react'
import { CalendarClock, Pencil, Plus } from 'lucide-react'
import { useAuth } from '@/auth/AuthContext'
import { usePaymentTerms, useSavePaymentTerm, type PaymentTerm } from '@/features/salesOrders/paymentTerms'
import { apiErrorMessage } from '@/lib/api'
import { invalidTo, toast } from '@/lib/notify'
import { PageHeader } from '@/components/PageHeader'
import { DataTable, type Column } from '@/components/DataTable'
import { Badge } from '@/components/ui/badge'
import { Button } from '@/components/ui/button'
import { Input } from '@/components/ui/input'
import { Label } from '@/components/ui/label'
import { Modal } from '@/components/ui/modal'
import { ActiveSwitch } from './CustomersPage'

function TermForm({ term, onClose }: { term?: PaymentTerm; onClose: () => void }) {
  const save = useSavePaymentTerm()
  const [name, setName] = useState(term?.name ?? '')
  const [active, setActive] = useState(term?.is_active ?? true)
  const [err, setErr] = useState<string | null>(null)
  const submit = () => {
    if (!name.trim()) return invalidTo(setErr, 'The name is required.', 'pt-name')
    save.mutate({ id: term?.id, name: name.trim(), is_active: active }, { onSuccess: () => { toast.success('Payment term saved.'); onClose() }, onError: (e) => setErr(apiErrorMessage(e)) })
  }
  return (
    <Modal open form onClose={onClose} title={term ? 'Edit Payment Term' : 'New Payment Term'}
      footer={<><Button variant="outline" size="sm" onClick={onClose}>Cancel</Button><Button size="sm" disabled={save.isPending} onClick={submit}>{save.isPending ? 'Saving…' : 'Save'}</Button></>}>
      <div className="space-y-3">
        <div className="space-y-1.5"><Label htmlFor="pt-name">Name *</Label><Input id="pt-name" autoFocus maxLength={100} placeholder="e.g. 30 Days" value={name} onChange={(e) => setName(e.target.value)} /></div>
        {term && <ActiveSwitch label="Payment term" on={active} onChange={setActive} />}
        {err && <p role="alert" className="text-sm text-destructive">{err}</p>}
      </div>
    </Modal>
  )
}

/** Master Payment Terms, chosen in SQ, SO and Customers. */
export function PaymentTermsPage() {
  const { hasPermission } = useAuth()
  const { all, ready, isLoading } = usePaymentTerms()
  const canManage = ready && hasPermission('master.customer.manage')
  const [form, setForm] = useState<PaymentTerm | 'new' | null>(null)
  const columns: Column<PaymentTerm>[] = [
    { key: 'name', header: 'Payment Terms', cell: (t) => <span className="font-medium">{t.name}</span> },
    { key: 'status', header: 'Status', cell: (t) => <Badge variant={t.is_active ? 'success' : 'neutral'}>{t.is_active ? 'Active' : 'Inactive'}</Badge> },
    ...(canManage ? [{ key: 'edit', header: <span className="sr-only">Actions</span>, className: 'text-right', cell: (t: PaymentTerm) => <Button size="sm" variant="ghost" className="h-8" onClick={() => setForm(t)}><Pencil className="size-3.5" /> Edit</Button> }] : []),
  ]
  return (
    <div className="space-y-4">
      <PageHeader title="Payment Terms" icon={<CalendarClock className="size-5" />} actions={canManage && <Button size="sm" onClick={() => setForm('new')}><Plus className="size-4" /> New Payment Term</Button>} />
      <DataTable columns={columns} rows={all} rowKey={(t) => t.id} isLoading={isLoading} emptyText={ready ? 'No payment terms yet.' : 'Available after the database migration.'} />
      {form && <TermForm term={form === 'new' ? undefined : form} onClose={() => setForm(null)} />}
    </div>
  )
}
