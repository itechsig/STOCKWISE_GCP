import { useState } from 'react'
import { useQuery } from '@tanstack/react-query'
import { Plug, Unplug } from 'lucide-react'
import { api } from '@/lib/api'
import { cn } from '@/lib/utils'
import { fmtDateTime } from '@/features/mrp/api'

interface Connection { name: string; state: 'CONNECTED' | 'DOWN' | 'QUIET' | 'NEW'; last_at: string | null; /** it reads our orders */ reads: boolean; /** its delivery statuses reach us */ tells: boolean }

const STATE: Record<Connection['state'], { label: string; dot: string }> = {
  CONNECTED: { label: 'Connected', dot: 'bg-emerald-500' },
  DOWN: { label: 'Cannot be reached', dot: 'bg-red-500' },
  QUIET: { label: 'No contact lately', dot: 'bg-amber-500' },
  NEW: { label: 'Waiting for the first contact', dot: 'bg-slate-400' },
}

/** Whether the Sales Orders are in contact with the DMS (or another system): one small sign, with the details behind it. */
export function SalesConnections() {
  const [open, setOpen] = useState(false)
  const { data } = useQuery({ queryKey: ['sales-orders', 'connections'], queryFn: async () => (await api.get<{ data: Connection[] }>('/api/sales-orders/connections')).data.data, refetchInterval: 30_000, retry: false })
  if (!data) return null
  const worst = (['DOWN', 'QUIET', 'NEW'] as const).find((s) => data.some((c) => c.state === s))
  const up = data.filter((c) => c.state === 'CONNECTED').length
  const text = data.length === 0 ? 'No system connected' : data.length === 1 ? `${data[0].name} · ${STATE[data[0].state].label}` : `${up} of ${data.length} systems connected`
  const Icon = up ? Plug : Unplug
  return (
    <div className="relative">
      <button type="button" aria-expanded={open} aria-label={`Connections: ${text}`} onClick={() => setOpen(!open)} disabled={data.length === 0}
        className={cn('inline-flex h-8 max-w-full items-center gap-1.5 rounded-full border bg-card px-3 text-xs font-medium enabled:hover:bg-muted', !up && 'text-muted-foreground')}>
        <span className={cn('size-2 shrink-0 rounded-full', data.length === 0 ? 'bg-slate-400' : STATE[worst ?? 'CONNECTED'].dot)} />
        <Icon className="size-3.5 shrink-0" /><span className="truncate">{text}</span>
      </button>
      {open && (
        <>
          <div className="fixed inset-0 z-10" onClick={() => setOpen(false)} />
          <ul className="absolute left-0 z-20 mt-1 w-72 max-w-[85vw] divide-y rounded-lg border bg-card text-sm shadow-lg md:left-auto md:right-0">
            {data.map((c) => (
              <li key={c.name} className="px-3 py-2.5">
                <div className="flex items-center gap-2"><span className={cn('size-2 shrink-0 rounded-full', STATE[c.state].dot)} /><span className="min-w-0 truncate font-medium">{c.name}</span></div>
                <div className="pl-4 text-xs text-muted-foreground">{STATE[c.state].label}{c.last_at && ` · ${fmtDateTime(c.last_at)}`}</div>
                <div className="pl-4 text-xs text-muted-foreground">{[c.reads && 'reads sales orders', c.tells && 'sends delivery status'].filter(Boolean).join(' · ')}</div>
              </li>
            ))}
          </ul>
        </>
      )}
    </div>
  )
}
