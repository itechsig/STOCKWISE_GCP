import { keepPreviousData, useMutation, useQuery, useQueryClient } from '@tanstack/react-query'
import { api } from '@/lib/api'

/** A Draft Purchase Information: items × vendors whose prices are filled, then set in the Purchase Information. */
export interface DraftSummary {
  id: number
  number: string
  note: string | null
  /** DRAFT with Purchasing · WAITING for the Director's pick · DONE approved (in the Purchase Information) */
  status: 'DRAFT' | 'WAITING' | 'DONE'
  created_by: string | null
  created_at: string | null
  updated_at: string | null
  done_by: string | null
  done_at: string | null
  /** the note given at Set Harga */
  done_note?: string | null
  submitted_by?: string | null
  submitted_at?: string | null
  /** the Director's note when the draft was sent back */
  return_note?: string | null
  items_count: number | null
  vendors_count: number | null
  cells_count: number | null
}

export interface DraftItem {
  id: number; code: string; description: string
  /** open PIs it is in already (it may go into another one too) */
  in_drafts?: string[]
  /** what its prices are per: the purchase unit (the vendors' unit, e.g. KG), else the item's own */
  unit: string | null
  unit_id?: number | null
  /** the item's own (stock) unit */
  stock_unit?: string | null
  stock_unit_id?: number | null
  /** 1 purchase unit = ratio × the stock unit; null when the content varies (counted at every receipt) */
  conversion?: 'FIXED' | 'VARIABLE' | 'UNKNOWN'
  ratio?: number | null
  variable?: boolean
  /** the units a vendor may sell it in: a fixed ratio to the stock unit, or counted at receipt (ratio null) */
  units?: { id: number; code: string; ratio: number | null; variable: boolean }[]
}

export interface Draft extends DraftSummary {
  items: DraftItem[]
  /** each vendor column: one quotation, its tax and number (copied to its prices at Set Harga) */
  vendors: { id: number; name: string; code: string | null; price_type: 'EXCL' | 'NETT'; ppn_rate: number; vendor_ref: string | null }[]
  /** "itemId:vendorId" → price */
  cells: Record<string, number>
  /** "itemId:vendorId" → the vendor's own unit of that crossing (else the item's unit) */
  cell_units?: Record<string, number>
  cell_units_ready?: boolean
  /** "itemId:vendorId" → 1 vendor unit = this many stock units, as the vendor says it (no fixed conversion yet) */
  cell_ratios?: Record<string, number>
  cell_ratios_ready?: boolean
  /** the Director's pick: item id → vendor id */
  chosen: Record<string, number>
  /** "itemId:vendorId" → the vendor's last price updates, newest first */
  updates?: Record<string, import('@/components/purchasing/LastUpdate').PriceUpdate[]>
  /** "itemId:vendorId" → the note of that crossing (with or without a price) */
  notes?: Record<string, string>
  /** false until the notes migration has run */
  notes_ready?: boolean
}

/** What is paid: the price plus its PPN (a nett price has none on top). */
export const paidPrice = (v: Pick<Draft['vendors'][number], 'price_type' | 'ppn_rate'>, price: number) => (v.price_type === 'NETT' ? price : price * (1 + v.ppn_rate / 100))

/** The cheapest vendor of an item by what is paid (null when fewer than two priced it). */
/** The unit of one crossing (the vendor's own, else the item's) and its conversion to the stock unit. */
export function cellUnit(d: Pick<Draft, 'items' | 'cell_units' | 'cell_ratios'>, itemId: number, vendorId: number, override?: number | null) {
  const i = d.items.find((x) => x.id === itemId)!
  const saved = d.cell_units?.[`${itemId}:${vendorId}`] ?? i.unit_id ?? i.stock_unit_id ?? null
  const id = override ?? saved
  const out = cellUnitOf(i, id)
  // no fixed conversion: what the vendor stated for this crossing (it belongs to the unit saved with it)
  const stated = d.cell_ratios?.[`${itemId}:${vendorId}`]
  if (out.ratio == null && stated != null && id === saved) return { ...out, ratio: stated, conversion: 'STATED' }
  return out
}

function cellUnitOf(i: DraftItem, id: number | null) {
  const u = i.units?.find((x) => x.id === id)
  const own = id === i.unit_id
  const isStock = id != null && id === i.stock_unit_id
  return {
    code: i.unit, unit_id: id, stock_unit: i.stock_unit, stock_unit_id: i.stock_unit_id, ...(own ? { unit: i.unit, ratio: i.ratio, conversion: i.conversion } : {}),
    ...(u && !own ? { unit: u.code, ratio: u.ratio, conversion: u.variable ? 'VARIABLE' : 'FIXED' } : {}),
    ...(isStock ? { ratio: 1, conversion: 'FIXED' } : {}),
  } as { unit: string | null; unit_id: number | null; stock_unit?: string | null; stock_unit_id?: number | null; ratio?: number | null; conversion?: string }
}

/** The cheapest by what is paid per stock unit (price + its PPN, over the vendor's unit ratio); a unit counted at receipt is not compared. */
export function lowestVendor(d: Pick<Draft, 'vendors' | 'cells' | 'items' | 'cell_units' | 'cell_ratios'>, itemId: number): number | null {
  const ps = d.vendors.flatMap((v) => {
    const price = d.cells[`${itemId}:${v.id}`]
    if (price == null) return []
    const u = cellUnit(d, itemId, v.id)
    const ratio = u.unit_id === u.stock_unit_id ? 1 : u.ratio
    return ratio ? [{ v: v.id, paid: paidPrice(v, price) / ratio }] : []
  })
  return ps.length < 2 ? null : ps.reduce((a, b) => (b.paid < a.paid ? b : a)).v
}

const KEY = ['price-list', 'drafts']

export function useDrafts(params: { status?: string; search?: string; page?: number }) {
  return useQuery({
    queryKey: [...KEY, 'list', params],
    placeholderData: keepPreviousData,
    queryFn: async () => (await api.get<{ data: DraftSummary[]; meta: { current_page: number; last_page: number; total: number } }>('/api/price-list/drafts', { params })).data,
  })
}

export function useDraft(id: number) {
  return useQuery({ queryKey: [...KEY, id], queryFn: async () => (await api.get<{ data: Draft }>(`/api/price-list/drafts/${id}`)).data.data })
}

/** Master Items no draft holds yet: what a new draft may take. */
export function useAvailableItems(search: string, enabled = true) {
  return useQuery({
    queryKey: [...KEY, 'available', search],
    enabled,
    placeholderData: keepPreviousData,
    queryFn: async () => (await api.get<{ data: DraftItem[] }>('/api/price-list/drafts/available-items', { params: { search: search || undefined, limit: 50 } })).data.data,
  })
}

export function useDraftActions(id?: number) {
  const qc = useQueryClient()
  const done = () => qc.invalidateQueries({ queryKey: KEY })
  const put = (d: Draft) => { qc.setQueryData([...KEY, d.id], d); void done() }
  // the Approval module holds the drafts sent to the Director
  const approvals = () => qc.invalidateQueries({ queryKey: ['item-requests', 'approvals'] })
  return {
    create: useMutation({
      mutationFn: async (body: { item_ids: number[]; vendor_ids: number[]; note?: string | null }) => (await api.post<{ data: Draft }>('/api/price-list/drafts', body)).data.data,
      meta: { successMessage: 'Draft Purchase Information created.' },
      onSuccess: put,
    }),
    addItems: useMutation({
      mutationFn: async (itemIds: number[]) => (await api.post<{ data: Draft }>(`/api/price-list/drafts/${id}/items`, { item_ids: itemIds })).data.data,
      onSuccess: put,
    }),
    addVendors: useMutation({
      mutationFn: async (vendorIds: number[]) => (await api.post<{ data: Draft }>(`/api/price-list/drafts/${id}/vendors`, { vendor_ids: vendorIds })).data.data,
      onSuccess: put,
    }),
    removeItem: useMutation({
      mutationFn: async (itemId: number) => (await api.delete<{ data: Draft }>(`/api/price-list/drafts/${id}/items/${itemId}`)).data.data,
      onSuccess: put,
    }),
    /** the unit an item is priced in (the vendors' unit); `estimate` is the ratio of a fixed one the item does not know yet */
    setItemUnit: useMutation({
      mutationFn: async ({ itemId, ...body }: { itemId: number; unit_id: number | null; estimate?: number | null }) =>
        (await api.put<{ data: Draft }>(`/api/price-list/drafts/${id}/items/${itemId}/unit`, body)).data.data,
      meta: { successMessage: false },
      onSuccess: put,
    }),
    removeVendor: useMutation({
      mutationFn: async (vendorId: number) => (await api.delete<{ data: Draft }>(`/api/price-list/drafts/${id}/vendors/${vendorId}`)).data.data,
      onSuccess: put,
    }),
    setVendorTerms: useMutation({
      mutationFn: async ({ vendorId, ...body }: { vendorId: number; price_type: 'EXCL' | 'NETT'; ppn_rate: number | null; vendor_ref: string | null }) =>
        (await api.put<{ data: Draft }>(`/api/price-list/drafts/${id}/vendors/${vendorId}`, body)).data.data,
      meta: { successMessage: false },
      onSuccess: put,
    }),
    setNote: useMutation({
      mutationFn: async (body: { item_id: number; vendor_id: number; note: string | null }) => (await api.put(`/api/price-list/drafts/${id}/notes`, body)).data,
      onSuccess: () => qc.invalidateQueries({ queryKey: [...KEY, id] }),
    }),
    setCell: useMutation({
      mutationFn: async (body: { item_id: number; vendor_id: number; price: number | null; unit_id?: number | null; ratio?: number | null }) => (await api.put(`/api/price-list/drafts/${id}/cells`, body)).data,
      onSuccess: () => qc.invalidateQueries({ queryKey: [...KEY, id] }),
    }),
    /** Purchasing → the Director */
    submit: useMutation({
      mutationFn: async (note?: string | null) => (await api.post<{ data: Draft }>(`/api/price-list/drafts/${id}/submit`, { note: note || null })).data.data,
      meta: { successMessage: 'Sent to the Director.' },
      onSuccess: (d) => { put(d); void approvals() },
    }),
    /** the Director picks the vendor of an item */
    choose: useMutation({
      mutationFn: async (body: { item_id: number; vendor_id: number }) => (await api.put<{ data: Draft }>(`/api/price-list/drafts/${id}/choice`, body)).data.data,
      meta: { successMessage: false },
      onSuccess: put,
    }),
    approve: useMutation({
      mutationFn: async (note?: string | null) => (await api.post<{ data: Draft }>(`/api/price-list/drafts/${id}/approve`, { note: note || null })).data.data,
      meta: { successMessage: 'Approved: prices set in the Purchase Information.' },
      onSuccess: (d) => { put(d); void qc.invalidateQueries({ queryKey: ['price-list'] }); void approvals() },
    }),
    sendBack: useMutation({
      mutationFn: async (note: string) => (await api.post<{ data: Draft }>(`/api/price-list/drafts/${id}/return`, { note })).data.data,
      meta: { successMessage: 'Returned to Purchasing.' },
      onSuccess: (d) => { put(d); void approvals() },
    }),
    remove: useMutation({
      mutationFn: async () => (await api.delete(`/api/price-list/drafts/${id}`)).data,
      meta: { successMessage: 'Draft deleted.' },
      onSuccess: done,
    }),
  }
}
