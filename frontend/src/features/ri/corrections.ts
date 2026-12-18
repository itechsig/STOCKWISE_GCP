import { useMutation, useQuery, useQueryClient } from '@tanstack/react-query'
import { api } from '@/lib/api'

/** Koreksi RI: asked by the warehouse, applied only when somebody else approves it. */
export type CorrectionStatus = 'PENDING' | 'APPROVED' | 'REJECTED' | 'CANCELLED'

export const CORRECTION_STATUS: Record<CorrectionStatus, { label: string; variant: 'warning' | 'success' | 'danger' | 'neutral' }> = {
  PENDING: { label: 'Waiting for approval', variant: 'warning' },
  APPROVED: { label: 'Approved', variant: 'success' },
  REJECTED: { label: 'Rejected', variant: 'danger' },
  CANCELLED: { label: 'Withdrawn', variant: 'neutral' },
}

export interface RiCorrection {
  id: number; ri_id: number; no_ri: string | null; status: CorrectionStatus; cancels: boolean
  old_qty: number; new_qty: number; old_stock_qty: number | null; new_stock_qty: number | null
  serials_remove: string[]; serials_add: string[]; reason: string
  requested_by: string | null; requested_at: string | null; decided_by: string | null; decided_at: string | null; decision_note: string | null
  can: { decide: boolean; cancel: boolean }
}

export interface RiCorrectionLine {
  id: number; kode_barang: string | null; deskripsi_barang: string | null; kuantitas: number; satuan: string | null
  base_satuan: string | null; stock_qty: number | null; counted: boolean; manage_sn: boolean; serials: string[]
  /** why it cannot be corrected (from Accurate, used goods back, one already waiting, …) */
  refusal: string | null; can_request: boolean
}

export interface RiCorrectionDetail extends RiCorrection {
  ri: { id: number; no_ri: string | null; tgl_ri: string | null; sumber: string | null; vendor: string | null; no_po: string | null; kode_barang: string | null; deskripsi_barang: string | null
    kuantitas: number; satuan: string | null; base_satuan: string | null; lokasi_gudang: string | null; free_stock: number | null } | null
}

export interface RiCorrectionBody { qty: string; stock_qty?: string | null; serials_remove: string[]; serials_add: string[]; reason: string }

const KEY = ['ri-corrections']

export function useRiCorrections(riId: number, enabled = true) {
  return useQuery({
    queryKey: [...KEY, 'ri', riId],
    enabled: enabled && riId > 0,
    queryFn: async () => (await api.get<{ data: { lines: RiCorrectionLine[]; corrections: RiCorrection[] } }>(`/api/ri/${riId}/corrections`)).data.data,
  })
}

export function useRiCorrection(id: number) {
  return useQuery({ queryKey: [...KEY, id], enabled: id > 0, queryFn: async () => (await api.get<{ data: RiCorrectionDetail }>(`/api/ri-corrections/${id}`)).data.data })
}

function refresh(qc: ReturnType<typeof useQueryClient>) {
  void qc.invalidateQueries({ queryKey: KEY })
  for (const k of ['ri', 'items', 'inventory', 'stock-card', 'stock-movements', 'purchase-orders']) void qc.invalidateQueries({ queryKey: [k] })
  void qc.invalidateQueries({ queryKey: ['item-requests', 'approvals'] })
}

export function useRequestRiCorrection() {
  const qc = useQueryClient()
  return useMutation({
    mutationFn: async ({ riId, body }: { riId: number; body: RiCorrectionBody }) => (await api.post<{ data: RiCorrection }>(`/api/ri/${riId}/corrections`, body)).data.data,
    meta: { successMessage: false },
    onSuccess: () => refresh(qc),
  })
}

export function useDecideRiCorrection() {
  const qc = useQueryClient()
  return useMutation({
    mutationFn: async ({ id, action, note }: { id: number; action: 'approve' | 'reject' | 'cancel'; note?: string | null }) =>
      (await api.post<{ data: RiCorrection }>(`/api/ri-corrections/${id}/${action}`, action === 'reject' ? { reason: note } : action === 'approve' ? { note: note ?? null } : {})).data.data,
    meta: { successMessage: false },
    onSettled: () => refresh(qc),
  })
}

export const correctionDone = { approve: 'Correction approved: the receipt, stock and PO are updated.', reject: 'Correction rejected.', cancel: 'Correction withdrawn.' } as const
