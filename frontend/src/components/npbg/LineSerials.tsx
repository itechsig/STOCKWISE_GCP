import { SerialPicker } from '@/components/npbg/SerialPicker'
import { useNpbgSerials } from '@/features/npbg/api'

/** The serials of one item in stock, to pick those going out (a handover, or a return to the vendor). */
export function LineSerials({ code, need, picked, onChange, requestId }: { code: string; need: number; picked: string[]; onChange: (v: string[]) => void; requestId?: number }) {
  // the serials this request holds (picked while verifying) are listed too
  const sn = useNpbgSerials(code, requestId)
  // its own serials (already on this NPBG) stay selectable
  const list = [...picked.filter((p) => !(sn.data?.data ?? []).some((s) => s.serial === p)).map((serial) => ({ serial, source: 'TYPED' as const, expired: null })), ...(sn.data?.data ?? [])]
  // old stock received without serials: units on hand with none recorded, so the label's number can be typed
  const allowTyped = sn.isSuccess && ((sn.data?.meta.unrecorded ?? 0) > 0 || (sn.data?.data ?? []).length < need)
  return <SerialPicker serials={list} loading={sn.isLoading} need={need} picked={picked} onChange={onChange} allowTyped={allowTyped} />
}
