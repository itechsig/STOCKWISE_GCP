import { useEffect, useState } from 'react'
import { useQuery } from '@tanstack/react-query'
import { Cloud, CloudDrizzle, CloudFog, CloudLightning, CloudMoon, CloudRain, CloudRainWind, CloudSnow, CloudSun, Moon, Sun, type LucideIcon } from 'lucide-react'
import { api } from '@/lib/api'

export interface Weather { symbol: string; temperature: number; /** the office's town when the device gave no location */ place: string | null }
export interface Look { icon: LucideIcon; label: string; chip: string; halo: string; spin: boolean }

/** MET Norway's symbol ("lightrainshowers_day") as an icon with its colours and its name */
export function weatherLook(symbol: string): Look {
  const night = symbol.endsWith('_night')
  const s = symbol.replace(/_.*/, '')
  const look = (icon: LucideIcon, label: string, chip: string, halo: string, spin = false): Look => ({ icon, label, chip, halo, spin })
  if (s.includes('thunder')) return look(CloudLightning, 'Hujan petir', 'from-slate-500 to-violet-700', 'bg-violet-400')
  if (s.includes('snow') || s.includes('sleet')) return look(CloudSnow, 'Salju', 'from-sky-200 to-sky-400', 'bg-sky-200')
  if (s.includes('rain')) {
    if (s.startsWith('light')) return look(CloudDrizzle, 'Hujan ringan', 'from-sky-400 to-blue-500', 'bg-sky-300')
    if (s.startsWith('heavy')) return look(CloudRainWind, 'Hujan lebat', 'from-blue-600 to-slate-700', 'bg-blue-400')
    return look(CloudRain, 'Hujan', 'from-sky-500 to-blue-700', 'bg-blue-300')
  }
  if (s === 'fog') return look(CloudFog, 'Berkabut', 'from-slate-300 to-slate-500', 'bg-slate-300')
  if (s === 'cloudy') return look(Cloud, 'Berawan', 'from-slate-400 to-slate-500', 'bg-slate-300')
  if (s === 'fair' || s === 'partlycloudy') {
    const label = s === 'fair' ? 'Cerah berawan' : 'Berawan sebagian'
    return night ? look(CloudMoon, label, 'from-indigo-400 to-slate-600', 'bg-indigo-300') : look(CloudSun, label, 'from-amber-300 to-sky-500', 'bg-amber-200')
  }
  return night ? look(Moon, 'Cerah', 'from-indigo-400 to-violet-600', 'bg-indigo-400') : look(Sun, 'Cerah', 'from-yellow-300 to-amber-500', 'bg-yellow-300', true)
}

/** The weather where this device is (asked once, to about 11 km); no permission or no https: the office's. */
export function useWeather() {
  // undefined while the browser asks
  const [at, setAt] = useState<{ lat: number; lon: number } | null | undefined>(() => (typeof navigator !== 'undefined' && navigator.geolocation && window.isSecureContext ? undefined : null))
  useEffect(() => {
    if (at !== undefined) return
    const round = (n: number) => Math.round(n * 10) / 10
    navigator.geolocation.getCurrentPosition((p) => setAt({ lat: round(p.coords.latitude), lon: round(p.coords.longitude) }), () => setAt(null), { maximumAge: 3_600_000, timeout: 10_000 })
  }, [at])
  const q = useQuery({
    queryKey: ['weather', at],
    queryFn: async () => (await api.get<{ data: Weather | null }>('/api/weather', { params: at ?? undefined })).data.data,
    enabled: at !== undefined, staleTime: 30 * 60_000, refetchInterval: 30 * 60_000, retry: false,
  })
  return q.data?.symbol ? q.data : null
}

/** The time, again at each whole second. */
export function useNow() {
  const [now, setNow] = useState(() => new Date())
  useEffect(() => {
    let timer = 0
    const next = () => { timer = window.setTimeout(() => { setNow(new Date()); next() }, 1000 - (Date.now() % 1000)) }
    next()
    return () => window.clearTimeout(timer)
  }, [])
  return now
}
