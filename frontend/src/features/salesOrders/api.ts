import { keepPreviousData, useMutation, useQuery, useQueryClient } from '@tanstack/react-query'
import { api } from '@/lib/api'
import { typed } from '@/lib/money'
import type { OrderApproval } from '@/features/mrp/api'
import type { Paginated } from '@/types/inventory'

export type SoStatus = 'DRAFT' | 'WAITING' | 'CONFIRMED' | 'DONE' | 'CANCELLED'
export type Delivery = 'NONE' | 'PARTIAL' | 'FULL' | 'DELIVERED'
type Variant = 'warning' | 'default' | 'success' | 'neutral' | 'danger'

export const SO_STATUS: Record<SoStatus, { label: string; variant: Variant }> = {
  DRAFT: { label: 'Draft', variant: 'neutral' },
  WAITING: { label: 'Waiting approval', variant: 'warning' },
  CONFIRMED: { label: 'Approved', variant: 'default' },
  DONE: { label: 'Done', variant: 'success' },
  CANCELLED: { label: 'Cancelled', variant: 'neutral' },
}
export const DELIVERY: Record<Delivery, { label: string; variant: Variant }> = {
  NONE: { label: 'Not shipped', variant: 'neutral' },
  PARTIAL: { label: 'Partly shipped', variant: 'warning' },
  FULL: { label: 'Shipped', variant: 'default' },
  DELIVERED: { label: 'Delivered', variant: 'success' },
}
export const SO_ACTIVITY: Record<string, string> = {
  CREATED: 'Created', UPDATED: 'Updated', SUBMITTED: 'Sent to approval', APPROVED_MANAGER: 'Approved by the Manager', APPROVED_DIRECTOR: 'Approved by the Direktur',
  RETURNED: 'Returned to draft', REQUESTED: 'Goods asked from the warehouse', CREATED_FROM_SQ: 'Made from the approved quotation', REVISION_APPLIED: 'Quotation revision applied', REVIEW_REQUIRED: 'On hold: quotation revised', REVIEW_CLEARED: 'Hold lifted', DELIVERED: 'Received by the customer', CLOSED: 'Closed', CANCELLED: 'Cancelled',
  FILES_ADDED: 'Documents uploaded', FILE_REMOVED: 'Document removed', REQUEST_SKIPPED: 'Not asked from the warehouse', SD_CREATED: 'Sales Delivery made', SD_CANCELLED: 'Sales Delivery cancelled: the goods went back',
}

/** Another location of the same customer (one PT, several places), beside its main address. */
/** an address by column; null on a customer saved before the columns, which has the whole `address` only */
export interface AddressColumns { country?: string | null; province?: string | null; city?: string | null; street?: string | null; postal_code?: string | null }
export interface CustomerLocation extends AddressColumns { id?: number; name: string; /** the whole address as one text, written by the server from the columns */ address?: string | null; contact_person: string | null; phone: string | null; email?: string | null; /** false: no longer offered in SQ and SO */ is_active?: boolean }
export interface Customer extends AddressColumns { id: number; name: string; code: string | null; is_active: boolean; contact_person?: string | null; address?: string | null; phone?: string | null; email?: string | null; tax_no?: string | null; locations?: CustomerLocation[]; /** its invoicing address is offered in SQ and SO */ address_active?: boolean; /** the default of a new SQ / SO; not sent to who sees no prices */ terms_conditions?: string | null; /** its usual one, from Master Payment Terms */ payment_term_id?: number | null }

export interface So {
  id: number
  number: string
  status: SoStatus
  customer_name: string
  customer_po: string | null
  order_date: string
  delivery_date: string | null
  /** null: for who does not see prices (the warehouse) */
  total: number | null
  responsible_id: number | null
  responsible_name: string | null
  lines_count: number | null
  from_quotation?: boolean
  /** on hold: its quotation is being revised */
  review_required?: boolean
  /** once approved: how much the warehouse handed over */
  delivery: Delivery | null
  /** the DMS's word on it, once there is one */
  tracking?: TrackingStatus | null; tracking_label?: string | null
  tracking_info?: { driver: string | null; vehicle: string | null; at: string } | null
}

export interface SoLine extends Partial<import('@/lib/salesRows').RowFlags> {
  /** SECT = a section, GROUP = a subsection, NOTE = a note: none is counted; an optional item counts once selected */
  line_type?: import('@/lib/salesRows').RowType
  id: number; item_id: number | null; item_code: string | null; description: string | null; kind: 'BARANG' | 'JASA' | 'LIQUID' | 'TEXT'
  /** a text line of the quotation (service, description): never asked from the warehouse */
  non_stock?: boolean
  /** free stock of the item now (a guide; stock leaves at the Delivery Order handover) */
  available?: number | null
  /** picked up from: the item's warehouse in the Product Master, unless changed here */
  warehouse_id?: number | null; warehouse?: string | null
  /** typed freely, not matched to the Product Master yet */
  free?: boolean
  qty: number; unit: string | null; base_qty: number; base_unit: string | null
  price: number | null; discount_pct: number | null; line_total: number | null; note: string | null
  /** no price in Sales Information yet: a quotation first */
  price_missing?: boolean
  /** the quotation / Sales Information the price comes from */
  price_source?: string | null
  /** asked from / handed over by the warehouse (Base UOM) */
  requested: number; issued: number
}

/** where the DMS (it picks the driver and delivers) says a delivery is */
export type TrackingStatus = 'ACCEPTED' | 'ASSIGNED' | 'PICKED_UP' | 'ON_THE_WAY' | 'ARRIVED' | 'DELIVERED' | 'FAILED' | 'CANCELLED'
export const TRACKING: Record<TrackingStatus, { label: string; variant: Variant }> = {
  ACCEPTED: { label: 'Accepted by DMS', variant: 'neutral' }, ASSIGNED: { label: 'Driver assigned', variant: 'neutral' }, PICKED_UP: { label: 'Picked up', variant: 'warning' },
  ON_THE_WAY: { label: 'On the way', variant: 'warning' }, ARRIVED: { label: 'Arrived', variant: 'warning' }, DELIVERED: { label: 'Delivered', variant: 'success' },
  FAILED: { label: 'Delivery failed', variant: 'danger' }, CANCELLED: { label: 'Delivery cancelled', variant: 'danger' },
}
/** the status in the DMS's own words when it gives them, coloured by the step it stands for */
export const trackingText = (t: { status: TrackingStatus; label?: string | null }) => t.label || TRACKING[t.status].label

export interface SoDelivery {
  number: string; status: TrackingStatus; label?: string | null; at: string; delivery_order: string | null; driver: string | null; vehicle: string | null; received_by: string | null
  steps: { id: number; status: TrackingStatus; label?: string | null; at: string; note: string | null }[]
}

/** goods the warehouse made ready to ship */
export interface SoReady { at: string; by: string | null; photo: boolean }
export interface SoShipment { ready?: SoReady | null; id: number; no: string | null; shipped_at: string | null; taken_by: string | null; note: string | null; delivered: { on: string; to: string | null; note: string | null; by: string | null; at: string | null } | null }

export interface SoDetail extends So {
  customer_id: number
  customer: Customer | null
  delivery_address: string | null
  /** false until migration 2026_12_23_100000 has run */
  billing_ready?: boolean
  billing_address?: string | null
  /** PIC: who asked for it at the customer */
  contact_person?: string | null
  terms_conditions?: string | null
  /** how the goods reach the customer (the warehouse goes by it at the handover) */
  delivery_method?: import('@/components/sales/DeliveryMethod').DeliveryMethod | null
  delivery_note?: string | null
  delivery_method_ready?: boolean
  payment_terms: string | null
  notes: string | null
  ppn_rate: number | null
  subtotal: number | null
  ppn_amount: number
  created_by_id: number | null
  created_by_name: string | null
  created_at: string | null
  close_reason: string | null
  cancel_reason: string | null
  approval: OrderApproval | null
  /** the quotation it was made from (never changes) and the version in force */
  quotation?: { id: number; label: string; current_id: number | null; current_label: string | null; approved_at: string | null; approved_by: string | null; latest_id: number } | null
  /** stands on its own: every price comes from Sales Information */
  price_from_si?: boolean
  /** made by hand before quotations existed */
  legacy?: boolean
  review_note?: string | null
  /** something is still to be asked from the warehouse */
  can_request: boolean
  lines: SoLine[]
  /** false until migration 2026_12_23_140000 has run: no sections, notes or options */
  line_actions?: boolean
  requests: { id: number; number: string; status: string }[]
  /** when and by whom each step of the Item Request that counts was done */
  request_log?: Partial<Record<'verified' | 'manager' | 'director' | 'prepared' | 'ready' | 'picked_up', { at: string | null; by: string | null }>>
  delivery_orders: { no: string; id: number; status: string }[]
  /** SD: the delivery note of each shipment, by the shipment's id */
  sales_deliveries?: { id: number; number: string }[]
  /** what left the warehouse, and what the customer received */
  shipments: SoShipment[]
  deliveries?: SoDelivery[]
  /** the connection that reads the deliveries from the DMS; null = none is set up */
  dms?: { ok: boolean; checked_at: string | null } | null
  /** what was not in stock: the document buying it is in now */
  purchasing?: { item: string; number: string; step: 'PR' | 'PO' | 'DONE' | 'REJECTED'; stage: string }[]
  /** goods lie ready for the handover */
  prepared?: boolean
  /** made ready to ship by the warehouse, not picked up yet */
  ready?: (SoReady & { id: number; no: string | null })[]
  can_deliver: boolean
  activity: { id: number; action: string; note: string | null; user_name: string | null; at: string | null }[]
  /** the order's documents (the customer's PO …): only for who sees its prices */
  attachments?: SoFile[]
  attachments_ready?: boolean
}

export interface SoFile { id: number; name: string; mime: string | null; size: number; by: string | null; at: string | null }

/** Upload documents to an order; returns the order as it is then. */
export async function uploadSoFiles(id: number, files: File[]): Promise<SoDetail> {
  const form = new FormData()
  files.forEach((f) => form.append('files[]', f))
  return (await api.post<{ data: SoDetail }>(`/api/sales-orders/${id}/attachments`, form)).data.data
}

export async function deleteSoFile(id: number, fileId: number): Promise<SoDetail> {
  return (await api.delete<{ data: SoDetail }>(`/api/sales-orders/${id}/attachments/${fileId}`)).data.data
}

/** Saves one document, fetched with the session. */
export async function downloadSoFile(id: number, f: SoFile) {
  const res = await api.get(`/api/sales-orders/${id}/attachments/${f.id}`, { responseType: 'blob' })
  const url = URL.createObjectURL(res.data as Blob)
  const link = document.createElement('a')
  link.href = url
  link.download = f.name
  link.click()
  setTimeout(() => URL.revokeObjectURL(url), 10_000)
}

export interface SoPayload {
  customer_id: number; customer_po: string | null; order_date: string; delivery_date: string | null; delivery_address: string | null; billing_address: string | null; contact_person: string | null; terms_conditions: string | null; payment_terms: string | null; ppn_rate: number; notes: string | null
  delivery_method: import('@/components/sales/DeliveryMethod').DeliveryMethod; delivery_note: string | null
  /** item_id null = typed freely: the warehouse matches it to the Product Master when verifying the Item Request */
  lines: (Partial<import('@/lib/salesRows').RowFlags> & { line_type?: import('@/lib/salesRows').RowType; item_id: number | null; /** null = the item's in the Product Master */ warehouse_id?: number | null; description: string; qty: string; unit: string | null; price: string; discount_pct: string; note: string | null })[]
}

const KEY = 'sales-orders'

export function useSos(params: { search?: string; status?: string; from?: string; to?: string; page?: number }) {
  return useQuery({ queryKey: [KEY, 'list', params], queryFn: async () => (await api.get<Paginated<So>>('/api/sales-orders', { params })).data, placeholderData: keepPreviousData, refetchInterval: 30_000 })
}

export function useSo(id: number) {
  return useQuery({ queryKey: [KEY, id], queryFn: async () => (await api.get<{ data: SoDetail }>(`/api/sales-orders/${id}`)).data.data,
    // delivered by us: the DMS moves it along while the page is open
    refetchInterval: (q) => (q.state.data?.status === 'CONFIRMED' && q.state.data.delivery_method === 'DELIVERY' ? 10_000 : false) })
}

/** While an order delivered by us is open, the DMS is read every half minute; the order then shows what is new. */
export function useReadDms(so: SoDetail) {
  const qc = useQueryClient()
  useQuery({ queryKey: ['so-read-dms', so.id], enabled: !!so.dms && so.status === 'CONFIRMED', refetchInterval: 30_000, retry: false, gcTime: 0,
    queryFn: async () => { const { data } = await api.post<{ data: SoDetail['dms'] }>(`/api/sales-orders/${so.id}/read-dms`); void qc.invalidateQueries({ queryKey: [KEY, so.id] }); return data.data } })
}

/** The last price Sales Information has for a customer: per item, or per name for what was quoted without an item. */
export interface SiPrice {
  si_id: number; item_id: number | null; item_code: string | null; description: string | null; unit: string | null
  price: number; discount_pct: number; non_stock: boolean; source: string; date: string | null; every_customer: boolean
}

export function useSiPrices(customerId: number | null) {
  return useQuery({
    queryKey: [KEY, 'prices', customerId], enabled: customerId != null,
    queryFn: async () => { const r = (await api.get<{ data: SiPrice[]; meta: { ready: boolean; billing_ready?: boolean; line_actions?: boolean } }>('/api/sales-orders/prices', { params: { customer_id: customerId } })).data; return { prices: r.data, ready: r.meta.ready, billingReady: r.meta.billing_ready !== false, lineActions: r.meta.line_actions === true } },
  })
}

/** What a new quotation / order is started with from another page (router state). */
export interface SalesPrefill {
  customer: Customer; delivery_address: string | null; delivery_method?: import('@/components/sales/DeliveryMethod').DeliveryMethod | null; delivery_note?: string | null
  customer_po?: string | null; payment_terms?: string | null; billing_address?: string | null; contact_person?: string | null; terms_conditions?: string | null
  lines: { item_id: number | null; code: string | null; description: string; unit: string | null; baseUnit: string | null; qty: string; note: string | null }[]
}

/** The quotation asking a price for the items of an order that have none yet. */
export const quotationFor = (so: SoDetail): SalesPrefill | null => so.customer && {
  customer: so.customer, delivery_address: so.delivery_address, delivery_method: so.delivery_method, delivery_note: so.delivery_note, billing_address: so.billing_address, contact_person: so.contact_person,
  lines: so.lines.filter((l) => l.price_missing).map((l) => ({ item_id: l.item_id, code: l.item_code, description: l.description ?? '', unit: l.unit, baseUnit: l.base_unit, qty: typed(l.qty), note: l.note })),
}

export function useSaveSo() {
  const qc = useQueryClient()
  return useMutation({
    mutationFn: async ({ id, data }: { id?: number; data: SoPayload }) => (id ? await api.put<{ data: SoDetail }>(`/api/sales-orders/${id}`, data) : await api.post<{ data: SoDetail }>('/api/sales-orders', data)).data.data,
    // the form says it itself
    meta: { successMessage: false },
    onSuccess: () => qc.invalidateQueries({ queryKey: [KEY] }),
  })
}

export function useSoStep(id: number) {
  const qc = useQueryClient()
  const onSuccess = () => { void qc.invalidateQueries({ queryKey: [KEY] }); void qc.invalidateQueries({ queryKey: ['item-requests'] }) }
  const post = async (path: string, body?: Record<string, unknown>) => (await api.post<{ data: SoDetail }>(`/api/sales-orders/${id}/${path}`, body ?? {})).data.data
  return {
    submit: useMutation({ mutationFn: (note: string | null) => post('submit', { note }), onSuccess }),
    decide: useMutation({ mutationFn: (d: { action: 'APPROVE' | 'RETURN'; note: string | null }) => post('decide', d), onSuccess }),
    requestGoods: useMutation({ mutationFn: async () => (await api.post<{ data: { id: number; number: string } }>(`/api/sales-orders/${id}/request-goods`)).data.data, onSuccess }),
    delivered: useMutation({ mutationFn: ({ shipment, ...d }: { shipment: number; delivered_on: string; delivered_to: string; note: string | null; photo: string }) => post(`shipments/${shipment}/delivered`, d), onSuccess }),
    close: useMutation({ mutationFn: (reason: string | null) => post('close', { reason }), onSuccess }),
    cancel: useMutation({ mutationFn: (reason: string | null) => post('cancel', { reason }), onSuccess }),
  }
}

/** The proof of receipt of a shipment, or of its goods ready to ship (needs the session). */
export async function shipmentProof(order: number, shipment: number, slot: 'delivered' | 'ready' = 'delivered'): Promise<Blob> {
  return (await api.get(`/api/sales-orders/${order}/shipments/${shipment}/photo`, { params: { slot }, responseType: 'blob' })).data as Blob
}

export function useCustomers(params: { search?: string; is_active?: string } = {}) {
  return useQuery({ queryKey: ['customers', params], queryFn: async () => (await api.get<{ data: Customer[] }>('/api/customers', { params: { ...params, limit: 2000 } })).data.data })
}

/** false until the server has the address columns (their migration) */
export function useAddressReady() {
  return useQuery({ queryKey: ['customers', 'address-ready'], queryFn: async () => (await api.get<{ address_ready?: boolean }>('/api/customers', { params: { limit: 1 } })).data.address_ready !== false }).data ?? true
}

export function useSaveCustomer() {
  const qc = useQueryClient()
  return useMutation({
    mutationFn: async ({ id, ...data }: Partial<Customer> & { id?: number }) => (id ? await api.put<{ data: Customer }>(`/api/customers/${id}`, data) : await api.post<{ data: Customer }>('/api/customers', data)).data.data,
    onSuccess: () => qc.invalidateQueries({ queryKey: ['customers'] }),
  })
}
