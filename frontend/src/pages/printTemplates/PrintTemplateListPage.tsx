import { useMemo, useState } from 'react'
import { Link, useNavigate } from 'react-router-dom'
import { Copy, LayoutTemplate, Plus, Star, Trash2 } from 'lucide-react'
import { apiErrorMessage } from '@/lib/api'
import { PageHeader } from '@/components/PageHeader'
import { Badge } from '@/components/ui/badge'
import { Button } from '@/components/ui/button'
import { Input } from '@/components/ui/input'
import { Label } from '@/components/ui/label'
import { Modal } from '@/components/ui/modal'
import { Select } from '@/components/ui/select'
import { confirmDialog } from '@/components/ui/confirm'
import {
  useCatalog, useCreateTemplate, useDeleteTemplate, useDuplicateTemplate, usePatchTemplate, useTemplates,
  type DocType, type NewTemplate, type Orientation,
} from '@/features/printTemplates/api'

/** Desain Cetakan (like Accurate's): the print designs of every document type; made and given to roles by the Super Admin. */
const fmtDateTime = (v: string | null) => (v ? new Date(v).toLocaleString('en-GB', { dateStyle: 'medium', timeStyle: 'short' }) : '—')

export function PrintTemplateListPage() {
  const list = useTemplates()
  const catalog = useCatalog()
  const patch = usePatchTemplate()
  const duplicate = useDuplicateTemplate()
  const remove = useDeleteTemplate()
  const navigate = useNavigate()
  const [type, setType] = useState<'' | DocType>('')
  const [adding, setAdding] = useState(false)
  const [err, setErr] = useState<string | null>(null)

  const roleName = useMemo(() => Object.fromEntries((catalog.data?.roles ?? []).map((r) => [r.slug, r.name])), [catalog.data])
  const rows = (list.data ?? []).filter((t) => !type || t.doc_type === type)
  const fail = (e: unknown) => setErr(apiErrorMessage(e))

  return (
    <div className="space-y-4">
      <PageHeader
        title="Print Designs"
        actions={<Button size="sm" onClick={() => setAdding(true)} disabled={!catalog.data}><Plus className="size-4" /> New design</Button>}
      />
      <p className="max-w-3xl text-sm text-muted-foreground">
        Templates for printing documents on plain paper (A3, A4, A5 or a custom size). Each document type can have several designs;
        the <b>default</b> one is offered first when printing. Leave <i>Who can print</i> empty to let everyone who sees the document use it.
      </p>

      <div className="flex flex-wrap items-center gap-2">
        <Select className="h-9 w-64" value={type} onChange={(e) => setType(e.target.value as DocType | '')}>
          <option value="">All document types</option>
          {(catalog.data?.types ?? []).map((t) => <option key={t.key} value={t.key}>{t.label}</option>)}
        </Select>
        {err && <span className="text-sm text-destructive">{err}</span>}
      </div>

      <div className="overflow-x-auto rounded-lg border bg-card">
        <table className="w-full text-sm">
          <thead className="bg-muted/50 text-left text-xs uppercase text-muted-foreground">
            <tr>
              <th className="px-3 py-2">Design</th>
              <th className="px-3 py-2">Document</th>
              <th className="px-3 py-2">Paper</th>
              <th className="px-3 py-2">Who can print</th>
              <th className="px-3 py-2">Updated</th>
              <th className="px-3 py-2 text-right">Actions</th>
            </tr>
          </thead>
          <tbody>
            {list.isLoading && <tr><td colSpan={6} className="px-3 py-6 text-center text-muted-foreground">Loading…</td></tr>}
            {!list.isLoading && rows.length === 0 && (
              <tr><td colSpan={6} className="px-3 py-8 text-center text-muted-foreground">
                No designs yet. Documents print with the <b>Standard</b> layout until one is made.
              </td></tr>
            )}
            {rows.map((t) => (
              <tr key={t.id} className="border-t">
                <td className="px-3 py-2">
                  <Link to={`/settings/print-designs/${t.id}`} className="font-medium text-primary hover:underline">{t.name}</Link>
                  <div className="mt-0.5 flex gap-1">
                    {t.is_default && <Badge variant="success">Default</Badge>}
                    {!t.is_active && <Badge variant="neutral">Inactive</Badge>}
                  </div>
                </td>
                <td className="px-3 py-2">{t.doc_label ?? t.doc_type}</td>
                <td className="px-3 py-2 whitespace-nowrap">{t.paper}</td>
                <td className="px-3 py-2">{t.roles.length ? t.roles.map((r) => roleName[r] ?? r).join(', ') : <span className="text-muted-foreground">Everyone</span>}</td>
                <td className="px-3 py-2 whitespace-nowrap text-xs text-muted-foreground">{fmtDateTime(t.updated_at)}{t.updated_by ? ` · ${t.updated_by}` : ''}</td>
                <td className="px-3 py-2">
                  <div className="flex justify-end gap-1">
                    <Button size="sm" variant="outline" onClick={() => navigate(`/settings/print-designs/${t.id}`)}><LayoutTemplate className="size-4" /> Open designer</Button>
                    {!t.is_default && (
                      <Button size="sm" variant="ghost" title="Make default" onClick={() => patch.mutate({ id: t.id, is_default: true }, { onError: fail })}><Star className="size-4" /></Button>
                    )}
                    <Button size="sm" variant="ghost" onClick={() => patch.mutate({ id: t.id, is_active: !t.is_active }, { onError: fail })}>
                      {t.is_active ? 'Deactivate' : 'Activate'}
                    </Button>
                    <Button size="sm" variant="ghost" title="Duplicate" onClick={() => duplicate.mutate(t.id, { onError: fail })}><Copy className="size-4" /></Button>
                    <Button size="sm" variant="ghost" title="Delete" className="text-destructive"
                      onClick={async () => { if (await confirmDialog({ message: `Delete design "${t.name}"?`, danger: true, confirmLabel: 'Delete' })) remove.mutate(t.id, { onError: fail }) }}>
                      <Trash2 className="size-4" />
                    </Button>
                  </div>
                </td>
              </tr>
            ))}
          </tbody>
        </table>
      </div>

      {adding && catalog.data && <NewDesignModal onClose={() => setAdding(false)} defaultType={type || undefined} />}
    </div>
  )
}

function NewDesignModal({ onClose, defaultType }: { onClose: () => void; defaultType?: DocType }) {
  const catalog = useCatalog()
  const list = useTemplates()
  const create = useCreateTemplate()
  const navigate = useNavigate()
  const [form, setForm] = useState<NewTemplate>({ name: '', doc_type: defaultType ?? 'DO', start: 'standard', size: 'A4', orientation: 'portrait', roles: [] })
  const [err, setErr] = useState<string | null>(null)
  const copies = (list.data ?? []).filter((t) => t.doc_type === form.doc_type)
  const set = (p: Partial<NewTemplate>) => setForm((f) => ({ ...f, ...p }))

  const submit = () => {
    setErr(null)
    if (!form.name.trim()) return setErr('Fill in the design name.')
    if (form.start === 'copy' && !form.copy_id) return setErr('Choose the design to copy.')
    create.mutate(form, { onSuccess: (t) => navigate(`/settings/print-designs/${t.id}`), onError: (e) => setErr(apiErrorMessage(e)) })
  }

  return (
    <Modal open onClose={onClose} title="New print design" className="max-w-lg"
      footer={<><Button variant="outline" size="sm" onClick={onClose}>Cancel</Button><Button size="sm" disabled={create.isPending} onClick={submit}>Save & open designer</Button></>}>
      <div className="space-y-3">
        <div className="space-y-1">
          <Label>Design name</Label>
          <Input autoFocus value={form.name} maxLength={120} placeholder="e.g. Delivery Order A5" onChange={(e) => set({ name: e.target.value })} />
        </div>
        <div className="space-y-1">
          <Label>Document type</Label>
          <Select value={form.doc_type} onChange={(e) => set({ doc_type: e.target.value as DocType, copy_id: null })}>
            {(catalog.data?.types ?? []).map((t) => <option key={t.key} value={t.key}>{t.label}</option>)}
          </Select>
        </div>
        <div className="space-y-1">
          <Label>Layout</Label>
          <Select value={form.start} onChange={(e) => set({ start: e.target.value as NewTemplate['start'] })}>
            <option value="standard">Standard (letterhead, fields, item table, signatures)</option>
            <option value="blank">Blank page</option>
            <option value="copy" disabled={copies.length === 0}>Copy an existing design</option>
          </Select>
        </div>
        {form.start === 'copy' ? (
          <div className="space-y-1">
            <Label>Copy from</Label>
            <Select value={form.copy_id ?? ''} onChange={(e) => set({ copy_id: Number(e.target.value) || null })}>
              <option value="">Choose…</option>
              {copies.map((t) => <option key={t.id} value={t.id}>{t.name}</option>)}
            </Select>
          </div>
        ) : (
          <div className="grid grid-cols-2 gap-3">
            <div className="space-y-1">
              <Label>Paper</Label>
              <Select value={form.size} onChange={(e) => set({ size: e.target.value as 'A3' | 'A4' | 'A5' })}>
                <option value="A4">A4</option><option value="A5">A5</option><option value="A3">A3</option>
              </Select>
            </div>
            <div className="space-y-1">
              <Label>Orientation</Label>
              <Select value={form.orientation} onChange={(e) => set({ orientation: e.target.value as Orientation })}>
                <option value="portrait">Portrait</option><option value="landscape">Landscape</option>
              </Select>
            </div>
            <p className="col-span-2 text-xs text-muted-foreground">A custom paper size can be set in the designer.</p>
          </div>
        )}
        <RolePicker value={form.roles ?? []} onChange={(roles) => set({ roles })} />
        {err && <p className="text-sm text-destructive">{err}</p>}
      </div>
    </Modal>
  )
}

export function RolePicker({ value, onChange }: { value: string[]; onChange: (v: string[]) => void }) {
  const catalog = useCatalog()
  return (
    <div className="space-y-1">
      <Label>Who can print with it</Label>
      <div className="flex flex-wrap gap-x-4 gap-y-1.5 rounded-md border p-2">
        {(catalog.data?.roles ?? []).map((r) => (
          <label key={r.slug} className="flex items-center gap-1.5 text-sm">
            <input type="checkbox" checked={value.includes(r.slug)}
              onChange={(e) => onChange(e.target.checked ? [...value, r.slug] : value.filter((s) => s !== r.slug))} />
            {r.name}
          </label>
        ))}
      </div>
      <p className="text-xs text-muted-foreground">None ticked: everyone who can open the document.</p>
    </div>
  )
}
