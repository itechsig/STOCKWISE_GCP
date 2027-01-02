import { useState } from 'react'
import { Pencil, Percent, Plus } from 'lucide-react'
import { useAuth } from '@/auth/AuthContext'
import { usePpnRates, useSavePpnRate, type PpnRate } from '@/features/ppn/api'
import { apiErrorMessage } from '@/lib/api'
import { invalidTo } from '@/lib/notify'
import { PageHeader } from '@/components/PageHeader'
import { DataTable, type Column } from '@/components/DataTable'
import { Badge } from '@/components/ui/badge'
import { Button } from '@/components/ui/button'
import { Input } from '@/components/ui/input'
import { Label } from '@/components/ui/label'
import { Modal } from '@/components/ui/modal'

function RateForm({ rate, onClose }: { rate?: PpnRate; onClose: () => void }) {
  const save = useSavePpnRate()
  const [name, setName] = useState(rate?.name ?? '')
  const [percent, setPercent] = useState(rate ? String(rate.rate) : '')
  const [active, setActive] = useState(rate?.is_active ?? true)
  const [usual, setUsual] = useState(rate?.is_default ?? false)
  const [err, setErr] = useState<string | null>(null)
  const submit = () => {
    const value = Number(percent.replace(',', '.'))
    if (!name.trim()) return invalidTo(setErr, 'The name is required.', 'ppn-name')
    if (!percent.trim() || !(value >= 0 && value <= 100)) return invalidTo(setErr, 'The rate is a number from 0 to 100.', 'ppn-rate')
    save.mutate({ id: rate?.id, name: name.trim(), rate: value, is_active: active, is_default: usual }, { onSuccess: onClose, onError: (e) => setErr(apiErrorMessage(e)) })
  }
  return (
    <Modal open form onClose={onClose} title={rate ? 'Edit PPN' : 'New PPN'}
      footer={<><Button variant="outline" size="sm" onClick={onClose}>Cancel</Button><Button size="sm" disabled={save.isPending} onClick={submit}>{save.isPending ? 'Saving…' : 'Save'}</Button></>}>
      <div className="space-y-3">
        <div className="grid grid-cols-[1fr_7rem] gap-3">
          <div className="space-y-1.5"><Label htmlFor="ppn-name">Name *</Label><Input id="ppn-name" autoFocus maxLength={50} placeholder="e.g. PPN 11%" value={name} onChange={(e) => setName(e.target.value)} /></div>
          <div className="space-y-1.5"><Label htmlFor="ppn-rate">Rate (%) *</Label><Input id="ppn-rate" inputMode="decimal" className="text-right tabular-nums" value={percent} onChange={(e) => setPercent(e.target.value)} /></div>
        </div>
        {/* the default stays active, and is moved by making another one the default */}
        {!rate?.is_default && (
          <div className="flex flex-wrap gap-x-5 gap-y-2 text-sm">
            <label className="flex items-center gap-2"><input type="checkbox" className="size-4" checked={active} disabled={usual} onChange={(e) => setActive(e.target.checked)} /> Active</label>
            <label className="flex items-center gap-2"><input type="checkbox" className="size-4" checked={usual} onChange={(e) => { setUsual(e.target.checked); if (e.target.checked) setActive(true) }} /> Default for new documents</label>
          </div>
        )}
        {err && <p role="alert" className="text-sm text-destructive">{err}</p>}
      </div>
    </Modal>
  )
}

/** Master PPN: the rates chosen in SQ and Purchase Information; the default one also goes into a new SO. */
export function PpnRatesPage() {
  const { hasPermission } = useAuth()
  const { all, ready, isLoading } = usePpnRates()
  const canManage = ready && hasPermission('accounting.setup')
  const [form, setForm] = useState<PpnRate | 'new' | null>(null)
  const columns: Column<PpnRate>[] = [
    { key: 'name', header: 'PPN', cell: (r) => <span className="inline-flex items-center gap-2 font-medium">{r.name}{r.is_default && <Badge variant="default">Default</Badge>}</span> },
    { key: 'rate', header: 'Rate', className: 'text-right tabular-nums', cell: (r) => `${r.rate.toLocaleString('id-ID')}%` },
    { key: 'status', header: 'Status', cell: (r) => <Badge variant={r.is_active ? 'success' : 'neutral'}>{r.is_active ? 'Active' : 'Inactive'}</Badge> },
    ...(canManage ? [{ key: 'edit', header: <span className="sr-only">Actions</span>, className: 'text-right', cell: (r: PpnRate) => <Button size="sm" variant="ghost" className="h-8" onClick={() => setForm(r)}><Pencil className="size-3.5" /> Edit</Button> }] : []),
  ]
  return (
    <div className="space-y-4">
      <PageHeader title="PPN" icon={<Percent className="size-5" />} actions={canManage && <Button size="sm" onClick={() => setForm('new')}><Plus className="size-4" /> New PPN</Button>} />
      <DataTable columns={columns} rows={all} rowKey={(r) => r.rate} isLoading={isLoading} emptyText="No PPN rates yet." />
      {form && <RateForm rate={form === 'new' ? undefined : form} onClose={() => setForm(null)} />}
    </div>
  )
}
