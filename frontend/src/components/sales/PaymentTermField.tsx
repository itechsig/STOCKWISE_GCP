import { usePaymentTerms } from '@/features/salesOrders/paymentTerms'
import { Input } from '@/components/ui/input'
import { Select } from '@/components/ui/select'

/** The payment term of a document, chosen from the master. One saved before (typed, renamed or switched off) stays shown. */
export function PaymentTermField({ id, value, onChange }: { id?: string; value: string; onChange: (name: string) => void }) {
  const { ready, all } = usePaymentTerms()
  if (!ready) return <Input id={id} maxLength={100} value={value} onChange={(e) => onChange(e.target.value)} />
  const offered = all.filter((t) => t.is_active)
  return (
    <Select id={id} value={value} onChange={(e) => onChange(e.target.value)}>
      <option value="" />
      {value && !offered.some((t) => t.name === value) && <option value={value}>{value}</option>}
      {offered.map((t) => <option key={t.id} value={t.name}>{t.name}</option>)}
    </Select>
  )
}
