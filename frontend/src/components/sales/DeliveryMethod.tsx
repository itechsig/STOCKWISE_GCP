import { Package, Store, Truck } from 'lucide-react'
import { cn } from '@/lib/utils'
import { Input } from '@/components/ui/input'
import { Select } from '@/components/ui/select'

export type DeliveryMethod = 'DELIVERY' | 'PICKUP' | 'COURIER'

/** how a Sales Order's goods reach the customer: the warehouse goes by it at the handover. Delivered by us has no note: the DMS picks the driver. */
export const DELIVERY_METHOD: Record<DeliveryMethod, { label: string; note: string | null; Icon: typeof Truck }> = {
  DELIVERY: { label: 'Delivered by us', note: null, Icon: Truck },
  PICKUP: { label: 'Picked up by the customer', note: 'Who picks it up (optional)', Icon: Store },
  COURIER: { label: 'Parcel / courier', note: 'Courier, e.g. JNE, J&T (optional)', Icon: Package },
}

export const deliveryText = (m?: string | null, note?: string | null) =>
  m ? `${DELIVERY_METHOD[m as DeliveryMethod]?.label ?? m}${note ? ` · ${note}` : ''}` : null

/** The choice (required) as a dropdown; its short note, when there is one, stands beside it. */
export function DeliveryMethodField({ value, note, onChange, onNote }: { value: DeliveryMethod | ''; note: string; onChange: (m: DeliveryMethod | '') => void; onNote: (n: string) => void }) {
  const hint = value && DELIVERY_METHOD[value].note
  return (
    <div className={cn('grid gap-x-4 gap-y-2', hint && 'sm:grid-cols-2')}>
      <Select id="delivery-method" aria-label="Delivery method" value={value} onChange={(e) => onChange(e.target.value as DeliveryMethod | '')}>
        <option value="" />
        {(Object.keys(DELIVERY_METHOD) as DeliveryMethod[]).map((k) => <option key={k} value={k}>{DELIVERY_METHOD[k].label}</option>)}
      </Select>
      {hint && <Input aria-label="Delivery note" maxLength={150} placeholder={hint} value={note} onChange={(e) => onNote(e.target.value)} />}
    </div>
  )
}
