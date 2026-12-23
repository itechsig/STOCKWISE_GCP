import type { PoHeadDraft } from '@/components/purchasing/PoHead'
import { DraftRestored } from '@/components/FormDraftNote'
import { useFormDraft, useKeepDraft, type FormDraft } from '@/lib/formDraft'
import { rupiah, typed } from '@/lib/money'
import { useEffect, useMemo, useState, type ReactNode } from 'react'
import { useNavigate } from 'react-router-dom'
import { ArrowRightLeft, BadgeCheck, FileText, Loader2, Lock, Package, Trash2, TriangleAlert, Undo2, X } from 'lucide-react'
import { apiErrorMessage } from '@/lib/api'
import { saveOnce } from '@/lib/duplicate'
import { invalidTo, toast } from '@/lib/notify'
import { cn } from '@/lib/utils'
import { usePoDraftActions, usePoDraftLines, type PoDraftLine } from '@/features/poDrafts/api'
import { useCreatePo, usePoSupplierItems } from '@/features/purchasing/api'
import { useAuth } from '@/auth/AuthContext'
import { NewDraftModal } from '@/pages/PriceListDraftPages'
import { PoHeadFields, usePoHead, type PoHeadState } from '@/components/purchasing/PoHead'
import { LastUpdate } from '@/components/purchasing/LastUpdate'
import { PickerField, PickerModal, type PickRow } from '@/components/purchasing/PickerModal'
import { Button } from '@/components/ui/button'
import { Input } from '@/components/ui/input'
import { Modal } from '@/components/ui/modal'

type Mode = 'PR' | 'ITEM'
interface Props {
  mode: Mode
  /** items of Purchase Requests ticked before: these, of their Purchase Requests */
  lineIds?: number[]
  onClose: () => void
  onDone: () => void
}

const PickTag = () => <span className="mt-1 inline-flex items-center gap-1 rounded bg-emerald-600 px-1.5 py-0.5 text-[11px] font-semibold text-white"><BadgeCheck className="size-3" />Director Pick<Lock className="size-3" /></span>

const fmtQty = (n: number) => n.toLocaleString('id-ID', { maximumFractionDigits: 2 })
/** "1.200.000" / "1200,5" / "1200.5" → a number */
const num = (v: string) => {
  const t = v.trim().replace(/\s/g, '')
  return /^\d{1,3}(\.\d{3})+(,\d+)?$/.test(t) ? Number(t.replace(/\./g, '').replace(',', '.')) : Number(t.replace(',', '.'))
}

/** a PO left before it was made; the items of both ways are kept */
interface PoDraft { mode: Mode; head: PoHeadDraft; prs: string[]; dropped: number[]; prQty: Record<number, string>; itemQty: Record<number, string> }

/** Create a PO: the head (supplier, ship to, dates), then its items from Purchase Request(s) or picked directly. */
export function PoCreateModal(props: Props) {
  const [round, setRound] = useState(0)
  return <PoCreate key={round} {...props} onRestart={() => setRound((r) => r + 1)} />
}

function PoCreate({ mode: start, lineIds, onClose, onDone, onRestart }: Props & { onRestart: () => void }) {
  // items ticked in Orders start a PO of their own
  const draft = useFormDraft<PoDraft>(lineIds ? null : 'po')
  const kept = draft.saved?.data
  const [mode, setMode] = useState<Mode>(kept?.mode ?? start)
  // ticked in Orders: their supplier (of the first, when they have several)
  const { data } = usePoDraftLines({})
  const head = usePoHead((lineIds ?? []).map((id) => data?.data.find((l) => l.id === id)?.pi?.vendor_id).find(Boolean) ?? null, kept?.head)
  const tabs = (
    <div className="inline-flex rounded-lg border bg-muted/50 p-0.5" role="radiogroup" aria-label="Create PO from">
      {([['PR', 'From Purchase Request', FileText], ['ITEM', 'From items', Package]] as const).map(([k, label, Icon]) => (
        <button key={k} type="button" role="radio" aria-checked={mode === k} onClick={() => setMode(k)}
          className={cn('inline-flex items-center gap-1.5 rounded-md px-3 py-1.5 text-sm font-medium', mode === k ? 'bg-card text-foreground shadow-sm ring-1 ring-border' : 'text-muted-foreground hover:text-foreground')}>
          <Icon className="size-4" />{label}
        </button>
      ))}
    </div>
  )
  const note = <DraftRestored draft={draft} onRestart={onRestart} />
  return mode === 'PR' ? <FromPr draft={draft} note={note} tabs={tabs} head={head} lineIds={lineIds} onClose={onClose} onDone={onDone} /> : <FromItems draft={draft} note={note} tabs={tabs} head={head} onClose={onClose} onDone={onDone} />
}

/** The page: the head, then the items card (its tabs and picker on top), then the footer with the total. */
function Layout({ note, head, tabs, picker, chips, count, total, pending, onSubmit, onClose, children }: {
  note: ReactNode; head: PoHeadState; tabs: ReactNode; picker: ReactNode; chips?: ReactNode; count: number; total: number; pending: boolean
  onSubmit: () => void; onClose: () => void; children: ReactNode
}) {
  return (
    <Modal page open onClose={onClose} title="Create PO"
      footer={<>
        <span className="mr-auto text-sm">{count > 0 ? <><span className="text-muted-foreground">{count} item{count > 1 ? 's' : ''} · Total </span><span className="font-semibold tabular-nums">{rupiah(total)}</span></> : <span className="text-muted-foreground">No item in this PO yet</span>}</span>
        <Button variant="outline" size="sm" onClick={onClose}>Cancel</Button>
        <Button size="sm" disabled={pending || !count} onClick={onSubmit}>{pending && <Loader2 className="size-4 animate-spin" />} Create PO & submit</Button>
      </>}>
      <div className="mx-auto max-w-[1400px] space-y-4">
        <p className="text-sm text-muted-foreground">One PO, one supplier. Prices come from the Purchase Information picked by the Director; the PO then goes to the Director.</p>
        {note}
        <PoHeadFields head={head} />
        <section className="rounded-lg border bg-card" aria-label="Items">
          <div className="flex flex-wrap items-center justify-between gap-3 border-b px-4 py-2.5">
            <h3 className="text-sm font-semibold">2 · Items</h3>
            {tabs}
          </div>
          <div className="space-y-4 p-4">
            <div className="space-y-2" data-field="po-items">
              {picker}
              {chips}
            </div>
            {children}
          </div>
        </section>
      </div>
    </Modal>
  )
}

const Empty = ({ children }: { children: ReactNode }) => <p className="rounded-lg border border-dashed px-3 py-8 text-center text-sm text-muted-foreground">{children}</p>

// ------------------------------------------------------------------ from a Purchase Request

const prKey = (l: PoDraftLine) => l.ppb?.no_ppb ?? 'Non-PR'

/**
 * Every item of the picked Purchase Request(s): the supplier's at the PI price are ordered; the others wait (another
 * supplier's PO, or a Purchase Information first). An item deleted here is not ordered: it stays in its Purchase Request.
 */
function FromPr({ draft, note, tabs, head, lineIds, onClose, onDone }: Omit<Props, 'mode'> & { draft: FormDraft<PoDraft>; note: ReactNode; tabs: ReactNode; head: PoHeadState }) {
  const left = draft.saved?.data
  const act = usePoDraftActions()
  const navigate = useNavigate()
  const { hasPermission } = useAuth()
  const { data, isLoading } = usePoDraftLines({})
  const waiting = useMemo(() => (data?.data ?? []).filter((l) => l.stage !== 'PO'), [data])
  const [prs, setPrs] = useState<string[]>(left?.prs ?? [])
  const [dropped, setDropped] = useState<Set<number>>(() => new Set(left?.dropped))
  const [picking, setPicking] = useState<string | null>(null)
  // while the popup is open: the Purchase Requests ticked in it, with the items chosen of each
  const [sel, setSel] = useState<Map<string, Set<number>>>(new Map())
  // the popup of one Purchase Request's items; `fresh` = just ticked, so closing it unticks the request
  const [itemsOf, setItemsOf] = useState<{ no: string; fresh: boolean } | null>(null)
  const [piFor, setPiFor] = useState<PoDraftLine[] | null>(null)
  const [qty, setQty] = useState<Record<number, string>>(left?.prQty ?? {})
  const [err, setErr] = useState<string | null>(null)

  // ticked in Orders: their Purchase Requests, with the other items of them left out
  const [seeded, setSeeded] = useState(!lineIds)
  useEffect(() => {
    if (seeded || !data || !lineIds) return
    const ticked = new Set(lineIds)
    const nos = new Set(waiting.filter((l) => ticked.has(l.id)).map(prKey))
    setPrs([...nos])
    setDropped(new Set(waiting.filter((l) => nos.has(prKey(l)) && !ticked.has(l.id)).map((l) => l.id)))
    setSeeded(true)
  }, [data, seeded, lineIds, waiting])

  const byPr = useMemo(() => {
    const m = new Map<string, PoDraftLine[]>()
    for (const l of waiting) m.set(prKey(l), [...(m.get(prKey(l)) ?? []), l])
    return m
  }, [waiting])
  const mine = (l: PoDraftLine) => l.pi != null && l.pi.vendor_id === head.vendorId
  const ofPicked = waiting.filter((l) => prs.includes(prKey(l)))
  const kept = ofPicked.filter((l) => !dropped.has(l.id))
  const out = ofPicked.filter((l) => dropped.has(l.id))
  const lines = kept.filter(mine)
  const others = kept.filter((l) => l.pi && !mine(l))
  const noPi = kept.filter((l) => !l.pi)
  // the other suppliers of what was picked, for a switch
  const otherVendors = [...new Map(others.map((l) => [l.pi!.vendor_id, l.pi!.vendor_name ?? `Vendor #${l.pi!.vendor_id}`])).entries()]

  // every approved Purchase Request waiting, all can be ticked; what is ready for the supplier is said per row
  const prRows: PickRow[] = [...byPr.entries()].map(([no, ls]) => {
    const priced = ls.filter((l) => l.pi).length
    const ready = head.vendorId ? ls.filter(mine).length : priced
    return {
      key: no,
      title: <><span className="font-medium">{no}</span> <span className="text-xs text-muted-foreground">{[ls[0].ppb?.peminta, ls[0].ppb?.divisi].filter(Boolean).join(' · ')}</span></>,
      sub: <span className="line-clamp-2">{ls.map((l) => `${l.description} (${fmtQty(l.qty)} ${l.unit ?? ''})${l.pi ? '' : ' · no PI'}`).join(', ')}</span>,
      right: (
        <span className="flex flex-col items-end gap-0.5">
          {sel.has(no)
            ? <button type="button" className="font-medium text-primary hover:underline" aria-label={`Choose items of ${no}`}
                onClick={(e) => { e.preventDefault(); e.stopPropagation(); setItemsOf({ no, fresh: false }) }}>{sel.get(no)!.size} of {ls.length} item{ls.length > 1 ? 's' : ''} · choose</button>
            : <span>{ls.length} item{ls.length > 1 ? 's' : ''}</span>}
          {ready > 0 ? <span className="text-emerald-700 dark:text-emerald-400">{ready} ready{head.vendorId ? ' for this supplier' : ''}</span> : null}
          {ls.length - priced > 0 && <span className="text-amber-700 dark:text-amber-400">{ls.length - priced} no PI yet</span>}
        </span>
      ),
      text: [no, ls[0].ppb?.peminta, ls[0].ppb?.divisi, ...ls.map((l) => `${l.item_code ?? ''} ${l.description}`)].join(' '),
    }
  })
  /** the requests used, with the items left out of them (by default: those left out before, of the requests kept) */
  const applyPrs = (nos: string[], out?: Set<number>) => {
    const gone = prs.filter((no) => !nos.includes(no))
    const left = out ?? new Set([...dropped].filter((id) => !gone.some((no) => (byPr.get(no) ?? []).some((l) => l.id === id))))
    setPrs(nos)
    setDropped(left)
    // no supplier yet: the one most of these items are priced for
    if (!head.vendorId) {
      const count = new Map<number, number>()
      for (const l of waiting) if (nos.includes(prKey(l)) && !left.has(l.id) && l.pi) count.set(l.pi.vendor_id, (count.get(l.pi.vendor_id) ?? 0) + 1)
      const top = [...count.entries()].sort((a, b) => b[1] - a[1])[0]
      if (top && head.suppliers.some((s) => s.id === top[0])) head.pickSupplier(top[0])
    }
    setPicking(null)
  }
  const removePr = (no: string) => applyPrs(prs.filter((x) => x !== no))

  const idsOf = (no: string) => (byPr.get(no) ?? []).map((l) => l.id)
  /** the popup opens with what is in the PO now */
  const openPicker = (typed: string) => {
    setSel(new Map(prs.map((no) => [no, new Set(idsOf(no).filter((id) => !dropped.has(id)))])))
    setPicking(typed)
  }
  /** a request ticked: all its items, and the popup of its items to choose from; untick: it goes */
  const tickPrs = (keys: string[]) => {
    const added = keys.filter((k) => !sel.has(k))
    const next = new Map([...sel].filter(([k]) => keys.includes(k)))
    for (const k of added) next.set(k, new Set(idsOf(k)))
    setSel(next)
    if (added.length === 1) setItemsOf({ no: added[0], fresh: true })
  }
  const chooseItems = (no: string, ids: number[]) => {
    setSel((m) => { const n = new Map(m); if (ids.length) n.set(no, new Set(ids)); else n.delete(no); return n })
    setItemsOf(null)
  }
  const closeItems = () => {
    if (itemsOf?.fresh) setSel((m) => { const n = new Map(m); n.delete(itemsOf.no); return n })
    setItemsOf(null)
  }
  const applyPicked = (nos: string[]) => applyPrs(nos, new Set(nos.flatMap((no) => idsOf(no).filter((id) => !sel.get(no)?.has(id)))))
  const itemRows: PickRow[] = itemsOf ? (byPr.get(itemsOf.no) ?? []).map((l) => ({
    key: String(l.id), text: `${l.item_code ?? ''} ${l.description}`,
    title: <><span className="font-medium">{l.description}</span>{l.item_code && <span className="text-xs text-muted-foreground"> · {l.item_code}</span>}</>,
    sub: <>{fmtQty(l.qty)} {l.unit ?? ''}</>,
    right: l.pi
      ? <span className="flex flex-col items-end"><span>{l.pi.vendor_name ?? `Vendor #${l.pi.vendor_id}`}</span><span>{rupiah(l.pi.unit_price)} · 1 {l.pi.po_unit ?? l.unit}</span></span>
      : <span className="text-amber-700 dark:text-amber-400">no PI yet</span>,
  })) : []

  // in the PO's unit: the PI's (a PCS request sold per KG is ordered in KG, and how much is typed)
  const qtyOf = (l: PoDraftLine) => qty[l.id] ?? (l.pi!.po_qty == null ? '' : typed(l.pi!.po_qty))
  const sub = (l: PoDraftLine) => (num(qtyOf(l)) || 0) * l.pi!.unit_price
  const total = lines.reduce((t, l) => t + sub(l), 0)
  const drop = (id: number) => setDropped((d) => new Set(d).add(id))
  const restore = (id: number) => setDropped((d) => { const n = new Set(d); n.delete(id); return n })

  useKeepDraft<PoDraft>(draft, { mode: 'PR', head: head.state, prs, dropped: [...dropped], prQty: qty, itemQty: left?.itemQty ?? {} }, { title: [head.supplier?.name, lines.length && `${lines.length} items`].filter(Boolean).join(' · '), worth: head.state.picked != null || prs.length > 0 })

  const submit = () => {
    setErr(null)
    const missing = head.problem()
    if (missing) return invalidTo(setErr, ...missing)
    if (!prs.length) return invalidTo(setErr, 'Pick a Purchase Request number first.', 'po-items')
    if (!lines.length) return invalidTo(setErr, 'No item can be ordered from this supplier yet: a Purchase Information approved by the Director is needed first.')
    const bad = lines.find((l) => !(num(qtyOf(l)) > 0))
    if (bad) return invalidTo(setErr, `Fill in qty (> 0) of ${bad.description}${bad.pi!.variable ? `, in ${bad.pi!.po_unit}` : ''}.`, `Qty ${bad.description}`)
    act.createPo.mutate({ ...head.payload(), line_ids: lines.map((l) => l.id), lines: lines.map((l) => ({ id: l.id, qty: num(qtyOf(l)) })) }, {
      onSuccess: (pos) => {
        draft.clear()
        toast.success(`PO ${pos[0].number} created and submitted to the Director.`)
        onDone()
        navigate(`/purchase-orders/${pos[0].id}`)
      },
      onError: (e) => setErr(apiErrorMessage(e)),
    })
  }

  const piItems = (ls: PoDraftLine[]) => ls.filter((l) => l.item_id != null)
  const picker = (
    <>
      <PickerField placeholder={isLoading ? 'Loading…' : prs.length ? 'Add or remove Purchase Requests…' : 'Click or type to pick approved Purchase Requests…'} disabled={isLoading} onOpen={openPicker} />
      {picking !== null && (
        <PickerModal title="Pick Purchase Requests" description="Approved and waiting to be ordered. Tick one to choose its items, then tick another to add its items too. An item left out stays waiting in its Purchase Request."
          rows={prRows} selected={prs} value={[...sel.keys()]} onChange={tickPrs} initialSearch={picking} placeholder="Search number, item, requester, division"
          empty="No approved Purchase Request is waiting." applyLabel={(n) => (n ? `Use ${n} Purchase Request${n > 1 ? 's' : ''}` : 'Use none')}
          onApply={applyPicked} onClose={() => setPicking(null)} />
      )}
      {picking !== null && itemsOf && (
        <PickerModal key={itemsOf.no} title={`Items of ${itemsOf.no}`} description="Tick the items for this PO. The ones not ticked stay waiting in the Purchase Request."
          rows={itemRows} selected={[...(sel.get(itemsOf.no) ?? [])].map(String)} placeholder="Search code, name"
          empty="No item waiting in this Purchase Request." applyLabel={(n) => (n ? `Use ${n} item${n > 1 ? 's' : ''}` : 'Use none')}
          onApply={(keys) => chooseItems(itemsOf.no, keys.map(Number))} onClose={closeItems} />
      )}
    </>
  )
  const chips = prs.length > 0 && (
    <div className="flex flex-wrap items-center gap-1.5">
      {prs.map((no) => (
        <span key={no} className="inline-flex items-center gap-1 rounded-full border bg-primary/5 px-2.5 py-0.5 text-sm">{no}
          <button type="button" aria-label={`Remove ${no}`} className="text-muted-foreground hover:text-destructive" onClick={() => removePr(no)}><X className="size-3.5" /></button>
        </span>
      ))}
    </div>
  )

  return (
    <Layout note={note} head={head} tabs={tabs} picker={picker} chips={chips} count={lines.length} total={total} pending={act.createPo.isPending} onSubmit={submit} onClose={onClose}>
      {!prs.length && <Empty>Pick one or more approved Purchase Requests above: all their items come in here.</Empty>}
      {prs.length > 0 && !head.vendorId && (
        <p className="rounded-lg border border-amber-300 bg-amber-50/60 px-3 py-2 text-sm text-amber-900 dark:border-amber-800 dark:bg-amber-950/20 dark:text-amber-200">
          Pick the supplier in step 1: only its items (priced in the Purchase Information) are ordered in this PO.
        </p>
      )}

      {lines.length > 0 && (
        <div className="overflow-x-auto rounded-lg border">
          <table className="w-full min-w-[720px] text-sm">
            <thead className="whitespace-nowrap border-b bg-muted/40 text-left text-xs text-muted-foreground">
              <tr><th className="min-w-[16rem] px-3 py-2 font-medium">Item</th><th className="px-3 py-2 font-medium">Purchase Request</th><th className="px-3 py-2 text-right font-medium">Qty</th><th className="px-3 py-2 text-right font-medium">Price (PI)</th><th className="px-3 py-2 text-right font-medium">Subtotal</th><th className="w-10" /></tr>
            </thead>
            <tbody className="divide-y">
              {lines.map((l) => (
                <tr key={l.id} className="align-top">
                  <td className="px-3 py-2.5"><div className="font-medium">{l.description}</div><div className="text-xs text-muted-foreground">{l.item_code}</div><PickTag /></td>
                  <td className="whitespace-nowrap px-3 py-2.5 text-xs"><div>{prKey(l)}</div><div className="text-muted-foreground">{[l.ppb?.peminta, l.ppb?.divisi].filter(Boolean).join(' · ')}</div></td>
                  <td className="px-3 py-2">
                    <div className="flex items-center justify-end gap-1">
                      <Input className="h-9 w-20 text-right tabular-nums" inputMode="decimal" value={qtyOf(l)} aria-label={`Qty ${l.description}`} onChange={(e) => setQty((q) => ({ ...q, [l.id]: e.target.value }))} />
                      <span className="w-10 text-xs text-muted-foreground">{l.pi!.po_unit ?? l.unit ?? ''}</span>
                    </div>
                    {l.pi!.po_unit_id !== l.unit_id && (
                      <div className="mt-1 whitespace-nowrap text-right text-[11px] text-muted-foreground">
                        requested {fmtQty(l.pi!.need_base)} {l.pi!.base_unit ?? l.unit}
                        {l.pi!.ratio ? <> · = {fmtQty(Math.round((num(qtyOf(l)) || 0) * l.pi!.ratio * 100) / 100)} {l.pi!.base_unit}</> : null}
                        {l.pi!.variable && <div className="text-sky-700 dark:text-sky-300">content varies: counted at receipt</div>}
                        {l.pi!.history && l.pi!.history.receipts > 0 && <div title="What earlier receipts made. Reference only.">earlier {fmtQty(l.pi!.history.min ?? 0)}–{fmtQty(l.pi!.history.max ?? 0)} {l.pi!.base_unit}/{l.pi!.po_unit} ({l.pi!.history.receipts} receipts)</div>}
                      </div>
                    )}
                  </td>
                  <td className="whitespace-nowrap px-3 py-2.5 text-right tabular-nums">{rupiah(l.pi!.unit_price)}<span className="text-xs text-muted-foreground"> · 1 {l.pi!.po_unit ?? l.unit}</span>
                    <LastUpdate className="ml-auto" updates={l.pi!.updates} now={l.pi!.unit_price} unit={l.pi!.po_unit} label={`${l.description} · ${l.pi!.vendor_name ?? ''}`} /></td>
                  <td className="whitespace-nowrap px-3 py-2.5 text-right font-medium tabular-nums">{rupiah(sub(l))}</td>
                  <td className="px-2 py-2.5">
                    <button type="button" aria-label={`Delete ${l.description}`} title="Not in this PO: it stays in the Purchase Request" className="text-muted-foreground hover:text-destructive" onClick={() => drop(l.id)}><Trash2 className="size-4" /></button>
                  </td>
                </tr>
              ))}
            </tbody>
          </table>
        </div>
      )}
      {prs.length > 0 && head.vendorId && lines.length === 0 && (
        <Empty>Nothing of the picked Purchase Requests is priced for {head.supplier?.name ?? 'this supplier'}. See below what they are waiting for.</Empty>
      )}

      {(noPi.length > 0 || others.length > 0 || out.length > 0) && (
        <div className="grid gap-3 lg:grid-cols-2">
          {noPi.length > 0 && (
            <section className="rounded-lg border border-amber-300 bg-amber-50/60 p-3 text-sm dark:border-amber-800 dark:bg-amber-950/20">
              <div className="flex flex-wrap items-center justify-between gap-2">
                <div className="flex items-center gap-2 font-medium text-amber-900 dark:text-amber-200"><TriangleAlert className="size-4" /> No Purchase Information yet ({noPi.length})</div>
                {hasPermission('rfq.create') && piItems(noPi).length > 0 && (
                  <Button size="sm" variant="outline" onClick={() => setPiFor(piItems(noPi))}><FileText className="size-4" /> Create PI for these</Button>
                )}
              </div>
              <p className="mt-0.5 text-xs text-amber-900/80 dark:text-amber-200/80">Not ordered now: once the Director picks a vendor and approves the PI, they can be ordered.</p>
              <ul className="mt-2 space-y-0.5 text-xs">{noPi.map((l) => <li key={l.id}>{l.description} <span className="text-muted-foreground">· {fmtQty(l.qty)} {l.unit ?? ''} · {prKey(l)}{l.pi_draft ? ` · ${l.pi_draft.number} ${l.pi_draft.status === 'WAITING' ? 'waiting for the Director' : 'draft'}` : ''}</span></li>)}</ul>
            </section>
          )}
          {others.length > 0 && (
            <section className="rounded-lg border border-dashed p-3 text-sm">
              <div className="font-medium">Priced for another supplier ({others.length}) <span className="font-normal text-muted-foreground">ordered in their own PO</span></div>
              <ul className="mt-2 space-y-0.5 text-xs">{others.map((l) => <li key={l.id} className="text-muted-foreground">{l.description} · {prKey(l)} · <span className="text-foreground">{l.pi!.vendor_name ?? `Vendor #${l.pi!.vendor_id}`}</span></li>)}</ul>
              <div className="mt-2 flex flex-wrap gap-2">
                {otherVendors.filter(([id]) => head.suppliers.some((s) => s.id === id)).map(([id, name]) => (
                  <Button key={id} size="sm" variant="outline" onClick={() => head.pickSupplier(id)}><ArrowRightLeft className="size-4" /> Make this PO for {name}</Button>
                ))}
              </div>
            </section>
          )}
          {out.length > 0 && (
            <section className="rounded-lg border border-dashed p-3 text-sm">
              <div className="font-medium">Not in this PO ({out.length}) <span className="font-normal text-muted-foreground">stays in the Purchase Request, to be ordered later</span></div>
              <ul className="mt-2 space-y-1">
                {out.map((l) => (
                  <li key={l.id} className="flex items-center justify-between gap-3">
                    <span className="min-w-0 truncate text-xs text-muted-foreground">{l.description} · {fmtQty(l.qty)} {l.unit ?? ''} · {prKey(l)}</span>
                    <button type="button" className="inline-flex shrink-0 items-center gap-1 text-xs text-primary hover:underline" onClick={() => restore(l.id)}><Undo2 className="size-3.5" /> Put back</button>
                  </li>
                ))}
              </ul>
            </section>
          )}
        </div>
      )}
      {err && <p className="text-sm text-destructive">{err}</p>}
      {piFor && <NewDraftModal open onClose={() => setPiFor(null)} initialItems={piFor.map((l) => ({ id: l.item_id!, code: l.item_code ?? '', description: l.description, unit: l.unit }))} />}
    </Layout>
  )
}

// ------------------------------------------------------------------ from items

/** Items ordered directly, without a Purchase Request: those the Director picked the supplier for, at the Purchase Information price. */
function FromItems({ draft, note, tabs, head, onClose, onDone }: { draft: FormDraft<PoDraft>; note: ReactNode; tabs: ReactNode; head: PoHeadState; onClose: () => void; onDone: () => void }) {
  const create = useCreatePo()
  const navigate = useNavigate()
  const { hasPermission } = useAuth()
  const { data: items, isLoading } = usePoSupplierItems(head.vendorId)
  const kept = draft.saved?.data
  // what is typed is kept when the supplier is changed back
  const [qty, setQty] = useState<Record<number, string>>(kept?.itemQty ?? {})
  const [picking, setPicking] = useState<string | null>(null)
  const [makingPi, setMakingPi] = useState(false)
  const [err, setErr] = useState<string | null>(null)
  const rows = (items ?? []).filter((r) => r.item_id in qty)
  const sub = (r: (typeof rows)[number]) => (num(qty[r.item_id]) || 0) * r.price
  const total = rows.reduce((t, r) => t + sub(r), 0)
  const remove = (id: number) => setQty((q) => { const n = { ...q }; delete n[id]; return n })
  const itemRows: PickRow[] = (items ?? []).map((r) => ({
    key: String(r.item_id), text: `${r.code} ${r.description}`,
    title: <><span className="text-[13px] text-muted-foreground">{r.code}</span> {r.description}</>,
    right: <>{rupiah(r.price)} · 1 {r.unit}</>,
  }))
  // ticked = in the PO; the qty typed of the ones kept stays
  const applyItems = (keys: string[]) => {
    setQty((q) => Object.fromEntries(keys.map((k) => [Number(k), q[Number(k)] ?? ''])))
    setPicking(null)
  }

  useKeepDraft<PoDraft>(draft, { mode: 'ITEM', head: head.state, prs: kept?.prs ?? [], dropped: kept?.dropped ?? [], prQty: kept?.prQty ?? {}, itemQty: qty }, { title: [head.supplier?.name, rows.length && `${rows.length} items`].filter(Boolean).join(' · '), worth: head.state.picked != null || Object.keys(qty).length > 0 })

  const submit = () => {
    setErr(null)
    const missing = head.problem()
    if (missing) return invalidTo(setErr, ...missing)
    if (!rows.length) return invalidTo(setErr, 'Add the items to buy.', 'po-items')
    const bad = rows.find((r) => !(num(qty[r.item_id]) > 0))
    if (bad) return invalidTo(setErr, `Fill in qty (> 0) of ${bad.description}, in ${bad.unit}.`, `Qty ${bad.description}`)
    // never the same PO twice (two admins, one need): the server asks first
    saveOnce(create.mutate, { ...head.payload(), items: rows.map((r) => ({ item_id: r.item_id, qty: num(qty[r.item_id]) })) },
      (pos) => {
        draft.clear()
        toast.success(`PO ${pos[0].number} created and submitted to the Director.`)
        onDone()
        navigate(`/purchase-orders/${pos[0].id}`)
      }, setErr)
  }

  const picker = (
    <div className="flex flex-wrap items-center gap-2">
      <div className="min-w-[16rem] flex-1 sm:max-w-md">
        <PickerField placeholder={!head.vendorId ? 'Pick the supplier in step 1 first' : isLoading ? 'Loading…' : 'Click or type to add items: code, name, size…'} disabled={!head.vendorId || isLoading} onOpen={setPicking} />
      </div>
      {hasPermission('rfq.create') && <Button size="sm" variant="outline" title="An item not listed needs a Purchase Information with this supplier first" onClick={() => setMakingPi(true)}><FileText className="size-4" /> Item not listed? Create PI</Button>}
      {picking !== null && (
        <PickerModal title={`Add items · ${head.supplier?.name ?? 'supplier'}`} description="The items this supplier sells in the Purchase Information (the Director's pick). Tick one or more."
          rows={itemRows} selected={rows.map((r) => String(r.item_id))} initialSearch={picking} placeholder="Search code, name, size, brand…"
          empty="No item of this supplier in the Purchase Information." applyLabel={(n) => (n ? `Use ${n} item${n > 1 ? 's' : ''}` : 'Use none')}
          footerExtra={hasPermission('rfq.create') ? <Button size="sm" variant="ghost" onClick={() => { setPicking(null); setMakingPi(true) }}>Item not listed? Create PI</Button> : undefined}
          onApply={applyItems} onClose={() => setPicking(null)} />
      )}
    </div>
  )

  return (
    <Layout note={note} head={head} tabs={tabs} picker={picker} count={rows.length} total={total} pending={create.isPending} onSubmit={submit} onClose={onClose}>
      {!head.vendorId && <Empty>Pick the supplier in step 1: the items it sells (in the Purchase Information) can then be added.</Empty>}
      {head.vendorId && !isLoading && itemRows.length === 0 && <Empty>{head.supplier?.name ?? 'This supplier'} has no item in the Purchase Information yet: create a PI first, the Director picks and approves it.</Empty>}
      {head.vendorId && itemRows.length > 0 && rows.length === 0 && <Empty>Click the field above to add items of {head.supplier?.name ?? 'this supplier'}.</Empty>}
      {rows.length > 0 && (
        <div className="overflow-x-auto rounded-lg border">
          <table className="w-full min-w-[640px] text-sm">
            <thead className="whitespace-nowrap border-b bg-muted/40 text-left text-xs text-muted-foreground">
              <tr><th className="min-w-[16rem] px-3 py-2 font-medium">Item</th><th className="px-3 py-2 text-right font-medium">Qty *</th><th className="px-3 py-2 text-right font-medium">Price (PI)</th><th className="px-3 py-2 text-right font-medium">Subtotal</th><th className="w-10" /></tr>
            </thead>
            <tbody className="divide-y">
              {rows.map((r) => (
                <tr key={r.item_id} className="align-top">
                  <td className="px-3 py-2.5"><div className="font-medium">{r.description}</div><div className="text-xs text-muted-foreground">{r.code}</div><PickTag /></td>
                  <td className="px-3 py-2">
                    <div className="flex items-center justify-end gap-1">
                      <Input className="h-9 w-24 text-right tabular-nums" inputMode="decimal" aria-label={`Qty ${r.description}`} value={qty[r.item_id]} onChange={(e) => setQty((q) => ({ ...q, [r.item_id]: e.target.value }))} />
                      <span className="w-10 text-xs text-muted-foreground">{r.unit}</span>
                    </div>
                    {r.variable && <div className="mt-1 text-right text-[11px] text-sky-700 dark:text-sky-300">stock {r.stock_unit}: counted at receipt</div>}
                  </td>
                  <td className="whitespace-nowrap px-3 py-2.5 text-right tabular-nums">{rupiah(r.price)}<span className="text-xs text-muted-foreground"> · 1 {r.unit}</span>
                    <LastUpdate className="ml-auto" updates={r.updates} now={r.price} unit={r.unit} label={`${r.description} · ${head.supplier?.name ?? ''}`} /></td>
                  <td className="whitespace-nowrap px-3 py-2.5 text-right font-medium tabular-nums">{rupiah(sub(r))}</td>
                  <td className="px-2 py-2.5"><button type="button" aria-label={`Delete ${r.description}`} className="text-muted-foreground hover:text-destructive" onClick={() => remove(r.item_id)}><Trash2 className="size-4" /></button></td>
                </tr>
              ))}
            </tbody>
          </table>
        </div>
      )}
      {err && <p className="text-sm text-destructive">{err}</p>}
      {makingPi && <NewDraftModal open onClose={() => setMakingPi(false)} />}
    </Layout>
  )
}
