import { money } from '@/lib/money'
import { useMemo, useState } from 'react'
import { ClipboardCopy, ClipboardPaste } from 'lucide-react'
import { useAuth } from '@/auth/AuthContext'
import {
  COST_SOURCES, copyTable, fmtQty, parsePastedCosts, today, useAccountingStatus, useOpeningPreview, useRevalue, useRevalueBulk, useStartValuation, useValuedItems,
  type CostSource, type ValuedItem,
} from '@/features/accounting/api'
import { api, apiErrorMessage } from '@/lib/api'
import { toast as notify } from '@/lib/notify'
import { matchesWords } from '@/lib/search'
import { PageHeader } from '@/components/PageHeader'
import { FilterBar } from '@/components/FilterBar'
import { useInfiniteRows } from '@/components/InfiniteRows'
import { Badge } from '@/components/ui/badge'
import { Button } from '@/components/ui/button'
import { Input } from '@/components/ui/input'
import { Label } from '@/components/ui/label'
import { Modal } from '@/components/ui/modal'
import { confirmDialog } from '@/components/ui/confirm'
import { Select } from '@/components/ui/select'
import { AccountingGate, Money } from './common'

const SOURCE_VARIANT: Record<CostSource, 'success' | 'default' | 'warning' | 'danger' | 'neutral'> = { PO: 'success', PI: 'default', ARSIP: 'neutral', MANUAL: 'warning', NONE: 'danger' }

/** the columns Keuangan copies to Excel: the price goes in the last one */
const COPY_HEADER = ['Kode', 'Deskripsi', 'Satuan', 'Qty', 'Harga per satuan']

/** Before the start: the opening value of the stock; after it: the moving-average value of each item. */
export function ValuationPage() {
  const status = useAccountingStatus()
  return (
    <AccountingGate>
      {status.data?.started_at ? <ValuedStock startedAt={status.data.started_at} /> : <Opening />}
    </AccountingGate>
  )
}

function Opening() {
  const { hasPermission } = useAuth()
  const canSetup = hasPermission('accounting.setup')
  const [sources, setSources] = useState<string[]>(['PO', 'PI', 'ARSIP'])
  const [sort, setSort] = useState<'value' | 'code'>('value')
  const [pasting, setPasting] = useState(false)
  const [date, setDate] = useState(today())
  const [search, setSearch] = useState('')
  const [onlyMissing, setOnlyMissing] = useState(false)
  const [overrides, setOverrides] = useState<Record<number, string>>({})
  const preview = useOpeningPreview(sources, canSetup)
  const start = useStartValuation()
  const toggle = (s: string) => setSources((x) => (x.includes(s) ? x.filter((y) => y !== s) : [...x, s]))

  const rows = useMemo(() => (preview.data?.rows ?? []).map((r) => {
    const typed = overrides[r.item_id]
    const cost = typed !== undefined && typed !== '' ? Number(typed) : r.cost
    return { ...r, cost, typed: typed !== undefined && typed !== '', value: Math.round(r.qty * cost * 100) / 100 }
  }), [preview.data, overrides])
  const total = rows.reduce((s, r) => s + r.value, 0)
  const missing = rows.filter((r) => r.cost <= 0).length
  const shown = rows.filter((r) => (!onlyMissing || r.cost <= 0) && (!search || matchesWords(`${r.code ?? ''} ${r.description ?? ''}`, search)))
    .sort((a, b) => (sort === 'value' ? b.value - a.value : (a.code ?? '').localeCompare(b.code ?? ''))).slice(0, 300)
  const byCode = useMemo(() => new Map(rows.map((r) => [(r.code ?? '').toUpperCase(), r])), [rows])
  const copyMissing = async () => {
    const list = rows.filter((r) => r.cost <= 0)
    const ok = await copyTable(COPY_HEADER, list.map((r) => [r.code, r.description, r.unit, r.qty, '']))
    notify[ok ? 'success' : 'error'](ok ? `${list.length} barang tanpa harga disalin. Tempel ke Excel, isi kolom Harga, lalu Paste prices.` : 'Clipboard tidak bisa dipakai di browser ini.')
  }

  const go = async () => {
    const ok = await confirmDialog({
      title: 'Start stock valuation',
      message: `Nilai awal persediaan ${money(total)} untuk ${rows.length} barang, tanggal ${date}.${missing ? `\n${missing} barang belum punya harga (nilai 0, bisa diubah nanti lewat revaluasi).` : ''}\nSetelah ini setiap pergerakan stok bernilai dan membuat jurnal. Tidak bisa diulang.`,
      confirmLabel: 'Start valuation',
    })
    if (!ok) return
    const typed = Object.fromEntries(Object.entries(overrides).filter(([, v]) => v !== '' && !Number.isNaN(Number(v))).map(([k, v]) => [Number(k), Number(v)]))
    start.mutate({ date, sources, overrides: typed })
  }

  if (!canSetup) {
    return <div className="space-y-4"><PageHeader title="Inventory Valuation" /><p className="text-sm text-muted-foreground">Stock valuation has not started yet. Keuangan starts it.</p></div>
  }

  return (
    <div className="space-y-4">
      <PageHeader title="Inventory Valuation" actions={<>
        <Button size="sm" variant="outline" disabled={!missing} onClick={() => void copyMissing()}><ClipboardCopy className="size-4" /> Copy items without price</Button>
        <Button size="sm" variant="outline" disabled={!preview.data} onClick={() => setPasting(true)}><ClipboardPaste className="size-4" /> Paste prices</Button>
        <Button size="sm" disabled={!preview.data || start.isPending || rows.length === 0} onClick={() => void go()}>Start valuation</Button>
      </>} />
      <p className="max-w-3xl text-sm text-muted-foreground">
        Every item in stock gets an opening average cost per stock unit. Stock movements are valued only after the start; until then nothing changes for the warehouse.
        One opening journal books the total: Inventory against Opening equity.
      </p>
      {(preview.isError || start.isError) && <p role="alert" className="rounded-md bg-destructive/10 px-3 py-2 text-sm text-destructive">{apiErrorMessage(preview.error ?? start.error)}</p>}

      <div className="grid gap-3 sm:grid-cols-3">
        <div className="rounded-lg border bg-card p-4"><p className="text-xs text-muted-foreground">Opening value</p><p className="mt-1 text-2xl font-semibold"><Money value={total} /></p></div>
        <div className="rounded-lg border bg-card p-4"><p className="text-xs text-muted-foreground">Items in stock</p><p className="mt-1 text-2xl font-semibold tabular-nums">{rows.length}</p>
          <p className="mt-1 text-xs text-muted-foreground">{Object.entries(preview.data?.by_source ?? {}).map(([k, n]) => `${COST_SOURCES[k as CostSource]}: ${n}`).join(' · ')}</p></div>
        <div className="rounded-lg border bg-card p-4"><p className="text-xs text-muted-foreground">Without a price</p><p className={`mt-1 text-2xl font-semibold tabular-nums ${missing ? 'text-red-700' : ''}`}>{missing}</p></div>
      </div>

      <FilterBar>
        <span className="text-sm text-muted-foreground">Price from</span>
        {(['PO', 'PI', 'ARSIP'] as const).map((s, i) => (
          <label key={s} className="flex items-center gap-2 text-sm"><input type="checkbox" checked={sources.includes(s)} onChange={() => toggle(s)} />{i + 1}. {COST_SOURCES[s]}</label>
        ))}
        <div className="flex items-center gap-2"><Label htmlFor="val-date" className="whitespace-nowrap">Opening date</Label><Input id="val-date" type="date" max={today()} value={date} onChange={(e) => setDate(e.target.value)} className="w-40" /></div>
      </FilterBar>
      <FilterBar>
        <Input className="w-full sm:max-w-sm" placeholder="Search item…" value={search} onChange={(e) => setSearch(e.target.value)} />
        <label className="flex items-center gap-2 text-sm"><input type="checkbox" checked={onlyMissing} onChange={(e) => setOnlyMissing(e.target.checked)} /> Only items without a price</label>
        <div className="w-full sm:w-48"><Select aria-label="Sort" value={sort} onChange={(e) => setSort(e.target.value as 'value' | 'code')}>
          <option value="value">Largest value first</option><option value="code">By code</option>
        </Select></div>
      </FilterBar>

      <div className="overflow-x-auto rounded-lg border bg-card">
        <table className="w-full min-w-[44rem] text-sm">
          <thead className="bg-muted/50 text-left text-xs text-muted-foreground"><tr>
            <th className="px-3 py-2">Item</th><th className="px-3 py-2 text-right">Qty</th><th className="px-3 py-2">Price from</th><th className="px-3 py-2 text-right">Cost / unit</th><th className="px-3 py-2 text-right">Value</th>
          </tr></thead>
          <tbody>
            {preview.isLoading && <tr><td colSpan={5} className="py-6 text-center text-muted-foreground">Loading…</td></tr>}
            {shown.map((r) => (
              <tr key={r.item_id} className="border-t">
                <td className="px-3 py-1.5"><span className="font-medium">{r.code}</span> <span className="text-muted-foreground">{r.description}</span></td>
                <td className="whitespace-nowrap px-3 py-1.5 text-right tabular-nums">{fmtQty(r.qty)} {r.unit}</td>
                <td className="px-3 py-1.5"><Badge variant={SOURCE_VARIANT[r.typed ? 'MANUAL' : r.source]}>{COST_SOURCES[r.typed ? 'MANUAL' : r.source]}</Badge></td>
                <td className="w-40 px-3 py-1.5"><Input type="number" min={0} step="any" aria-label={`Cost ${r.code}`} className="h-8 text-right"
                  value={overrides[r.item_id] ?? String(r.cost || '')} placeholder="0" onChange={(e) => setOverrides((x) => ({ ...x, [r.item_id]: e.target.value }))} /></td>
                <td className="whitespace-nowrap px-3 py-1.5 text-right"><Money value={r.value} /></td>
              </tr>
            ))}
            {preview.data && shown.length === 0 && <tr><td colSpan={5} className="py-6 text-center text-muted-foreground">No item.</td></tr>}
          </tbody>
        </table>
      </div>
      {rows.length > 300 && <p className="text-xs text-muted-foreground">Showing 300 of the matching items: search to find the others.</p>}
      {pasting && <PasteCostsModal title="Paste opening prices" find={(code) => byCode.get(code.toUpperCase()) ?? null}
        onClose={() => setPasting(false)}
        onApply={(list) => {
          setOverrides((x) => ({ ...x, ...Object.fromEntries(list.map((r) => [byCode.get(r.code.toUpperCase())!.item_id, String(r.cost)])) }))
          setPasting(false)
          notify.success(`${list.length} harga dipakai. Periksa lalu Start valuation.`)
        }} />}
    </div>
  )
}

interface Pasted { code: string; cost: number }

/**
 * Prices pasted from Excel (code first, price in the last column): each row checked against the items before it is
 * used. `find` tells whether a code is one of the items here (null: the server checks the codes).
 */
function PasteCostsModal({ title, find, onApply, onClose, withReason, busy, error }: {
  title: string
  find: ((code: string) => { description: string | null } | null) | null
  onApply: (rows: Pasted[], reason: string) => void
  onClose: () => void
  withReason?: boolean
  busy?: boolean
  error?: unknown
}) {
  const [text, setText] = useState('')
  const [reason, setReason] = useState('')
  const parsed = useMemo(() => parsePastedCosts(text).map((r) => {
    const item = find ? find(r.code) : undefined
    const status = r.cost == null ? 'no price' : item === null ? 'not found' : 'ok'
    return { ...r, item, status }
  }), [text, find])
  const good = parsed.filter((r) => r.status === 'ok')
  const rows = good.map((r) => ({ code: r.code, cost: r.cost as number }))

  return (
    <Modal open onClose={onClose} title={title} page
      footer={<>
        <span className="mr-auto text-sm text-muted-foreground">{parsed.length ? `${good.length} of ${parsed.length} rows ready` : 'Paste the rows from Excel'}</span>
        <Button variant="outline" size="sm" onClick={onClose}>Cancel</Button>
        <Button size="sm" disabled={!good.length || busy || (withReason && reason.trim().length < 3)} onClick={() => onApply(rows, reason)}>Use {good.length || ''} prices</Button>
      </>}>
      <div className="space-y-3">
        <p className="text-sm text-muted-foreground">Select the rows in Excel (header included or not) and paste them here. The first column is the item code, the <b>last</b> column the price per stock unit. A row whose last column is empty is skipped.</p>
        <textarea aria-label="Pasted rows" className="h-40 w-full rounded-md border bg-card p-2 font-mono text-xs" value={text} onChange={(e) => setText(e.target.value)} placeholder={'KODE\tDeskripsi\tSatuan\tQty\tHarga\nABC.0001\tBAUT M10\tPCS\t12\t2.500'} />
        {withReason && <div className="max-w-xl space-y-1.5"><Label htmlFor="paste-reason">Reason *</Label><Input id="paste-reason" value={reason} onChange={(e) => setReason(e.target.value)} placeholder="e.g. harga dari daftar harga pembelian 2026" /></div>}
        {error != null && <p role="alert" className="text-sm text-destructive">{apiErrorMessage(error)}</p>}
        {parsed.length > 0 && (
          <div className="overflow-x-auto rounded-lg border bg-card">
            <table className="w-full min-w-[36rem] text-sm">
              <thead className="bg-muted/50 text-left text-xs text-muted-foreground"><tr><th className="px-3 py-2">Code</th><th className="px-3 py-2">Item</th><th className="px-3 py-2 text-right">Price</th><th className="px-3 py-2">Check</th></tr></thead>
              <tbody>
                {parsed.slice(0, 500).map((r, i) => (
                  <tr key={i} className="border-t">
                    <td className="px-3 py-1.5 font-medium">{r.code}</td>
                    <td className="px-3 py-1.5 text-muted-foreground">{r.item?.description ?? (find ? '' : 'checked when saved')}</td>
                    <td className="px-3 py-1.5 text-right">{r.cost == null ? '–' : <Money value={r.cost} />}</td>
                    <td className="px-3 py-1.5"><Badge variant={r.status === 'ok' ? 'success' : r.status === 'no price' ? 'neutral' : 'danger'}>{r.status === 'ok' ? 'OK' : r.status === 'no price' ? 'No price' : 'Not in stock'}</Badge></td>
                  </tr>
                ))}
              </tbody>
            </table>
          </div>
        )}
      </div>
    </Modal>
  )
}

function ValuedStock({ startedAt }: { startedAt: string }) {
  const { hasPermission } = useAuth()
  const canSetup = hasPermission('accounting.setup')
  const [search, setSearch] = useState('')
  const [withoutCost, setWithoutCost] = useState(false)
  const [page, setPage] = useState(1)
  const [editing, setEditing] = useState<ValuedItem | null>(null)
  const { data, isLoading, isError, error } = useValuedItems({ search: search || undefined, without_cost: withoutCost ? 1 : undefined, page })
  const { rows, footer } = useInfiniteRows(data, page, setPage, 'accounting-inventory')
  const reset = (f: () => void) => { f(); setPage(1) }
  const [pasting, setPasting] = useState(false)
  const bulk = useRevalueBulk()
  const copyMissing = async () => {
    const all: ValuedItem[] = []
    for (let p = 1; p < 100; p++) {
      const r = (await api.get<{ data: ValuedItem[]; meta: { last_page: number } }>('/api/accounting/inventory', { params: { without_cost: 1, per_page: 200, page: p } })).data
      all.push(...r.data)
      if (p >= r.meta.last_page) break
    }
    const ok = await copyTable(COPY_HEADER, all.map((r) => [r.code, r.description, r.unit, r.qty, '']))
    notify[ok ? 'success' : 'error'](ok ? `${all.length} barang tanpa harga disalin. Tempel ke Excel, isi kolom Harga, lalu Paste prices.` : 'Clipboard tidak bisa dipakai di browser ini.')
  }

  return (
    <div className="space-y-4">
      <PageHeader title="Inventory Valuation" actions={canSetup && <>
        <Button size="sm" variant="outline" onClick={() => void copyMissing()}><ClipboardCopy className="size-4" /> Copy items without cost</Button>
        <Button size="sm" variant="outline" onClick={() => setPasting(true)}><ClipboardPaste className="size-4" /> Paste prices</Button>
      </>} />
      <div className="grid gap-3 sm:grid-cols-3">
        <div className="rounded-lg border bg-card p-4"><p className="text-xs text-muted-foreground">Inventory value{search || withoutCost ? ' (filtered)' : ''}</p><p className="mt-1 text-2xl font-semibold"><Money value={data?.meta.value} /></p></div>
        <div className="rounded-lg border bg-card p-4"><p className="text-xs text-muted-foreground">Items</p><p className="mt-1 text-2xl font-semibold tabular-nums">{data?.meta.total ?? '–'}</p></div>
        <div className="rounded-lg border bg-card p-4"><p className="text-xs text-muted-foreground">Valuation started</p><p className="mt-1 text-lg font-semibold">{new Date(startedAt).toLocaleString('en-GB', { day: 'numeric', month: 'short', year: 'numeric', hour: '2-digit', minute: '2-digit' })}</p></div>
      </div>
      <FilterBar>
        <Input className="w-full sm:max-w-sm" placeholder="Search item…" value={search} onChange={(e) => reset(() => setSearch(e.target.value))} />
        <label className="flex items-center gap-2 text-sm"><input type="checkbox" checked={withoutCost} onChange={(e) => reset(() => setWithoutCost(e.target.checked))} /> Only items in stock without a cost</label>
      </FilterBar>
      {isError && <p role="alert" className="rounded-md bg-destructive/10 px-3 py-2 text-sm text-destructive">{apiErrorMessage(error)}</p>}
      <div className="overflow-x-auto rounded-lg border bg-card">
        <table className="w-full min-w-[48rem] text-sm">
          <thead className="bg-muted/50 text-left text-xs text-muted-foreground"><tr>
            <th className="px-3 py-2">Item</th><th className="px-3 py-2">Category</th><th className="px-3 py-2 text-right">Qty</th><th className="px-3 py-2 text-right">Average cost</th><th className="px-3 py-2 text-right">Value</th><th className="px-3 py-2" />
          </tr></thead>
          <tbody>
            {isLoading && rows.length === 0 && <tr><td colSpan={6} className="py-6 text-center text-muted-foreground">Loading…</td></tr>}
            {rows.map((r) => (
              <tr key={r.item_id} className="border-t">
                <td className="px-3 py-1.5"><span className="font-medium">{r.code}</span> <span className="text-muted-foreground">{r.description}</span></td>
                <td className="px-3 py-1.5 text-muted-foreground">{r.category ?? '-'}</td>
                <td className="whitespace-nowrap px-3 py-1.5 text-right tabular-nums">{fmtQty(r.qty)} {r.unit}</td>
                <td className={`whitespace-nowrap px-3 py-1.5 text-right ${r.avg_cost <= 0 && r.qty > 0 ? 'text-red-700' : ''}`}><Money value={r.avg_cost} /></td>
                <td className="whitespace-nowrap px-3 py-1.5 text-right"><Money value={r.value} /></td>
                <td className="px-3 py-1.5 text-right">{canSetup && <Button size="sm" variant="outline" onClick={() => setEditing(r)}>Revalue</Button>}</td>
              </tr>
            ))}
            {!isLoading && rows.length === 0 && <tr><td colSpan={6} className="py-6 text-center text-muted-foreground">No item.</td></tr>}
          </tbody>
        </table>
        {footer}
      </div>
      {editing && <RevalueModal item={editing} onClose={() => setEditing(null)} />}
      {pasting && <PasteCostsModal title="Paste new average costs" find={null} withReason busy={bulk.isPending} error={bulk.error ?? undefined}
        onClose={() => setPasting(false)}
        onApply={(list, reason) => bulk.mutate({ reason, rows: list }, {
          onSuccess: (r) => {
            setPasting(false)
            notify.success(`${r.changed} barang direvaluasi${r.journal_number ? ` · jurnal ${r.journal_number}` : ''}${r.unknown.length ? ` · ${r.unknown.length} kode tidak ditemukan: ${r.unknown.slice(0, 10).join(', ')}` : ''}`)
          },
        })} />}
    </div>
  )
}

function RevalueModal({ item, onClose }: { item: ValuedItem; onClose: () => void }) {
  const [cost, setCost] = useState(item.avg_cost ? String(item.avg_cost) : '')
  const [reason, setReason] = useState('')
  const revalue = useRevalue()
  const next = Math.round(item.qty * Number(cost || 0) * 100) / 100
  const submit = () => revalue.mutate({ item: item.item_id, cost: Number(cost || 0), reason }, { onSuccess: onClose })

  return (
    <Modal open onClose={onClose} title={`Revalue ${item.code}`}
      footer={<><Button variant="outline" size="sm" onClick={onClose}>Cancel</Button><Button size="sm" disabled={revalue.isPending || cost === '' || reason.trim().length < 3} onClick={submit}>Save</Button></>}>
      <form className="space-y-3" onSubmit={(e) => { e.preventDefault(); submit() }}>
        <p className="text-sm text-muted-foreground">{item.description} · {fmtQty(item.qty)} {item.unit} in stock</p>
        <div className="space-y-1.5"><Label htmlFor="rv-cost">New average cost per {item.unit ?? 'unit'} *</Label><Input id="rv-cost" type="number" min={0} step="any" value={cost} onChange={(e) => setCost(e.target.value)} /></div>
        <div className="space-y-1.5"><Label htmlFor="rv-reason">Reason *</Label><Input id="rv-reason" value={reason} onChange={(e) => setReason(e.target.value)} placeholder="e.g. harga beli terakhir dari faktur" /></div>
        <p className="text-sm">Value <Money value={item.value} /> → <Money value={next} className="font-semibold" /> (difference <Money value={next - item.value} />, journaled against Revaluation difference)</p>
        {revalue.isError && <p role="alert" className="text-sm text-destructive">{apiErrorMessage(revalue.error)}</p>}
      </form>
    </Modal>
  )
}
