import { useEffect, useRef, useState } from 'react'
import { FileDown, LayoutTemplate, Printer } from 'lucide-react'
import { api, apiErrorMessage } from '@/lib/api'
import { Button } from '@/components/ui/button'
import { Modal } from '@/components/ui/modal'
import { Select } from '@/components/ui/select'
import { usePrintChoices, type DocType } from '@/features/printTemplates/api'

/**
 * Print a document with a print design (Desain Cetakan, set up by the Super Admin): pick one of the designs the
 * user may use, see it in the same page (an iframe, never a new tab: new windows crashed Chrome on this printer)
 * and print it or download its PDF. Plain paper: everything on the design is printed.
 */
export function TemplatePrintButton({ docType, id, label = 'Print design' }: { docType: DocType; id: number; label?: string }) {
  const [open, setOpen] = useState(false)
  const choices = usePrintChoices(docType, id, open)
  const [template, setTemplate] = useState<number | null>(null)
  const [html, setHtml] = useState<string | null>(null)
  const [err, setErr] = useState<string | null>(null)
  const [busy, setBusy] = useState(false)
  const [pdfBusy, setPdfBusy] = useState(false)
  const frame = useRef<HTMLIFrameElement>(null)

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

  const close = () => { setOpen(false); setHtml(null); setErr(null) }

  return (
    <>
      <Button size="sm" variant="outline" onClick={() => setOpen(true)}>
        <LayoutTemplate className="size-4" /> {label}
      </Button>
      {open && (
        <Modal
          open
          onClose={close}
          title="Print with design"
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
