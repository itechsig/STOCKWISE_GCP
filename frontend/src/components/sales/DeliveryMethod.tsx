import { Package, Store, Truck } from 'lucide-react'
import { cn } from '@/lib/utils'
import { Input } from '@/components/ui/input'
import { Select } from '@/components/ui/select'

export type DeliveryMethod = 'DELIVERY' | 'PICKUP' | 'COURIER'

/** how a Sales Order's goods reach the customer: the warehouse goes by it at the handover. Delivered by us has no note: the DMS picks the driver. */
export const DELIVERY_METHOD: Record<DeliveryMethod, { label: string; hint: string; note: string | null; Icon: typeof Truck }> = {
  DELIVERY: { label: 'Delivered by us', hint: 'Our vehicle / driver takes it to the customer', note: null, Icon: Truck },
  PICKUP: { label: 'Picked up by the customer', hint: 'The customer collects it at the warehouse', note: 'Who picks it up (optional)', Icon: Store },
  COURIER: { label: 'Parcel / courier', hint: 'Sent as a parcel with a courier', note: 'Courier, e.g. JNE, J&T (optional)', Icon: Package },
}

export const deliveryText = (m?: string | null, note?: string | null) =>
  m ? `${DELIVERY_METHOD[m as DeliveryMethod]?.label ?? m}${note ? ` · ${note}` : ''}` : null

/** The choice (required) and a short note beside it. */
export function DeliveryMethodField({ value, note, onChange, onNote }: { value: DeliveryMethod | ''; note: string; onChange: (m: DeliveryMethod) => void; onNote: (n: string) => void }) {
  return (
    <div className="space-y-2">
      <div role="radiogroup" data-field="delivery-method" aria-label="Delivery method" className="grid gap-2 sm:grid-cols-3">
        {(Object.keys(DELIVERY_METHOD) as DeliveryMethod[]).map((k) => {
          const { label, hint, Icon } = DELIVERY_METHOD[k]
          return (
            <button key={k} type="button" role="radio" aria-checked={value === k} onClick={() => onChange(k)}
              className={cn('flex items-start gap-2 rounded-lg border px-3 py-2 text-left transition-colors', value === k ? 'border-primary bg-primary/5 ring-1 ring-primary' : 'hover:bg-muted/50')}>
              <Icon className={cn('mt-0.5 size-4 shrink-0', value === k ? 'text-primary' : 'text-muted-foreground')} />
              <span><span className={cn('block text-sm font-medium', value === k && 'text-primary')}>{label}</span><span className="block text-xs text-muted-foreground">{hint}</span></span>
            </button>
          )
        })}
      </div>
      {value && DELIVERY_METHOD[value].note && <Input aria-label="Delivery note" maxLength={150} placeholder={DELIVERY_METHOD[value].note} value={note} onChange={(e) => onNote(e.target.value)} />}
    </div>
  )
}

/** The same choice as a dropdown, with the note beside it (the Sales Quotation form). Empty = not chosen yet. */
export function DeliveryMethodSelect({ value, note, onChange, onNote }: { value: DeliveryMethod | ''; note: string; onChange: (m: DeliveryMethod | '') => void; onNote: (n: string) => void }) {
  return (
    <div className="grid gap-2 sm:grid-cols-2">
      <Select aria-label="Delivery method" value={value} onChange={(e) => onChange(e.target.value as DeliveryMethod | '')}>
        <option value="">Pilih Pengiriman</option>
        {(Object.keys(DELIVERY_METHOD) as DeliveryMethod[]).map((k) => <option key={k} value={k}>{DELIVERY_METHOD[k].label}</option>)}
      </Select>
      {value && DELIVERY_METHOD[value].note && <Input aria-label="Delivery note" maxLength={150} placeholder={DELIVERY_METHOD[value].note} value={note} onChange={(e) => onNote(e.target.value)} />}
    </div>
  )
}
