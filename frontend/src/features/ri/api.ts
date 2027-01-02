import { keepPreviousData, useMutation, useQuery, useQueryClient } from '@tanstack/react-query'
import { api } from '@/lib/api'
import type { Paginated } from '@/types/inventory'

/** RI — mirror of Accurate APINV (header) + APITMDET (item lines), one row per line. Mostly read-only, bisa juga dibuat manual. */
export interface Ri {
  id: number
  no_ri: string | null
  tgl_ri: string | null
  /** true untuk RI yang dibuat manual di Stockwise (bukan Sync Accurate). */
  is_manual: boolean
  divisi: string | null
  /** where it comes from: PO, BEKAS (pengembalian bekas), MANUAL, ACCURATE (Accurate RI without PO) */
  sumber?: RiSource | 'ACCURATE'
  /** BEKAS: the Tracking Pengembalian Bekas row it brought back */
  used_return_row_id?: number | null
  vendor: string | null
  /** Resolved `vendors` row id — same one PO sync creates/uses for this Accurate vendor. */
  vendor_id?: number | null
  no_po: string | null
  shipdate: string | null
  kode_barang: string | null
  deskripsi_barang: string | null
  kuantitas: number | null
  satuan: string | null
  /** the ratio of this receipt (stock_qty ÷ kuantitas): never a factor of the item */
  unit_ratio?: number
  base_satuan?: string | null
  /** exactly what went into stock (null: a receipt from before, kuantitas × unit_ratio) */
  stock_qty?: number | null
  conversion_mode?: 'FIXED' | 'VARIABLE' | 'MANUAL' | null
  conversion_note?: string | null
  recorded_by?: { name: string | null; at: string | null } | null
  packages?: { seq: number; qty: number; counted: number; note: string | null }[]
  item_id?: number | null
  harga_satuan: number | null
  /** from the Accurate Department of the line (format since Sept 2026), else ITEMRESERVED3 */
  pemeriksa: string | null
  lokasi_gudang?: string | null
  lokasi_rak?: string | null
  /** template "RI [A5]": No. Surat Jalan [Invoice Number], Pengirim [Ship Via], FOB, No. PPB [Request No], No. Seri [SNLine] */
  no_surat_jalan?: string | null
  pengirim?: string | null
  fob?: string | null
  no_ppb?: string | null
  no_seri?: string | null
  keterangan: string | null
  /** Resolved one hop further back than source_po — the PPB date for the PO line this RI received against (full PPB -> PO -> RI chain). */
  tgl_ppb?: string | null
  /** Accurate's own APITMDET.POID/POSEQ chain — the PO line this RI line received against, if any (only ~46% of RI lines have one; the rest are internal stock-take style receipts with no PO). */
  source_po?: { purchase_order_id: number; purchase_order_item_id: number; number: string | null; date: string | null } | null
  accurate_synced_at: string | null
  /** proof photos of a manual RI (foto1..foto3), on its detail */
  photos?: string[]
  /** documents of the RI (surat jalan / invoice, slots doc1..doc3, photo or PDF), on its detail */
  documents?: { slot: string; file_name: string | null; mime: string | null }[]
  /** every line of the same RI document, on its detail */
  lines?: { id: number; kode_barang: string | null; deskripsi_barang: string | null; kuantitas: number | null; satuan: string | null; unit_ratio?: number; base_satuan?: string | null; stock_qty?: number | null; conversion_mode?: Ri['conversion_mode']; conversion_note?: string | null; harga_satuan: number | null; no_seri: string | null; no_po: string | null; no_ppb: string | null; photos?: string[] }[]
  created_at: string
  updated_at: string
}

export type RiSource = 'PO' | 'BEKAS' | 'MANUAL' | 'MO'
/** the sources a new Receipt may have; BEKAS is off for now (older Receipts keep it) */
export const RI_NEW_SOURCES: RiSource[] = ['PO', 'MO', 'MANUAL']

export const RI_SOURCE: Record<RiSource | 'ACCURATE', string> = {
  PO: 'From PO', BEKAS: 'Pengembalian bekas', MANUAL: 'Manual', ACCURATE: 'Accurate (tanpa PO)', MO: 'Leftover from MO',
}

/** Leftover material of an MO in production, waiting to come back to the warehouse */
export interface RiMoLeftover { id: number; mo_id: number; mo_number: string; mo_product: string; item_id: number; kode_barang: string | null; deskripsi: string | null; satuan: string | null; estimate: number; received: number; manage_sn?: boolean }

export function useRiMoLeftovers(search: string, enabled: boolean) {
  return useQuery({
    queryKey: ['ri', 'mo-leftovers', search],
    enabled,
    queryFn: async () => (await api.get<{ data: RiMoLeftover[] }>('/api/ri/mo-leftovers', { params: { search: search || undefined } })).data.data,
  })
}

export function useRiList(params: {
  search?: string
  divisi?: string
  sumber?: string
  vendor?: string
  date_from?: string
  date_to?: string
  page?: number
}) {
  return useQuery({
    queryKey: ['ri', params],
    queryFn: async () => (await api.get<Paginated<Ri>>('/api/ri', { params })).data,
    placeholderData: keepPreviousData,
  })
}

/** Distinct vendor text values actually in the RI data — not every row resolves to a `vendors` master row, so options come from the data itself. */
export function useRiVendorOptions() {
  return useQuery({
    queryKey: ['ri', 'vendor-options'],
    queryFn: async () => (await api.get<{ data: string[] }>('/api/ri/vendor-options')).data.data,
    staleTime: 5 * 60_000,
  })
}

/** The active warehouses a receipt can put its goods in. */
export function useRiWarehouses(enabled = true) {
  return useQuery({
    queryKey: ['ri', 'warehouses'],
    enabled,
    staleTime: 5 * 60_000,
    queryFn: async () => (await api.get<{ data: { id: number; code: string; name: string }[] }>('/api/ri/warehouses')).data.data,
  })
}

/** Where an item is kept (Product Master): null = not in the master, warehouse_id null = no warehouse set yet. */
export function useItemWarehouse(code: string, enabled: boolean) {
  return useQuery({
    queryKey: ['ri', 'item-warehouse', code], enabled: enabled && code.length >= 2, staleTime: 30_000,
    queryFn: async () => (await api.get<{ data: { warehouse_id: number | null } | null }>('/api/ri/item-warehouse', { params: { code } })).data.data,
  })
}

/** Payload untuk membuat RI manual (penerimaan barang yang tidak lewat Accurate). */
export interface RiCreatePayload extends CountPayload {
  client_key?: string
  /** where the goods go (empty: the item's default warehouse, else the first) */
  warehouse_id?: number | null
  /** asked and answered: the item is kept in another warehouse */
  warehouse_checked?: boolean
  /** confirmed: not the same as a recent look-alike (App\Support\DuplicateGuard) */
  allow_duplicate?: boolean
  divisi: 'NA' | 'ATK' | 'NV'
  vendor?: string | null
  no_po?: string | null
  no_surat_jalan?: string | null
  kode_barang?: string | null
  deskripsi_barang: string
  kuantitas: number
  satuan?: string | null
  harga_satuan?: number | null
  /** one per unit, all or none */
  serials?: string[]
  pemeriksa?: string | null
  tgl_ri?: string | null
  keterangan?: string | null
  /** goods of a STOCKWISE PO line (maybe part of it) */
  purchase_order_item_id?: number | null
  sumber: RiSource
  /** BEKAS: the used goods coming back (Tracking Pengembalian Bekas row) */
  used_return_row_id?: number | null
  /** MO: the leftover material of the MO coming back (the quantity is what really came back) */
  mrp_leftover_id?: number | null
  /** goods replacing a returned line (Purchase Return) */
  purchase_return_line_id?: number | null
  /** 1 to 3 proof photos (JPEG data URLs) */
  photos: string[]
}

/** One proof photo of a RI, fetched with the session (an object URL). */
export function useRiPhoto(id: number, slot: string) {
  return useQuery({
    queryKey: ['ri', id, 'photo', slot],
    staleTime: Infinity,
    queryFn: async () => URL.createObjectURL((await api.get(`/api/ri/${id}/photo/${slot}`, { responseType: 'blob' })).data as Blob),
  })
}

export function useCreateRi() {
  const qc = useQueryClient()
  return useMutation({
    mutationFn: async (payload: RiCreatePayload) => (await api.post<{ data: Ri }>('/api/ri', payload)).data.data,
    onSuccess: () => Promise.all([qc.invalidateQueries({ queryKey: ['ri'] }), qc.invalidateQueries({ queryKey: ['purchase-orders'] }), qc.invalidateQueries({ queryKey: ['item-requests'] }),
      qc.invalidateQueries({ queryKey: ['npbg'] }), qc.invalidateQueries({ queryKey: ['used-returns'] }), qc.invalidateQueries({ queryKey: ['purchase-returns'] })]),
  })
}

export function useRi(id: number | null) {
  return useQuery({
    queryKey: ['ri', id],
    enabled: id != null,
    queryFn: async () => (await api.get<{ data: Ri }>(`/api/ri/${id}`)).data.data,
  })
}

/**
 * The middle segment of an RI number (RI/NA/.., RI/ATK/.., RI/NV/..) is the kind
 * of receipt, not a division (stored as `divisi` for historical reasons):
 * NA/ATK receipts always reference a PO; NV ones never do and are returns /
 * stock found in the warehouse (verified against live APINV data 2026-09-29).
 */
export function riJenis(code: string | null | undefined): string {
  switch ((code ?? '').toUpperCase()) {
    case 'NA': return 'Purchase'
    case 'ATK': return 'Office Supplies Purchase'
    case 'NV': return 'Non-vendor (pengembalian)'
    default: return code || '—'
  }
}

/** A STOCKWISE PO line still waiting for goods — the "From PO" picker of a manual RI. */
export interface RiPoLine {
  id: number
  po_id: number
  po_number: string
  vendor: string | null
  kode_barang: string | null
  deskripsi: string
  satuan: string | null
  qty: number
  received: number
  remaining: number
  unit_price: number | null
}

/** Used goods still to come back (Tracking Pengembalian Bekas, no RI yet) — the "Pengembalian bekas" picker. */
export interface RiUsedReturnLine {
  id: number
  npbg_no: string
  npbg_date: string | null
  deskripsi: string | null
  qty: number | null
  satuan: string | null
  item_no: number | null
  kode_barang: string | null
  pelanggan: string | null
  peminta: string | null
  divisi: string | null
}

export function useRiUsedReturnLines(search: string, enabled: boolean) {
  return useQuery({
    queryKey: ['ri', 'used-return-lines', search],
    enabled,
    queryFn: async () => (await api.get<{ data: RiUsedReturnLine[] }>('/api/ri/used-return-lines', { params: { search: search || undefined } })).data.data,
  })
}

/** A STOCKWISE PO that can still receive goods, with ALL its lines — "RI dari PO". */
export interface RiPoOrder {
  id: number
  number: string
  date: string | null
  vendor: string | null
  status: string
  lines: ({ id: number; kode_barang: string | null; deskripsi: string; satuan: string | null; no_ppb: string | null; vendor?: string | null; qty: number; received: number; remaining: number; unit_price: number | null
    item_id?: number | null
    /** where the Product Master keeps the item */
    warehouse_id?: number | null
    /** what was requested, in the item's own unit, when the PO orders it in another */
    requested_base_qty?: number | null
    /** the item is tracked by serial number (Master Barang): "Has SN" starts ticked */
    manage_sn?: boolean } & LineConversion)[]
}

/** FIXED: a ratio. VARIABLE: counted at every receipt. UNKNOWN: no ratio known, counted by hand. */
export type ConversionMode = 'FIXED' | 'VARIABLE' | 'UNKNOWN'

/** What the counted receipts of an item made of one purchase unit: reference only. */
export interface ConversionHistory {
  unit: string; base_unit: string | null; receipts: number; average: number | null; min: number | null; max: number | null; latest: number | null; latest_at: string | null
  mode?: ConversionMode
  trend: { ri_id: number; no_ri: string | null; date: string | null; qty: number; stock_qty: number; ratio: number; vendor: string | null; mode: string }[]
}

/** How a received line becomes stock. */
export interface LineConversion {
  mode?: ConversionMode
  /** FIXED only: one unit makes this many of the item's own unit */
  unit_ratio: number | null
  base_unit: string | null
  stock_unit?: string | null
  unit_problem: string | null
  variable?: boolean
  history?: Omit<ConversionHistory, 'trend'> | null
  warn_pct?: number
  warn_min_receipts?: number
}

export function useConversionHistory(itemId: number, unit: string) {
  return useQuery({ queryKey: ['ri', 'conversion-history', itemId, unit], queryFn: async () => (await api.get<{ data: ConversionHistory }>(`/api/items/${itemId}/conversion-history`, { params: { unit } })).data.data })
}

/** The conversion of an item and a unit typed on a manual receipt; null when there is nothing to convert. */
export function useTypedConversion(code: string, unit: string, enabled: boolean) {
  return useQuery({
    queryKey: ['ri', 'conversion', code, unit], enabled: enabled && code.length >= 2 && unit.length >= 1,
    queryFn: async () => (await api.get<{ data: (LineConversion & { item_id: number; unit: string }) | null }>('/api/ri/conversion', { params: { code, unit } })).data.data,
  })
}

export function useRiPoOrders(search: string, enabled: boolean) {
  return useQuery({
    queryKey: ['ri', 'po-orders', search],
    enabled,
    queryFn: async () => (await api.get<{ data: RiPoOrder[] }>('/api/ri/po-orders', { params: { search: search || undefined } })).data.data,
  })
}

export interface CountPayload { qty_counted?: number; count_manually?: boolean; conversion_note?: string | null; packages?: { qty: number; counted: number; note: string | null }[] }

/** One RI for the goods of a PO that arrived: per line how much came (part is fine), photos and documents. */
export interface RiFromPoPayload {
  purchase_order_id: number
  divisi: 'NA' | 'ATK' | 'NV'
  no_surat_jalan?: string | null
  pemeriksa?: string | null
  tgl_ri?: string | null
  keterangan?: string | null
  /** each item received with its own proof photos (1 to 3) */
  /** the count: how many of the item's own unit (what goes to stock), per package when it was counted so */
  lines: ({ purchase_order_item_id: number; qty: number; serials?: string[]; photos: string[]; /** picked for this item, after being asked */ warehouse_id?: number } & CountPayload)[]
  /** the form's own key: sent twice, received once */
  client_key?: string
  warehouse_id?: number | null
  documents?: { data: string; name: string }[]
  allow_duplicate?: boolean
}

export function useCreateRiFromPo() {
  const qc = useQueryClient()
  return useMutation({
    mutationFn: async (payload: RiFromPoPayload) => (await api.post<{ data: Ri }>('/api/ri/from-po', payload)).data.data,
    onSuccess: () => Promise.all([qc.invalidateQueries({ queryKey: ['ri'] }), qc.invalidateQueries({ queryKey: ['purchase-orders'] }), qc.invalidateQueries({ queryKey: ['item-requests'] })]),
  })
}

/** A failed file request answers with a Blob: its JSON message is read back so it can be shown. */
async function saveXlsx(request: Promise<{ data: unknown; headers?: unknown }>, fallbackName: string) {
  let res: { data: unknown; headers?: unknown }
  try {
    res = await request
  } catch (e) {
    const body = (e as { response?: { data?: unknown } }).response?.data
    if (body instanceof Blob) {
      let message: string | undefined
      try { message = (JSON.parse(await body.text()) as { message?: string }).message } catch { /* not JSON: the generic error stays */ }
      if (message) throw new Error(message)
    }
    throw e
  }
  const disposition = (res.headers as Record<string, string> | undefined)?.['content-disposition'] ?? ''
  const name = /filename="?([^";]+)"?/.exec(disposition)?.[1] ?? fallbackName
  const url = URL.createObjectURL(res.data as Blob)
  const a = document.createElement('a')
  a.href = url
  a.download = name
  a.click()
  setTimeout(() => URL.revokeObjectURL(url), 60_000)
}

export interface RiSerialTemplateLine { key: number; kode?: string | null; deskripsi?: string | null; satuan?: string | null; qty: number; serials?: string[] }

/** An Excel with one row per unit, to fill in. */
export function downloadRiSerialTemplate(name: string, lines: RiSerialTemplateLine[]) {
  return saveXlsx(api.post('/api/ri/serials/template', { name, lines }, { responseType: 'blob' }), 'serial-ri.xlsx')
}

/** The serial numbers recorded on an RI. */
export function exportRiSerials(riId: number) {
  return saveXlsx(api.get(`/api/ri/${riId}/serials-export`, { responseType: 'blob' }), 'serial-ri.xlsx')
}

/** What a filled Excel holds, per line. The server checks the file; nothing is saved until the RI is. */
export async function importRiSerials(file: File) {
  const form = new FormData()
  form.append('file', file)
  return (await api.post<{ data: { key: number; serials: string[] }[] }>('/api/ri/serials/import', form)).data.data
}

export function useRiPoLines(search: string, enabled: boolean) {
  return useQuery({
    queryKey: ['ri', 'po-lines', search],
    enabled,
    queryFn: async () => (await api.get<{ data: RiPoLine[] }>('/api/ri/po-lines', { params: { search: search || undefined } })).data.data,
  })
}
