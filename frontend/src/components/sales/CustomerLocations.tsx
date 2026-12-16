import { useState } from 'react'
import { useCustomers, type Customer } from '@/features/salesOrders/api'
import { Button } from '@/components/ui/button'
import { Input } from '@/components/ui/input'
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

/**
 * One field for an address: chosen from the customer's addresses, or typed when it is another one (then the same field
 * becomes a text box). A customer without addresses: typed.
 */
export function AddressField({ id, addresses, value, onChange, text }: {
  id: string; addresses: CustomerAddress[]; value: string; onChange: (address: string) => void
  text: { placeholder: string; other: string; back: string }
}) {
  const [other, setOther] = useState(false)
  const at = addresses.findIndex((a) => a.address === value)
  if (addresses.length > 0 && !other && (at >= 0 || !value)) {
    return (
      <Select id={id} value={at < 0 ? '' : String(at)} onChange={(e) => {
        if (e.target.value === 'other') { setOther(true); onChange('') } else onChange(e.target.value === '' ? '' : addresses[Number(e.target.value)].address)
      }}>
        <option value="">{text.placeholder}</option>
        {addresses.map((a, i) => <option key={i} value={i}>{a.label}: {a.address}</option>)}
        <option value="other">{text.other}</option>
      </Select>
    )
  }
  return (
    <div className="flex gap-2">
      <Input id={id} maxLength={255} value={value} onChange={(e) => { setOther(true); onChange(e.target.value) }} />
      {addresses.length > 0 && <Button type="button" variant="outline" size="sm" className="h-10 shrink-0" onClick={() => { setOther(false); onChange('') }}>{text.back}</Button>}
    </div>
  )
}
