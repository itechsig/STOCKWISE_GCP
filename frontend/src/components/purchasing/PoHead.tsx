import { useState } from 'react'
import { usePoSuppliers, type PoHeadPayload } from '@/features/purchasing/api'
import { useAuth } from '@/auth/AuthContext'
import { Input } from '@/components/ui/input'
import { Label } from '@/components/ui/label'
import { SearchSelect } from '@/components/ui/search-select'
import { Textarea } from '@/components/ui/textarea'

const OTHER = 'other'

/** the head as it was left */
export interface PoHeadDraft { picked: number | null | undefined; address: string | null; keep: boolean; placeKey: string | null; otherName: string; shipAddress: string | null; date: string; expected: string; notes: string }

/** The head of a new PO: the supplier first (its address comes along), then where the goods are sent to and the dates. */
// oxlint-disable-next-line react/only-export-components
export function usePoHead(firstVendor: number | null = null, kept?: PoHeadDraft) {
  const { data, isLoading } = usePoSuppliers()
  const suppliers = data?.data ?? []
  const places = data?.meta.places ?? []
  const ready = !!data?.meta.ship_to_ready
  const [picked, setPicked] = useState<number | null | undefined>(kept?.picked)
  const vendorId = picked === undefined ? (suppliers.some((s) => s.id === firstVendor) ? firstVendor : null) : picked
  const supplier = suppliers.find((s) => s.id === vendorId) ?? null
  // null = as the master has it
  const [address, setAddress] = useState<string | null>(kept?.address ?? null)
  const [keep, setKeep] = useState(kept?.keep ?? false)
  const [placeKey, setPlaceKey] = useState<string | null>(kept?.placeKey ?? null)
  const place = places.find((p) => p.key === (placeKey ?? places[0]?.key)) ?? null
  const [otherName, setOtherName] = useState(kept?.otherName ?? '')
  const [shipAddress, setShipAddress] = useState<string | null>(kept?.shipAddress ?? null)
  const [date, setDate] = useState(() => kept?.date || new Date().toLocaleDateString('en-CA'))
  const [expected, setExpected] = useState(kept?.expected ?? '')
  const [notes, setNotes] = useState(kept?.notes ?? '')

  const supplierAddress = address ?? supplier?.address ?? ''
  const shipTo = place?.name ?? otherName.trim()
  const pickSupplier = (id: number | null) => { setPicked(id); setAddress(null); setKeep(false) }
  /** what is missing in the head and its field, or null */
  const problem = (): [string, string] | null => {
    if (!vendorId) return ['Pick the supplier first.', 'po-supplier']
    if (!date) return ['PO date is required.', 'po-date']
    if (ready && !shipTo) return ['Fill in where the goods are sent to (Ship to).', 'Ship to name']
    return null
  }
  const payload = (): PoHeadPayload => ({
    vendor_id: vendorId!, site_id: place?.site_id ?? places[0]?.site_id ?? null, date, expected_date: expected || null, notes: notes.trim() || null,
    ...(ready ? {
      supplier_address: supplierAddress.trim() || null, ship_to_name: shipTo, ship_to_address: (shipAddress ?? place?.address ?? '').trim() || null,
      ...(keep && supplierAddress.trim() !== (supplier?.address ?? '') ? { save_supplier_address: true } : {}),
    } : {}),
  })
  const state: PoHeadDraft = { picked, address, keep, placeKey, otherName, shipAddress, date, expected, notes }
  return {
    state, isLoading, suppliers, places, ready, vendorId, supplier, pickSupplier, problem, payload,
    f: { supplierAddress, setAddress, keep, setKeep, placeKey: placeKey ?? places[0]?.key ?? '', setPlace: (k: string) => { setPlaceKey(k); setShipAddress(null) }, place, otherName, setOtherName, shipAddress: shipAddress ?? place?.address ?? '', setShipAddress, date, setDate, expected, setExpected, notes, setNotes },
  }
}

export type PoHeadState = ReturnType<typeof usePoHead>

export function PoHeadFields({ head }: { head: PoHeadState }) {
  const { hasPermission } = useAuth()
  const { f, supplier } = head
  const changed = f.supplierAddress.trim() !== '' && f.supplierAddress.trim() !== (supplier?.address ?? '')
  return (
    <section className="rounded-lg border bg-card" aria-label="Purchase order">
      <h3 className="border-b px-4 py-2.5 text-sm font-semibold">1 · Supplier &amp; delivery</h3>
      <div className="grid gap-x-4 gap-y-3 p-4 md:grid-cols-2 xl:grid-cols-4">
        <div className="space-y-1">
          <Label htmlFor="po-supplier">Supplier *</Label>
          <SearchSelect id="po-supplier" aria-label="Supplier" value={head.vendorId ? String(head.vendorId) : ''} placeholder={head.isLoading ? 'Loading…' : 'Pick the supplier'}
            options={head.suppliers.map((s) => ({ value: String(s.id), label: `${s.name}${s.waiting ? ` · ${s.waiting} requested` : ''}${s.items ? '' : ' · no PI yet'}` }))}
            onChange={(v) => head.pickSupplier(v ? Number(v) : null)} />
          {head.supplier && !head.supplier.items && <p className="text-xs text-amber-700 dark:text-amber-300">{head.supplier.name} has no item in the Purchase Information yet: create a PI first, the Director picks and approves it.</p>}
          {!head.isLoading && head.suppliers.length === 0 && <p className="text-xs text-amber-700 dark:text-amber-300">No active vendor in Master Data › Vendor yet.</p>}
          {supplier && (supplier.phone || supplier.email) && <p className="text-xs text-muted-foreground">{[supplier.phone, supplier.email].filter(Boolean).join(' · ')}</p>}
        </div>
        <div className="space-y-1">
          <Label htmlFor="po-supplier-address">Supplier address</Label>
          <Textarea id="po-supplier-address" rows={2} maxLength={255} value={f.supplierAddress} disabled={!head.ready || !supplier} onChange={(e) => f.setAddress(e.target.value)}
            placeholder={supplier ? 'Not in the Vendor master yet' : 'Comes with the supplier'} />
          {changed && hasPermission('master.vendor.manage') && (
            <label className="flex items-center gap-2 text-xs"><input type="checkbox" checked={f.keep} onChange={(e) => f.setKeep(e.target.checked)} /> Save this address in the Vendor master</label>
          )}
        </div>
        {head.ready && (
          <>
            <div className="space-y-1">
              <Label htmlFor="po-ship-to">Ship to *</Label>
              <SearchSelect id="po-ship-to" aria-label="Ship to" value={f.placeKey} options={[...head.places.map((p) => ({ value: p.key, label: p.name })), { value: OTHER, label: 'Other address' }]} onChange={(v) => f.setPlace(v || OTHER)} />
              {!f.place && <Input value={f.otherName} maxLength={150} onChange={(e) => f.setOtherName(e.target.value)} aria-label="Ship to name" placeholder="Name of the place" />}
            </div>
            <div className="space-y-1">
              <Label htmlFor="po-ship-address">Ship to address</Label>
              <Textarea id="po-ship-address" rows={2} maxLength={255} value={f.shipAddress} onChange={(e) => f.setShipAddress(e.target.value)} placeholder="Address the goods are sent to" />
            </div>
          </>
        )}
        <div className="space-y-1"><Label htmlFor="po-date">PO date *</Label><Input id="po-date" type="date" value={f.date} onChange={(e) => f.setDate(e.target.value)} /></div>
        <div className="space-y-1"><Label htmlFor="po-exp">Estimated arrival</Label><Input id="po-exp" type="date" min={f.date || undefined} value={f.expected} onChange={(e) => f.setExpected(e.target.value)} /></div>
        <div className="space-y-1 md:col-span-2"><Label htmlFor="po-notes">Remarks</Label><Input id="po-notes" value={f.notes} maxLength={2000} onChange={(e) => f.setNotes(e.target.value)} placeholder="Optional" /></div>
      </div>
    </section>
  )
}
