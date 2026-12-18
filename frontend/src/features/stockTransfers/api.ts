import { keepPreviousData, useMutation, useQuery, useQueryClient } from '@tanstack/react-query'
import { api } from '@/lib/api'
import type { Paginated } from '@/types/inventory'

/** Transfer Stok: posted when made (the goods move at once); REVERSED when moved back with a reason. */
export type TransferStatus = 'POSTED' | 'REVERSED'

export const TRANSFER_STATUS: Record<TransferStatus, { label: string; variant: 'success' | 'neutral' }> = {
  POSTED: { label: 'Moved', variant: 'success' },
  REVERSED: { label: 'Cancelled', variant: 'neutral' },
}

export interface WarehouseRef { id: number; code: string; name: string }

export interface Transfer {
  id: number; number: string; date: string | null; status: TransferStatus; notes: string | null
  from: WarehouseRef | null; to: WarehouseRef | null; created_by: string | null; created_at: string | null
  lines_count?: number; total_qty?: number
}

export interface TransferLine { id: number; item_id: number; code: string | null; description: string | null; unit: string | null; qty: number; note: string | null }

export interface TransferDetail extends Transfer {
  reversed_by: string | null; reversed_at: string | null; reverse_reason: string | null
  lines: TransferLine[]
  can: { reverse: boolean }
}

/** A Master Item with its free stock (on hand − held) per warehouse id. */
export interface TransferItem { id: number; code: string; description: string; unit: string | null; free: Record<string, number> }

export interface TransferBody {
  transfer_date: string; from_warehouse_id: number; to_warehouse_id: number; notes: string | null
  lines: { item_id: number; qty: string; note: string | null }[]
}

const KEY = ['stock-transfers']

export interface TransferFilters { search?: string; warehouse_id?: string; status?: string; page?: number }

export function useTransfers(params: TransferFilters) {
  return useQuery({
    queryKey: [...KEY, 'list', params],
    placeholderData: keepPreviousData,
    queryFn: async () => (await api.get<Paginated<Transfer>>('/api/stock-transfers', { params })).data,
  })
}

export function useTransfer(id: number) {
  return useQuery({ queryKey: [...KEY, id], enabled: id > 0, queryFn: async () => (await api.get<{ data: TransferDetail }>(`/api/stock-transfers/${id}`)).data.data })
}

export function useTransferWarehouses(enabled = true) {
  return useQuery({
    queryKey: [...KEY, 'options'],
    enabled,
    staleTime: 5 * 60_000,
    queryFn: async () => (await api.get<{ data: { warehouses: WarehouseRef[] } }>('/api/stock-transfers/form-options')).data.data.warehouses,
  })
}

export function useTransferItems(search: string, enabled = true) {
  return useQuery({
    queryKey: [...KEY, 'items', search],
    enabled,
    placeholderData: keepPreviousData,
    queryFn: async () => (await api.get<{ data: TransferItem[] }>('/api/stock-transfers/items', { params: { search: search || undefined } })).data.data,
  })
}

function invalidateStock(qc: ReturnType<typeof useQueryClient>) {
  void qc.invalidateQueries({ queryKey: KEY })
  for (const k of ['items', 'inventory', 'stock-card', 'stock-movements']) void qc.invalidateQueries({ queryKey: [k] })
}

export function useCreateTransfer() {
  const qc = useQueryClient()
  return useMutation({
    mutationFn: async (body: TransferBody) => (await api.post<{ data: TransferDetail }>('/api/stock-transfers', body)).data.data,
    meta: { successMessage: false },
    onSuccess: () => invalidateStock(qc),
  })
}

export function useReverseTransfer() {
  const qc = useQueryClient()
  return useMutation({
    mutationFn: async ({ id, reason }: { id: number; reason: string }) => (await api.post<{ data: TransferDetail }>(`/api/stock-transfers/${id}/reverse`, { reason })).data.data,
    meta: { successMessage: false },
    onSettled: () => invalidateStock(qc),
  })
}

export const fmtQty = (n: number | null | undefined) => (n == null ? '–' : n.toLocaleString('id-ID', { maximumFractionDigits: 2 }))
