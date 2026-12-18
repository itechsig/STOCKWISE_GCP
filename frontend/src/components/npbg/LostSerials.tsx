import { SerialPicker } from '@/components/npbg/SerialPicker'
import { useNpbgSerials } from '@/features/npbg/api'

/** A line of an item with serial numbers whose stock goes down by `lost` (a count, an adjustment). */
export interface LostLine { id: number; code: string; label: string; lost: number }

/** The lines going down that need their serials named, from what a page lists. */
export const lostLines = <T,>(rows: T[], pick: (r: T) => { id: number; code: string | null; label: string | null; diff: number | null | undefined; sn: boolean | undefined }): LostLine[] =>
  rows.map(pick).filter((r) => r.sn && r.code && (r.diff ?? 0) < 0).map((r) => ({ id: r.id, code: r.code!, label: r.label ?? r.code!, lost: Math.abs(r.diff!) }))

function One({ line, picked, onChange }: { line: LostLine; picked: string[]; onChange: (v: string[]) => void }) {
  const sn = useNpbgSerials(line.code)
  const most = Math.ceil(line.lost - 0.0001)
  // units without a recorded serial have none to name
  const least = Math.max(0, most - (sn.data?.meta.unrecorded ?? 0))
  return (
    <div className="space-y-1">
      <div className="text-sm font-medium">{line.label} <span className="font-normal text-muted-foreground">· {line.code} · {most} unit(s) gone</span></div>
      <p className="text-xs text-muted-foreground">
        Tick the serial numbers of the units no longer there{least < most ? ` (at least ${least}: ${most - least} unit(s) in stock have no serial recorded)` : ''}.
      </p>
      <SerialPicker serials={sn.data?.data ?? []} loading={sn.isLoading} need={most} picked={picked} onChange={onChange} />
    </div>
  )
}

/** Which serial numbers are gone, per line (sent as {line id: [serials]}). */
export function LostSerials({ lines, value, onChange }: { lines: LostLine[]; value: Record<number, string[]>; onChange: (v: Record<number, string[]>) => void }) {
  if (lines.length === 0) return null
  return (
    <div className="space-y-3">
      {lines.map((l) => <One key={l.id} line={l} picked={value[l.id] ?? []} onChange={(v) => onChange({ ...value, [l.id]: v })} />)}
    </div>
  )
}
