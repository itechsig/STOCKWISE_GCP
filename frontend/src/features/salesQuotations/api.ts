import { keepPreviousData, useMutation, useQuery, useQueryClient } from '@tanstack/react-query'
import { api } from '@/lib/api'
import type { Paginated } from '@/types/inventory'
import type { Customer } from '@/features/salesOrders/api'
import type { DeliveryMethod } from '@/components/sales/DeliveryMethod'

export type SqStatus = 'DRAFT' | 'WAITING' | 'REVISION' | 'APPROVED' | 'EXPIRED' | 'REJECTED' | 'CONFIRMED' | 'SUPERSEDED' | 'CLOSED' | 'CANCELLED'
export type CustomerResponse = 'ACCEPTED' | 'CHANGES' | 'DECLINED'
type Variant = 'warning' | 'default' | 'success' | 'neutral' | 'danger'

export const SQ_STATUS: Record<SqStatus, { label: string; variant: Variant }> = {
  DRAFT: { label: 'Draft', variant: 'neutral' },
  WAITING: { label: 'Waiting Director approval', variant: 'warning' },
  REVISION: { label: 'Revision required', variant: 'warning' },
  APPROVED: { label: 'Approved', variant: 'default' },
  EXPIRED: { label: 'Expired', variant: 'danger' },
  REJECTED: { label: 'Rejected', variant: 'danger' },
  CONFIRMED: { label: 'Confirmed · Sales Order', variant: 'success' },
  CLOSED: { label: 'Closed', variant: 'success' },
  SUPERSEDED: { label: 'Superseded', variant: 'neutral' },
  CANCELLED: { label: 'Cancelled', variant: 'neutral' },
}
export const RESPONSE: Record<CustomerResponse, { label: string; variant: Variant }> = {
  ACCEPTED: { label: 'Customer accepted', variant: 'success' },
  CHANGES: { label: 'Customer asks changes', variant: 'warning' },
  DECLINED: { label: 'Customer declined', variant: 'danger' },
}
export const SQ_ACTIVITY: Record<string, string> = {
  CREATED: 'Created', UPDATED: 'Updated', SUBMITTED: 'Sent to the Director', APPROVED: 'Approved by the Director', REJECTED: 'Rejected by the Director',
  REVISION_REQUESTED: 'Director asked for a revision', REVISION_CREATED: 'Revision drafted', REVISED: 'Revised', SUPERSEDED: 'Superseded by a newer revision',
  LINK_CREATED: 'Quotation link made', LINK_RENEWED: 'Quotation link renewed', LINK_REVOKED: 'Quotation link revoked',
  OPTIONS_CHOSEN: 'Optional items chosen', CUSTOMER_ACCEPTED: 'Customer accepted', CUSTOMER_CHANGES: 'Customer asked for changes', CUSTOMER_DECLINED: 'Customer declined',
  PO_VERIFIED: "Customer's PO checked: matches", PO_MISMATCH: "Customer's PO differs", CONFIRMED: 'Confirmed: Sales Order made', REVISION_APPLIED: 'Revision applied to the Sales Order',
  EMAIL_SENT: 'Emailed to the customer', EMAIL_FAILED: 'Email to the customer failed', WHATSAPP_OPENED: 'WhatsApp opened for the customer',
  CANCELLED: 'Cancelled', FILES_ADDED: 'Documents uploaded', FILE_REMOVED: 'Document removed',
}

export interface Sq {
  id: number
  number: string
  revision: number
  /** "SQ/XI/26/001 Rev.1" */
  label: string
  status: SqStatus
  customer_name: string
  quotation_date: string
  valid_until: string
  total: number
  po_number: string | null
  po_status: 'VERIFIED' | 'MISMATCH' | null
  customer_answer: CustomerResponse | null
  responsible_name: string | null
  lines_count: number | null
  sales_order_id: number | null
  order_number?: string | null
}

/** SECT = a section, GROUP = a subsection, NOTE = a note: none is counted; an optional item counts once selected */
export interface SqLine extends Partial<import('@/lib/salesRows').RowFlags> {
  id: number; line_type: 'FREE' | 'TEXT' | import('@/lib/salesRows').RowType; item_id: number | null; item_code: string | null; description: string | null; kind: string
  qty: number; unit: string | null; base_qty: number; base_unit: string | null; price: number; discount_pct: number; line_total: number; note: string | null
  section?: string | null
  po_qty: number | null; po_price: number | null
}

export interface PoDifference { type: 'CUSTOMER' | 'TERMS' | 'QTY' | 'PRICE' | 'MISSING' | 'EXTRA'; label: string; line_id?: number; quotation?: string | null; po?: string | null }
export interface SqFile { id: number; kind: 'PO' | 'OTHER'; name: string; mime: string | null; size: number; by: string | null; at: string | null }
export interface SqSent { status: 'EMAIL_SENT' | 'EMAIL_FAILED' | 'WHATSAPP_OPENED'; to: string | null; at: string | null }
type Step = { at: string | null; by: string | null } | null

export interface SqDetail extends Sq {
  root_id: number; previous_id: number | null; revision_reason: string | null; is_latest: boolean; latest_id: number
  customer_id: number; customer: Customer | null
  delivery_address: string | null; delivery_method: DeliveryMethod | null; delivery_note: string | null; delivery_terms: string | null; payment_terms: string | null; notes: string | null
  ppn_rate: number; subtotal: number; ppn_amount: number
  /** false until migration 2026_12_14_100000 has run: the fields below are not kept yet */
  form_ready?: boolean
  contact_person?: string | null; billing_address?: string | null
  sender_name?: string | null; terms_conditions?: string | null; rfq_reference?: string | null
  /** where it goes once approved; `sending` is null until migration 2026_12_16_120000 has run */
  customer_email?: string | null; customer_whatsapp?: string | null
  sending?: { email: SqSent | null; whatsapp: SqSent | null; /** why this server sends no email to customers */ email_blocked: string | null } | null
  created_by_name: string | null; created_at: string | null
  submitted: Step; approved: Step; confirmed: Step; cancelled: Step; cancel_reason: string | null
  decision: { value: 'APPROVED' | 'REJECTED' | 'REVISION'; note: string | null; at: string | null; by: string | null } | null
  customer_response: { value: CustomerResponse; name: string | null; note: string | null; at: string | null } | null
  po: { number: string | null; date: string | null; status: 'VERIFIED' | 'MISMATCH' | null; checked: Step; differences: PoDifference[] }
  lines: SqLine[]
  /** false until migration 2026_12_23_140000 has run: no sections, notes or options */
  line_actions?: boolean
  changes: { field: string; before: string | null; after: string | null }[]
  versions: { id: number; label: string; revision: number; status: SqStatus; total: number; approved_at: string | null; reason: string | null; in_order: boolean }[]
  order: { id: number; number: string; status: string; review_required: boolean; version_id: number; original_id: number } | null
  open_revision: { id: number; label: string; status: SqStatus } | null
  /** why it cannot become a Sales Order now (empty = it can) */
  blockers: string[]
  /** the customer accepted it: its prices are in Sales Information */
  accepted?: boolean
  /** its Sales Order is made on its own, in Sales Orders (no order was made from it) */
  order_apart?: boolean
  can: { order?: boolean; send?: boolean; edit: boolean; submit: boolean; decide: boolean; revise: boolean; respond: boolean; confirm: boolean; confirm_applies: boolean; cancel: boolean; files: boolean }
  references: SiRow[]
  attachments: SqFile[]
  activity: { id: number; action: string; note: string | null; user_name: string | null; revision: number; at: string | null }[]
}

export interface SqPayload {
  customer_id: number; quotation_date: string; valid_until: string; delivery_address: string | null; delivery_method: DeliveryMethod | null; delivery_note: string | null
  delivery_terms: string | null; payment_terms: string | null; ppn_rate: number; notes: string | null
  contact_person: string | null; billing_address: string | null; sender_name: string | null; terms_conditions: string | null; rfq_reference: string | null
  customer_email: string | null; customer_whatsapp: string | null
  lines: (Partial<import('@/lib/salesRows').RowFlags> & { line_type: SqLine['line_type']; item_id: number | null; description: string | null; qty: string; unit: string | null; price: string; discount_pct: string; note: string | null; section: string | null })[]
}

export interface SqFormOptions {
  line_actions?: boolean
  form_ready: boolean; /** false until migration 2026_12_16_100000 has run: the billing address is not kept yet */ billing_ready?: boolean; contacts: string[]; last_terms: string | null
  contact_ready?: boolean; /** why approved quotations are not emailed from this server */ email_blocked?: string | null; send_to?: { email: string | null; whatsapp: string | null }
}

/** The contact persons / last terms used for this customer. */
export function useSqFormOptions(customerId: number | null) {
  return useQuery({
    queryKey: [KEY, 'form-options', customerId],
    queryFn: async () => (await api.get<{ data: SqFormOptions }>('/api/sales-quotations/form-options', { params: { customer_id: customerId ?? undefined } })).data.data,
    placeholderData: keepPreviousData,
  })
}

const KEY = 'sales-quotations'

/** What an item was last quoted at to one delivery address of the customer. */
export interface SqLastPrice { item_id: number; delivery_address: string | null; price: number; discount_pct: number; unit: string | null; label: string; date: string | null }

export function useSqLastPrices(customerId: number | null, except?: number) {
  return useQuery({
    queryKey: [KEY, 'last-prices', customerId, except ?? 0], enabled: !!customerId,
    queryFn: async () => (await api.get<{ data: SqLastPrice[] }>('/api/sales-quotations/last-prices', { params: { customer_id: customerId, except } })).data.data,
  })
}

export function useSqs(params: { search?: string; status?: string; page?: number }) {
  return useQuery({ queryKey: [KEY, 'list', params], queryFn: async () => (await api.get<Paginated<Sq>>('/api/sales-quotations', { params })).data, placeholderData: keepPreviousData })
}

export function useSq(id: number) {
  return useQuery({ queryKey: [KEY, id], queryFn: async () => (await api.get<{ data: SqDetail }>(`/api/sales-quotations/${id}`)).data.data, enabled: id > 0 })
}

export function useSaveSq() {
  const qc = useQueryClient()
  return useMutation({
    mutationFn: async ({ id, data }: { id?: number; data: SqPayload }) => (id ? await api.put<{ data: SqDetail }>(`/api/sales-quotations/${id}`, data) : await api.post<{ data: SqDetail }>('/api/sales-quotations', data)).data.data,
    // the form says it itself
    meta: { successMessage: false },
    onSuccess: () => qc.invalidateQueries({ queryKey: [KEY] }),
  })
}

export function useSqStep(id: number) {
  const qc = useQueryClient()
  const onSuccess = () => { void qc.invalidateQueries({ queryKey: [KEY] }); void qc.invalidateQueries({ queryKey: ['sales-orders'] }); void qc.invalidateQueries({ queryKey: ['approvals'] }) }
  const post = async (path: string, body?: Record<string, unknown>) => (await api.post<{ data: SqDetail }>(`/api/sales-quotations/${id}/${path}`, body ?? {})).data.data
  return {
    submit: useMutation({ mutationFn: (note: string | null) => post('submit', { note }), onSuccess }),
    decide: useMutation({ mutationFn: (d: { action: 'APPROVE' | 'REJECT' | 'REVISION'; note: string | null }) => post('decide', d), onSuccess }),
    revise: useMutation({ mutationFn: (reason: string) => post('revise', { reason }), onSuccess }),
    respond: useMutation({ mutationFn: (d: { response: CustomerResponse; name: string; note: string | null; /** the optional items the customer takes */ options?: number[] }) => post('respond', d), onSuccess }),
    confirm: useMutation({ mutationFn: async (delivery_date: string | null) => (await api.post<{ data: { id: number; number: string } }>(`/api/sales-quotations/${id}/confirm`, { delivery_date })).data.data, onSuccess }),
    cancel: useMutation({ mutationFn: (reason: string | null) => post('cancel', { reason }), onSuccess }),
    send: useMutation({ mutationFn: async (d: { channel: 'email' | 'whatsapp'; to: string }) => (await api.post<{ data: SqDetail; whatsapp_url: string | null }>(`/api/sales-quotations/${id}/send`, d)).data, onSettled: onSuccess }),
  }
}

export async function uploadSqFiles(id: number, files: File[], kind: 'PO' | 'OTHER'): Promise<SqDetail> {
  const form = new FormData()
  form.append('kind', kind)
  files.forEach((f) => form.append('files[]', f))
  return (await api.post<{ data: SqDetail }>(`/api/sales-quotations/${id}/attachments`, form)).data.data
}

export async function deleteSqFile(id: number, fileId: number): Promise<SqDetail> {
  return (await api.delete<{ data: SqDetail }>(`/api/sales-quotations/${id}/attachments/${fileId}`)).data.data
}

export async function downloadSqFile(id: number, f: { id: number; name: string }) {
  const res = await api.get(`/api/sales-quotations/${id}/attachments/${f.id}`, { responseType: 'blob' })
  const url = URL.createObjectURL(res.data as Blob)
  const link = document.createElement('a')
  link.href = url
  link.download = f.name
  link.click()
  setTimeout(() => URL.revokeObjectURL(url), 10_000)
}

// ------------------------------------------------------------------ Sales Information (SI)

export type SiKind = 'PRICE' | 'SPEC' | 'TERMS' | 'NOTE'
export const SI_KIND: Record<SiKind, string> = { PRICE: 'Price reference', SPEC: 'Product specification', TERMS: 'Commercial terms', NOTE: 'Customer note' }

export interface SiRow {
  id: number; kind: SiKind; kind_label: string; title: string; content: string | null
  customer_id: number | null; customer_name: string | null; item_id: number | null; item_code: string | null; item_name: string | null
  price: number | null; unit: string | null; payment_terms: string | null; delivery_terms: string | null
  valid_from: string | null; valid_until: string | null; is_active: boolean; updated_at: string | null
  /** written by an approved quotation (the history of what was quoted to this customer) */
  sales_quotation_id?: number | null; sales_quotation_label?: string | null; qty?: number | null; discount_pct?: number | null
}
export interface SiDetail extends SiRow { history: { id: number; action: string; changes: Record<string, [string | null, string | null]>; user_name: string | null; at: string | null }[] }
export type SiPayload = Omit<SiRow, 'id' | 'kind_label' | 'customer_name' | 'item_code' | 'item_name' | 'updated_at' | 'sales_quotation_id' | 'sales_quotation_label' | 'qty' | 'discount_pct'>

export function useSis(params: { search?: string; kind?: string; active?: string; customer_id?: number; page?: number }) {
  return useQuery({ queryKey: ['sales-information', 'list', params], queryFn: async () => (await api.get<Paginated<SiRow>>('/api/sales-information', { params })).data, placeholderData: keepPreviousData })
}

export function useSi(id: number | null) {
  return useQuery({ queryKey: ['sales-information', id], queryFn: async () => (await api.get<{ data: SiDetail }>(`/api/sales-information/${id}`)).data.data, enabled: !!id })
}

/** What SI says for a quotation being typed (a hint, never copied by itself). */
export function useSiReference(customerId: number | null, itemIds: number[], enabled: boolean) {
  const ids = [...new Set(itemIds)].sort((a, b) => a - b).join(',')
  return useQuery({
    queryKey: ['sales-information', 'reference', customerId, ids],
    queryFn: async () => (await api.get<{ data: SiRow[] }>('/api/sales-information/reference', { params: { customer_id: customerId ?? undefined, item_ids: ids || undefined } })).data.data,
    enabled: enabled && !!customerId,
  })
}

export function useSaveSi() {
  const qc = useQueryClient()
  return useMutation({
    mutationFn: async ({ id, data }: { id?: number; data: SiPayload }) => (id ? await api.put<{ data: SiDetail }>(`/api/sales-information/${id}`, data) : await api.post<{ data: SiDetail }>('/api/sales-information', data)).data.data,
    onSuccess: () => qc.invalidateQueries({ queryKey: ['sales-information'] }),
  })
}
