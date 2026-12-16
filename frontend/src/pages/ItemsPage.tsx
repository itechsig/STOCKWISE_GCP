import { useEffect, useMemo, useState } from 'react'
import { useSearchParams } from 'react-router-dom'
import { Columns3, Eye, Package, Pencil, Trash2, Plus, Sparkles } from 'lucide-react'
import { useAccurateCategoryOptions, useDeleteItem, useItemOptions, useItems, useUnits, useWarehouses } from '@/features/inventory/api'
import { useAuth } from '@/auth/AuthContext'
import { apiErrorMessage } from '@/lib/api'
import { ItemFormModal } from '@/components/ItemFormModal'
import { SmartSearchModal } from '@/components/items/SmartSearchModal'
import { ItemNamesCell } from '@/components/items/ItemNames'
import { ItemHistoryModal } from '@/components/ItemHistoryModal'
import { ItemSerialsModal } from '@/components/ItemSerialsModal'
import { ExportBar } from '@/components/export/ExportBar'
import { PageHeader } from '@/components/PageHeader'
import { DataTable, type Column } from '@/components/DataTable'
import { cn } from '@/lib/utils'
import { RangeFilter } from '@/components/RangeFilter'
import { rangeParams, type Range } from '@/lib/range'
import { Badge, PriorityBadge, StatusBadge } from '@/components/ui/badge'
import { Button } from '@/components/ui/button'
import { Input } from '@/components/ui/input'
import type { Item } from '@/types/inventory'
import { useInfiniteRows } from '@/components/InfiniteRows'
import { confirmDialog } from '@/components/ui/confirm'
import { FilterBar } from '@/components/FilterBar'

const HIDDEN_COLUMNS_STORAGE_KEY = 'stockwise:items-hidden-columns'

function loadHiddenColumns(): Set<string> {
  try {
    const raw = localStorage.getItem(HIDDEN_COLUMNS_STORAGE_KEY)
    return raw ? new Set(JSON.parse(raw) as string[]) : new Set()
  } catch {
    return new Set()
  }
}

export function ItemsPage() {
  const { hasPermission } = useAuth()
  // ?search=<kode> — opened from a link elsewhere (e.g. Hasil Produk in Manufaktur)
  const [params] = useSearchParams()
  const urlSearch = params.get('search') ?? ''
  // ?kind=BARANG|JASA — the sidebar's Master Produk › Barang / Jasa
  const [, setParams] = useSearchParams()
  const kind = (params.get('kind') ?? '').toUpperCase()
  const setKind = (k: string) => setParams((p) => { const n = new URLSearchParams(p); if (k) n.set('kind', k); else n.delete('kind'); return n }, { replace: true })
  const [search, setSearch] = useState(urlSearch)
  useEffect(() => setSearch(urlSearch), [urlSearch])
  const [status, setStatus] = useState('')
  const [induk, setInduk] = useState('')
  const [anak1, setAnak1] = useState('')
  const [anak2, setAnak2] = useState('')
  const [anak3, setAnak3] = useState('')
  const [unitId, setUnitId] = useState('')
  const [warehouseId, setWarehouseId] = useState('')
  const [manageSn, setManageSn] = useState('')
  const [brand, setBrand] = useState('')
  const [smartOpen, setSmartOpen] = useState(false)
  // number ranges (from–to) of the QTY / Available / Lead Time columns
  const [qtyRange, setQtyRange] = useState<Range>({ min: '', max: '' })
  const [availRange, setAvailRange] = useState<Range>({ min: '', max: '' })
  const [ltRange, setLtRange] = useState<Range>({ min: '', max: '' })
  const [page, setPage] = useState(1)
  const [formOpen, setFormOpen] = useState(false)
  const [editing, setEditing] = useState<Item | null>(null)
  const [historyItem, setHistoryItem] = useState<Item | null>(null)
  const [serialItem, setSerialItem] = useState<Item | null>(null)
  const [err, setErr] = useState<string | null>(null)
  const del = useDeleteItem()
  const { data: branches } = useAccurateCategoryOptions()
  const { data: units } = useUnits()
  const { data: warehouses } = useWarehouses()

  // Filter kategori bertingkat dibangun client-side dari daftar cabang nyata
  // (accurate_category_anak_1/2/3) — sama seperti CategoryPicker.tsx untuk
  // tree Excel. Kategori Induk BUKAN bagian dari tingkatan anak_1/2/3 (itu
  // diturunkan dari 3 huruf depan kode barang, sistem klasifikasi yang
  // berbeda) — jadi dropdown-nya independen, tidak cascading ke anak_1/2/3.
  // the fixed Kategori Induk list (same as the item form), plus any other value the data still has
  const { data: itemOptions } = useItemOptions()
  const indukOptions = useMemo(() => {
    const fixed = itemOptions?.induk ?? []
    const extra = [...new Set(branches?.map((b) => b.accurate_category_induk).filter((v): v is string => v != null && !fixed.includes(v)) ?? [])].sort()
    return [...fixed, ...extra]
  }, [branches, itemOptions])
  const anak1Options = useMemo(
    () => [...new Set(branches?.map((b) => b.accurate_category_anak_1).filter((v): v is string => v != null) ?? [])].sort(),
    [branches]
  )
  const anak2Options = useMemo(
    () =>
      [
        ...new Set(
          branches?.filter((b) => b.accurate_category_anak_1 === anak1).map((b) => b.accurate_category_anak_2) ?? []
        ),
      ].filter((v): v is string => v != null).sort(),
    [branches, anak1]
  )
  const anak3Options = useMemo(
    () =>
      [
        ...new Set(
          branches
            ?.filter((b) => b.accurate_category_anak_1 === anak1 && b.accurate_category_anak_2 === anak2)
            .map((b) => b.accurate_category_anak_3) ?? []
        ),
      ].filter((v): v is string => v != null).sort(),
    [branches, anak1, anak2]
  )

  function pickAnak1(v: string) {
    setAnak1(v)
    setAnak2('')
    setAnak3('')
    setPage(1)
  }

  function pickAnak2(v: string) {
    setAnak2(v)
    setAnak3('')
    setPage(1)
  }

  const activeFilters = {
    search: search || undefined,
    product_kind: kind || undefined,
    status: (kind !== 'JASA' && status) || undefined,
    accurate_category_induk: induk || undefined,
    accurate_category_anak_1: anak1 || undefined,
    accurate_category_anak_2: anak2 || undefined,
    accurate_category_anak_3: anak3 || undefined,
    // the filters about units and stock are not there for services
    unit_id: unitId && kind !== 'JASA' ? Number(unitId) : undefined,
    warehouse_id: warehouseId && kind !== 'JASA' ? Number(warehouseId) : undefined,
    manage_sn: (kind !== 'JASA' && manageSn) || undefined,
    brand: brand || undefined,
    ...(kind !== 'JASA' ? { ...rangeParams('qty', qtyRange), ...rangeParams('available', availRange) } : {}),
    ...rangeParams('lead_time', ltRange),
  }

  const { data, isLoading, isError } = useItems({ ...activeFilters, page, per_page: 25 })
  // scroll to the end instead of Sebelumnya/Berikutnya (pages appended while scrolling)
  const { rows: scrollRows, footer: scrollFooter } = useInfiniteRows(data, page, setPage)

  const canEdit = hasPermission('item.update')
  const canDelete = hasPermission('item.delete')

  function openCreate() {
    setEditing(null)
    setFormOpen(true)
  }

  function openEdit(item: Item) {
    setEditing(item)
    setFormOpen(true)
  }

  useEffect(() => setPage(1), [kind])

  async function remove(item: Item) {
    if (!(await confirmDialog(`Delete product ${item.code} — ${item.description}?`))) return
    setErr(null)
    del.mutate(item.id, { onError: (e) => setErr(apiErrorMessage(e)) })
  }

  // a service has no unit and no stock: nothing of those on its list, a dash on the list of everything
  const services = kind === 'JASA'
  const STOCK_COLUMNS = ['unit', 'qty', 'forecast', 'blueprint', 'gudang', 'rak', 'blueprint_img', 'blueprint_pdf', 'available', 'ss', 'min_pr', 'status', 'priority']

  const allColumns: Column<Item>[] = [
    {
      key: 'code',
      header: 'Product Code',
      // Menempel (sticky) di kiri — tetap terlihat tanpa harus geser tabel ke
      // kanan, supaya kode barang & ikon histori selalu kelihatan di antara
      // banyak kolom kategori/analisis di sebelah kanannya.
      className: 'sticky left-0 z-10 whitespace-nowrap border-r bg-muted',
      cell: (r) => (
        <div className="flex items-center gap-2">
          <span className="text-[13px]">{r.code}</span>
          {r.search_relevance && <span className={cn('rounded px-1 text-[10px] font-medium', ['Exact code', 'Exact name', 'Same size'].includes(r.search_relevance) ? 'bg-emerald-50 text-emerald-700' : r.search_relevance === 'Partly matching' ? 'bg-amber-50 text-amber-800' : 'bg-slate-100 text-slate-600')}
            title="Why this item matched the search">{r.search_relevance}</span>}
          {r.manage_sn && (
            <button type="button" onClick={(e) => { e.stopPropagation(); setSerialItem(r) }}
              className="rounded bg-violet-100 px-1 text-[10px] font-semibold text-violet-700 hover:bg-violet-200" title="View serial numbers" aria-label={`View serial numbers ${r.code}`}>SN</button>
          )}
          <button
            className="text-muted-foreground hover:text-primary"
            onClick={(e) => { e.stopPropagation(); setHistoryItem(r) }}
            title="View item history"
            aria-label="View item history"
          >
            <Eye className="size-4" />
          </button>
        </div>
      ),
    },
    {
      key: 'kind',
      header: 'Type',
      className: 'whitespace-nowrap',
      cell: (r) => <Badge variant={r.product_kind === 'JASA' ? 'warning' : r.product_kind === 'LIQUID' ? 'default' : 'neutral'}>{r.product_kind === 'JASA' ? 'Services' : r.product_kind === 'LIQUID' ? 'Liquid' : 'Item'}</Badge>,
    },
    { key: 'induk', header: 'Main Category', className: 'whitespace-nowrap', cell: (r) => r.category_breakdown?.induk ?? '—' },
    { key: 'anak1', header: 'Sub Category 1', className: 'whitespace-nowrap', cell: (r) => r.category_breakdown?.anak_1 ?? '—' },
    { key: 'anak2', header: 'Sub Category 2', className: 'whitespace-nowrap', cell: (r) => r.category_breakdown?.anak_2 ?? '—' },
    { key: 'anak3', header: 'Sub Category 3', className: 'whitespace-nowrap', cell: (r) => r.category_breakdown?.anak_3 ?? '—' },
    { key: 'description', header: 'Product Description', className: 'whitespace-nowrap', cell: (r) => r.description },
    { key: 'unit', header: 'UOM', className: 'whitespace-nowrap', cell: (r) => (r.product_kind === 'JASA' ? '—' : r.unit?.code ?? '—') },
    {
      key: 'qty',
      header: 'QTY',
      className: 'whitespace-nowrap',
      cell: (r) => {
        if (r.product_kind === 'JASA') return '—'
        const q = r.stock_qty ?? r.accurate_qty_onhand
        return q != null ? <span className="tabular-nums">{q}</span> : '—'
      },
    },
    {
      key: 'forecast',
      header: 'Forecast',
      className: 'whitespace-nowrap',
      cell: (r) => {
        if (r.forecast_qty == null || r.product_kind === 'JASA') return '—'
        const inc = r.incoming
        const parts = [inc?.ppb ? `+${inc.ppb} Purchase Request` : '', inc?.po ? `+${inc.po} PO` : ''].filter(Boolean)
        return (
          <span className="tabular-nums" title={inc?.total ? `QTY ${r.stock_qty ?? 0} + ${parts.join(' ')} (already approved): ${inc.docs.join(', ')}` : undefined}>
            {r.forecast_qty}
            {parts.length > 0 && <span className="ml-1 text-xs text-muted-foreground">({parts.join(', ')})</span>}
          </span>
        )
      },
    },
    {
      key: 'blueprint',
      header: 'Needs Blueprint?',
      className: 'whitespace-nowrap',
      cell: (r) => <Badge variant={r.needs_blueprint ? 'warning' : 'neutral'}>{r.needs_blueprint ? 'Yes' : 'No'}</Badge>,
    },
    { key: 'alias', header: 'Alias', cell: (r) => <ItemNamesCell names={r.names} /> },
    { key: 'gudang', header: 'Warehouse Location', className: 'whitespace-nowrap', cell: (r) => r.default_warehouse?.code ?? '—' },
    { key: 'rak', header: 'Rack Location', className: 'whitespace-nowrap', cell: (r) => r.default_location?.code ?? '—' },
    {
      key: 'blueprint_img',
      header: 'Blueprint IMG',
      className: 'whitespace-nowrap',
      cell: (r) => (r.blueprint_img_path ? <span className="text-[13px]">{r.blueprint_img_path}</span> : '—'),
    },
    {
      key: 'blueprint_pdf',
      header: 'Blueprint Detail PDF',
      className: 'whitespace-nowrap',
      cell: (r) => (r.blueprint_pdf_path ? <span className="text-[13px]">{r.blueprint_pdf_path}</span> : '—'),
    },
    { key: 'lt', header: 'Lead Time', className: 'whitespace-nowrap', cell: (r) => (r.lead_time_days != null ? `${r.lead_time_days} hr` : '—') },
    {
      key: 'available',
      header: 'Available',
      className: 'whitespace-nowrap',
      cell: (r) =>
        r.analysis && r.product_kind !== 'JASA'
          ? r.analysis.stock_known
            ? r.analysis.available
            : <span className="text-muted-foreground">UNKNOWN</span>
          : '—',
    },
    { key: 'ss', header: 'Safety Stock', className: 'whitespace-nowrap', cell: (r) => r.analysis?.safety_stock ?? r.safety_stock ?? '—' },
    { key: 'min_pr', header: 'MIN PR', className: 'whitespace-nowrap', cell: (r) => r.min_pr ?? '—' },
    { key: 'status', header: 'Status', className: 'whitespace-nowrap', cell: (r) => (r.analysis ? <StatusBadge status={r.analysis.status} /> : '—') },
    { key: 'priority', header: 'Priority', className: 'whitespace-nowrap', cell: (r) => (r.analysis ? <PriorityBadge level={r.analysis.priority_level} /> : '—') },
    ...(canEdit || canDelete
      ? [
          {
            key: 'actions',
            header: '',
            cell: (r: Item) => (
              <div className="flex items-center gap-2">
                {canEdit && (
                  <button className="text-muted-foreground hover:text-primary" onClick={() => openEdit(r)} aria-label="Edit">
                    <Pencil className="size-4" />
                  </button>
                )}
                {canDelete && (
                  <button className="text-muted-foreground hover:text-destructive" onClick={() => remove(r)} aria-label="Delete">
                    <Trash2 className="size-4" />
                  </button>
                )}
              </div>
            ),
          } satisfies Column<Item>,
        ]
      : []),
  ]

  const columns = services ? allColumns.filter((c) => !STOCK_COLUMNS.includes(c.key)) : allColumns

  const [hiddenCols, setHiddenCols] = useState<Set<string>>(loadHiddenColumns)
  const [colMenuOpen, setColMenuOpen] = useState(false)

  useEffect(() => {
    try {
      localStorage.setItem(HIDDEN_COLUMNS_STORAGE_KEY, JSON.stringify([...hiddenCols]))
    } catch {
      // localStorage tidak tersedia (mode privat, dll) — abaikan, cukup tidak persisten.
    }
  }, [hiddenCols])

  function toggleColumn(key: string) {
    setHiddenCols((prev) => {
      const next = new Set(prev)
      if (next.has(key)) next.delete(key)
      else next.add(key)
      return next
    })
  }

  // Kode Barang, Histori & kolom aksi selalu tampil — sisanya bisa disembunyikan.
  const ALWAYS_VISIBLE = ['code', 'history', 'actions']
  const toggleableColumns = columns.filter((c) => !ALWAYS_VISIBLE.includes(c.key))
  const visibleColumns = columns.filter((c) => ALWAYS_VISIBLE.includes(c.key) || !hiddenCols.has(c.key))

  return (
    <div className="space-y-4">
      <PageHeader
        title={kind === 'JASA' ? 'Master Data · Services' : kind === 'BARANG' ? 'Master Data · Items' : kind === 'LIQUID' ? 'Master Data · Liquid' : 'Master Data · Items & Services'}
        subtitle={`${data ? `${data.meta.total.toLocaleString('id-ID')} product` : 'Loading…'} — ${services ? 'services: no unit, no stock' : 'items (with stock) and services, with their categories'}`}
        icon={<Package className="size-5" />}
        actions={
          <div className="flex flex-wrap items-center gap-2">
            <ExportBar dataset="items" filters={activeFilters} filenameBase="master-produk" viewPermission="report.items" />
            {hasPermission('item.create') && (
              <Button size="sm" onClick={openCreate}>
                <Plus className="size-4" />
                Add Product
              </Button>
            )}
          </div>
        }
      />

      {/* Semua / Barang / Jasa */}
      <div className="inline-flex rounded-lg border bg-card p-0.5" role="tablist" aria-label="Product type">
        {([['', 'All'], ['BARANG', 'Item'], ['LIQUID', 'Liquid'], ['JASA', 'Services']] as const).map(([k, label]) => (
          <button key={k || 'all'} type="button" role="tab" aria-selected={kind === k} onClick={() => setKind(k)}
            className={kind === k ? 'rounded-md bg-primary/10 px-4 py-1.5 text-sm font-medium text-primary' : 'rounded-md px-4 py-1.5 text-sm text-muted-foreground hover:bg-muted hover:text-foreground'}>
            {label}
          </button>
        ))}
      </div>

      {/* the column picker stays in sight on a phone too (not folded behind "Filter") */}
      <FilterBar end={
        <div className="relative">
          <Button size="sm" variant="outline" onClick={() => setColMenuOpen((v) => !v)}>
            <Columns3 className="size-4" />
            Columns
          </Button>
          {colMenuOpen && (
            <>
              <div className="fixed inset-0 z-10" onClick={() => setColMenuOpen(false)} />
              <div className="absolute right-0 z-20 mt-1 max-h-80 w-64 overflow-y-auto rounded-lg border bg-card p-1.5 shadow-lg">
                {toggleableColumns.map((c) => (
                  <label key={c.key} className="flex items-center gap-2 rounded px-2 py-1.5 text-sm hover:bg-muted/60">
                    <input
                      type="checkbox"
                      checked={!hiddenCols.has(c.key)}
                      onChange={() => toggleColumn(c.key)}
                    />
                    {c.header}
                  </label>
                ))}
              </div>
            </>
          )}
        </div>
      }>
        <Input
          placeholder="Search code / description…"
          className="max-w-xs"
          value={search}
          onChange={(e) => {
            setSearch(e.target.value)
            setBrand('')
            setPage(1)
          }}
        />
        <Button size="sm" variant="outline" className="h-9" onClick={() => setSmartOpen(true)} title="Brands, item count and total stock of a specification">
          <Sparkles className="size-4" />
          Smart Search
        </Button>
        <select
          className="h-9 max-w-full rounded-md border border-input bg-card px-3 text-sm"
          value={induk}
          onChange={(e) => {
            setInduk(e.target.value)
            setPage(1)
          }}
        >
          <option value="">All Main Categories</option>
          {indukOptions.map((c) => (
            <option key={c} value={c}>
              {c}
            </option>
          ))}
        </select>
        <select
          className="h-9 max-w-full rounded-md border border-input bg-card px-3 text-sm"
          value={anak1}
          onChange={(e) => pickAnak1(e.target.value)}
        >
          <option value="">All Sub Category 1</option>
          {anak1Options.map((c) => (
            <option key={c} value={c}>
              {c}
            </option>
          ))}
        </select>
        <select
          className="h-9 max-w-full rounded-md border border-input bg-card px-3 text-sm disabled:bg-muted disabled:text-muted-foreground"
          value={anak2}
          disabled={!anak1 || anak2Options.length === 0}
          onChange={(e) => pickAnak2(e.target.value)}
        >
          <option value="">All Sub Category 2</option>
          {anak2Options.map((c) => (
            <option key={c} value={c}>
              {c}
            </option>
          ))}
        </select>
        <select
          className="h-9 max-w-full rounded-md border border-input bg-card px-3 text-sm disabled:bg-muted disabled:text-muted-foreground"
          value={anak3}
          disabled={!anak2 || anak3Options.length === 0}
          onChange={(e) => {
            setAnak3(e.target.value)
            setPage(1)
          }}
        >
          <option value="">All Sub Category 3</option>
          {anak3Options.map((c) => (
            <option key={c} value={c}>
              {c}
            </option>
          ))}
        </select>
        {!services && <>
        <select
          className="h-9 max-w-full rounded-md border border-input bg-card px-3 text-sm"
          value={unitId}
          onChange={(e) => {
            setUnitId(e.target.value)
            setPage(1)
          }}
        >
          <option value="">All UOM</option>
          {units?.map((u) => (
            <option key={u.id} value={u.id}>
              {u.code}
            </option>
          ))}
        </select>
        <select
          className="h-9 max-w-full rounded-md border border-input bg-card px-3 text-sm"
          value={warehouseId}
          onChange={(e) => {
            setWarehouseId(e.target.value)
            setPage(1)
          }}
        >
          <option value="">All Warehouses</option>
          {warehouses?.map((w) => (
            <option key={w.id} value={w.id}>
              {w.name}
            </option>
          ))}
        </select>
        <select
          className="h-9 max-w-full rounded-md border border-input bg-card px-3 text-sm"
          value={status}
          onChange={(e) => {
            setStatus(e.target.value)
            setPage(1)
          }}
        >
          <option value="">All statuses</option>
          <option value="AMAN">Safe</option>
          <option value="TIDAK_AMAN">Unsafe</option>
          <option value="BEP">Out of Stock (BEP)</option>
        </select>
        <select
          className="h-9 max-w-full rounded-md border border-input bg-card px-3 text-sm"
          value={manageSn}
          aria-label="Serial number"
          onChange={(e) => {
            setManageSn(e.target.value)
            setPage(1)
          }}
        >
          <option value="">With / without SN</option>
          <option value="1">Uses serial number (SN)</option>
          <option value="0">No serial number</option>
        </select>
        </>}
        {!services && <RangeFilter label="QTY" value={qtyRange} onChange={(v) => { setQtyRange(v); setPage(1) }} />}
        {!services && <RangeFilter label="Available" value={availRange} onChange={(v) => { setAvailRange(v); setPage(1) }} />}
        <RangeFilter label="Lead Time" unit="days" step="1" value={ltRange} onChange={(v) => { setLtRange(v); setPage(1) }} />
      </FilterBar>

      {search && ((data?.meta.search?.brands.length ?? 0) > 0 || brand) && (
        <div className="flex flex-wrap items-center gap-1.5 text-xs" aria-label="Brands">
          <span className="text-muted-foreground">Brand:</span>
          <button type="button" onClick={() => { setBrand(''); setPage(1) }} className={cn('rounded-full border px-2.5 py-0.5', !brand ? 'border-primary bg-primary/10 text-primary' : 'bg-card hover:bg-muted')}>All</button>
          {(brand ? [brand] : data?.meta.search?.brands ?? []).map((b) => (
            <button key={b} type="button" onClick={() => { setBrand(brand === b ? '' : b); setPage(1) }}
              className={cn('rounded-full border px-2.5 py-0.5', brand === b ? 'border-primary bg-primary/10 text-primary' : 'bg-card hover:bg-muted')}>{b}</button>
          ))}
          <span className="text-muted-foreground">· read from the item name</span>
        </div>
      )}
      {isError && <p className="text-sm text-destructive">Failed to load data.</p>}
      {err && <p className="text-sm text-destructive">{err}</p>}

      <DataTable
        columns={visibleColumns}
        rows={scrollRows}
        notes={{ entity: 'item' }} rowKey={(r) => r.id}
        isLoading={isLoading}
        containerClassName="max-h-[65vh] overflow-y-auto"
        emptyText={search ? `No item matches “${search}”. Try fewer words, another spelling (e.g. 7.50-16 or 750 R16), or the item code.` : undefined}
        stickyHeader
        footer={scrollFooter}
      />

      <ItemFormModal open={formOpen} onClose={() => setFormOpen(false)} item={editing} initial={kind === 'JASA' || kind === 'LIQUID' ? { kind } : undefined} />
      {smartOpen && <SmartSearchModal open onClose={() => setSmartOpen(false)} />}
      <ItemSerialsModal item={serialItem} onClose={() => setSerialItem(null)} />
      {historyItem && (
        <ItemHistoryModal
          itemId={historyItem.id}
          itemCode={historyItem.code}
          itemDescription={historyItem.description}
          onClose={() => setHistoryItem(null)}
        />
      )}
    </div>
  )
}
