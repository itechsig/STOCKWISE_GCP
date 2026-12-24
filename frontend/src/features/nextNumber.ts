import { useQuery } from '@tanstack/react-query'
import { api } from '@/lib/api'

/**
 * The number a new SQ / SO gets if it is saved now. It is taken only when saving, so a form closed again skips none;
 * asked again every half minute, as someone else may save first.
 */
export function useNextNumber(doc: 'sales-quotations' | 'sales-orders', enabled: boolean): string | undefined {
  return useQuery({
    queryKey: [doc, 'next-number'], enabled, refetchOnMount: 'always', refetchInterval: 30_000,
    queryFn: async () => (await api.get<{ data: { number: string } }>(`/api/${doc}/next-number`)).data.data.number,
  }).data
}
