import { Trash2 } from 'lucide-react'
import type { ItemName } from '@/types/inventory'
import { useVendors } from '@/features/purchasing/api'
import { useAuth } from '@/auth/AuthContext'
import { Button } from '@/components/ui/button'
import { Input } from '@/components/ui/input'
import { Select } from '@/components/ui/select'

export type NameKind = ItemName['kind']
export interface NameRow { id?: number; kind: NameKind; name: string; vendor_id: number | null }
export const NAME_KINDS: { kind: NameKind; label: string; hint: string; placeholder: string }[] = [
  { kind: 'TEKNIS', label: 'Technical name', hint: 'As the technicians or the datasheet call it', placeholder: 'e.g. Deep Groove Ball Bearing 6204 ZZ' },
  { kind: 'VENDOR', label: 'Vendor name', hint: 'As a vendor writes it on the quotation or invoice', placeholder: 'e.g. NSK 6204DDU' },
  { kind: 'GUDANG', label: 'Warehouse name', hint: 'As the warehouse admin calls it every day', placeholder: 'e.g. Laher dinamo' },
  { kind: 'SALES', label: 'Sales name', hint: 'As Sales or the customer calls it (also added from a Sales Quotation / Sales Order line)', placeholder: 'e.g. Tabung oksigen 6 m3' },
]
export const kindLabel = (k: NameKind) => NAME_KINDS.find((x) => x.kind === k)?.label ?? k

/** The other names of an item, per kind: every item search finds it by any of them. */
export function ItemNamesEditor({ rows, onChange }: { rows: NameRow[]; onChange: (rows: NameRow[]) => void }) {
  const { hasPermission } = useAuth()
  const vendors = useVendors({ is_active: 'true', limit: 2000 })
  const set = (i: number, patch: Partial<NameRow>) => onChange(rows.map((r, j) => (j === i ? { ...r, ...patch } : r)))
  const order = NAME_KINDS.map((k) => k.kind)
  const shown = rows.map((r, i) => ({ r, i })).sort((a, b) => order.indexOf(a.r.kind) - order.indexOf(b.r.kind) || a.i - b.i)
  return (
    <div className="space-y-3">
      {shown.length > 0 && (
        <ul className="space-y-2">
          {shown.map(({ r, i }) => {
            const k = NAME_KINDS.find((x) => x.kind === r.kind)!
            return (
              <li key={r.id ?? `n${i}`} className="flex flex-wrap items-center gap-2 sm:flex-nowrap">
                <span className="w-full shrink-0 text-xs font-medium text-muted-foreground sm:w-32" title={k.hint}>{k.label}</span>
                <div className="flex min-w-0 flex-1 flex-col gap-2 sm:flex-row">
                  <Input className="min-w-0 flex-1" maxLength={400} aria-label={k.label} placeholder={k.placeholder} autoFocus={!r.id && !r.name} value={r.name} onChange={(e) => set(i, { name: e.target.value })} />
                  {r.kind === 'VENDOR' && hasPermission('master.vendor.view') && (
                    <div className="sm:w-48"><Select aria-label="Whose name" value={r.vendor_id ?? ''} onChange={(e) => set(i, { vendor_id: e.target.value ? Number(e.target.value) : null })}>
                      <option value="">Any vendor</option>
                      {(vendors.data ?? []).map((v) => <option key={v.id} value={v.id}>{v.name}</option>)}
                    </Select></div>
                  )}
                </div>
                <Button type="button" variant="ghost" size="sm" className="text-muted-foreground hover:text-destructive" aria-label={`Remove ${r.name || k.label}`} onClick={() => onChange(rows.filter((_, j) => j !== i))}><Trash2 className="size-4" /></Button>
              </li>
            )
          })}
        </ul>
      )}
      <div className="flex flex-wrap gap-2">
        {NAME_KINDS.map((k) => (
          <Button key={k.kind} type="button" variant="outline" size="sm" aria-label={`Add ${k.label}`} title={k.hint} onClick={() => onChange([...rows, { kind: k.kind, name: '', vendor_id: null }])}>{`+ ${k.label}`}</Button>
        ))}
      </div>
    </div>
  )
}

/** The names in a list: the kind as a small label. */
export function ItemNamesCell({ names }: { names?: ItemName[] }) {
  if (!names?.length) return <span className="text-muted-foreground">—</span>
  const short: Record<NameKind, string> = { TEKNIS: 'Tech', VENDOR: 'Vendor', GUDANG: 'Whse', SALES: 'Sales' }
  return (
    <ul className="space-y-0.5 text-xs">
      {names.map((n) => <li key={n.id} className="whitespace-nowrap"><span className="mr-1 rounded bg-muted px-1 text-[10.5px] text-muted-foreground" title={`${kindLabel(n.kind)}${n.vendor ? ` · ${n.vendor}` : ''}`}>{short[n.kind]}</span>{n.name}</li>)}
    </ul>
  )
}
