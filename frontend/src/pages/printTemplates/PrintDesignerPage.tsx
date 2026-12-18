import { useCallback, useEffect, useMemo, useRef, useState, type PointerEvent as RPointerEvent, type ReactNode } from 'react'
import { useParams } from 'react-router-dom'
import {
  AlignCenter, AlignJustify, AlignLeft, AlignRight, ArrowDown, ArrowUp, Barcode as BarcodeIcon, Bold, ChevronDown, ChevronRight, Copy, Eye, FunctionSquare,
  Grid3x3, Hash, Image as ImageIcon, Italic, Layers, Lock, Minus, QrCode, Redo2, Save, Settings2, Signature, Square, Table2, Trash2, Type, Underline, Undo2, Unlock, ZoomIn, ZoomOut,
} from 'lucide-react'
import { apiErrorMessage } from '@/lib/api'
import { BackLink } from '@/components/BackLink'
import { Badge } from '@/components/ui/badge'
import { Button } from '@/components/ui/button'
import { Input } from '@/components/ui/input'
import { Label } from '@/components/ui/label'
import { Modal } from '@/components/ui/modal'
import { Select } from '@/components/ui/select'
import { Textarea } from '@/components/ui/textarea'
import { cn } from '@/lib/utils'
import {
  previewHtml, useCatalog, useSamples, useTemplate, useUpdateTemplate,
  type Cell, type CellRow, type El, type Field, type FieldGroup, type Fn, type GridEl, type Layout, type Paper, type TableEl, type TemplateDetail, type TextEl,
} from '@/features/printTemplates/api'
import { RolePicker } from './PrintTemplateListPage'

const PX_PER_MM = 96 / 25.4
const PAPERS: Record<'A3' | 'A4' | 'A5', [number, number]> = { A3: [297, 420], A4: [210, 297], A5: [148, 210] }
const r2 = (v: number) => Math.round(v * 100) / 100
let seq = 0
const newId = () => `e${Date.now().toString(36)}${(seq++).toString(36)}`
/** an element before it has its id (Omit spread over each kind) */
type NewEl = El extends infer E ? (E extends El ? Omit<E, 'id'> : never) : never
type Patch = Record<string, unknown>

const TEXT_DEFAULTS = { size: 9, font: 'Arial', color: '#111111', bold: false, italic: false, underline: false, align: 'left' as const, valign: 'top' as const, border: false, fill: null, show: 'all' as const }
const KIND: Record<El['type'], string> = { text: 'Text', image: 'Image', line: 'Line', rect: 'Box', table: 'Item table', barcode: 'Barcode / QR', grid: 'Free table' }
const emptyCell = (): Cell => ({ text: '', span: 1, align: 'left' })
const newRow = (n: number, h?: number): CellRow => ({ ...(h ? { h } : {}), bold: false, fill: null, visibleIf: '', cells: Array.from({ length: n }, emptyCell) })
/** which columns of a row a cell covers: index → the cell that prints there (covered ones are skipped) */
const spanned = (cells: Cell[]) => {
  const out: { c: number; cell: Cell; span: number }[] = []
  for (let c = 0; c < cells.length; c++) {
    const span = Math.max(1, Math.min(cells.length - c, cells[c].span || 1))
    out.push({ c, cell: cells[c], span })
    c += span - 1
  }
  return out
}
const SHOW: Record<string, string> = { first: 'first page', last: 'last page', notlast: 'not last page' }

/** Desain Cetakan's designer: the sheet in mm, elements added from the left, moved and sized with the mouse, set on the right. */
export function PrintDesignerPage() {
  const id = Number(useParams().id)
  const tpl = useTemplate(id)
  if (tpl.isLoading) return <p className="p-6 text-sm text-muted-foreground">Loading design…</p>
  if (!tpl.data) return <p className="p-6 text-sm text-destructive">{tpl.error ? apiErrorMessage(tpl.error) : 'Design not found.'}</p>
  return <Designer key={tpl.data.id} template={tpl.data} />
}

function Designer({ template }: { template: TemplateDetail }) {
  const catalog = useCatalog()
  const save = useUpdateTemplate(template.id)
  const type = catalog.data?.types.find((t) => t.key === template.doc_type)
  const groups = useMemo(() => type?.fields.groups ?? [], [type])
  const lineGroups = useMemo(() => type?.fields.lines ?? [], [type])
  const functions = catalog.data?.functions ?? []
  /** path → "Feature › column", for showing {{path}} on the canvas */
  const labelOf = useMemo(() => {
    const m: Record<string, string> = {}
    for (const g of [...groups, ...lineGroups]) for (const f of g.fields) m[f.key] = g.key && g.key !== 'system' ? `${g.label} › ${f.label}` : f.label
    return m
  }, [groups, lineGroups])

  const [name, setName] = useState(template.name)
  const [layout, setLayout] = useState<Layout>(template.layout)
  const [saved, setSaved] = useState(JSON.stringify({ n: template.name, l: template.layout }))
  const [sel, setSel] = useState<string | null>(null)
  /** the cell of a free table being edited (kept inside the table where it is shown) */
  const [cell, setCell] = useState<{ r: number; c: number }>({ r: 0, c: 0 })
  const [zoom, setZoom] = useState(1)
  const [snap, setSnap] = useState(true)
  const [err, setErr] = useState<string | null>(null)
  const [preview, setPreview] = useState(false)
  const [settings, setSettings] = useState(false)
  const [leftTab, setLeftTab] = useState<'fields' | 'functions' | 'layers'>('fields')
  const past = useRef<Layout[]>([])
  const future = useRef<Layout[]>([])
  const lastPush = useRef(0)
  /** the text box that last had focus, and where its caret was: fields and functions go there */
  const caret = useRef<{ el: HTMLTextAreaElement | HTMLInputElement; apply: (v: string) => void } | null>(null)

  const dirty = JSON.stringify({ n: name, l: layout }) !== saved
  const scale = PX_PER_MM * zoom
  const { width: W, height: H } = layout.page
  const selected = layout.elements.find((e) => e.id === sel) ?? null
  const hasTable = layout.elements.some((e) => e.type === 'table')

  /** change the layout; `merge`: part of a quick run of changes (typing, dragging) kept as one undo step */
  const change = useCallback((next: Layout | ((l: Layout) => Layout), merge = false) => {
    setLayout((cur) => {
      const n = typeof next === 'function' ? next(cur) : next
      const now = Date.now()
      if (!merge || now - lastPush.current > 800) {
        past.current = [...past.current.slice(-80), cur]
        future.current = []
      }
      lastPush.current = now
      return n
    })
  }, [])
  const patchEl = useCallback((elId: string, p: Patch, merge = true) => {
    change((l) => ({ ...l, elements: l.elements.map((e) => (e.id === elId ? ({ ...e, ...p } as El) : e)) }), merge)
  }, [change])
  const undo = useCallback(() => {
    const prev = past.current.pop()
    if (!prev) return
    setLayout((cur) => { future.current.push(cur); return prev })
  }, [])
  const redo = useCallback(() => {
    const nxt = future.current.pop()
    if (!nxt) return
    setLayout((cur) => { past.current.push(cur); return nxt })
  }, [])

  const add = (el: NewEl) => {
    const e = { ...el, id: newId() } as El
    change((l) => ({ ...l, elements: [...l.elements, e] }))
    setSel(e.id)
  }
  const addText = (text: string, x = 15, y = 15, w = 60, extra: Partial<TextEl> = {}) =>
    add({ type: 'text', x, y, w, h: 5, text, ...TEXT_DEFAULTS, ...extra } as NewEl)

  /** a field or formula: into the text box being edited, else a new text */
  const insert = (snippet: string) => {
    const c = caret.current
    if (c && document.body.contains(c.el)) {
      const at = c.el.selectionStart ?? c.el.value.length
      const end = c.el.selectionEnd ?? at
      c.apply(c.el.value.slice(0, at) + snippet + c.el.value.slice(end))
      requestAnimationFrame(() => { c.el.focus(); c.el.setSelectionRange(at + snippet.length, at + snippet.length) })
      return
    }
    addText(snippet, 15, 15, 60)
  }
  const addField = (f: Field, withLabel: boolean) => {
    if (f.type === 'image') {
      add({ type: 'image', x: 15, y: 15, w: 35, h: 15, src: `field:${f.key}`, fit: 'contain', align: 'center', show: 'all' })
      return
    }
    if (withLabel) {
      const lab = { type: 'text', x: 15, y: 15, w: 30, h: 5, text: labelOf[f.key]?.split(' › ').pop() ?? f.label, ...TEXT_DEFAULTS, bold: true, id: newId() } as TextEl
      const val = { type: 'text', x: 45, y: 15, w: 60, h: 5, text: `: {{${f.key}}}`, ...TEXT_DEFAULTS, id: newId() } as TextEl
      change((l) => ({ ...l, elements: [...l.elements, lab, val] }))
      setSel(val.id)
      return
    }
    insert(`{{${f.key}}}`)
  }
  const addTable = () => {
    const lines = lineGroups[0]?.fields ?? []
    const cols = lines.slice(0, 6).map((f) => ({ field: f.key, expr: '', header: f.label, w: f.key === 'description' ? 60 : f.key === 'no' ? 8 : 20, footer: '', align: (f.key === 'no' ? 'center' : f.type === 'number' || f.type === 'money' ? 'right' : 'left') as 'left' | 'center' | 'right' }))
    add({ type: 'table', x: 10, y: 60, w: W - 20, h: Math.min(120, H - 80), rowHeight: 6, headerHeight: 7, size: 8, font: 'Arial', color: '#111111', border: 'grid', headerFill: '#eeeeee', fillEmpty: false, columns: cols, show: 'all', sortBy: '', sortDir: 'asc', rowFilter: '' } as NewEl)
  }
  const addSignature = () => {
    const y = H - 45
    const hasApprover = groups.some((g) => g.key === 'approver')
    const who = hasApprover ? 'approver' : groups.some((g) => g.key === 'creator') ? 'creator' : null
    const els: El[] = [
      { type: 'text', x: 15, y, w: 50, h: 5, text: hasApprover ? 'Disetujui oleh' : 'Dibuat oleh', ...TEXT_DEFAULTS, align: 'center', show: 'last', id: newId() } as TextEl,
      ...(who ? [{ type: 'image', x: 22, y: y + 5, w: 36, h: 15, src: `field:${who}.signature`, fit: 'contain', align: 'center', show: 'last', id: newId() } as El] : []),
      { type: 'line', x: 20, y: y + 22, w: 40, h: 0, thickness: 0.25, color: '#111111', show: 'last', id: newId() } as El,
      { type: 'text', x: 15, y: y + 23, w: 50, h: 5, text: who ? `{{${who}.name}}` : '(                          )', ...TEXT_DEFAULTS, align: 'center', show: 'last', id: newId() } as TextEl,
    ]
    change((l) => ({ ...l, elements: [...l.elements, ...els] }))
    setSel(els[0].id)
  }
  const removeSel = useCallback(() => {
    if (!sel) return
    change((l) => ({ ...l, elements: l.elements.filter((e) => e.id !== sel) }))
    setSel(null)
  }, [sel, change])
  const duplicateSel = useCallback(() => {
    if (!selected || selected.type === 'table') return
    const e = { ...selected, id: newId(), x: r2(selected.x + 3), y: r2(selected.y + 3) } as El
    change((l) => ({ ...l, elements: [...l.elements, e] }))
    setSel(e.id)
  }, [selected, change])
  const reorder = (dir: 1 | -1) => {
    if (!sel) return
    change((l) => {
      const els = [...l.elements]
      const i = els.findIndex((e) => e.id === sel)
      const [e] = els.splice(i, 1)
      els.splice(dir === 1 ? els.length : 0, 0, e)
      return { ...l, elements: els }
    })
  }
  const align = (how: 'left' | 'hcenter' | 'right' | 'top' | 'vcenter' | 'bottom') => {
    if (!selected) return
    const p: Patch = {
      left: { x: 0 }, right: { x: r2(W - selected.w) }, hcenter: { x: r2((W - selected.w) / 2) },
      top: { y: 0 }, bottom: { y: r2(H - selected.h) }, vcenter: { y: r2((H - selected.h) / 2) },
    }[how]
    patchEl(selected.id, p, false)
  }

  const doSave = useCallback(() => {
    setErr(null)
    save.mutate({ name, layout }, {
      onSuccess: (t) => { setLayout(t.layout); setName(t.name); setSaved(JSON.stringify({ n: t.name, l: t.layout })) },
      onError: (e) => setErr(apiErrorMessage(e)),
    })
  }, [name, layout, save])

  // keyboard: Delete, arrows, Ctrl+Z / Y / D / S (not while typing in a field)
  useEffect(() => {
    const onKey = (ev: KeyboardEvent) => {
      const t = ev.target as HTMLElement
      const typing = t && (t.tagName === 'INPUT' || t.tagName === 'TEXTAREA' || t.tagName === 'SELECT' || t.isContentEditable)
      const mod = ev.ctrlKey || ev.metaKey
      if (mod && ev.key.toLowerCase() === 's') { ev.preventDefault(); doSave(); return }
      if (typing || preview || settings) return
      if (mod && ev.key.toLowerCase() === 'z') { ev.preventDefault(); if (ev.shiftKey) redo(); else undo(); return }
      if (mod && ev.key.toLowerCase() === 'y') { ev.preventDefault(); redo(); return }
      if (mod && ev.key.toLowerCase() === 'd') { ev.preventDefault(); duplicateSel(); return }
      if (!selected) return
      if (ev.key === 'Escape') { setSel(null); return }
      if (selected.locked) return
      if (ev.key === 'Delete' || ev.key === 'Backspace') { ev.preventDefault(); removeSel(); return }
      const step = ev.shiftKey ? 5 : 0.5
      const d = { ArrowLeft: [-step, 0], ArrowRight: [step, 0], ArrowUp: [0, -step], ArrowDown: [0, step] }[ev.key]
      if (d) { ev.preventDefault(); patchEl(selected.id, { x: r2(selected.x + d[0]), y: r2(selected.y + d[1]) }) }
    }
    window.addEventListener('keydown', onKey)
    return () => window.removeEventListener('keydown', onKey)
  }, [selected, doSave, undo, redo, duplicateSel, removeSel, patchEl, preview, settings])

  useEffect(() => {
    if (!dirty) return
    const warn = (e: BeforeUnloadEvent) => { e.preventDefault() }
    window.addEventListener('beforeunload', warn)
    return () => window.removeEventListener('beforeunload', warn)
  }, [dirty])

  // dragging / resizing with the pointer, in mm
  const drag = useRef<{ id: string; mode: 'move' | 'resize'; sx: number; sy: number; ox: number; oy: number; ow: number; oh: number; rows?: CellRow[] } | null>(null)
  const startDrag = (ev: RPointerEvent, el: El, mode: 'move' | 'resize') => {
    ev.stopPropagation()
    ev.preventDefault()
    setSel(el.id)
    caret.current = null
    if (el.locked) return
    drag.current = { id: el.id, mode, sx: ev.clientX, sy: ev.clientY, ox: el.x, oy: el.y, ow: el.w, oh: el.h, rows: el.type === 'grid' ? el.rows : undefined }
    past.current = [...past.current.slice(-80), layout]
    future.current = []
    const g = (v: number) => (snap ? Math.round(v * 2) / 2 : r2(v))
    const move = (e: PointerEvent) => {
      const d = drag.current
      if (!d) return
      const dx = (e.clientX - d.sx) / scale
      const dy = (e.clientY - d.sy) / scale
      setLayout((l) => ({
        ...l,
        elements: l.elements.map((x) => {
          if (x.id !== d.id) return x
          if (d.mode === 'move') return { ...x, x: g(d.ox + dx), y: g(d.oy + dy) }
          if (x.type === 'grid' && d.rows) { // a free table: its rows grow with it
            const h = Math.max(4, g(d.oh + dy))
            const k = h / (d.oh || 1)
            return { ...x, w: Math.max(4, g(d.ow + dx)), h, rows: d.rows.map((r) => ({ ...r, h: r2(Math.max(2, (r.h ?? 6) * k)) })) }
          }
          const isLine = x.type === 'line'
          const horizontal = isLine && d.ow >= d.oh
          return { ...x, w: isLine && !horizontal ? 0 : Math.max(1, g(d.ow + dx)), h: isLine && horizontal ? 0 : Math.max(isLine ? 1 : 2, g(d.oh + dy)) }
        }),
      }))
    }
    const up = () => {
      drag.current = null
      window.removeEventListener('pointermove', move)
      window.removeEventListener('pointerup', up)
    }
    window.addEventListener('pointermove', move)
    window.addEventListener('pointerup', up)
  }

  const setPaper = (size: Paper, orientation = layout.page.orientation, w?: number, h?: number) => {
    if (size === 'CUSTOM') {
      change((l) => ({ ...l, page: { size, orientation, width: w ?? l.page.width, height: h ?? l.page.height } }))
      return
    }
    const [pw, ph] = PAPERS[size]
    change((l) => ({ ...l, page: { size, orientation, width: orientation === 'landscape' ? ph : pw, height: orientation === 'landscape' ? pw : ph } }))
  }
  /** a text box whose caret takes fields and functions */
  const track = (apply: (v: string) => void) => ({
    onFocus: (e: { currentTarget: HTMLTextAreaElement | HTMLInputElement }) => { caret.current = { el: e.currentTarget, apply } },
  })

  return (
    <div className="flex h-[calc(100vh-5rem)] flex-col gap-2">
      {/* top bar */}
      <div className="flex flex-wrap items-center gap-2 rounded-lg border bg-card px-3 py-2">
        <BackLink to="/settings/print-designs" label="Print Designs" keep />
        <Input className="h-8 w-60 font-medium" value={name} maxLength={120} onChange={(e) => setName(e.target.value)} aria-label="Design name" />
        <Badge variant="neutral">{type?.label ?? template.doc_type}</Badge>
        <span className="mx-1 h-6 w-px bg-border" />
        <Select className="h-8 w-28" value={layout.page.size} onChange={(e) => setPaper(e.target.value as Paper)} aria-label="Paper">
          <option value="A4">A4</option><option value="A5">A5</option><option value="A3">A3</option><option value="CUSTOM">Custom</option>
        </Select>
        {layout.page.size === 'CUSTOM' ? (
          <span className="flex items-center gap-1 text-xs text-muted-foreground">
            <NumInput className="w-16" value={W} onChange={(v) => setPaper('CUSTOM', layout.page.orientation, v, H)} /> ×
            <NumInput className="w-16" value={H} onChange={(v) => setPaper('CUSTOM', layout.page.orientation, W, v)} /> mm
          </span>
        ) : (
          <Select className="h-8 w-32" value={layout.page.orientation} onChange={(e) => setPaper(layout.page.size, e.target.value as 'portrait' | 'landscape')} aria-label="Orientation">
            <option value="portrait">Portrait</option><option value="landscape">Landscape</option>
          </Select>
        )}
        <span className="mx-1 h-6 w-px bg-border" />
        <Button size="sm" variant="ghost" title="Undo (Ctrl+Z)" onClick={undo}><Undo2 className="size-4" /></Button>
        <Button size="sm" variant="ghost" title="Redo (Ctrl+Y)" onClick={redo}><Redo2 className="size-4" /></Button>
        <Button size="sm" variant="ghost" title="Zoom out" onClick={() => setZoom((z) => Math.max(0.4, r2(z - 0.1)))}><ZoomOut className="size-4" /></Button>
        <span className="w-10 text-center text-xs tabular-nums">{Math.round(zoom * 100)}%</span>
        <Button size="sm" variant="ghost" title="Zoom in" onClick={() => setZoom((z) => Math.min(2.5, r2(z + 0.1)))}><ZoomIn className="size-4" /></Button>
        <label className="flex items-center gap-1 text-xs"><input type="checkbox" checked={snap} onChange={(e) => setSnap(e.target.checked)} /> Snap 0.5 mm</label>
        <div className="ml-auto flex items-center gap-2">
          {err && <span className="max-w-sm truncate text-xs text-destructive" title={err}>{err}</span>}
          <span className="text-xs text-muted-foreground">{dirty ? 'Unsaved changes' : 'Saved'}</span>
          <Button size="sm" variant="outline" onClick={() => setSettings(true)}><Settings2 className="size-4" /> Settings</Button>
          <Button size="sm" variant="outline" onClick={() => setPreview(true)}><Eye className="size-4" /> Preview</Button>
          <Button size="sm" disabled={save.isPending || !dirty} onClick={doSave}><Save className="size-4" /> {save.isPending ? 'Saving…' : 'Save'}</Button>
        </div>
      </div>

      <div className="flex min-h-0 flex-1 gap-2">
        {/* left: add elements; fields by feature, functions, layers */}
        <aside className="flex w-64 shrink-0 flex-col gap-3 overflow-y-auto rounded-lg border bg-card p-3">
          <div>
            <p className="mb-1.5 text-xs font-semibold uppercase text-muted-foreground">Add element</p>
            <div className="grid grid-cols-2 gap-1.5">
              <Tool icon={<Type className="size-4" />} label="Text" onClick={() => addText('Text')} />
              <Tool icon={<ImageIcon className="size-4" />} label="Image / logo" onClick={() => add({ type: 'image', x: 10, y: 10, w: 25, h: 15, src: 'logo', fit: 'contain', align: 'left', show: 'all' })} />
              <Tool icon={<Minus className="size-4" />} label="Line" onClick={() => add({ type: 'line', x: 10, y: 30, w: W - 20, h: 0, thickness: 0.3, color: '#111111', dash: 'solid', show: 'all' })} />
              <Tool icon={<Square className="size-4" />} label="Box" onClick={() => add({ type: 'rect', x: 10, y: 30, w: 60, h: 25, thickness: 0.3, color: '#111111', fill: null, radius: 0, dash: 'solid', show: 'all' })} />
              <Tool icon={<Table2 className="size-4" />} label="Item table" disabled={hasTable} title={hasTable ? 'A design has one item table' : undefined} onClick={addTable} />
              <Tool icon={<Hash className="size-4" />} label="Page no." onClick={() => addText('Hal. {{page}} / {{pages}}', W - 45, H - 12, 35, { align: 'right', size: 7 })} />
              <Tool icon={<Signature className="size-4" />} label="Signature" onClick={addSignature} />
              <Tool icon={<BarcodeIcon className="size-4" />} label="Barcode" onClick={() => add({ type: 'barcode', x: 10, y: 10, w: 60, h: 12, value: '{{number}}', kind: 'code128', showText: true, size: 7, show: 'all' })} />
              <Tool icon={<Grid3x3 className="size-4" />} label="Free table" onClick={() => add({ type: 'grid', x: 10, y: 40, w: 100, h: 18, cols: [30, 70], rows: [newRow(2, 6), newRow(2, 6), newRow(2, 6)], size: 9, font: 'Arial', color: '#111111', border: 'grid', lineWidth: 0.25, lineColor: '#111111', valign: 'middle', wrap: true, show: 'all' })} />
              <Tool icon={<QrCode className="size-4" />} label="QR code" onClick={() => add({ type: 'barcode', x: 10, y: 10, w: 25, h: 25, value: '{{number}}', kind: 'qr', showText: false, show: 'all' })} />
            </div>
          </div>
          <div className="flex rounded-md border p-0.5 text-xs">
            {([['fields', 'Fields'], ['functions', 'Formulas'], ['layers', 'Layers']] as const).map(([k, l]) => (
              <button key={k} type="button" onClick={() => setLeftTab(k)} className={cn('flex-1 rounded px-2 py-1', leftTab === k ? 'bg-primary/10 font-medium text-primary' : 'text-muted-foreground hover:bg-muted')}>{l}</button>
            ))}
          </div>
          {leftTab === 'fields' && (
            <>
              <FieldTree groups={groups} onAdd={addField} />
              <p className="text-[11px] leading-snug text-muted-foreground">
                Pick a feature, then its column. <b>+ value</b> goes into the text you are editing (or a new text); <b>+ both</b> adds its label too.
                Item columns are set on the table.
              </p>
            </>
          )}
          {leftTab === 'functions' && <FunctionList functions={functions} onInsert={(f) => insert(`{{${f.example}}}`)} />}
          {leftTab === 'layers' && (
            <ul className="space-y-0.5">
              {[...layout.elements].reverse().map((e) => (
                <li key={e.id}>
                  <button type="button" onClick={() => setSel(e.id)} className={cn('flex w-full items-center gap-1.5 rounded px-1.5 py-1 text-left text-xs hover:bg-muted', e.id === sel && 'bg-primary/10 text-primary')}>
                    {e.locked ? <Lock className="size-3 shrink-0" /> : <Layers className="size-3 shrink-0 text-muted-foreground" />}
                    <span className="min-w-0 flex-1 truncate">{e.name || describe(e, labelOf)}</span>
                    <span className="text-[10px] text-muted-foreground">{KIND[e.type]}</span>
                  </button>
                </li>
              ))}
            </ul>
          )}
        </aside>

        {/* canvas */}
        <main className="min-w-0 flex-1 overflow-auto rounded-lg border bg-slate-200 p-6" onPointerDown={() => setSel(null)}>
          <div className="relative mx-auto bg-white shadow-md" style={{ width: W * scale, height: H * scale }}>
            {layout.elements.map((el) => (
              <Shape key={el.id} el={el} scale={scale} selected={el.id === sel} labelOf={labelOf} cell={el.id === sel ? cell : null}
                onCell={(r, c) => setCell({ r, c })}
                onMove={(ev) => startDrag(ev, el, 'move')} onResize={(ev) => startDrag(ev, el, 'resize')} />
            ))}
          </div>
          <p className="mt-2 text-center text-xs text-muted-foreground">
            {W} × {H} mm · drag to move, the corner to size · arrows nudge (Shift = 5 mm) · Delete removes · Ctrl+D duplicates · Ctrl+S saves
          </p>
        </main>

        {/* right: properties */}
        <aside className="w-80 shrink-0 overflow-y-auto rounded-lg border bg-card p-3">
          {selected ? (
            <Props el={selected} lineGroups={lineGroups} imageFields={groups.flatMap((g) => g.fields.filter((f) => f.type === 'image').map((f) => ({ key: f.key, label: labelOf[f.key] ?? f.label })))}
              fonts={catalog.data?.fonts ?? ['Arial']} track={track} onAlign={align} cell={cell} onCell={setCell}
              onChange={(p, merge) => patchEl(selected.id, p, merge)} onDelete={removeSel} onDuplicate={duplicateSel} onFront={() => reorder(1)} onBack={() => reorder(-1)} />
          ) : (
            <div className="space-y-2 text-sm text-muted-foreground">
              <p className="font-medium text-foreground">No element selected</p>
              <p>Click an element on the page (or in <b>Layers</b>) to set its position, text, font, when it prints and the condition it prints on.</p>
              <p>Write formulas between <code>{'{{ }}'}</code>, for example <code>{'{{total | terbilang}}'}</code>, <code>{'{{date | date("d F Y")}}'}</code>, <code>{'{{sum(lines.qty)}}'}</code> or <code>{'{{status == "APPROVED" ? "SAH" : "DRAFT"}}'}</code>. The <b>Formulas</b> tab lists every function.</p>
              <p>Elements set to <b>last page</b> (totals, signatures) print once, on the item table's last page.</p>
            </div>
          )}
        </aside>
      </div>

      {preview && <PreviewModal template={template} layout={layout} onClose={() => setPreview(false)} />}
      {settings && <SettingsModal template={template} onClose={() => setSettings(false)} />}
    </div>
  )
}

/** what an element shows, in words (Layers) */
function describe(e: El, labelOf: Record<string, string>): string {
  const show = (t: string) => t.replace(/\{\{\s*([a-z0-9_.]+)\s*\}\}/gi, (_m, k: string) => `[${labelOf[k] ?? k}]`).replace(/\{\{[^}]*\}\}/g, '[ƒ]')
  switch (e.type) {
    case 'text': return show(e.text).slice(0, 40) || 'Text'
    case 'image': return e.src === 'logo' ? 'Company logo' : e.src.startsWith('field:') ? labelOf[e.src.slice(6)] ?? e.src.slice(6) : 'Uploaded image'
    case 'barcode': return `${e.kind === 'qr' ? 'QR' : 'Barcode'} ${show(e.value)}`
    case 'table': return `${e.columns.length} columns`
    case 'grid': return `${e.rows.length} rows × ${e.cols.length} columns`
    default: return KIND[e.type]
  }
}

function Tool({ icon, label, onClick, disabled, title }: { icon: ReactNode; label: string; onClick: () => void; disabled?: boolean; title?: string }) {
  return (
    <button type="button" disabled={disabled} title={title} onClick={onClick}
      className="flex items-center gap-1.5 rounded-md border px-2 py-1.5 text-left text-xs hover:bg-muted disabled:cursor-not-allowed disabled:opacity-40">
      {icon}{label}
    </button>
  )
}

/** the fields by feature (the document, its vendor, who made it, the company…) then column */
function FieldTree({ groups, onAdd }: { groups: FieldGroup[]; onAdd: (f: Field, withLabel: boolean) => void }) {
  const [q, setQ] = useState('')
  const [open, setOpen] = useState<Record<string, boolean>>({ '': true })
  const needle = q.trim().toLowerCase()
  return (
    <div className="min-h-0">
      <Input className="mb-1.5 h-8" placeholder="Search feature or column…" value={q} onChange={(e) => setQ(e.target.value)} />
      {groups.map((g) => {
        const fields = g.fields.filter((f) => !needle || f.label.toLowerCase().includes(needle) || f.key.toLowerCase().includes(needle) || g.label.toLowerCase().includes(needle))
        if (fields.length === 0) return null
        const isOpen = needle !== '' || open[g.key]
        return (
          <div key={g.key} className="mb-1">
            <button type="button" className="flex w-full items-center gap-1 rounded px-1 py-1 text-left text-xs font-semibold hover:bg-muted" onClick={() => setOpen((o) => ({ ...o, [g.key]: !isOpen }))}>
              {isOpen ? <ChevronDown className="size-3.5" /> : <ChevronRight className="size-3.5" />}
              <span className="min-w-0 flex-1 truncate">{g.label}</span>
              <span className="text-[10px] font-normal text-muted-foreground">{g.fields.length}</span>
            </button>
            {isOpen && (
              <ul className="ml-3 space-y-0.5 border-l pl-1.5">
                {fields.map((f) => (
                  <li key={f.key} className="flex items-center gap-1 rounded px-1 py-0.5 text-xs hover:bg-muted">
                    <span className="min-w-0 flex-1 truncate" title={`{{${f.key}}} · ${f.type}`}>{f.label}</span>
                    {f.type === 'image'
                      ? <button type="button" className="rounded px-1 text-primary hover:bg-primary/10" title="Add as image" onClick={() => onAdd(f, false)}>+ image</button>
                      : <>
                          <button type="button" className="rounded px-1 text-primary hover:bg-primary/10" title="Add the value" onClick={() => onAdd(f, false)}>+ value</button>
                          <button type="button" className="rounded px-1 text-primary hover:bg-primary/10" title="Add label and value" onClick={() => onAdd(f, true)}>+ both</button>
                        </>}
                  </li>
                ))}
              </ul>
            )}
          </div>
        )
      })}
    </div>
  )
}

function FunctionList({ functions, onInsert }: { functions: Fn[]; onInsert: (f: Fn) => void }) {
  const [q, setQ] = useState('')
  const shown = functions.filter((f) => !q || f.name.includes(q.toLowerCase()) || f.description.toLowerCase().includes(q.toLowerCase()))
  return (
    <div className="space-y-2">
      <Input className="h-8" placeholder="Search function…" value={q} onChange={(e) => setQ(e.target.value)} />
      <div className="rounded-md bg-muted/50 p-2 text-[11px] leading-snug text-muted-foreground">
        Operators: <code>+ - * / %</code> · <code>== != &lt; &gt; &lt;= &gt;=</code> · <code>and or not</code> · <code>cond ? a : b</code> · pipe <code>value | fn(…)</code>.
        Text in quotes: <code>"SAH"</code>. A dot goes into a record: <code>vendor.name</code>; over the items: <code>lines.qty</code>.
      </div>
      <ul className="space-y-1">
        {shown.map((f) => (
          <li key={f.name}>
            <button type="button" onClick={() => onInsert(f)} className="w-full rounded border px-2 py-1 text-left text-xs hover:bg-muted" title="Insert the example">
              <span className="font-mono font-semibold text-primary">{f.name}</span><span className="text-muted-foreground">({f.args})</span>
              <span className="block text-muted-foreground">{f.description}</span>
              <code className="block truncate text-[10px]">{`{{${f.example}}}`}</code>
            </button>
          </li>
        ))}
      </ul>
    </div>
  )
}

/** one element drawn on the canvas (an approximation of the print) */
function Shape({ el, scale, selected, labelOf, cell, onCell, onMove, onResize }: {
  el: El; scale: number; selected: boolean; labelOf: Record<string, string>; cell: { r: number; c: number } | null; onCell: (r: number, c: number) => void
  onMove: (ev: RPointerEvent) => void; onResize: (ev: RPointerEvent) => void
}) {
  const isLine = el.type === 'line'
  const horizontal = isLine && el.w >= el.h
  const hit = 6 // px of grab area around a line
  const box = isLine
    ? (horizontal
        ? { left: el.x * scale, top: el.y * scale - hit / 2, width: el.w * scale, height: hit }
        : { left: el.x * scale - hit / 2, top: el.y * scale, width: hit, height: el.h * scale })
    : { left: el.x * scale, top: el.y * scale, width: Math.max(4, el.w * scale), height: Math.max(4, el.h * scale) }
  const pt = (size: number) => (size * scale * 25.4) / 72 // pt → px at this zoom
  const shown = (t: string) => t.replace(/\{\{\s*([a-z0-9_.]+)\s*\}\}/gi, (_m, k: string) => `[${labelOf[k] ?? k}]`).replace(/\{\{[^}]*\}\}/g, '[ƒ]')
  const badges = [el.show !== 'all' ? SHOW[el.show] : null, el.visibleIf ? 'if…' : null, el.locked ? 'locked' : null].filter(Boolean)

  let inner: ReactNode = null
  if (el.type === 'text') {
    inner = (
      <div className="flex h-full w-full overflow-hidden whitespace-pre-wrap break-words" style={{
        fontFamily: el.font, fontSize: pt(el.size), fontWeight: el.bold ? 700 : 400, fontStyle: el.italic ? 'italic' : 'normal',
        textDecoration: el.underline ? 'underline' : 'none', color: el.color, lineHeight: 1.25, textAlign: el.align, letterSpacing: el.spacing ? `${el.spacing}pt` : undefined,
        justifyContent: { left: 'flex-start', center: 'center', right: 'flex-end', justify: 'stretch' }[el.align], alignItems: { top: 'flex-start', middle: 'center', bottom: 'flex-end' }[el.valign],
        border: el.border ? `${Math.max(1, (el.borderWidth ?? 0.25) * scale)}px solid ${el.borderColor ?? '#111'}` : undefined, background: el.fill ?? undefined,
        padding: el.border ? `${0.5 * scale}px ${1 * scale}px` : 0, whiteSpace: el.nowrap ? 'nowrap' : undefined, transform: el.rotate ? `rotate(${el.rotate}deg)` : undefined,
      }}>
        <span className="w-full">{shown(el.text) || ' '}</span>
      </div>
    )
  } else if (el.type === 'image') {
    inner = el.src === 'logo'
      ? <img src="/logo.png" alt="" className="h-full w-full object-contain" style={{ objectPosition: `${el.align ?? 'left'} center` }} onError={(e) => { (e.target as HTMLImageElement).style.display = 'none' }} />
      : el.src.startsWith('field:')
        ? <div className="flex h-full w-full items-center justify-center border border-dashed border-slate-300 text-[10px] text-slate-400">[{labelOf[el.src.slice(6)] ?? el.src.slice(6)}]</div>
        : <img src={el.src} alt="" className="h-full w-full" style={{ objectFit: el.fit === 'stretch' ? 'fill' : 'contain', objectPosition: `${el.align ?? 'left'} center` }} />
  } else if (el.type === 'line') {
    const b = `${Math.max(1, el.thickness * scale)}px ${el.dash ?? 'solid'} ${el.color}`
    inner = <div className="absolute" style={horizontal ? { left: 0, right: 0, top: hit / 2, borderTop: b } : { top: 0, bottom: 0, left: hit / 2, borderLeft: b }} />
  } else if (el.type === 'rect') {
    inner = <div className="h-full w-full" style={{ border: el.thickness > 0 ? `${Math.max(1, el.thickness * scale)}px ${el.dash ?? 'solid'} ${el.color}` : undefined, background: el.fill ?? undefined, borderRadius: el.radius * scale }} />
  } else if (el.type === 'barcode') {
    inner = (
      <div className="flex h-full w-full flex-col items-center justify-center border border-dashed border-slate-300 bg-white text-slate-500">
        {el.kind === 'qr' ? <QrCode className="size-2/3" strokeWidth={1.2} /> : <div className="h-2/3 w-full" style={{ background: 'repeating-linear-gradient(90deg,#111 0 2px,#fff 2px 4px,#111 4px 5px,#fff 5px 8px)' }} />}
        <span className="max-w-full truncate text-[9px]">{shown(el.value)}</span>
      </div>
    )
  } else if (el.type === 'grid') {
    const total = el.cols.reduce((a, b) => a + b, 0) || 1
    const line = el.border === 'none' ? undefined : `1px solid ${el.lineColor ?? '#111'}`
    inner = (
      <table className="h-full w-full table-fixed border-collapse" style={{ fontFamily: el.font, fontSize: pt(el.size), color: el.color, border: el.border === 'outer' ? line : undefined }}>
        <colgroup>{el.cols.map((w, i) => <col key={i} style={{ width: `${(w / total) * 100}%` }} />)}</colgroup>
        <tbody>
          {el.rows.map((row, r) => (
            <tr key={r} style={{ height: (row.h ?? 6) * scale, fontWeight: row.bold ? 700 : undefined, background: row.fill ?? undefined }}>
              {spanned(row.cells).map(({ c, cell: x, span }) => (
                <td key={c} colSpan={span} onPointerDown={() => onCell(r, c)}
                  className={cn('overflow-hidden px-0.5', el.wrap === false ? 'truncate' : 'break-words', cell && cell.r === r && cell.c === c && 'outline outline-2 -outline-offset-2 outline-sky-500')}
                  style={{ textAlign: x.align, fontWeight: x.bold ? 700 : undefined, background: x.fill ?? undefined, verticalAlign: el.valign ?? 'middle',
                    border: el.border === 'grid' ? line : undefined, borderBottom: el.border === 'rows' ? line : undefined }}>
                  {shown(x.text)}{row.visibleIf ? <span className="ml-1 text-[9px] text-amber-700">if…</span> : null}
                </td>
              ))}
            </tr>
          ))}
        </tbody>
      </table>
    )
  } else if (el.type === 'table') {
    const total = el.columns.reduce((s, c) => s + c.w, 0) || 1
    const rows = Math.max(1, Math.floor((el.h - el.headerHeight) / el.rowHeight))
    const line = el.border === 'none' ? undefined : `1px solid ${el.lineColor ?? '#111'}`
    const footer = el.columns.some((c) => (c.footer ?? '').trim())
    inner = (
      <div className="h-full w-full overflow-hidden" style={{ fontFamily: el.font, fontSize: pt(el.size), color: el.color }}>
        <table className="w-full table-fixed border-collapse">
          <colgroup>{el.columns.map((c, i) => <col key={i} style={{ width: `${(c.w / total) * 100}%` }} />)}</colgroup>
          <thead>
            <tr style={{ height: el.headerHeight * scale }}>
              {el.columns.map((c, i) => <th key={i} className="truncate px-0.5 font-bold" style={{ textAlign: c.align, border: el.border === 'grid' ? line : undefined, borderTop: line, borderBottom: line, background: el.headerFill ?? undefined, color: el.headerColor ?? undefined }}>{c.header}</th>)}
            </tr>
          </thead>
          <tbody>
            {Array.from({ length: Math.min(rows, 3) }, (_, r) => (
              <tr key={r} style={{ height: el.rowHeight * scale, background: el.zebra && r % 2 ? el.zebra : undefined }}>
                {el.columns.map((c, i) => <td key={i} className="truncate px-0.5 text-slate-400" style={{ textAlign: c.align, border: el.border === 'grid' ? line : undefined, borderBottom: line }}>{r === 0 ? (c.expr ? shown(c.expr) : `[${labelOf[c.field] ?? c.field}]`) : ''}</td>)}
              </tr>
            ))}
            {footer && (
              <tr style={{ height: el.rowHeight * scale, background: el.footerFill ?? undefined }}>
                {el.columns.map((c, i) => <td key={i} className="truncate px-0.5 font-bold text-slate-500" style={{ textAlign: c.align, border: el.border === 'grid' ? line : undefined, borderTop: line }}>{shown(c.footer ?? '')}</td>)}
              </tr>
            )}
            {(el.extraRows ?? []).map((row, r) => (
              <tr key={`x${r}`} style={{ height: el.rowHeight * scale, background: row.fill ?? undefined, fontWeight: row.bold ? 700 : undefined }}>
                {spanned(row.cells).map(({ c, cell: x, span }) => <td key={c} colSpan={span} className="truncate px-0.5 text-slate-600" style={{ textAlign: x.align, fontWeight: x.bold ? 700 : undefined, background: x.fill ?? undefined, border: el.border === 'grid' ? line : undefined, borderBottom: line }}>{shown(x.text)}</td>)}
              </tr>
            ))}
          </tbody>
        </table>
        <div className="mt-0.5 text-[10px] text-slate-400">{rows} rows per page{el.sortBy ? ` · sorted by ${el.sortBy}` : ''}{el.rowFilter ? ' · filtered' : ''}</div>
      </div>
    )
  }

  return (
    <div
      className={cn('absolute select-none', el.locked ? 'cursor-default' : 'cursor-move', selected ? 'outline outline-2 outline-primary' : 'hover:outline hover:outline-1 hover:outline-primary/50', el.type === 'table' && 'outline-dashed')}
      style={box}
      onPointerDown={onMove}
    >
      {badges.length > 0 && <span className="absolute -top-3.5 left-0 whitespace-nowrap rounded bg-amber-100 px-1 text-[9px] leading-tight text-amber-800">{badges.join(' · ')}</span>}
      {inner}
      {selected && !el.locked && (
        <span onPointerDown={onResize} className="absolute -bottom-1.5 -right-1.5 size-3 cursor-nwse-resize rounded-sm border border-white bg-primary" />
      )}
    </div>
  )
}

function NumInput({ value, onChange, className, step = 0.5, min }: { value: number; onChange: (v: number) => void; className?: string; step?: number; min?: number }) {
  const [text, setText] = useState(String(value))
  useEffect(() => { setText(String(value)) }, [value])
  return (
    <Input type="number" step={step} min={min} className={cn('h-8 px-2 text-xs', className)} value={text}
      onChange={(e) => { setText(e.target.value); const v = Number(e.target.value); if (e.target.value !== '' && Number.isFinite(v)) onChange(r2(v)) }} />
  )
}

function Row({ label, children, hint }: { label: string; children: ReactNode; hint?: string }) {
  return <div className="space-y-1"><Label className="text-xs">{label}</Label>{children}{hint && <p className="text-[11px] leading-snug text-muted-foreground">{hint}</p>}</div>
}

function Toggle({ on, onClick, title, children }: { on: boolean; onClick: () => void; title: string; children: ReactNode }) {
  return (
    <button type="button" title={title} aria-pressed={on} onClick={onClick}
      className={cn('flex size-8 items-center justify-center rounded-md border', on ? 'border-primary bg-primary/10 text-primary' : 'hover:bg-muted')}>{children}</button>
  )
}

function ColorInput({ value, onChange, allowNone }: { value: string | null | undefined; onChange: (v: string | null) => void; allowNone?: boolean }) {
  return (
    <div className="flex items-center gap-2">
      <input type="color" className="h-8 w-10 cursor-pointer rounded border" value={value ?? '#ffffff'} onChange={(e) => onChange(e.target.value)} />
      {allowNone && <label className="flex items-center gap-1 text-xs"><input type="checkbox" checked={!value} onChange={(e) => onChange(e.target.checked ? null : '#eeeeee')} /> none</label>}
    </div>
  )
}

type Track = (apply: (v: string) => void) => { onFocus: (e: { currentTarget: HTMLTextAreaElement | HTMLInputElement }) => void }

function Props({ el, lineGroups, imageFields, fonts, track, onAlign, cell, onCell, onChange, onDelete, onDuplicate, onFront, onBack }: {
  el: El; lineGroups: FieldGroup[]; imageFields: { key: string; label: string }[]; fonts: string[]; track: Track
  cell: { r: number; c: number }; onCell: (c: { r: number; c: number }) => void
  onAlign: (how: 'left' | 'hcenter' | 'right' | 'top' | 'vcenter' | 'bottom') => void
  onChange: (p: Patch, merge?: boolean) => void; onDelete: () => void; onDuplicate: () => void; onFront: () => void; onBack: () => void
}) {
  const upload = (file: File | undefined) => {
    if (!file) return
    if (file.size > 500 * 1024) { alert('The image may be at most 500 KB.'); return }
    const fr = new FileReader()
    fr.onload = () => onChange({ src: String(fr.result) }, false)
    fr.readAsDataURL(file)
  }

  return (
    <div className="space-y-3">
      <div className="flex items-center justify-between">
        <p className="font-semibold">{KIND[el.type]}</p>
        <div className="flex gap-0.5">
          <Button size="sm" variant="ghost" title={el.locked ? 'Unlock' : 'Lock (no moving)'} onClick={() => onChange({ locked: !el.locked }, false)}>{el.locked ? <Lock className="size-4" /> : <Unlock className="size-4" />}</Button>
          <Button size="sm" variant="ghost" title="Bring to front" onClick={onFront}><ArrowUp className="size-4" /></Button>
          <Button size="sm" variant="ghost" title="Send to back" onClick={onBack}><ArrowDown className="size-4" /></Button>
          {el.type !== 'table' && <Button size="sm" variant="ghost" title="Duplicate (Ctrl+D)" onClick={onDuplicate}><Copy className="size-4" /></Button>}
          <Button size="sm" variant="ghost" title="Delete" className="text-destructive" onClick={onDelete}><Trash2 className="size-4" /></Button>
        </div>
      </div>
      <Row label="Name (Layers)"><Input className="h-8 text-xs" value={el.name ?? ''} maxLength={60} placeholder={KIND[el.type]} onChange={(e) => onChange({ name: e.target.value })} /></Row>

      <div className="grid grid-cols-4 gap-1.5">
        {(['x', 'y', 'w', 'h'] as const).map((k) => (
          <Row key={k} label={{ x: 'X', y: 'Y', w: 'Width', h: 'Height' }[k]}>
            <NumInput value={el[k]} onChange={(v) => onChange({ [k]: v })} />
          </Row>
        ))}
      </div>
      <div className="flex flex-wrap gap-1 text-[11px]">
        {([['left', 'Page left'], ['hcenter', 'Center'], ['right', 'Page right'], ['top', 'Top'], ['vcenter', 'Middle'], ['bottom', 'Bottom']] as const).map(([k, l]) => (
          <button key={k} type="button" className="rounded border px-1.5 py-0.5 hover:bg-muted" onClick={() => onAlign(k)}>{l}</button>
        ))}
      </div>
      <Row label="Prints on">
        <Select className="h-8 text-xs" value={el.show} onChange={(e) => onChange({ show: e.target.value as El['show'] }, false)} disabled={el.type === 'table'}>
          <option value="all">Every page</option><option value="first">First page only</option><option value="last">Last page only</option><option value="notlast">Every page but the last</option>
        </Select>
      </Row>
      <Row label="Show when (condition)" hint='Empty = always. E.g. total > 0, status == "APPROVED", not empty(notes), page == pages'>
        <Input className="h-8 font-mono text-xs" value={el.visibleIf ?? ''} placeholder="always" onChange={(e) => onChange({ visibleIf: e.target.value })} {...track((v) => onChange({ visibleIf: v }))} />
      </Row>

      {el.type === 'text' && (
        <Row label="Text" hint="Fields and formulas between {{ }}; click a field or a function on the left to put it at the cursor.">
          <Textarea rows={4} className="font-mono text-xs" value={el.text} onChange={(e) => onChange({ text: e.target.value })} {...track((v) => onChange({ text: v }, false))} />
        </Row>
      )}

      {(el.type === 'text' || el.type === 'table' || el.type === 'grid') && (
        <div className="grid grid-cols-2 gap-1.5">
          <Row label="Font">
            <Select className="h-8 text-xs" value={el.font} onChange={(e) => onChange({ font: e.target.value }, false)}>
              {fonts.map((f) => <option key={f} value={f}>{f}</option>)}
            </Select>
          </Row>
          <Row label="Size (pt)"><NumInput value={el.size} step={0.5} min={4} onChange={(v) => onChange({ size: v })} /></Row>
          <Row label="Color"><ColorInput value={el.color} onChange={(v) => onChange({ color: v ?? '#111111' })} /></Row>
        </div>
      )}

      {el.type === 'text' && (
        <>
          <div className="flex flex-wrap gap-1">
            <Toggle title="Bold" on={el.bold} onClick={() => onChange({ bold: !el.bold }, false)}><Bold className="size-4" /></Toggle>
            <Toggle title="Italic" on={el.italic} onClick={() => onChange({ italic: !el.italic }, false)}><Italic className="size-4" /></Toggle>
            <Toggle title="Underline" on={el.underline} onClick={() => onChange({ underline: !el.underline }, false)}><Underline className="size-4" /></Toggle>
            <span className="w-1" />
            <Toggle title="Left" on={el.align === 'left'} onClick={() => onChange({ align: 'left' }, false)}><AlignLeft className="size-4" /></Toggle>
            <Toggle title="Center" on={el.align === 'center'} onClick={() => onChange({ align: 'center' }, false)}><AlignCenter className="size-4" /></Toggle>
            <Toggle title="Right" on={el.align === 'right'} onClick={() => onChange({ align: 'right' }, false)}><AlignRight className="size-4" /></Toggle>
            <Toggle title="Justify" on={el.align === 'justify'} onClick={() => onChange({ align: 'justify' }, false)}><AlignJustify className="size-4" /></Toggle>
          </div>
          <div className="grid grid-cols-2 gap-1.5">
            <Row label="Vertical">
              <Select className="h-8 text-xs" value={el.valign} onChange={(e) => onChange({ valign: e.target.value as TextEl['valign'] }, false)}>
                <option value="top">Top</option><option value="middle">Middle</option><option value="bottom">Bottom</option>
              </Select>
            </Row>
            <Row label="Rotate">
              <Select className="h-8 text-xs" value={el.rotate ?? 0} onChange={(e) => onChange({ rotate: Number(e.target.value) }, false)}>
                <option value={0}>0°</option><option value={90}>90°</option><option value={180}>180°</option><option value={270}>270°</option>
              </Select>
            </Row>
            <Row label="Letter spacing (pt)"><NumInput value={el.spacing ?? 0} step={0.1} onChange={(v) => onChange({ spacing: v })} /></Row>
            <Row label="Background"><ColorInput allowNone value={el.fill} onChange={(v) => onChange({ fill: v })} /></Row>
          </div>
          <div className="flex flex-wrap items-center gap-3 text-xs">
            <label className="flex items-center gap-1.5"><input type="checkbox" checked={!!el.nowrap} onChange={(e) => onChange({ nowrap: e.target.checked }, false)} /> One line (no wrap)</label>
            <label className="flex items-center gap-1.5"><input type="checkbox" checked={el.border} onChange={(e) => onChange({ border: e.target.checked }, false)} /> Border</label>
          </div>
          {el.border && (
            <div className="grid grid-cols-2 gap-1.5">
              <Row label="Border (mm)"><NumInput value={el.borderWidth ?? 0.25} step={0.05} min={0.1} onChange={(v) => onChange({ borderWidth: v })} /></Row>
              <Row label="Border color"><ColorInput value={el.borderColor ?? '#111111'} onChange={(v) => onChange({ borderColor: v ?? '#111111' })} /></Row>
            </div>
          )}
        </>
      )}

      {el.type === 'image' && (
        <>
          <Row label="Image">
            <Select className="h-8 text-xs" value={el.src === 'logo' ? 'logo' : el.src.startsWith('field:') ? el.src : 'upload'}
              onChange={(e) => { const v = e.target.value; if (v !== 'upload') onChange({ src: v }, false) }}>
              <option value="logo">Company logo</option>
              {imageFields.map((f) => <option key={f.key} value={`field:${f.key}`}>{f.label}</option>)}
              <option value="upload">Uploaded image…</option>
            </Select>
          </Row>
          <input type="file" accept="image/png,image/jpeg,image/gif,image/webp" className="text-xs" onChange={(e) => upload(e.target.files?.[0])} />
          <div className="grid grid-cols-2 gap-1.5">
            <Row label="Fit">
              <Select className="h-8 text-xs" value={el.fit ?? 'contain'} onChange={(e) => onChange({ fit: e.target.value as 'contain' | 'stretch' }, false)}>
                <option value="contain">Keep proportion</option><option value="stretch">Stretch</option>
              </Select>
            </Row>
            <Row label="Align">
              <Select className="h-8 text-xs" value={el.align ?? 'left'} onChange={(e) => onChange({ align: e.target.value as 'left' }, false)}>
                <option value="left">Left</option><option value="center">Center</option><option value="right">Right</option>
              </Select>
            </Row>
          </div>
        </>
      )}

      {el.type === 'barcode' && (
        <>
          <Row label="Type">
            <Select className="h-8 text-xs" value={el.kind} onChange={(e) => onChange({ kind: e.target.value as 'qr' | 'code128' }, false)}>
              <option value="code128">Barcode (Code 128)</option><option value="qr">QR code</option>
            </Select>
          </Row>
          <Row label="Value" hint="Text with fields / formulas, e.g. {{number}} or a link.">
            <Textarea rows={2} className="font-mono text-xs" value={el.value} onChange={(e) => onChange({ value: e.target.value })} {...track((v) => onChange({ value: v }, false))} />
          </Row>
          <div className="grid grid-cols-2 gap-1.5">
            <label className="flex items-end gap-1.5 pb-2 text-xs"><input type="checkbox" checked={el.showText} onChange={(e) => onChange({ showText: e.target.checked }, false)} /> Show the text</label>
            <Row label="Text size (pt)"><NumInput value={el.size ?? 7} step={0.5} min={4} onChange={(v) => onChange({ size: v })} /></Row>
          </div>
        </>
      )}

      {(el.type === 'line' || el.type === 'rect') && (
        <div className="grid grid-cols-2 gap-1.5">
          <Row label="Thickness (mm)"><NumInput value={el.thickness} step={0.05} min={0} onChange={(v) => onChange({ thickness: v })} /></Row>
          <Row label="Color"><ColorInput value={el.color} onChange={(v) => onChange({ color: v ?? '#111111' })} /></Row>
          <Row label="Style">
            <Select className="h-8 text-xs" value={el.dash ?? 'solid'} onChange={(e) => onChange({ dash: e.target.value as 'solid' }, false)}>
              <option value="solid">Solid</option><option value="dashed">Dashed</option><option value="dotted">Dotted</option>
            </Select>
          </Row>
          {el.type === 'rect' && (
            <>
              <Row label="Fill"><ColorInput allowNone value={el.fill} onChange={(v) => onChange({ fill: v })} /></Row>
              <Row label="Radius (mm)"><NumInput value={el.radius} step={0.5} min={0} onChange={(v) => onChange({ radius: v })} /></Row>
            </>
          )}
          {el.type === 'line' && (
            <Button size="sm" variant="outline" className="col-span-2" onClick={() => onChange((el.w >= el.h ? { w: 0, h: el.w } : { w: el.h, h: 0 }), false)}>
              Make {el.w >= el.h ? 'vertical' : 'horizontal'}
            </Button>
          )}
        </div>
      )}

      {el.type === 'table' && <TableProps el={el} lineGroups={lineGroups} track={track} onChange={onChange} />}
      {el.type === 'grid' && <GridProps el={el} cell={cell} onCell={onCell} track={track} onChange={onChange} />}
    </div>
  )
}

function TableProps({ el, lineGroups, track, onChange }: { el: TableEl; lineGroups: FieldGroup[]; track: Track; onChange: (p: Patch, merge?: boolean) => void }) {
  const set = (columns: TableEl['columns'], merge = false) => onChange({ columns }, merge)
  const all = lineGroups.flatMap((g) => g.fields.map((f) => ({ ...f, group: g.label })))
  const label = Object.fromEntries(all.map((f) => [f.key, f.key.includes('.') ? `${f.group} › ${f.label}` : f.label]))
  const col = (i: number, p: Partial<TableEl['columns'][number]>, merge = true) => set(el.columns.map((x, j) => (j === i ? { ...x, ...p } : x)), merge)
  const move = (i: number, d: -1 | 1) => {
    const c = [...el.columns]
    const j = i + d
    if (j < 0 || j >= c.length) return
    ;[c[i], c[j]] = [c[j], c[i]]
    set(c)
  }
  const fieldOptions = lineGroups.map((g) => (
    <optgroup key={g.key} label={g.label}>{g.fields.map((f) => <option key={f.key} value={f.key}>{f.label}</option>)}</optgroup>
  ))
  return (
    <div className="space-y-3">
      <div className="grid grid-cols-2 gap-1.5">
        <Row label="Row height (mm)"><NumInput value={el.rowHeight} step={0.5} min={3} onChange={(v) => onChange({ rowHeight: v })} /></Row>
        <Row label="Header height (mm)"><NumInput value={el.headerHeight} step={0.5} min={3} onChange={(v) => onChange({ headerHeight: v })} /></Row>
        <Row label="Lines">
          <Select className="h-8 text-xs" value={el.border} onChange={(e) => onChange({ border: e.target.value as TableEl['border'] }, false)}>
            <option value="grid">Grid</option><option value="rows">Rows only</option><option value="outer">Outline</option><option value="none">None</option>
          </Select>
        </Row>
        <Row label="Line (mm)"><NumInput value={el.lineWidth ?? 0.25} step={0.05} min={0.1} onChange={(v) => onChange({ lineWidth: v })} /></Row>
        <Row label="Header fill"><ColorInput allowNone value={el.headerFill} onChange={(v) => onChange({ headerFill: v })} /></Row>
        <Row label="Header text"><ColorInput allowNone value={el.headerColor} onChange={(v) => onChange({ headerColor: v })} /></Row>
        <Row label="Stripe rows"><ColorInput allowNone value={el.zebra} onChange={(v) => onChange({ zebra: v })} /></Row>
        <Row label="Total row fill"><ColorInput allowNone value={el.footerFill} onChange={(v) => onChange({ footerFill: v })} /></Row>
        <Row label="Cell vertical">
          <Select className="h-8 text-xs" value={el.valign ?? 'middle'} onChange={(e) => onChange({ valign: e.target.value as 'middle' }, false)}>
            <option value="top">Top</option><option value="middle">Middle</option><option value="bottom">Bottom</option>
          </Select>
        </Row>
      </div>
      <div className="flex flex-wrap gap-3 text-xs">
        <label className="flex items-center gap-1.5"><input type="checkbox" checked={el.fillEmpty} onChange={(e) => onChange({ fillEmpty: e.target.checked }, false)} /> Draw empty rows</label>
        <label className="flex items-center gap-1.5"><input type="checkbox" checked={!!el.wrap} onChange={(e) => onChange({ wrap: e.target.checked }, false)} /> Wrap long text</label>
      </div>
      <div className="grid grid-cols-[1fr_5.5rem] gap-1.5">
        <Row label="Sort rows by">
          <Select className="h-8 text-xs" value={el.sortBy ?? ''} onChange={(e) => onChange({ sortBy: e.target.value }, false)}>
            <option value="">As in the document</option>
            {fieldOptions}
          </Select>
        </Row>
        <Row label="Order">
          <Select className="h-8 text-xs" value={el.sortDir ?? 'asc'} onChange={(e) => onChange({ sortDir: e.target.value as 'asc' | 'desc' }, false)} disabled={!el.sortBy}>
            <option value="asc">A → Z</option><option value="desc">Z → A</option>
          </Select>
        </Row>
      </div>
      <Row label="Only rows where" hint='E.g. qty > 0, item.kind != "JASA", not empty(serials)'>
        <Input className="h-8 font-mono text-xs" value={el.rowFilter ?? ''} placeholder="every row" onChange={(e) => onChange({ rowFilter: e.target.value })} {...track((v) => onChange({ rowFilter: v }))} />
      </Row>
      <p className="text-xs text-muted-foreground">More rows than fit continue on the next page; the table's height sets how many fit. A column total prints in a row after the last item.</p>

      <div className="space-y-1.5">
        <p className="text-xs font-semibold uppercase text-muted-foreground">Columns (width is relative)</p>
        {el.columns.map((c, i) => {
          const formula = c.expr !== undefined && (c.expr !== '' || !c.field)
          return (
            <div key={i} className="space-y-1 rounded-md border p-1.5">
              <div className="flex items-center gap-1">
                <span className="min-w-0 flex-1 truncate text-xs font-medium" title={c.field}>{formula ? 'ƒ Formula' : label[c.field] ?? c.field}</span>
                <button type="button" className="rounded p-0.5 hover:bg-muted" title="Move left" onClick={() => move(i, -1)}><ArrowUp className="size-3.5" /></button>
                <button type="button" className="rounded p-0.5 hover:bg-muted" title="Move right" onClick={() => move(i, 1)}><ArrowDown className="size-3.5" /></button>
                <button type="button" className="rounded p-0.5 text-destructive hover:bg-muted" title="Remove" disabled={el.columns.length === 1}
                  onClick={() => set(el.columns.filter((_, j) => j !== i))}><Trash2 className="size-3.5" /></button>
              </div>
              <Select className="h-7 text-xs" value={formula ? '__formula' : c.field} onChange={(e) => {
                const v = e.target.value
                if (v === '__formula') col(i, { expr: c.field ? `{{${c.field}}}` : '{{}}', field: '' }, false)
                else col(i, { field: v, expr: '', header: c.header || (label[v] ?? v) }, false)
              }}>
                {fieldOptions}
                <option value="__formula">ƒ Formula…</option>
              </Select>
              {formula && (
                <Textarea rows={2} className="font-mono text-xs" value={c.expr ?? ''} placeholder="{{item_code}} - {{item.name}}"
                  onChange={(e) => col(i, { expr: e.target.value })} {...track((v) => col(i, { expr: v }, false))} />
              )}
              <div className="grid grid-cols-[1fr_3.5rem_4.5rem] gap-1">
                <Input className="h-7 px-1.5 text-xs" value={c.header} placeholder="Header" onChange={(e) => col(i, { header: e.target.value })} />
                <NumInput className="h-7" step={1} min={1} value={c.w} onChange={(v) => col(i, { w: v })} />
                <Select className="h-7 text-xs" value={c.align} onChange={(e) => col(i, { align: e.target.value as 'left' | 'center' | 'right' }, false)}>
                  <option value="left">Left</option><option value="center">Center</option><option value="right">Right</option>
                </Select>
              </div>
              <Input className="h-7 px-1.5 font-mono text-xs" value={c.footer ?? ''} placeholder="Total row, e.g. {{sum(lines.qty)}}"
                onChange={(e) => col(i, { footer: e.target.value })} {...track((v) => col(i, { footer: v }, false))} />
            </div>
          )
        })}
        <Select className="h-8 text-xs" value="" onChange={(e) => {
          const v = e.target.value
          if (!v) return
          if (v === '__formula') set([...el.columns, { field: '', expr: '{{}}', header: 'Formula', w: 20, align: 'left', footer: '' }])
          else {
            const f = all.find((x) => x.key === v)
            if (f) set([...el.columns, { field: f.key, expr: '', header: f.label, w: 20, align: f.type === 'number' || f.type === 'money' ? 'right' : 'left', footer: '' }])
          }
        }}>
          <option value="">+ Add column…</option>
          {fieldOptions}
          <option value="__formula">ƒ Formula column</option>
        </Select>
      </div>
      <ExtraRows el={el} track={track} onChange={onChange} />
      <p className="flex items-center gap-1 text-[11px] text-muted-foreground"><FunctionSquare className="size-3.5" /> In a column: a row's fields directly (<code>qty</code>, <code>item.name</code>), the document's with <code>doc.</code></p>
    </div>
  )
}

/** rows the designer adds after the items (subtotal, discount, tax, notes…), printed on the last page */
function ExtraRows({ el, track, onChange }: { el: TableEl; track: Track; onChange: (p: Patch, merge?: boolean) => void }) {
  const rows = el.extraRows ?? []
  const n = el.columns.length
  const set = (next: CellRow[], merge = false) => onChange({ extraRows: next }, merge)
  const patchRow = (r: number, p: Partial<CellRow>, merge = true) => set(rows.map((x, i) => (i === r ? { ...x, ...p } : x)), merge)
  const patchCell = (r: number, c: number, p: Partial<Cell>, merge = true) =>
    patchRow(r, { cells: fit(rows[r].cells, n).map((x, i) => (i === c ? { ...x, ...p } : x)) }, merge)
  return (
    <div className="space-y-1.5">
      <p className="text-xs font-semibold uppercase text-muted-foreground">Extra rows (after the items)</p>
      <p className="text-[11px] leading-snug text-muted-foreground">Your own rows under the items, on the last page: subtotal, discount, PPN, grand total, notes… Each cell takes text and {'{{ }}'}; <b>Span</b> joins it with the cells on its right.</p>
      {rows.map((row, r) => (
        <div key={r} className="space-y-1 rounded-md border p-1.5">
          <div className="flex items-center gap-1">
            <span className="flex-1 text-xs font-medium">Row {r + 1}</span>
            <label className="flex items-center gap-1 text-[11px]"><input type="checkbox" checked={row.bold} onChange={(e) => patchRow(r, { bold: e.target.checked }, false)} /> Bold</label>
            <button type="button" className="rounded p-0.5 hover:bg-muted" title="Up" onClick={() => { if (r > 0) { const x = [...rows]; [x[r - 1], x[r]] = [x[r], x[r - 1]]; set(x) } }}><ArrowUp className="size-3.5" /></button>
            <button type="button" className="rounded p-0.5 hover:bg-muted" title="Down" onClick={() => { if (r < rows.length - 1) { const x = [...rows]; [x[r + 1], x[r]] = [x[r], x[r + 1]]; set(x) } }}><ArrowDown className="size-3.5" /></button>
            <button type="button" className="rounded p-0.5 text-destructive hover:bg-muted" title="Remove row" onClick={() => set(rows.filter((_, i) => i !== r))}><Trash2 className="size-3.5" /></button>
          </div>
          {spanned(fit(row.cells, n)).map(({ c, cell: x, span }) => (
            <div key={c} className="space-y-0.5">
              <p className="text-[10px] text-muted-foreground">{el.columns.slice(c, c + span).map((k) => k.header || '—').join(' + ')}</p>
              <div className="grid grid-cols-[1fr_3rem_3.6rem] gap-1">
                <Input className="h-7 px-1.5 font-mono text-xs" value={x.text} placeholder="text / {{formula}}" onChange={(e) => patchCell(r, c, { text: e.target.value })} {...track((v) => patchCell(r, c, { text: v }, false))} />
                <Select className="h-7 px-1 text-xs" title="Span (columns)" value={span} onChange={(e) => patchCell(r, c, { span: Number(e.target.value) }, false)}>
                  {Array.from({ length: n - c }, (_, i) => <option key={i} value={i + 1}>{i + 1}</option>)}
                </Select>
                <Select className="h-7 px-1 text-xs" value={x.align} onChange={(e) => patchCell(r, c, { align: e.target.value as Cell['align'] }, false)}>
                  <option value="left">Left</option><option value="center">Center</option><option value="right">Right</option>
                </Select>
              </div>
            </div>
          ))}
          <div className="grid grid-cols-[1fr_auto] items-center gap-1">
            <Input className="h-7 px-1.5 font-mono text-xs" value={row.visibleIf} placeholder="show when… (always)" onChange={(e) => patchRow(r, { visibleIf: e.target.value })} {...track((v) => patchRow(r, { visibleIf: v }, false))} />
            <ColorInput allowNone value={row.fill} onChange={(v) => patchRow(r, { fill: v }, false)} />
          </div>
        </div>
      ))}
      <Button size="sm" variant="outline" className="w-full" onClick={() => set([...rows, newRow(n)])}>+ Add row</Button>
    </div>
  )
}

/** a row's cells, one per column (columns added or removed since) */
function fit(cells: Cell[], n: number): Cell[] {
  return Array.from({ length: n }, (_, i) => cells[i] ?? emptyCell())
}

/** a free table: click a cell on the page (or pick it here) to write in it; rows and columns added, removed, joined */
function GridProps({ el, cell, onCell, track, onChange }: {
  el: GridEl; cell: { r: number; c: number }; onCell: (c: { r: number; c: number }) => void; track: Track; onChange: (p: Patch, merge?: boolean) => void
}) {
  const n = el.cols.length
  const r = Math.min(cell.r, el.rows.length - 1)
  const c = Math.min(cell.c, n - 1)
  const row = el.rows[r]
  const x = fit(row.cells, n)[c]
  const height = (rows: CellRow[]) => r2(rows.reduce((s, y) => s + (y.h ?? 6), 0))
  const setRows = (rows: CellRow[], merge = false) => onChange({ rows, h: height(rows) }, merge)
  const patchRow = (p: Partial<CellRow>, merge = true) => setRows(el.rows.map((y, i) => (i === r ? { ...y, ...p } : y)), merge)
  const patchCell = (p: Partial<Cell>, merge = true) => patchRow({ cells: fit(row.cells, n).map((y, i) => (i === c ? { ...y, ...p } : y)) }, merge)

  const addRow = (at: number) => { const rows = [...el.rows]; rows.splice(at, 0, newRow(n, row.h ?? 6)); setRows(rows); onCell({ r: at, c }) }
  const delRow = () => { if (el.rows.length > 1) { setRows(el.rows.filter((_, i) => i !== r)); onCell({ r: Math.max(0, r - 1), c }) } }
  const addCol = (at: number) => {
    const cols = [...el.cols]; cols.splice(at, 0, 20)
    onChange({ cols, rows: el.rows.map((y) => { const cells = fit(y.cells, n); cells.splice(at, 0, emptyCell()); return { ...y, cells } }) }, false)
    onCell({ r, c: at })
  }
  const delCol = () => {
    if (n === 1) return
    onChange({ cols: el.cols.filter((_, i) => i !== c), rows: el.rows.map((y) => ({ ...y, cells: fit(y.cells, n).filter((_, i) => i !== c).map((z, i, a) => ({ ...z, span: Math.min(z.span || 1, a.length - i) })) })) }, false)
    onCell({ r, c: Math.max(0, c - 1) })
  }
  const span = Math.max(1, Math.min(n - c, x.span || 1))

  return (
    <div className="space-y-3">
      <div className="grid grid-cols-2 gap-1.5">
        <Row label="Lines">
          <Select className="h-8 text-xs" value={el.border} onChange={(e) => onChange({ border: e.target.value as GridEl['border'] }, false)}>
            <option value="grid">Grid</option><option value="rows">Rows only</option><option value="outer">Outline</option><option value="none">None</option>
          </Select>
        </Row>
        <Row label="Line (mm)"><NumInput value={el.lineWidth ?? 0.25} step={0.05} min={0.1} onChange={(v) => onChange({ lineWidth: v })} /></Row>
        <Row label="Line color"><ColorInput value={el.lineColor ?? '#111111'} onChange={(v) => onChange({ lineColor: v ?? '#111111' })} /></Row>
        <Row label="Cell vertical">
          <Select className="h-8 text-xs" value={el.valign ?? 'middle'} onChange={(e) => onChange({ valign: e.target.value as 'middle' }, false)}>
            <option value="top">Top</option><option value="middle">Middle</option><option value="bottom">Bottom</option>
          </Select>
        </Row>
      </div>
      <label className="flex items-center gap-1.5 text-xs"><input type="checkbox" checked={el.wrap !== false} onChange={(e) => onChange({ wrap: e.target.checked }, false)} /> Wrap long text</label>

      <div className="space-y-2 rounded-md border p-2">
        <div className="flex items-center gap-1">
          <p className="flex-1 text-xs font-semibold">Cell — row {r + 1}, column {c + 1}</p>
          <Select className="h-7 w-16 px-1 text-xs" value={r} onChange={(e) => onCell({ r: Number(e.target.value), c })} aria-label="Row">
            {el.rows.map((_, i) => <option key={i} value={i}>R{i + 1}</option>)}
          </Select>
          <Select className="h-7 w-16 px-1 text-xs" value={c} onChange={(e) => onCell({ r, c: Number(e.target.value) })} aria-label="Column">
            {el.cols.map((_, i) => <option key={i} value={i}>C{i + 1}</option>)}
          </Select>
        </div>
        <Textarea rows={2} className="font-mono text-xs" value={x.text} placeholder="Text, {{field}} or {{formula}}" onChange={(e) => patchCell({ text: e.target.value })} {...track((v) => patchCell({ text: v }, false))} />
        <div className="flex flex-wrap items-center gap-1">
          <Toggle title="Bold" on={!!x.bold} onClick={() => patchCell({ bold: !x.bold }, false)}><Bold className="size-4" /></Toggle>
          <Toggle title="Left" on={x.align === 'left'} onClick={() => patchCell({ align: 'left' }, false)}><AlignLeft className="size-4" /></Toggle>
          <Toggle title="Center" on={x.align === 'center'} onClick={() => patchCell({ align: 'center' }, false)}><AlignCenter className="size-4" /></Toggle>
          <Toggle title="Right" on={x.align === 'right'} onClick={() => patchCell({ align: 'right' }, false)}><AlignRight className="size-4" /></Toggle>
          <ColorInput allowNone value={x.fill} onChange={(v) => patchCell({ fill: v }, false)} />
        </div>
        <div className="flex flex-wrap gap-1 text-[11px]">
          <button type="button" className="rounded border px-1.5 py-0.5 hover:bg-muted disabled:opacity-40" disabled={c + span >= n} onClick={() => patchCell({ span: span + 1 }, false)}>Merge right</button>
          <button type="button" className="rounded border px-1.5 py-0.5 hover:bg-muted disabled:opacity-40" disabled={span <= 1} onClick={() => patchCell({ span: 1 }, false)}>Split</button>
        </div>
      </div>

      <div className="space-y-2 rounded-md border p-2">
        <p className="text-xs font-semibold">Row {r + 1}</p>
        <div className="grid grid-cols-2 gap-1.5">
          <Row label="Height (mm)"><NumInput value={row.h ?? 6} step={0.5} min={2} onChange={(v) => patchRow({ h: v })} /></Row>
          <Row label="Fill"><ColorInput allowNone value={row.fill} onChange={(v) => patchRow({ fill: v }, false)} /></Row>
        </div>
        <label className="flex items-center gap-1.5 text-xs"><input type="checkbox" checked={row.bold} onChange={(e) => patchRow({ bold: e.target.checked }, false)} /> Bold row</label>
        <Input className="h-7 px-1.5 font-mono text-xs" value={row.visibleIf} placeholder="show when… (always)" onChange={(e) => patchRow({ visibleIf: e.target.value })} {...track((v) => patchRow({ visibleIf: v }, false))} />
        <div className="flex flex-wrap gap-1 text-[11px]">
          <button type="button" className="rounded border px-1.5 py-0.5 hover:bg-muted" onClick={() => addRow(r)}>+ Row above</button>
          <button type="button" className="rounded border px-1.5 py-0.5 hover:bg-muted" onClick={() => addRow(r + 1)}>+ Row below</button>
          <button type="button" className="rounded border px-1.5 py-0.5 text-destructive hover:bg-muted disabled:opacity-40" disabled={el.rows.length === 1} onClick={delRow}>Delete row</button>
        </div>
      </div>

      <div className="space-y-2 rounded-md border p-2">
        <p className="text-xs font-semibold">Column {c + 1}</p>
        <Row label="Width (relative)"><NumInput value={el.cols[c]} step={1} min={1} onChange={(v) => onChange({ cols: el.cols.map((w, i) => (i === c ? v : w)) })} /></Row>
        <div className="flex flex-wrap gap-1 text-[11px]">
          <button type="button" className="rounded border px-1.5 py-0.5 hover:bg-muted" onClick={() => addCol(c)}>+ Column left</button>
          <button type="button" className="rounded border px-1.5 py-0.5 hover:bg-muted" onClick={() => addCol(c + 1)}>+ Column right</button>
          <button type="button" className="rounded border px-1.5 py-0.5 text-destructive hover:bg-muted disabled:opacity-40" disabled={n === 1} onClick={delCol}>Delete column</button>
        </div>
      </div>
      <p className="text-[11px] text-muted-foreground">Click a cell on the page to edit it. A field or formula from the left goes into the cell you are typing in.</p>
    </div>
  )
}

function PreviewModal({ template, layout, onClose }: { template: TemplateDetail; layout: Layout; onClose: () => void }) {
  const samples = useSamples(template.doc_type)
  const [doc, setDoc] = useState<number | null>(null)
  const [html, setHtml] = useState<string | null>(null)
  const [err, setErr] = useState<string | null>(null)
  const picked = useRef(false)
  const frame = useRef<HTMLIFrameElement>(null)

  useEffect(() => {
    if (picked.current || !samples.data) return
    picked.current = true
    setDoc(samples.data[0]?.id ?? 0)
  }, [samples.data])

  useEffect(() => {
    if (doc === null) return
    let live = true
    setErr(null)
    previewHtml(template.doc_type, layout, doc || null)
      .then((h) => { if (live) setHtml(h) })
      .catch((e) => { if (live) setErr(apiErrorMessage(e)) })
    return () => { live = false }
  }, [doc, layout, template.doc_type])

  return (
    <Modal open onClose={onClose} title="Preview" className="max-w-5xl"
      footer={
        <>
          <label className="mr-auto flex items-center gap-2 text-sm">
            <span className="text-muted-foreground">Document</span>
            <Select className="h-8 w-64" value={doc ?? ''} onChange={(e) => setDoc(Number(e.target.value))}>
              <option value={0}>Sample data</option>
              {(samples.data ?? []).map((s) => <option key={s.id} value={s.id}>{s.label}</option>)}
            </Select>
          </label>
          <Button variant="outline" size="sm" onClick={onClose}>Close</Button>
          <Button size="sm" disabled={!html} onClick={() => frame.current?.contentWindow?.print()}>Print test</Button>
        </>
      }>
      {err && <p className="mb-2 text-sm text-destructive">{err}</p>}
      {html ? <iframe ref={frame} srcDoc={html} title="Preview" className="h-[72vh] w-full rounded border bg-slate-200" /> : <p className="text-sm text-muted-foreground">Preparing…</p>}
      <p className="mt-1 text-xs text-muted-foreground">The unsaved design is shown. A formula with a mistake shows in red here (never on paper). Money is empty for roles that see no prices.</p>
    </Modal>
  )
}

function SettingsModal({ template, onClose }: { template: TemplateDetail; onClose: () => void }) {
  const save = useUpdateTemplate(template.id)
  const [roles, setRoles] = useState<string[]>(template.roles)
  const [isDefault, setDefault] = useState(template.is_default)
  const [active, setActive] = useState(template.is_active)
  const [err, setErr] = useState<string | null>(null)
  const submit = () => {
    setErr(null)
    save.mutate({ roles, is_default: isDefault, is_active: active }, { onSuccess: onClose, onError: (e) => setErr(apiErrorMessage(e)) })
  }
  return (
    <Modal open onClose={onClose} title="Design settings" className="max-w-lg"
      footer={<><Button variant="outline" size="sm" onClick={onClose}>Cancel</Button><Button size="sm" disabled={save.isPending} onClick={submit}>Save settings</Button></>}>
      <div className="space-y-3">
        <label className="flex items-center gap-2 text-sm"><input type="checkbox" checked={isDefault} onChange={(e) => { setDefault(e.target.checked); if (e.target.checked) setActive(true) }} /> Default design for this document type</label>
        <label className="flex items-center gap-2 text-sm"><input type="checkbox" checked={active} onChange={(e) => { setActive(e.target.checked); if (!e.target.checked) setDefault(false) }} /> Active (offered when printing)</label>
        <RolePicker value={roles} onChange={setRoles} />
        {err && <p className="text-sm text-destructive">{err}</p>}
      </div>
    </Modal>
  )
}
