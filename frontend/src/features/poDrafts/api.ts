import { useMutation, useQueries, useQuery, useQueryClient } from '@tanstack/react-query'
import { api } from '@/lib/api'

/**
 * The PO flow of an item of a STOCKWISE PPB the Direktur approved:
 *   PPB Siap PO (SIAP) → Penawaran Harga (PENAWARAN: purchasing notes each vendor's price, availability, ETA)
 *   → Menunggu Direktur (MENUNGGU_DIREKTUR) → Dipilih Direktur (DIPILIH: one vendor tagged) → Draft PO (one PO = one vendor).
 */
export type PoStage = 'SIAP' | 'PENAWARAN' | 'MENUNGGU_DIREKTUR' | 'DIPILIH' | 'PO'

export interface PoQuote {
  id: number
  vendor_id: number
  vendor_name: string | null
  unit_price: number
  note: string | null
  availability: string | null
  eta: string | null
  by: string | null
  updated_at: string | null
  /** purchasing's last 3 price updates of this vendor, newest first */
  updates: { unit_price: number; at: string | null; by: string | null }[]
  /** the Direktur's pick */
  chosen: boolean
  chosen_by: string | null
  chosen_at: string | null
}

export interface PoPickLog {
  id: number
  action: 'PICK' | 'CHANGE' | 'RETURN'
  from_vendor: string | null
  from_price: number | null
  to_vendor: string | null
  to_price: number | null
  reason: string | null
  by: string | null
  at: string | null
}

export interface PoDraftLine {
  id: number
  item_id: number | null
  item_code: string | null
  description: string
  qty: number
  unit: string | null
  unit_id: number | null
  /** frozen as it was ordered, and the item's Base UOM when it differs */
  unit_ratio?: number | null
  base_unit?: string | null
  stage: PoStage
  po: { id: number; number: string | null; status: string | null; vendor_id: number | null; vendor_name?: string | null; unit_price?: number; line_total?: number; updates?: import('@/components/purchasing/LastUpdate').PriceUpdate[] } | null
  submitted_at: string | null
  /** why the Direktur sent it back to the Penawaran Harga */
  return_note: string | null
  chosen_quote_id: number | null
  /** the Direktur's vendor of this item in the Purchase Information: the PO's vendor by default */
  pi_pick_vendor_id?: number | null
  /** the PO is made from this: the Direktur's vendor and price (per the line's unit) in the Purchase Information; null = make a PI first */
  pi?: {
    vendor_id: number; vendor_name: string | null
    /** the PO line: ordered in the PI's unit (a PCS request sold per KG is ordered in KG), at the PI price per that unit */
    unit_price: number; po_unit: string | null; po_unit_id: number | null
    /** null: the content varies, so purchasing types how much to buy */
    po_qty: number | null
    /** 1 PO unit = ratio × the item's own unit (base_unit); variable: no ratio, the receipt counts */
    ratio: number | null; base_unit: string | null; variable: boolean
    /** what the counted receipts before made (reference only) */
    history?: { receipts: number; average: number | null; min: number | null; max: number | null; latest: number | null } | null
    /** what was requested, in the item's own unit */
    need_base: number
    price_type: 'EXCL' | 'NETT' | null; ppn_rate: number | null; valid_until: string | null
    /** the vendor's last price updates, newest first */
    updates?: import('@/components/purchasing/LastUpdate').PriceUpdate[]
  } | null
  /** a Draft Purchase Information of this item not approved yet */
  pi_draft?: { id: number; number: string; status: 'DRAFT' | 'WAITING' } | null
  /** the last 3 prices this item was bought at (approved POs), newest first — to compare with the offers */
  price_history: { po: string; date: string | null; vendor: string | null; unit_price: number }[]
  ppb: { id: number; no_ppb: string; divisi: string | null; peminta: string | null; tgl_ppb: string | null; tgl_diperlukan: string | null } | null
  /** an order without a Purchase Request (non-PR), still waiting: who added it, when, needed by */
  direct?: { date: string | null; requester: string | null; divisi: string | null; needed: string | null; notes: string | null } | null
  /** cheapest first */
  quotes: PoQuote[]
  /** the vendors chosen for this item: its columns in the Draft PO table, priced or not */
  draft_vendors: { id: number; name: string }[]
  /** every Director pick, change and return, newest first */
  pick_log: PoPickLog[]
}

export function usePoDraftLines(params: { search?: string; stage?: PoStage; done?: 1 }) {
  return useQuery({
    queryKey: ['po-draft-lines', params],
    queryFn: async () => (await api.get<{ data: PoDraftLine[]; meta: { total: number; stages: Partial<Record<PoStage, number>> } }>('/api/po-draft-lines', { params })).data,
  })
}

/** Per line: the units it can be ordered in, each with its size in the item's own unit. */
export function usePoLineUnits(lines: { id: number; item_id: number | null }[]) {
  return useQueries({
    queries: lines.map((l) => ({
      queryKey: ['po-draft-lines', l.id, 'units'],
      enabled: l.item_id != null,
      queryFn: async () => (await api.get<{ data: { base: string | null; units: { unit_id: number; code: string; ratio: number }[] } }>(`/api/po-draft-lines/${l.id}/units`)).data.data,
    })),
  })
}

/** Who may ask for a non-PR order (Data Pekerja) with their division, and the divisions; ready = the migration ran. */
export function usePoPeople() {
  return useQuery({
    queryKey: ['po-draft-lines', 'people'],
    staleTime: 10 * 60_000,
    queryFn: async () => (await api.get<{ data: { people: { name: string; divisi: string | null }[]; divisions: string[]; ready: boolean } }>('/api/po-draft-lines/people')).data.data,
  })
}

/** Add (non-PR): items to buy without a Purchase Request; they wait in Orders like the others. */
export function useAddDirect() {
  const qc = useQueryClient()
  return useMutation({
    mutationFn: async (body: { needed_date: string | null; notes: string | null; requester?: string | null; divisi?: string | null; lines: { item_id: number; qty: number }[] }) =>
      (await api.post<{ data: { id: number; lines: number } }>('/api/po-draft-lines/add', body)).data.data,
    meta: { successMessage: false },
    onSuccess: () => { void qc.invalidateQueries({ queryKey: ['po-draft-lines'] }) },
  })
}

export function usePoDraftActions() {
  const qc = useQueryClient()
  const done = () => { qc.invalidateQueries({ queryKey: ['po-draft-lines'] }); qc.invalidateQueries({ queryKey: ['reminders'] }); qc.invalidateQueries({ queryKey: ['vendors'] }) }
  const useMove = (path: string, message: string) => useMutation({
    mutationFn: async (line_ids: number[]) => (await api.post<{ data: { moved: number } }>(`/api/po-draft-lines/${path}`, { line_ids })).data.data,
    meta: { successMessage: message },
    onSuccess: done,
  })
  return {
    toQuotation: useMove('to-quotation', 'Items moved to Price Quotation.'),
    toDraftTable: useMutation({
      mutationFn: async (body: { line_ids: number[]; vendor_ids: number[] }) => (await api.post('/api/po-draft-lines/to-quotation', body)).data,
      meta: { successMessage: 'Items and vendors added to Draft PO.' },
      onSuccess: done,
    }),
    addVendors: useMutation({
      mutationFn: async (body: { line_ids: number[]; vendor_ids: number[] }) => (await api.post('/api/po-draft-lines/vendors', body)).data,
      meta: { successMessage: false },
      onSuccess: done,
    }),
    dropVendor: useMutation({
      mutationFn: async ({ vendor, line_ids }: { vendor: number; line_ids: number[] }) => (await api.delete(`/api/po-draft-lines/vendors/${vendor}`, { data: { line_ids } })).data,
      meta: { successMessage: false },
      onSuccess: done,
    }),
    setPrice: useMutation({
      // the note, availability and ETA of the quote go along: the server keeps only what it is sent
      mutationFn: async ({ id, ...body }: { id: number; vendor_id: number; unit_price: number; note?: string | null; availability?: string | null; eta?: string | null }) => (await api.put(`/api/po-draft-lines/${id}/quotes`, body)).data,
      meta: { successMessage: false },
      onSuccess: done,
    }),
    clearPrice: useMutation({
      mutationFn: async ({ id, quoteId }: { id: number; quoteId: number }) => (await api.delete(`/api/po-draft-lines/${id}/quotes/${quoteId}`)).data,
      meta: { successMessage: false },
      onSuccess: done,
    }),
    backToReady: useMove('back-to-ready', 'Item returned to Orders.'),
    submitQuotation: useMove('submit-quotation', 'Price Quotation submitted to the Director.'),
    quote: useMutation({
      mutationFn: async ({ id, ...body }: { id: number; vendor_id: number; unit_price: number; note?: string | null; availability?: string | null; eta?: string | null }) =>
        (await api.put<{ data: PoDraftLine }>(`/api/po-draft-lines/${id}/quotes`, body)).data.data,
      meta: { successMessage: 'Vendor price saved.' },
      onSuccess: done,
    }),
    removeQuote: useMutation({
      mutationFn: async ({ id, quoteId }: { id: number; quoteId: number }) =>
        (await api.delete<{ data: PoDraftLine }>(`/api/po-draft-lines/${id}/quotes/${quoteId}`)).data.data,
      onSuccess: done,
    }),
    choose: useMutation({
      mutationFn: async ({ id, quote_id }: { id: number; quote_id: number }) => (await api.post<{ data: PoDraftLine }>(`/api/po-draft-lines/${id}/choose`, { quote_id })).data.data,
      meta: { successMessage: 'Vendor picked.' },
      onSuccess: done,
    }),
    changePick: useMutation({
      mutationFn: async ({ id, quote_id, reason }: { id: number; quote_id: number; reason: string }) => (await api.post<{ data: PoDraftLine }>(`/api/po-draft-lines/${id}/change-pick`, { quote_id, reason })).data.data,
      meta: { successMessage: 'Director pick changed.' },
      onSuccess: done,
    }),
    returnQuotation: useMutation({
      mutationFn: async ({ id, note }: { id: number; note?: string | null }) => (await api.post<{ data: PoDraftLine }>(`/api/po-draft-lines/${id}/return`, { note })).data.data,
      meta: { successMessage: 'Returned to Price Quotation.' },
      onSuccess: done,
    }),
    submit: useMutation({
      mutationFn: async (body: { line_ids: number[]; vendor_id: number; date?: string; expected_date?: string | null; notes?: string | null; lines: { id: number; qty: number; unit_price: number; unit_id?: number }[] }) =>
        (await api.post<{ data: { id: number; number: string; total: number; lines: number } }>('/api/po-draft-lines/submit', body)).data.data,
      meta: { successMessage: 'Draft PO created and submitted to the Director.' },
      onSuccess: () => { done(); qc.invalidateQueries({ queryKey: ['purchase-orders'] }) },
    }),
    /** approved items straight to PO: vendor & price from the Purchase Information; one PO = one supplier */
    createPo: useMutation({
      mutationFn: async (body: import('@/features/purchasing/api').PoHeadPayload & { line_ids: number[]; lines?: { id: number; qty: number }[] }) =>
        (await api.post<{ data: { id: number; number: string; vendor_id: number; total: number; lines: number }[] }>('/api/po-draft-lines/create-po', body)).data.data,
      meta: { successMessage: false },
      onSuccess: () => { done(); qc.invalidateQueries({ queryKey: ['purchase-orders'] }) },
    }),
    updateItem: useMutation({
      mutationFn: async ({ id, ...body }: { id: number; description?: string; qty?: number; unit_id?: number | null }) =>
        (await api.put<{ data: PoDraftLine }>(`/api/po-draft-lines/${id}`, body)).data.data,
      meta: { successMessage: 'Item updated.' },
      onSuccess: done,
    }),
    removeItem: useMutation({
      mutationFn: async (id: number) => (await api.delete(`/api/po-draft-lines/${id}`)).data,
      meta: { successMessage: 'Item removed from Price Quotation.' },
      onSuccess: done,
    }),
  }
}
