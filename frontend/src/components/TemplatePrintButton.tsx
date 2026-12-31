import { useEffect, useRef, useState } from 'react'
import { Eye, FileDown, LayoutTemplate, Loader2, Printer } from 'lucide-react'
import { api, apiErrorMessage } from '@/lib/api'
import { Button } from '@/components/ui/button'
import { Modal } from '@/components/ui/modal'
import { Select } from '@/components/ui/select'
import { toast } from '@/lib/notify'
import { usePrintChoices, type DocType } from '@/features/printTemplates/api'

/**
 * Print a document with a print design (Desain Cetakan, set up by the Super Admin): pick one of the designs the
 * user may use, see it in the same page (an iframe, never a new tab: new windows crashed Chrome on this printer)
 * and print it or download its PDF. Plain paper: everything on the design is printed.
 * `icons`: two icons instead, preview (that same view) and print (at once, with the design used last).
 */
export function TemplatePrintButton({ docType, id, label = 'Print', icons = false }: { docType: DocType; id: number; label?: string; icons?: boolean }) {
  const [open, setOpen] = useState(false)
  const choices = usePrintChoices(docType, id, open)
  const [template, setTemplate] = useState<number | null>(null)
  const [html, setHtml] = useState<string | null>(null)
  const [err, setErr] = useState<string | null>(null)
  const [busy, setBusy] = useState(false)
  const [pdfBusy, setPdfBusy] = useState(false)
  const frame = useRef<HTMLIFrameElement>(null)
  /** printed without the preview: the document in a frame nobody sees */
  const [direct, setDirect] = useState<string | null>(null)
  const [printing, setPrinting] = useState(false)

  const key = `stockwise:print-design:${docType}`
  useEffect(() => {
    if (!choices.data || template !== null) return
    const saved = Number(localStorage.getItem(key))
    const pick = choices.data.find((c) => c.id === saved) ?? choices.data[0]
    setTemplate(pick?.id ?? 0)
  }, [choices.data, template, key])

  useEffect(() => {
    if (!open || template === null) return
    let live = true
    setBusy(true)
    setErr(null)
    api.get(`/api/print/${docType}/${id}`, { params: { template: template || undefined }, responseType: 'text' })
      .then((res) => { if (live) setHtml(res.data as string) })
      .catch((e) => { if (live) setErr(apiErrorMessage(e)) })
      .finally(() => { if (live) setBusy(false) })
    return () => { live = false }
  }, [open, template, docType, id])

  function choose(v: number) {
    setTemplate(v)
    try { localStorage.setItem(key, String(v)) } catch { /* ignore */ }
  }

  async function downloadPdf() {
    setPdfBusy(true)
    setErr(null)
    try {
      const res = await api.get(`/api/print/${docType}/${id}/pdf`, { params: { template: template || undefined }, responseType: 'blob' })
      const name = /filename="([^"]+)"/.exec(String(res.headers['content-disposition'] ?? ''))?.[1] ?? `${docType}.pdf`
      const href = URL.createObjectURL(res.data as Blob)
      const a = document.createElement('a')
      a.href = href
      a.download = name
      document.body.appendChild(a)
      a.click()
      a.remove()
      setTimeout(() => URL.revokeObjectURL(href), 10_000)
    } catch (e) {
      setErr(apiErrorMessage(e))
    } finally {
      setPdfBusy(false)
    }
  }

  async function printNow() {
    setPrinting(true)
    setDirect(null)
    try {
      const list = choices.data ?? (await choices.refetch({ throwOnError: true })).data ?? []
      const saved = Number(localStorage.getItem(key))
      const pick = list.find((c) => c.id === (template ?? saved)) ?? list[0]
      const res = await api.get(`/api/print/${docType}/${id}`, { params: { template: pick?.id || undefined }, responseType: 'text' })
      setDirect(res.data as string)
    } catch (e) {
      toast.fromError(e, apiErrorMessage(e))
      setPrinting(false)
    }
  }

  const close = () => { setOpen(false); setHtml(null); setErr(null) }

  return (
    <>
      {icons ? <>
        <Button size="icon" variant="outline" aria-label="Preview" title="Preview" onClick={() => setOpen(true)}><Eye className="size-4" /></Button>
        <Button size="icon" variant="outline" aria-label="Print" title="Print" disabled={printing} onClick={() => void printNow()}>
          {printing ? <Loader2 className="size-4 animate-spin" /> : <Printer className="size-4" />}
        </Button>
        {direct && <iframe srcDoc={direct} title="Print" aria-hidden tabIndex={-1} className="pointer-events-none fixed -left-[9999px] top-0 h-[297mm] w-[210mm]"
          onLoad={(e) => { setPrinting(false); e.currentTarget.contentWindow?.print() }} />}
      </> : <Button size="sm" variant="outline" onClick={() => setOpen(true)}>
        <LayoutTemplate className="size-4" /> {label}
      </Button>}
      {open && (
        <Modal
          open
          onClose={close}
          title={icons ? 'Preview' : 'Print with design'}
          className="max-w-5xl"
          footer={
            <>
              <label className="mr-auto flex items-center gap-2 text-sm">
                <span className="text-muted-foreground">Design</span>
                <Select className="h-8 w-64" value={template ?? ''} disabled={!choices.data} onChange={(e) => choose(Number(e.target.value))}>
                  {(choices.data ?? []).map((c) => <option key={c.id} value={c.id}>{c.name} · {c.paper}{c.is_default ? ' (default)' : ''}</option>)}
                </Select>
              </label>
              <Button variant="outline" size="sm" onClick={close}>Close</Button>
              <Button variant="outline" size="sm" disabled={pdfBusy || !html} onClick={downloadPdf}>
                <FileDown className="size-4" /> {pdfBusy ? 'Preparing…' : 'Download PDF'}
              </Button>
              <Button size="sm" disabled={!html || busy} onClick={() => frame.current?.contentWindow?.print()}>
                <Printer className="size-4" /> Print
              </Button>
            </>
          }
        >
          {err && <p className="mb-2 text-sm text-destructive">{err}</p>}
          {html
            ? <iframe ref={frame} srcDoc={html} title="Printed document" className="h-[72vh] w-full rounded border bg-slate-200" />
            : <p className="text-sm text-muted-foreground">{busy || choices.isLoading ? 'Preparing document…' : ''}</p>}
        </Modal>
      )}
    </>
  )
}
