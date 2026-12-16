import { useCustomers, type Customer } from '@/features/salesOrders/api'
import { Select } from '@/components/ui/select'

export interface CustomerAddress { label: string; address: string }

/** Every address of a customer: its main one first, then its locations. */
export function customerAddresses(c: Customer | null | undefined): CustomerAddress[] {
  if (!c) return []
  return [...(c.address ? [{ label: 'Alamat utama', address: c.address }] : []), ...(c.locations ?? []).map((l) => ({ label: l.name, address: l.address }))]
}

/** The addresses as Master Customer has them now (the customer inside a saved document carries no locations). */
export function useCustomerAddresses(c: Customer | null): CustomerAddress[] {
  const { data } = useCustomers({ is_active: '1' })
  return customerAddresses(c && (data?.find((x) => x.id === c.id) ?? c))
}

/** Fills an address field from one of the customer's locations; nothing to choose = not shown. */
export function LocationPicker({ addresses, value, onPick, placeholder }: { addresses: CustomerAddress[]; value: string; onPick: (address: string) => void; placeholder: string }) {
  if (addresses.length < 2) return null
  const at = addresses.findIndex((a) => a.address === value)
  return (
    <Select aria-label={placeholder} value={at < 0 ? '' : String(at)} onChange={(e) => { if (e.target.value !== '') onPick(addresses[Number(e.target.value)].address) }}>
      <option value="">{placeholder}</option>
      {addresses.map((a, i) => <option key={i} value={i}>{a.label}: {a.address}</option>)}
    </Select>
  )
}
