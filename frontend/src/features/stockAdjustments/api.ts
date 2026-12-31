import { keepPreviousData, useMutation, useQuery, useQueryClient } from '@tanstack/react-query'
import { api } from '@/lib/api'
import type { Paginated } from '@/types/inventory'

/** Stock Adjustment: DRAFT → SUBMITTED → approved = POSTED (the stock changes with the approval); REJECTED / CANCELLED. APPROVED: an old one, not posted yet. */
export type AdjStatus = 'DRAFT' | 'SUBMITTED' | 'APPROVED' | 'POSTED' | 'REJECTED' | 'CANCELLED'

export const ADJ_STATUS: Record<AdjStatus, { label: string; variant: 'neutral' | 'warning' | 'default' | 'success' | 'danger' }> = {
  DRAFT: { label: 'Draft', variant: 'neutral' },
  SUBMITTED: { label: 'Pending Approval', variant: 'warning' },
  APPROVED: { label: 'Approved, not posted', variant: 'default' },
  POSTED: { label: 'Posted', variant: 'success' },
  REJECTED: { label: 'Rejected', variant: 'danger' },
  CANCELLED: { label: 'Cancelled', variant: 'neutral' },
}

export interface Adjustment {
  id: number; number: string; date: string | null; warehouse: { id: number; code: string; name: string } | null
  reason: string; reason_label: string; notes: string | null; status: AdjStatus
  created_by: string | null; created_at: string | null; submitted_by: string | null; submitted_at: string | null
  approved_by: string | null; approved_at: string | null; approval_note: string | null
  rejected_by: string | null; rejected_at: string | null; reject_reason: string | null
  posted_by: string | null; posted_at: string | null
  cancelled_by: string | null; cancelled_at: string | null; cancel_reason: string | null
  accurate_recorded: boolean
  reversal_of: { id: number; number: string } | null
  reversals: { id: number; number: string; status: AdjStatus }[]
  lines_count: number; plus_qty: number; minus_qty: number; net_qty: number
}

export interface AdjLine {
  id: number; item_id: number; code: string | null; description: string | null; unit: string | null
  system_qty: number; actual_qty: number; difference: number; note: string | null
  /** the stock of today while it is not posted (another figure than system_qty: it moved) */
  current_qty: number | null
  stock_before: number | null; stock_after: number | null; stock_movement_id: number | null
  /** an item with serial numbers; once posted, the serials gone (or back, on a reversal) */
  manage_sn?: boolean; serials?: string[]
}

export interface AdjEvent { id: number; event: string; from: AdjStatus | null; to: AdjStatus | null; note: string | null; meta: { changes?: Record<string, [string | null, string | null]>; [k: string]: unknown } | null; user: string | null; at: string | null }

export interface AdjustmentDetail extends Adjustment {
  differ: number
  items: AdjLine[]
  /** why it cannot go on now (the stock moved, a running opname, …) */
  conflicts: string[]
  can: Record<'edit' | 'submit' | 'decide' | 'post' | 'reopen' | 'cancel' | 'reverse' | 'mark_accurate', boolean>
  events: AdjEvent[]
}

export interface AdjItem { id: number; code: string; description: string; unit: string | null; system_qty: number }

export interface AdjBody {
  adjustment_date: string; warehouse_id: number; reason: string; notes: string | null
  lines: { item_id: number; actual_qty: number; note: string | null }[]
}

const KEY = ['stock-adjustments']

export interface AdjFilters { search?: string; date_from?: string; date_to?: string; warehouse_id?: string; status?: string; reason?: string; page?: number }

export function useAdjustments(params: AdjFilters) {
  return useQuery({
    queryKey: [...KEY, 'list', params],
    placeholderData: keepPreviousData,
    queryFn: async () => (await api.get<Paginated<Adjustment>>('/api/stock-adjustments', { params })).data,
  })
}

export function useAdjustment(id: number) {
  return useQuery({ queryKey: [...KEY, id], enabled: id > 0, queryFn: async () => (await api.get<{ data: AdjustmentDetail }>(`/api/stock-adjustments/${id}`)).data.data })
}

export function useAdjOptions() {
  return useQuery({
    queryKey: [...KEY, 'options'],
    staleTime: 5 * 60_000,
    queryFn: async () => (await api.get<{ data: { warehouses: { id: number; code: string; name: string }[]; reasons: { key: string; label: string }[] } }>('/api/stock-adjustments/form-options')).data.data,
  })
}

/** Master Items with their stock in the warehouse now. */
export function useAdjItems(warehouseId: number | null, search: string, enabled = true) {
  return useQuery({
    queryKey: [...KEY, 'items', warehouseId, search],
    enabled: enabled && !!warehouseId,
    placeholderData: keepPreviousData,
    queryFn: async () => (await api.get<{ data: AdjItem[] }>('/api/stock-adjustments/items', { params: { warehouse_id: warehouseId, search: search || undefined } })).data.data,
  })
}

export async function fetchAdjItems(warehouseId: number, ids: number[]) {
  return (await api.get<{ data: AdjItem[] }>('/api/stock-adjustments/items', { params: { warehouse_id: warehouseId, ids } })).data.data
}

/** Save a draft: a new one (no id) or a change. */
export function useSaveAdjustment() {
  const qc = useQueryClient()
  return useMutation({
    mutationFn: async ({ id, body }: { id?: number; body: AdjBody }) =>
      (id ? await api.put<{ data: AdjustmentDetail }>(`/api/stock-adjustments/${id}`, body) : await api.post<{ data: AdjustmentDetail }>('/api/stock-adjustments', body)).data.data,
    meta: { successMessage: false },
    onSuccess: () => qc.invalidateQueries({ queryKey: KEY }),
  })
}

export type AdjAction = 'submit' | 'approve' | 'reject' | 'reopen' | 'cancel' | 'post' | 'reverse' | 'accurate-recorded'

const DONE: Record<AdjAction, string> = {
  submit: 'Submitted for approval.', approve: 'Approved: the stock is adjusted.', reject: 'Rejected.', reopen: 'Back to draft.', cancel: 'Cancelled.',
  post: 'Posted: the stock is adjusted.', reverse: 'Reversal draft created.', 'accurate-recorded': 'Marked as entered in Accurate.',
}

export function useAdjAction() {
  const qc = useQueryClient()
  return useMutation({
    mutationFn: async ({ id, action, data }: { id: number; action: AdjAction; data?: { note?: string | null; reason?: string; serials?: Record<number, string[]> } }) =>
      (await api.post<{ data: AdjustmentDetail }>(`/api/stock-adjustments/${id}/${action}`, data ?? {})).data.data,
    meta: { successMessage: false },
    // also after a refusal: what the page shows (the stock of today, the status) may be old
    onSettled: () => {
      void qc.invalidateQueries({ queryKey: KEY })
      void qc.invalidateQueries({ queryKey: ['item-requests', 'approvals'] })
      for (const k of ['items', 'inventory', 'stock-card', 'stock-movements']) void qc.invalidateQueries({ queryKey: [k] })
    },
  })
}
export const adjDone = (a: AdjAction) => DONE[a]

export const fmtQty = (n: number | null | undefined) => (n == null ? '–' : n.toLocaleString('id-ID', { maximumFractionDigits: 2 }))
export const signed = (n: number) => `${n > 0 ? '+' : ''}${fmtQty(n)}`
/** more = green, less = red */
export const diffTone = (n: number) => (n > 0 ? 'text-emerald-700 dark:text-emerald-400' : n < 0 ? 'text-red-600 dark:text-red-400' : 'text-muted-foreground')
