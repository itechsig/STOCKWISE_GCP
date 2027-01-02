import { useMutation, useQuery, useQueryClient } from '@tanstack/react-query'
import { api } from '@/lib/api'
import type { Customer } from './api'

export interface PaymentTerm { id: number; name: string; is_active: boolean }
const NONE: PaymentTerm[] = []

/** Master Payment Terms; not ready until its migration has run (then the terms are typed, as before). */
export function usePaymentTerms() {
  const q = useQuery({ queryKey: ['payment-terms'], staleTime: 60_000, queryFn: async () => (await api.get<{ ready: boolean; data: PaymentTerm[] }>('/api/payment-terms')).data })
  return { ready: q.data?.ready === true, all: q.data?.data ?? NONE, isLoading: q.isLoading }
}

/** The usual term of a customer as text, '' without one. */
export const termOf = (all: PaymentTerm[], c: Customer | null | undefined): string => all.find((t) => t.is_active && t.id === c?.payment_term_id)?.name ?? ''

export function useSavePaymentTerm() {
  const qc = useQueryClient()
  return useMutation({
    meta: { successMessage: 'Payment term saved.' },
    mutationFn: async ({ id, ...data }: Partial<PaymentTerm>) => (id ? await api.put(`/api/payment-terms/${id}`, data) : await api.post('/api/payment-terms', data)).data,
    onSuccess: () => qc.invalidateQueries({ queryKey: ['payment-terms'] }),
  })
}
