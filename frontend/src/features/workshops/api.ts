import { useMutation, useQuery, useQueryClient } from '@tanstack/react-query'
import { api } from '@/lib/api'

/** Master Workshop (bengkel): ours (internal) or outside, used by Sales Quotation and maintenance. */
export type Workshop = {
  id: number
  name: string
  is_internal: boolean
  /** typed freely, e.g. "Sidoarjo" */
  site: string | null
  is_active: boolean
  /** documents (quotations, maintenance) that use it: one in use is deactivated, not deleted */
  used: number
}

export type WorkshopPayload = { name?: string; is_internal?: boolean; site?: string | null; is_active?: boolean }

export function useWorkshops(params: { search?: string; is_active?: string; is_internal?: string } = {}) {
  return useQuery({
    queryKey: ['workshops', params],
    queryFn: async () => (await api.get<{ data: Workshop[] }>('/api/workshops', { params })).data.data,
  })
}

function useRefresh() {
  const qc = useQueryClient()
  return () => {
    void qc.invalidateQueries({ queryKey: ['workshops'] })
    // the Sales Quotation form lists the active workshops
    void qc.invalidateQueries({ queryKey: ['sales-quotations', 'form-options'] })
  }
}

export function useSaveWorkshop() {
  const refresh = useRefresh()
  return useMutation({
    mutationFn: async ({ id, ...body }: WorkshopPayload & { id?: number }) =>
      id
        ? (await api.put<{ data: Workshop }>(`/api/workshops/${id}`, body)).data.data
        : (await api.post<{ data: Workshop }>('/api/workshops', body)).data.data,
    onSuccess: refresh,
  })
}

export function useDeleteWorkshop() {
  const refresh = useRefresh()
  return useMutation({
    mutationFn: async (id: number) => (await api.delete(`/api/workshops/${id}`)).data,
    onSuccess: refresh,
  })
}
