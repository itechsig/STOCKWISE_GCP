import { useMutation, useQuery, useQueryClient } from '@tanstack/react-query'
import { api } from '@/lib/api'

export interface PpnRate { id: number | null; name: string; rate: number; is_active: boolean; is_default: boolean }
const NONE: PpnRate[] = []

/** Master PPN. Without its migration the server still gives the rates used before (`ready` false: not editable). */
export function usePpnRates() {
  const q = useQuery({ queryKey: ['ppn-rates'], staleTime: 60_000, queryFn: async () => (await api.get<{ ready: boolean; data: PpnRate[] }>('/api/ppn-rates')).data })
  const all = q.data?.data ?? NONE
  return { ready: q.data?.ready === true, all, usual: all.find((r) => r.is_default)?.rate ?? 11, isLoading: q.isLoading }
}

/** What a document can choose: the active rates, and its own one when that is switched off or changed by now. */
export function offeredRates(all: PpnRate[], own: number | null | undefined): Pick<PpnRate, 'name' | 'rate'>[] {
  const active = all.filter((r) => r.is_active)
  return own == null || active.some((r) => r.rate === own) ? active : [...active, { name: own ? `PPN ${own}%` : 'Tanpa PPN', rate: own }].sort((a, b) => a.rate - b.rate)
}

export function useSavePpnRate() {
  const qc = useQueryClient()
  return useMutation({
    meta: { successMessage: 'PPN saved.' },
    mutationFn: async ({ id, ...data }: Partial<PpnRate>) => (id ? await api.put(`/api/ppn-rates/${id}`, data) : await api.post('/api/ppn-rates', data)).data,
    onSuccess: () => qc.invalidateQueries({ queryKey: ['ppn-rates'] }),
  })
}
