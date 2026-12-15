import { useEffect, useState } from 'react'
import { Pencil, Plus, Trash2, Wrench } from 'lucide-react'
import { useAuth } from '@/auth/AuthContext'
import { useDeleteWorkshop, useSaveWorkshop, useWorkshops, type Workshop } from '@/features/workshops/api'
import { apiErrorMessage } from '@/lib/api'
import { invalidTo, toast } from '@/lib/notify'
import { confirmDialog } from '@/components/ui/confirm'
import { PageHeader } from '@/components/PageHeader'
import { DataTable, type Column } from '@/components/DataTable'
import { FilterBar } from '@/components/FilterBar'
import { Modal } from '@/components/ui/modal'
import { Badge } from '@/components/ui/badge'
import { Button } from '@/components/ui/button'
import { Input } from '@/components/ui/input'
import { Label } from '@/components/ui/label'
import { Select } from '@/components/ui/select'

type Draft = { id?: number; name: string; is_internal: boolean; site: string; is_active: boolean }
const EMPTY: Draft = { name: '', is_internal: true, site: '', is_active: true }

/** Add / edit one workshop. */
function WorkshopForm({ open, workshop, onClose }: { open: boolean; workshop: Workshop | null; onClose: () => void }) {
  const save = useSaveWorkshop()
  const [d, setD] = useState<Draft>(EMPTY)
  const [err, setErr] = useState<string | null>(null)
  useEffect(() => {
    if (!open) return
    setErr(null)
    setD(workshop
      ? { id: workshop.id, name: workshop.name, is_internal: workshop.is_internal, site: workshop.site ?? '', is_active: workshop.is_active }
      : EMPTY)
  }, [open, workshop])

  const submit = () => {
    setErr(null)
    if (!d.name.trim()) return invalidTo(setErr, 'Nama workshop wajib diisi.')
    save.mutate({
      id: d.id, name: d.name.trim(), is_internal: d.is_internal, site: d.site.trim() || null,
      ...(d.id ? { is_active: d.is_active } : {}),
    }, {
      onSuccess: () => { toast.success(d.id ? 'Workshop diperbarui.' : 'Workshop ditambahkan.'); onClose() },
      onError: (e) => setErr(apiErrorMessage(e)),
    })
  }

  return (
    <Modal form open={open} onClose={onClose} title={workshop ? `Ubah ${workshop.name}` : 'Tambah Workshop'} className="max-w-lg"
      description="Bengkel / workshop milik kita atau dari luar. Dipilih di Sales Quotation."
      footer={<>
        <Button variant="outline" size="sm" onClick={onClose}>Batal</Button>
        <Button size="sm" onClick={submit} disabled={save.isPending}>{save.isPending ? 'Menyimpan…' : 'Simpan'}</Button>
      </>}>
      <div className="space-y-3">
        <div className="space-y-1.5">
          <Label htmlFor="ws-name">Nama *</Label>
          <Input id="ws-name" value={d.name} maxLength={150} onChange={(e) => setD((x) => ({ ...x, name: e.target.value }))} placeholder="mis. Workshop SIG Cilegon" />
        </div>
        <div className="grid grid-cols-2 gap-3">
          <div className="space-y-1.5">
            <Label htmlFor="ws-kind">Jenis</Label>
            <Select id="ws-kind" value={d.is_internal ? '1' : '0'} onChange={(e) => setD((x) => ({ ...x, is_internal: e.target.value === '1' }))}>
              <option value="1">Internal (milik kita)</option>
              <option value="0">Luar (bengkel lain)</option>
            </Select>
          </div>
          <div className="space-y-1.5">
            <Label htmlFor="ws-site">Site</Label>
            <Input id="ws-site" value={d.site} maxLength={150} placeholder="mis. Sidoarjo" onChange={(e) => setD((x) => ({ ...x, site: e.target.value }))} />
          </div>
        </div>
        {workshop && (
          <label className="flex items-center gap-2 text-sm">
            <input type="checkbox" className="size-4 accent-primary" checked={d.is_active} onChange={(e) => setD((x) => ({ ...x, is_active: e.target.checked }))} />
            Aktif <span className="text-muted-foreground">(yang nonaktif tidak muncul lagi di pilihan SQ)</span>
          </label>
        )}
        {err && <p className="text-sm text-destructive">{err}</p>}
      </div>
    </Modal>
  )
}

/** Master Workshop: list, add, edit, deactivate; delete only one no document uses. */
export function WorkshopsPage() {
  const { hasPermission } = useAuth()
  const canManage = hasPermission('master.workshop.manage')
  const [typed, setTyped] = useState('')
  const [search, setSearch] = useState('')
  const [status, setStatus] = useState('')
  const [kind, setKind] = useState('')
  const [editing, setEditing] = useState<Workshop | null>(null)
  const [formOpen, setFormOpen] = useState(false)
  useEffect(() => { const t = setTimeout(() => setSearch(typed), 300); return () => clearTimeout(t) }, [typed])
  const { data, isLoading } = useWorkshops({ search: search || undefined, is_active: status || undefined, is_internal: kind || undefined })
  const remove = useDeleteWorkshop()
  const rows = data ?? []

  const del = async (w: Workshop) => {
    if (!(await confirmDialog({ message: `Hapus workshop ${w.name}?`, danger: true }))) return
    remove.mutate(w.id, {
      onSuccess: () => toast.success('Workshop dihapus.'),
      onError: (e) => toast.error(apiErrorMessage(e)),
    })
  }

  const columns: Column<Workshop>[] = [
    { key: 'name', header: 'Nama', cell: (w) => <span className="font-medium">{w.name}</span> },
    { key: 'kind', header: 'Jenis', cell: (w) => w.is_internal ? <Badge variant="default">Internal</Badge> : <Badge variant="neutral">Luar</Badge> },
    { key: 'site', header: 'Site', cell: (w) => w.site ?? '' },
    { key: 'used', header: 'Dipakai', className: 'text-right', cell: (w) => <span className="tabular-nums">{w.used ? `${w.used} dokumen` : ''}</span> },
    { key: 'status', header: 'Status', cell: (w) => w.is_active ? <Badge variant="success">Aktif</Badge> : <Badge variant="neutral">Nonaktif</Badge> },
    ...(canManage ? [{
      key: 'aksi', header: <span className="sr-only">Aksi</span>, className: 'text-right',
      cell: (w: Workshop) => (
        <span className="inline-flex gap-1">
          <Button size="sm" variant="ghost" className="h-8" onClick={() => { setEditing(w); setFormOpen(true) }}><Pencil className="size-3.5" /> Ubah</Button>
          {/* in use: deactivate instead, so the documents keep their workshop */}
          <Button size="sm" variant="ghost" className="h-8 text-destructive hover:text-destructive" disabled={w.used > 0 || remove.isPending}
            title={w.used > 0 ? 'Sudah dipakai di dokumen: nonaktifkan lewat Ubah' : undefined} onClick={() => void del(w)}>
            <Trash2 className="size-3.5" /> Hapus
          </Button>
        </span>
      ),
    }] : []),
  ]

  return (
    <div className="space-y-4">
      <PageHeader title="Master Data · Workshop" icon={<Wrench className="size-5" />}
        subtitle="Bengkel / workshop milik kita dan dari luar. Dipilih di Sales Quotation."
        actions={canManage && <Button size="sm" onClick={() => { setEditing(null); setFormOpen(true) }}><Plus className="size-4" /> Tambah</Button>} />

      <FilterBar end={<span className="text-xs text-muted-foreground">{rows.length.toLocaleString('id-ID')} workshop</span>}>
        <Input className="w-full sm:max-w-sm" placeholder="Cari nama workshop…" value={typed} onChange={(e) => setTyped(e.target.value)} />
        <div className="w-full sm:w-44">
          <Select aria-label="Jenis" value={kind} onChange={(e) => setKind(e.target.value)}>
            <option value="">Semua jenis</option>
            <option value="1">Internal</option>
            <option value="0">Luar</option>
          </Select>
        </div>
        <div className="w-full sm:w-44">
          <Select aria-label="Status" value={status} onChange={(e) => setStatus(e.target.value)}>
            <option value="">Semua status</option>
            <option value="1">Aktif</option>
            <option value="0">Nonaktif</option>
          </Select>
        </div>
      </FilterBar>

      <DataTable columns={columns} rows={rows} rowKey={(w) => w.id} isLoading={isLoading}
        emptyText={search || status || kind ? 'Tidak ada workshop untuk filter ini.' : 'Belum ada workshop.'} />

      <WorkshopForm open={formOpen} workshop={editing} onClose={() => setFormOpen(false)} />
    </div>
  )
}
