import { useRef, useState } from 'react'
import { useParams } from 'react-router-dom'
import { useMutation, useQuery, useQueryClient } from '@tanstack/react-query'
import { CheckCircle2, FileDown, Loader2, Printer } from 'lucide-react'
import logoUrl from '@/assets/logo.png'
import { exportElementToPdf } from '@/lib/exportDashboardPdf'
import { api, apiErrorMessage } from '@/lib/api'
import { Button } from '@/components/ui/button'
import { Input } from '@/components/ui/input'
import { Textarea } from '@/components/ui/textarea'

type State = 'OPEN' | 'ANSWERED' | 'EXPIRED' | 'UPDATING' | 'CONFIRMED' | 'CANCELLED' | 'PENDING'
interface PublicQuotation {
  state: State; number: string; customer_name: string; quotation_date?: string; valid_until?: string
  payment_terms?: string | null; delivery_terms?: string | null; delivery_address?: string | null; billing_address?: string | null; delivery?: string | null; notes?: string | null
  ppn_rate?: number; subtotal?: number; ppn_amount?: number; total?: number
  lines?: { description: string | null; code: string | null; qty: number; unit: string | null; price: number; discount_pct: number; line_total: number; note: string | null }[]
  company?: Company
  response?: { value: 'ACCEPTED' | 'CHANGES' | 'DECLINED'; name: string | null; at: string | null } | null
}
type Company = { name: string | null; address: string | null; phone: string | null; email: string | null; website: string | null }
const rp = (n?: number) => 'Rp ' + (n ?? 0).toLocaleString('id-ID')
const day = (d?: string | null) => (d ? new Date(d).toLocaleDateString('id-ID', { day: 'numeric', month: 'long', year: 'numeric' }) : '-')
const STATE: Record<State, string> = {
  OPEN: '', ANSWERED: 'Thank you, your answer was received.', EXPIRED: 'This quotation is no longer valid. Please contact us for a new one.',
  UPDATING: 'This quotation is being updated. You will receive the new version shortly.', CONFIRMED: 'This quotation was confirmed and is being processed.',
  CANCELLED: 'This quotation was withdrawn.', PENDING: 'This quotation is not ready yet.',
}
const ANSWER = { ACCEPTED: 'Accepted', CHANGES: 'Changes requested', DECLINED: 'Declined' }

/** The company's letterhead (kop surat): logo, name, contact lines, a double blue rule under it. */
function Letterhead({ company }: { company?: Company }) {
  const name = company?.name ?? 'PT SURYA INTI GAS'
  const contact = [company?.phone && `Telp. ${company.phone}`, company?.email, company?.website].filter(Boolean).join('  ·  ')
  return (
    <div className="flex items-center gap-4 border-b-4 border-double border-[#1e3a8a] pb-3 [print-color-adjust:exact]">
      <img src={logoUrl} alt="" className="size-16 shrink-0 sm:size-20" />
      <div className="min-w-0">
        <div className="text-xl font-bold tracking-wide text-[#1e3a8a] sm:text-2xl">{name}</div>
        {company?.address && <div className="text-xs text-slate-600 sm:text-sm">{company.address}</div>}
        {contact && <div className="text-xs text-slate-600 sm:text-sm">{contact}</div>}
      </div>
    </div>
  )
}

/** /quotation/:token — the customer's view of a quotation (no account). Answering never creates an order. */
export function PublicQuotationPage() {
  const { token = '' } = useParams()
  const qc = useQueryClient()
  const { data, isLoading, isError, error } = useQuery({ queryKey: ['public-quotation', token], queryFn: async () => (await api.get<{ data: PublicQuotation }>(`/api/public/quotations/${token}`)).data.data, retry: false })
  const [choice, setChoice] = useState<'ACCEPTED' | 'CHANGES' | 'DECLINED' | null>(null)
  const [name, setName] = useState('')
  const [note, setNote] = useState('')
  const [po, setPo] = useState('')
  const [files, setFiles] = useState<File[]>([])
  const [website, setWebsite] = useState('')
  const [err, setErr] = useState<string | null>(null)
  const sheet = useRef<HTMLDivElement>(null)
  const [saving, setSaving] = useState(false)
  const downloadPdf = async () => {
    if (!sheet.current || !data) return
    setSaving(true)
    try {
      await exportElementToPdf(sheet.current, { title: 'Sales Quotation', subtitle: data.number, filename: `Sales Quotation ${data.number.replace(/[\\/:*?"<>|]+/g, '-')}.pdf`, cover: false, jpeg: true })
    } finally { setSaving(false) }
  }
  const respond = useMutation({
    mutationFn: async () => {
      const form = new FormData()
      form.append('response', choice!)
      form.append('name', name.trim())
      if (note.trim()) form.append('note', note.trim())
      if (po.trim()) form.append('po_number', po.trim())
      form.append('website', website)
      files.forEach((f) => form.append('files[]', f))
      return (await api.post<{ data: PublicQuotation }>(`/api/public/quotations/${token}/respond`, form)).data.data
    },
    onSuccess: (d) => { qc.setQueryData(['public-quotation', token], d); setChoice(null) },
    onError: (e) => setErr(apiErrorMessage(e)),
  })
  const send = () => {
    setErr(null)
    if (!name.trim()) return setErr('Please fill in your name.')
    if (choice === 'CHANGES' && !note.trim()) return setErr('Please describe the changes you need.')
    respond.mutate()
  }

  return (
    <div className="min-h-screen bg-muted/30 px-4 py-8 print:bg-white print:p-0">
      {/* printing: one clean A4 sheet, only the quotation */}
      <style>{'@page { size: A4; margin: 12mm }'}</style>
      <div className="mx-auto max-w-3xl space-y-4">
        {isLoading && <div className="flex justify-center py-24"><Loader2 className="size-6 animate-spin text-muted-foreground" /></div>}
        {isError && <div className="rounded-lg border bg-card p-8 text-center text-sm">{apiErrorMessage(error)}</div>}
        {data && (
          <>
          <div className="flex flex-wrap items-center justify-end gap-2 print:hidden">
            <Button variant="outline" size="sm" disabled={saving} onClick={() => void downloadPdf()}>
              {saving ? <Loader2 className="size-4 animate-spin" /> : <FileDown className="size-4" />} Download PDF
            </Button>
            <Button variant="outline" size="sm" onClick={() => window.print()}><Printer className="size-4" /> Print</Button>
          </div>
          {STATE[data.state] && <p className="rounded-md border bg-card px-3 py-2 text-sm print:hidden">{STATE[data.state]}{data.response ? ` (${ANSWER[data.response.value]} by ${data.response.name ?? '-'})` : ''}</p>}
          <div className="rounded-lg border bg-card shadow-sm print:border-0 print:shadow-none">
          <div ref={sheet} className="space-y-5 bg-white p-6 text-slate-900 sm:p-8 print:p-0">
            <Letterhead company={data.company} />
            <div className="flex flex-wrap items-start justify-between gap-4">
              <div>
                <div className="text-xs uppercase tracking-wider text-slate-500">To</div>
                <div className="text-base font-semibold">{data.customer_name}</div>
                {(data.billing_address || data.delivery_address) && <div className="max-w-xs whitespace-pre-wrap text-sm text-slate-600">{data.billing_address || data.delivery_address}</div>}
              </div>
              <div className="text-right">
                <div className="text-lg font-bold tracking-wide text-[#1e3a8a] [print-color-adjust:exact]">SALES QUOTATION</div>
                <table className="ml-auto mt-1 text-sm">
                  <tbody>
                    <tr><td className="pr-3 text-left text-slate-500">Number</td><td className="font-mono font-medium">{data.number}</td></tr>
                    {data.quotation_date && <tr><td className="pr-3 text-left text-slate-500">Date</td><td>{day(data.quotation_date)}</td></tr>}
                    {data.valid_until && <tr><td className="pr-3 text-left text-slate-500">Valid until</td><td>{day(data.valid_until)}</td></tr>}
                  </tbody>
                </table>
              </div>
            </div>
            {data.lines && (
              <div className="overflow-x-auto">
                <table className="w-full text-sm">
                  <thead className="bg-[#1e3a8a] text-left text-xs [print-color-adjust:exact]"><tr className="[&>th]:font-semibold [&>th]:!text-white">
                    <th className="px-2 py-2 text-center">No</th><th className="px-2 py-2">Description</th><th className="px-2 py-2 text-right">Qty</th>
                    <th className="px-2 py-2 text-right">Price</th><th className="px-2 py-2 text-right">Disc.</th><th className="px-2 py-2 text-right">Amount</th></tr></thead>
                  <tbody>{data.lines.map((l, i) => (
                    <tr key={i} className="border-b border-slate-200 align-top">
                      <td className="px-2 py-2 text-center tabular-nums text-slate-500">{i + 1}</td>
                      <td className="px-2 py-2">{l.description}{l.note && <div className="text-xs text-slate-500">{l.note}</div>}</td>
                      <td className="whitespace-nowrap px-2 py-2 text-right tabular-nums">{l.qty.toLocaleString('id-ID')} {l.unit}</td>
                      <td className="whitespace-nowrap px-2 py-2 text-right tabular-nums">{rp(l.price)}</td>
                      <td className="px-2 py-2 text-right tabular-nums">{l.discount_pct ? `${l.discount_pct}%` : ''}</td>
                      <td className="whitespace-nowrap px-2 py-2 text-right tabular-nums">{rp(l.line_total)}</td></tr>
                  ))}</tbody>
                  <tfoot className="text-right">
                    <tr><td colSpan={5} className="px-2 pt-3 text-slate-500">Subtotal</td><td className="px-2 pt-3 tabular-nums">{rp(data.subtotal)}</td></tr>
                    <tr><td colSpan={5} className="px-2 text-slate-500">{data.ppn_rate ? `PPN ${data.ppn_rate}%` : 'No PPN'}</td><td className="px-2 tabular-nums">{rp(data.ppn_amount)}</td></tr>
                    <tr><td colSpan={4} /><td colSpan={2} className="px-2 pt-1.5"><div className="h-0.5 bg-slate-800 [print-color-adjust:exact]" /></td></tr>
                    <tr className="font-semibold"><td colSpan={5} className="px-2 pb-2 pt-1.5">Total</td><td className="px-2 pb-2 pt-1.5 tabular-nums">{rp(data.total)}</td></tr>
                  </tfoot>
                </table>
              </div>
            )}
            <dl className="grid gap-3 text-sm sm:grid-cols-2">
              {data.payment_terms && <div><dt className="text-xs uppercase tracking-wider text-slate-500">Payment terms</dt><dd>{data.payment_terms}</dd></div>}
              {data.delivery_terms && <div><dt className="text-xs uppercase tracking-wider text-slate-500">Delivery terms</dt><dd>{data.delivery_terms}</dd></div>}
              {data.delivery && <div><dt className="text-xs uppercase tracking-wider text-slate-500">Delivery</dt><dd>{data.delivery}</dd></div>}
              {data.billing_address && data.delivery_address && data.delivery_address !== data.billing_address && <div><dt className="text-xs uppercase tracking-wider text-slate-500">Delivery address</dt><dd>{data.delivery_address}</dd></div>}
              {data.notes && <div className="sm:col-span-2"><dt className="text-xs uppercase tracking-wider text-slate-500">Notes</dt><dd className="whitespace-pre-wrap">{data.notes}</dd></div>}
            </dl>
            {data.lines && (
              <div className="flex justify-end pt-4 [break-inside:avoid]">
                <div className="w-56 text-center text-sm">
                  <div>Best regards,</div>
                  <div className="font-semibold">{data.company?.name ?? 'PT SURYA INTI GAS'}</div>
                  <div className="mt-16 border-t border-slate-400" />
                </div>
              </div>
            )}
          </div>
            {data.state === 'OPEN' && (
              <div className="space-y-3 border-t px-6 py-4 sm:px-8 print:hidden">
                {!choice ? (
                  <div className="flex flex-wrap gap-2">
                    <Button onClick={() => setChoice('ACCEPTED')}><CheckCircle2 className="size-4" /> Accept quotation</Button>
                    <Button variant="outline" onClick={() => setChoice('CHANGES')}>Request changes</Button>
                    <Button variant="outline" className="text-destructive" onClick={() => setChoice('DECLINED')}>Decline</Button>
                  </div>
                ) : (
                  <div className="space-y-3">
                    <div className="text-sm font-medium">{ANSWER[choice]}</div>
                    <Input aria-label="Your name" placeholder="Your name *" maxLength={150} value={name} onChange={(e) => setName(e.target.value)} />
                    {choice === 'ACCEPTED' && <>
                      <Input aria-label="PO number" placeholder="Your PO number (optional)" maxLength={60} value={po} onChange={(e) => setPo(e.target.value)} />
                      <label className="block text-sm"><span className="text-xs text-muted-foreground">Attach your PO document (optional, PDF / image, max 10 MB each)</span>
                        <Input type="file" multiple accept=".pdf,.jpg,.jpeg,.png,.webp,.doc,.docx,.xls,.xlsx" onChange={(e) => setFiles(Array.from(e.target.files ?? []).slice(0, 5))} /></label>
                    </>}
                    <Textarea rows={3} maxLength={1000} aria-label="Note" placeholder={choice === 'CHANGES' ? 'What should be changed? *' : 'Note (optional)'} value={note} onChange={(e) => setNote(e.target.value)} />
                    <input type="text" tabIndex={-1} autoComplete="off" className="hidden" aria-hidden value={website} onChange={(e) => setWebsite(e.target.value)} />
                    {err && <p className="text-sm text-destructive">{err}</p>}
                    <div className="flex gap-2"><Button variant="ghost" onClick={() => setChoice(null)}>Back</Button><Button disabled={respond.isPending} onClick={send}>{respond.isPending && <Loader2 className="size-4 animate-spin" />} Send answer</Button></div>
                  </div>
                )}
              </div>
            )}
          </div>
          </>
        )}
      </div>
    </div>
  )
}
