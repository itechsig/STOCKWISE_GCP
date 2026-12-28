import { useState } from 'react'
import { useCustomers, type Customer } from '@/features/salesOrders/api'
import { Button } from '@/components/ui/button'
import { Input } from '@/components/ui/input'
import { Select } from '@/components/ui/select'

export interface CustomerAddress { label: string; address: string }

/**
 * Every active address of a customer, named by what it is for: "Invoicing" and "Delivery (its name)". Those of the field
 * itself come first, so an address that serves both is shown there under the field's own name.
 */
export function customerAddresses(c: Customer | null | undefined, first: 'invoicing' | 'delivery'): CustomerAddress[] {
  if (!c) return []
  const main = defaultInvoicing(c)
  const invoicing = main ? [{ label: 'Invoicing', address: main }] : []
  const delivery = (c.locations ?? []).flatMap((l) => (l.address && l.is_active !== false ? [{ label: l.name ? `Delivery (${l.name})` : 'Delivery', address: l.address }] : []))
  return first === 'delivery' ? [...delivery, ...invoicing] : [...invoicing, ...delivery]
}

/** Where it is billed: its invoicing address, unless switched off. */
export const defaultInvoicing = (c: Customer | null | undefined): string => (c && c.address_active !== false ? c.address ?? '' : '')

/** Where its goods go unless the user says otherwise: the only delivery address, or the invoicing one without any; with several, '' (choose). */
export function defaultDelivery(c: Customer | null | undefined): string {
  const places = (c?.locations ?? []).flatMap((l) => (l.address && l.is_active !== false ? [l.address] : []))
  return places.length === 1 ? places[0] : places.length ? '' : defaultInvoicing(c)
}

/** The customer as Master Customer has it now (the one inside a saved document carries no locations). */
export function useMasterCustomer(c: Customer | null): Customer | null {
  const { data } = useCustomers({ is_active: '1' })
  return c && (data?.find((x) => x.id === c.id) ?? c)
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
