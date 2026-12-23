import { useState } from 'react'
import { Loader2, Trash2 } from 'lucide-react'
import { apiErrorMessage } from '@/lib/api'
import { invalidTo, toast } from '@/lib/notify'
import { useAddDirect, usePoPeople } from '@/features/poDrafts/api'
import { SearchSelect } from '@/components/ui/search-select'
import { ItemPicker } from '@/components/ItemPicker'
import { Button } from '@/components/ui/button'
import { Input } from '@/components/ui/input'
import { Label } from '@/components/ui/label'
import { Modal } from '@/components/ui/modal'

interface Row { id: number; code: string; description: string; unit: string | null; qty: string }

/**
 * Add (non-PR): items to buy without a Purchase Request. They wait in Orders like the items of an approved Purchase
 * Request (code, item, qty, unit, division, requester, needed); the supplier is picked later, at Create PO.
 */
export function AddDirectModal({ onClose }: { onClose: () => void }) {
  const add = useAddDirect()
  const people = usePoPeople()
  const ready = !!people.data?.ready
  const [requester, setRequester] = useState('')
  const [divisi, setDivisi] = useState('')
  const [rows, setRows] = useState<Row[]>([])
  const [needed, setNeeded] = useState('')
  const [notes, setNotes] = useState('')
  const [err, setErr] = useState<string | null>(null)
  const submit = () => {
    setErr(null)
    if (ready && !requester) return invalidTo(setErr, 'Pick the requester.', 'np-requester')
    if (ready && !divisi) return invalidTo(setErr, 'Pick the division.', 'np-divisi')
    if (!rows.length) return invalidTo(setErr, 'Add the items to buy.', 'Search items')
    const bad = rows.find((r) => !(Number(r.qty.replace(',', '.')) > 0))
    if (bad) return invalidTo(setErr, `Fill in the quantity of ${bad.description} (more than 0).`, `Qty ${bad.description}`)
    add.mutate({ needed_date: needed || null, notes: notes.trim() || null, ...(ready ? { requester, divisi } : {}), lines: rows.map((r) => ({ item_id: r.id, qty: Number(r.qty.replace(',', '.')) })) }, {
      onSuccess: (d) => { toast.success(`${d.lines} items added to Orders.`); onClose() },
      onError: (e) => setErr(apiErrorMessage(e)),
    })
  }
  return (
    <Modal open onClose={onClose} title="Add order (non-PR)" className="max-w-3xl"
      description="Items to buy without a Purchase Request. They wait in Orders like the others; the supplier and price are picked at Create PO."
      footer={<>
        <span className="mr-auto text-sm text-muted-foreground">{rows.length} items</span>
        <Button variant="outline" size="sm" onClick={onClose}>Cancel</Button>
        <Button size="sm" disabled={add.isPending} onClick={submit}>{add.isPending && <Loader2 className="size-4 animate-spin" />} Add to Orders</Button>
      </>}>
      <div className="space-y-4">
        {ready && (
          <div className="grid gap-3 sm:grid-cols-2">
            <div className="space-y-1"><Label htmlFor="np-requester">Requester *</Label>
              <SearchSelect id="np-requester" aria-label="Requester" value={requester} placeholder={people.isLoading ? 'Loading…' : 'Pick the requester'}
                options={(people.data?.people ?? []).map((p) => ({ value: p.name, label: p.divisi ? `${p.name} · ${p.divisi}` : p.name }))}
                onChange={(v) => { setRequester(v); const d = people.data?.people.find((p) => p.name === v)?.divisi; if (d) setDivisi(d) }} /></div>
            <div className="space-y-1"><Label htmlFor="np-divisi">Division *</Label>
              <SearchSelect id="np-divisi" aria-label="Division" value={divisi} placeholder="Pick the division"
                options={[...new Set([...(people.data?.divisions ?? []), ...(divisi ? [divisi] : [])])].map((d) => ({ value: d, label: d }))} onChange={setDivisi} /></div>
          </div>
        )}
        <ItemPicker onPick={(it) => setRows((rs) => (rs.some((r) => r.id === it.id) ? rs : [...rs, { id: it.id, code: it.code, description: it.description, unit: it.unit, qty: '' }]))} />
        <div className="overflow-x-auto rounded-lg border">
          <table className="w-full text-sm">
            <thead className="whitespace-nowrap border-b bg-muted/40 text-left text-xs text-muted-foreground">
              <tr><th className="px-3 py-2 font-medium">Code</th><th className="min-w-[14rem] px-3 py-2 font-medium">Item</th><th className="px-3 py-2 text-right font-medium">Qty *</th><th className="px-3 py-2 font-medium">Unit</th><th className="w-10" /></tr>
            </thead>
            <tbody className="divide-y">
              {rows.length === 0 && <tr><td colSpan={5} className="px-3 py-8 text-center text-muted-foreground">Search an item above to add it.</td></tr>}
              {rows.map((r) => (
                <tr key={r.id}>
                  <td className="whitespace-nowrap px-3 py-2 text-[13px]">{r.code}</td>
                  <td className="px-3 py-2 font-medium">{r.description}</td>
                  <td className="px-3 py-2"><Input className="ml-auto h-9 w-24 text-right tabular-nums" inputMode="decimal" aria-label={`Qty ${r.description}`} value={r.qty} onChange={(e) => setRows((rs) => rs.map((x) => (x.id === r.id ? { ...x, qty: e.target.value } : x)))} /></td>
                  <td className="px-3 py-2 text-xs">{r.unit ?? '—'}</td>
                  <td className="px-2 py-2"><button type="button" aria-label={`Remove ${r.description}`} className="text-muted-foreground hover:text-destructive" onClick={() => setRows((rs) => rs.filter((x) => x.id !== r.id))}><Trash2 className="size-4" /></button></td>
                </tr>
              ))}
            </tbody>
          </table>
        </div>
        <div className="grid gap-3 sm:grid-cols-2">
          <div className="space-y-1"><Label htmlFor="np-needed">Needed by</Label><Input id="np-needed" type="date" value={needed} onChange={(e) => setNeeded(e.target.value)} /></div>
          <div className="space-y-1"><Label htmlFor="np-notes">Remarks</Label><Input id="np-notes" maxLength={2000} value={notes} onChange={(e) => setNotes(e.target.value)} placeholder="Optional, e.g. workshop stock" /></div>
        </div>
        {err && <p className="text-sm text-destructive">{err}</p>}
      </div>
    </Modal>
  )
}
