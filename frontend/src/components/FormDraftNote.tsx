import { FilePen } from 'lucide-react'
import type { FormDraft } from '@/lib/formDraft'
import { useUnfinished } from '@/lib/formDraft'
import { confirmDialog } from '@/components/ui/confirm'
import { Button } from '@/components/ui/button'

const when = (at: string) => new Date(at).toLocaleString('en-GB', { day: '2-digit', month: 'short', hour: '2-digit', minute: '2-digit' })

/** In a list: the form left before it was finished. */
export function UnfinishedDraft({ kind, onOpen }: { kind: string; onOpen: () => void }) {
  const { draft, discard } = useUnfinished(kind)
  if (!draft) return null
  return (
    <div className="flex flex-wrap items-center gap-x-3 gap-y-1 rounded-lg border border-dashed bg-card px-3 py-2 text-sm">
      <FilePen className="size-4 shrink-0 text-muted-foreground" />
      <span className="min-w-0 flex-1 truncate"><span className="font-medium">Unfinished draft</span> <span className="text-muted-foreground">{[draft.title, when(draft.at)].filter(Boolean).join(' · ')}</span></span>
      <Button size="sm" variant="ghost" className="h-8" onClick={async () => { if (await confirmDialog({ message: 'Delete this unfinished draft?', danger: true })) discard() }}>Delete</Button>
      <Button size="sm" variant="outline" className="h-8" onClick={onOpen}>Continue</Button>
    </div>
  )
}

/** In a form opened with what was left there. */
export function DraftRestored<T>({ draft, onRestart, lang = 'en' }: { draft: FormDraft<T>; onRestart: () => void; lang?: 'en' | 'id' }) {
  if (!draft.saved) return null
  return (
    <p className="text-xs text-muted-foreground">{lang === 'id' ? 'Draft dilanjutkan' : 'Draft continued'} · {when(draft.saved.at)} ·{' '}
      <button type="button" className="text-primary hover:underline" onClick={() => { draft.clear(); onRestart() }}>{lang === 'id' ? 'Mulai baru' : 'Start over'}</button></p>
  )
}
