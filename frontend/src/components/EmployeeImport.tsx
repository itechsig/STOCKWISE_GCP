import { useRef, useState } from 'react'
import { AlertTriangle, Download, FileUp, Loader2 } from 'lucide-react'
import { downloadEmployeeTemplate, useImportEmployees, usePreviewEmployees, type EmployeeImportPlan } from '@/features/employees/api'
import { apiErrorMessage } from '@/lib/api'
import { toast } from '@/lib/notify'
import { Badge } from '@/components/ui/badge'
import { Button } from '@/components/ui/button'
import { Modal } from '@/components/ui/modal'

const FIELD: Record<string, string> = { name: 'Name', department: 'Division', position: 'Position', education: 'Education', phone_wa: 'Phone', phone_office: 'Office phone', status: 'Status' }
const ACTION = {
  ERROR: { label: 'Wrong', variant: 'danger' }, UPDATE: { label: 'Update', variant: 'default' }, NEW: { label: 'New', variant: 'success' }, SAME: { label: 'No change', variant: 'neutral' },
} as const

/** Employees from Excel: pick the file, see what it does row by row, then save it. */
export function EmployeeImport({ onClose }: { onClose: () => void }) {
  const input = useRef<HTMLInputElement>(null)
  const preview = usePreviewEmployees()
  const save = useImportEmployees()
  const [file, setFile] = useState<File | null>(null)
  const [plan, setPlan] = useState<EmployeeImportPlan | null>(null)
  const [err, setErr] = useState<string | null>(null)
  const onError = (e: unknown) => setErr(apiErrorMessage(e))
  const pick = (f: File) => {
    setErr(null); setPlan(null); setFile(f)
    preview.mutate(f, { onSuccess: setPlan, onError })
  }
  const c = plan?.counts
  const todo = c ? c.NEW + c.UPDATE : 0
  // what needs a look comes first
  const rows = plan ? (['ERROR', 'UPDATE', 'NEW', 'SAME'] as const).flatMap((a) => plan.rows.filter((r) => r.action === a)) : []

  return (
    <Modal open onClose={onClose} title="Import employees" className="max-w-3xl"
      footer={<>
        <Button variant="outline" size="sm" onClick={onClose}>Cancel</Button>
        <Button size="sm" disabled={!file || !c || c.ERROR > 0 || todo === 0 || save.isPending}
          onClick={() => file && save.mutate(file, { onSuccess: (r) => { toast.success(`${r.created} employees added, ${r.updated} updated.`); onClose() }, onError })}>
          {save.isPending && <Loader2 className="size-4 animate-spin" />} {todo ? `Save ${todo} employees` : 'Save'}
        </Button>
      </>}>
      <div className="space-y-3 text-sm">
        <div className="flex flex-wrap items-center gap-2">
          <input ref={input} type="file" accept=".xlsx,.xls" className="hidden" aria-label="Employee Excel file" onChange={(e) => { const f = e.target.files?.[0]; e.target.value = ''; if (f) pick(f) }} />
          <Button size="sm" variant={file ? 'outline' : 'default'} disabled={preview.isPending} onClick={() => input.current?.click()}>
            {preview.isPending ? <Loader2 className="size-4 animate-spin" /> : <FileUp className="size-4" />} {file ? 'Choose another file' : 'Choose Excel file'}
          </Button>
          {file ? <span className="min-w-0 break-all text-muted-foreground">{file.name}{plan && ` · ${plan.sheet}`}</span>
            : <Button size="sm" variant="ghost" onClick={() => void downloadEmployeeTemplate().catch(onError)}><Download className="size-4" /> Template</Button>}
        </div>
        {err && <p className="text-destructive">{err}</p>}
        {plan && c && (
          <>
            <div className="flex flex-wrap gap-x-5 gap-y-1">
              {(['NEW', 'UPDATE', 'SAME', 'ERROR'] as const).map((a) => (a !== 'ERROR' || c.ERROR > 0) && <span key={a} className={a === 'ERROR' ? 'text-destructive' : undefined}><b className="tabular-nums">{c[a]}</b> {ACTION[a].label.toLowerCase()}</span>)}
            </div>
            {plan.warnings.map((w) => <p key={w} className="flex gap-2 text-amber-700 dark:text-amber-400"><AlertTriangle className="mt-0.5 size-4 shrink-0" />{w}</p>)}
            {plan.new_departments.length > 0 && <p className="text-muted-foreground"><span className="text-foreground">{plan.new_departments.length} new divisions:</span> {plan.new_departments.join(', ')}</p>}
            <ul className="max-h-[45vh] divide-y overflow-y-auto rounded-md border">
              {rows.map((r) => (
                <li key={r.row} className="flex items-start gap-3 px-3 py-2">
                  <span className="w-8 shrink-0 text-right text-xs leading-5 tabular-nums text-muted-foreground" title="Row in Excel">{r.row}</span>
                  <div className="min-w-0 flex-1">
                    <div className="break-words font-medium">{r.name || '—'}</div>
                    {r.errors.map((e) => <div key={e} className="text-xs text-destructive">{e}</div>)}
                    {r.action === 'NEW' && <div className="text-xs text-muted-foreground">{r.changes.filter((x) => x.field !== 'name').map((x) => x.to).join(' · ')}</div>}
                    {r.action === 'UPDATE' && r.changes.map((x) => <div key={x.field} className="text-xs text-muted-foreground">{FIELD[x.field]}: {x.from && <><s>{x.from}</s> → </>}<span className="text-foreground">{x.to}</span></div>)}
                  </div>
                  <Badge variant={ACTION[r.action].variant}>{ACTION[r.action].label}</Badge>
                </li>
              ))}
            </ul>
          </>
        )}
      </div>
    </Modal>
  )
}
