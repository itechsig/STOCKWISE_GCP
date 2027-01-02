import { Link, useParams } from 'react-router-dom'
import { useAuth } from '@/auth/AuthContext'
import { apiErrorMessage } from '@/lib/api'
import { toast } from '@/lib/notify'
import { SD_STATUS, sdPhoto, useSd, type SdPhoto } from '@/features/salesDeliveries/api'
import { trackingText } from '@/features/salesOrders/api'
import { fmtDate, fmtDateTime, fmtQty } from '@/features/mrp/api'
import { deliveryText } from '@/components/sales/DeliveryMethod'
import { BackLink } from '@/components/BackLink'
import { DetailFallback } from '@/components/DetailFallback'
import { DocPage, DocPair, DocSection, DocSheet, MetaList } from '@/components/doc/DocLayout'
import { TemplatePrintButton } from '@/components/TemplatePrintButton'
import { Badge } from '@/components/ui/badge'
import { Button } from '@/components/ui/button'
import { showBlob } from '@/components/ui/lightbox'

const PHOTO: Record<SdPhoto, string> = { ready: 'Goods', handover: 'Pickup', signature: 'Signature', delivered: 'Signed delivery note' }
const link = 'text-primary hover:underline'

/** One SD (surat jalan): what goes to the customer, where, with whom, and the proof of it. No prices. */
export function SalesDeliveryDetailPage() {
  const id = Number(useParams().id)
  const { hasPermission } = useAuth()
  const { data: d, isLoading } = useSd(id)
  const back = { to: '/sales-deliveries', label: 'Sales Deliveries' }
  if (!d) return <div className="space-y-4"><BackLink {...back} /><DetailFallback loading={isLoading} /></div>
  const serials = d.lines.some((l) => l.serials)
  return (
    <DocPage back={back} number={d.number} subtitle={d.customer_name} status={<Badge variant={SD_STATUS[d.status].variant}>{SD_STATUS[d.status].label}</Badge>}
      actions={<TemplatePrintButton docType="SD" id={d.id} />}>
      <DocSheet>
        <DocPair>
          <DocSection title="Delivery">
            <MetaList items={[
              { label: 'Date', value: fmtDate(d.date) },
              { label: 'Delivery address', value: d.delivery_address },
              { label: 'PIC', value: [d.contact_person, d.phone].filter(Boolean).join(' · ') },
              { label: 'Method', value: deliveryText(d.delivery_method, d.delivery_note) },
              { label: 'Driver / vehicle', value: [d.driver, d.vehicle].filter(Boolean).join(' · ') },
              { label: 'DMS', value: d.tracking && `${d.tracking.number} · ${trackingText(d.tracking)}` },
              { label: 'Ready Order', value: d.ready && `${fmtDateTime(d.ready.at)}${d.ready.by ? ` · ${d.ready.by}` : ''}` },
              { label: 'Picked up', value: d.shipped_at && `${fmtDateTime(d.shipped_at)}${d.taken_by ? ` · ${d.taken_by}` : ''}` },
              { label: 'Received by', value: d.delivered ? `${d.delivered.to ?? '-'} · ${fmtDate(d.delivered.on)}` : d.tracking?.received_by },
              { label: 'Note', value: d.delivered?.note ?? d.note },
            ]} />
          </DocSection>
          <DocSection title="References">
            <MetaList items={[
              { label: 'Sales Order', value: <Link className={link} to={`/sales-orders/${d.sales_order.id}`}>{d.sales_order.number}</Link> },
              { label: 'Customer PO no.', value: d.customer_po },
              { label: 'Item Request', value: hasPermission('item_request.view') ? <Link className={link} to={`/item-requests/${d.item_request.id}`}>{d.item_request.number}</Link> : d.item_request.number },
              { label: 'Delivery Order', value: d.npbg_id && hasPermission('npbg.view') ? <Link className={link} to={`/npbg/${d.npbg_id}`}>{d.npbg}</Link> : d.npbg },
            ]} />
          </DocSection>
        </DocPair>
        <DocSection title="Items" count={d.lines.length} flush>
          <div className="overflow-x-auto">
            <table className="w-full text-[13px]">
              <thead className="border-b bg-muted/40 text-left text-xs text-muted-foreground"><tr>
                <th className="w-10 py-2.5 pl-4 font-medium">#</th><th className="px-4 py-2.5 font-medium">Item</th>{serials && <th className="px-4 py-2.5 font-medium">Serial no.</th>}<th className="px-4 py-2.5 text-right font-medium">Qty</th>
              </tr></thead>
              <tbody className="divide-y">{d.lines.map((l, i) => (
                <tr key={i} className="align-top">
                  <td className="py-3 pl-4 text-muted-foreground">{i + 1}</td>
                  <td className="px-4 py-3"><div className="font-medium">{l.description}</div><div className="text-xs text-muted-foreground">{l.item_code}</div></td>
                  {serials && <td className="whitespace-pre-wrap px-4 py-3 text-xs">{l.serials}</td>}
                  <td className="whitespace-nowrap px-4 py-3 text-right font-medium tabular-nums">{fmtQty(l.qty)} <span className="text-xs font-normal text-muted-foreground">{l.unit}</span></td>
                </tr>
              ))}</tbody>
            </table>
          </div>
        </DocSection>
        {d.photos.length > 0 && <DocSection title="Photos">
          <div className="flex flex-wrap gap-2">{d.photos.map((p) => <Button key={p} size="sm" variant="outline" onClick={() => void sdPhoto(d.id, p).then((b) => showBlob(b, { alt: `${PHOTO[p]} ${d.number}` })).catch((e) => toast.fromError(e, apiErrorMessage(e)))}>{PHOTO[p]}</Button>)}</div>
        </DocSection>}
      </DocSheet>
    </DocPage>
  )
}
