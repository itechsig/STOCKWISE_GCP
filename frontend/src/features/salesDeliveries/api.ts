import { keepPreviousData, useQuery } from '@tanstack/react-query'
import { api } from '@/lib/api'
import type { Paginated } from '@/types/inventory'

/** SD: the delivery note (surat jalan) of one shipment of a Sales Order, made by itself. No prices. */
export type SdStatus = 'PREPARED' | 'READY' | 'SHIPPED' | 'DELIVERED'

export const SD_STATUS: Record<SdStatus, { label: string; variant: 'warning' | 'default' | 'success' | 'neutral' }> = {
  PREPARED: { label: 'Waiting for Ready Order', variant: 'warning' },
  READY: { label: 'Ready Order', variant: 'default' },
  SHIPPED: { label: 'Picked up', variant: 'default' },
  DELIVERED: { label: 'Delivered', variant: 'success' },
}

export interface Sd {
  /** of the shipment */
  id: number
  number: string
  date: string
  status: SdStatus
  sales_order: { id: number; number: string; status: string }
  customer_name: string
  customer_po: string | null
  delivery_address: string | null
  delivery_date: string | null
  delivery_method: string | null
  delivery_note: string | null
  npbg: string | null
  taken_by: string | null
  driver: string | null
  vehicle: string | null
  /** what the DMS says of it */
  tracking: { status: import('@/features/salesOrders/api').SoDelivery['status']; label: string | null; number: string; at: string; received_by: string | null } | null
}

export type SdPhoto = 'ready' | 'handover' | 'signature' | 'delivered'

export interface SdDetail extends Sd {
  contact_person: string | null
  phone: string | null
  item_request: { id: number; number: string }
  npbg_id: number | null
  ready: { at: string; by: string | null; photo: boolean } | null
  shipped_at: string | null
  note: string | null
  photos: SdPhoto[]
  delivered: { on: string; to: string | null; note: string | null; by: string | null } | null
  lines: { item_id: number | null; item_code: string | null; description: string; qty: number; unit: string | null; serials: string | null }[]
}

const KEY = 'sales-orders' // refreshed with the orders they belong to

export function useSds(params: { search?: string; status?: string; from?: string; to?: string; page?: number }) {
  return useQuery({ queryKey: [KEY, 'sd', params], queryFn: async () => (await api.get<Paginated<Sd>>('/api/sales-deliveries', { params })).data, placeholderData: keepPreviousData })
}

export function useSd(id: number) {
  return useQuery({ queryKey: [KEY, 'sd', id], queryFn: async () => (await api.get<{ data: SdDetail }>(`/api/sales-deliveries/${id}`)).data.data })
}

export async function sdPhoto(id: number, slot: SdPhoto): Promise<Blob> {
  return (await api.get(`/api/sales-deliveries/${id}/photo/${slot}`, { responseType: 'blob' })).data as Blob
}
