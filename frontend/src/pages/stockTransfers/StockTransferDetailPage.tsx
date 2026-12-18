import { useState } from 'react'
import { useParams } from 'react-router-dom'
import { Loader2, RotateCcw } from 'lucide-react'
import { fmtQty, useReverseTransfer, useTransfer } from '@/features/stockTransfers/api'
import { Route, TransferStatusBadge, fmtDate } from '@/pages/stockTransfers/StockTransferListPage'
import { apiErrorMessage } from '@/lib/api'
import { toast } from '@/lib/notify'
import { BackLink } from '@/components/BackLink'
import { DetailFallback } from '@/components/DetailFallback'
import { DocPage, DocSection, FieldGrid } from '@/components/doc/DocLayout'
import { Button } from '@/components/ui/button'
import { Label } from '@/components/ui/label'
import { Modal } from '@/components/ui/modal'
import { Textarea } from '@/components/ui/textarea'
import { TemplatePrintButton } from '@/components/TemplatePrintButton'

const fmtAt = (v: string | null) => (v ? new Date(v).toLocaleString('en-GB', { dateStyle: 'medium', timeStyle: 'short' }) : '–')

/** One transfer: where from, where to, which items; cancelled (moved back) with a reason. */
export function StockTransferDetailPage() {
  const id = Number(useParams().id) || 0
  const { data: d, isLoading, isError, error } = useTransfer(id)
  const reverse = useReverseTransfer()
  const [asking, setAsking] = useState(false)
  const [reason, setReason] = useState('')

  if (isError) return <div className="space-y-4"><BackLink to="/stock-transfers" label="Stock Transfer" /><p role="alert" className="text-sm text-destructive">{apiErrorMessage(error)}</p></div>
  if (isLoading || !d) return <div className="space-y-4"><BackLink to="/stock-transfers" label="Stock Transfer" /><DetailFallback loading={isLoading} /></div>

  const confirm = () => {
    if (!reason.trim()) { toast.invalid('Write the reason.'); return }
    reverse.mutate({ id, reason: reason.trim() }, {
      onSuccess: () => { toast.success('Transfer cancelled: the goods are back in ' + (d.from?.code ?? 'the source') + '.'); setAsking(false); setReason('') },
      onError: (e) => toast.fromError(e, apiErrorMessage(e)),
    })
  }

  return (
    <DocPage
      back={{ to: '/stock-transfers', label: 'Stock Transfer' }} kind="Stock Transfer" number={d.number}
      status={<TransferStatusBadge status={d.status} />}
      subtitle={<span className="inline-flex flex-wrap items-center gap-2"><Route t={d} /> · {fmtDate(d.date)}</span>}
      actions={<>{d.can.reverse && <Button size="sm" variant="outline" onClick={() => { setReason(''); setAsking(true) }}><RotateCcw className="size-4" /> Cancel transfer</Button>}<TemplatePrintButton docType="TRANSFER" id={d.id} /></>}
    >
      {d.status === 'REVERSED' && <p className="rounded-md border bg-muted/40 px-3 py-2 text-sm"><b>Cancelled by {d.reversed_by} ({fmtAt(d.reversed_at)}):</b> {d.reverse_reason}. The goods went back to {d.from?.code}.</p>}
      <DocSection title="Information">
        <FieldGrid cols={3} items={[
          { label: 'Date', value: fmtDate(d.date) },
          { label: 'From warehouse', value: d.from ? `${d.from.code}${d.from.name !== d.from.code ? ` — ${d.from.name}` : ''}` : '–' },
          { label: 'To warehouse', value: d.to ? `${d.to.code}${d.to.name !== d.to.code ? ` — ${d.to.name}` : ''}` : '–' },
          { label: 'Created by', value: `${d.created_by ?? '–'} · ${fmtAt(d.created_at)}` },
          { label: 'Items', value: d.lines.length },
        ]} />
        {d.notes && <p className="mt-3 whitespace-pre-wrap border-t pt-3"><span className="text-muted-foreground">Notes: </span>{d.notes}</p>}
      </DocSection>
      <DocSection title="Items" count={d.lines.length} flush>
        <div className="overflow-x-auto">
          <table className="w-full min-w-[560px] text-sm">
            <thead className="border-b bg-muted/40 text-left text-xs text-muted-foreground">
              <tr><th className="w-10 px-3 py-2 text-right font-medium">#</th><th className="px-3 py-2 font-medium">Item</th><th className="px-3 py-2 text-right font-medium">Qty</th><th className="px-3 py-2 font-medium">UOM</th><th className="px-3 py-2 font-medium">Note</th></tr>
            </thead>
            <tbody className="divide-y">
              {d.lines.map((l, i) => (
                <tr key={l.id}>
                  <td className="px-3 py-2 text-right text-xs tabular-nums text-muted-foreground">{i + 1}</td>
                  <td className="px-3 py-2"><div className="font-medium">{l.description}</div><div className="text-xs text-muted-foreground">{l.code}</div></td>
                  <td className="px-3 py-2 text-right font-semibold tabular-nums">{fmtQty(l.qty)}</td>
                  <td className="px-3 py-2">{l.unit ?? '-'}</td>
                  <td className="px-3 py-2 text-muted-foreground">{l.note ?? ''}</td>
                </tr>
              ))}
            </tbody>
          </table>
        </div>
      </DocSection>

      {asking && (
        <Modal open onClose={() => setAsking(false)} className="max-w-md" title={`Cancel ${d.number}?`}
          description={`The goods go back from ${d.to?.code} to ${d.from?.code}. Only possible while they are still free in ${d.to?.code}.`}
          footer={<>
            <Button variant="outline" size="sm" onClick={() => setAsking(false)}>Close</Button>
            <Button size="sm" disabled={reverse.isPending} onClick={confirm}>{reverse.isPending && <Loader2 className="size-4 animate-spin" />}Cancel transfer</Button>
          </>}>
          <div className="space-y-1.5"><Label htmlFor="trf-why">Reason *</Label><Textarea id="trf-why" rows={3} maxLength={255} autoFocus value={reason} onChange={(e) => setReason(e.target.value)} /></div>
        </Modal>
      )}
    </DocPage>
  )
}
