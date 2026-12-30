import { useEffect, useState } from 'react'
import { useQuery } from '@tanstack/react-query'
import { Cloud, CloudDrizzle, CloudFog, CloudLightning, CloudMoon, CloudRain, CloudRainWind, CloudSnow, CloudSun, Moon, Sun, type LucideIcon } from 'lucide-react'
import { api } from '@/lib/api'

export interface Weather { symbol: string; temperature: number; /** the device's kecamatan, else the office's town */ place: string | null; /** the station that saw it, or the forecast */ source?: string }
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

export interface Scene { kind: 'clear' | 'partly' | 'cloudy' | 'fog' | 'rain' | 'storm' | 'snow'; heavy: boolean; night: boolean }

/** The sky the launcher shows for MET Norway's symbol. Symbols without _day / _night (rain, cloudy, fog) take the hour. */
export function weatherScene(symbol: string, now = new Date()): Scene {
  const s = symbol.replace(/_.*/, '')
  const h = now.getHours()
  const night = symbol.endsWith('_night') || (!symbol.endsWith('_day') && (h >= 18 || h < 5))
  const kind = s.includes('thunder') ? 'storm' : s.includes('snow') || s.includes('sleet') ? 'snow' : s.includes('rain') ? 'rain'
    : s === 'fog' ? 'fog' : s === 'cloudy' ? 'cloudy' : s === 'fair' || s === 'partlycloudy' ? 'partly' : 'clear'
  return { kind, heavy: s.startsWith('heavy'), night }
}

const LAST = 'stockwise_weather'
const TEN_MINUTES = 10 * 60_000

/** the last weather this browser showed, up to 3 hours old */
function lastWeather(): Weather | null {
  try {
    const { at, weather } = JSON.parse(localStorage.getItem(LAST) ?? '') as { at: number; weather: Weather }
    return Date.now() - at < 18 * TEN_MINUTES && weather.symbol ? weather : null
  } catch { return null }
}

/**
 * The office's weather at once, then the one where this device is (asked once, to about 1 km; only on https and when allowed;
 * a rough guess, such as from the internet address, is not used: it would name the wrong kecamatan).
 * No answer: the last weather stays, and it is asked again each minute.
 */
export function useWeather() {
  const [at, setAt] = useState<{ lat: number; lon: number } | null>(null)
  const [last, setLast] = useState(lastWeather)
  useEffect(() => {
    if (!window.isSecureContext || !navigator.geolocation) return
    let here = true
    const round = (n: number) => Math.round(n * 100) / 100
    navigator.geolocation.getCurrentPosition((p) => { if (here && p.coords.accuracy <= 5000) setAt({ lat: round(p.coords.latitude), lon: round(p.coords.longitude) }) }, () => {}, { enableHighAccuracy: true, maximumAge: 600_000, timeout: 15_000 })
    return () => { here = false }
  }, [])
  const { data, dataUpdatedAt } = useQuery({
    queryKey: ['weather', at],
    queryFn: async () => (await api.get<{ data: Weather | null }>('/api/weather', { params: at ?? undefined })).data.data,
    staleTime: (q) => (q.state.data?.symbol ? TEN_MINUTES : 0), refetchInterval: (q) => (q.state.data?.symbol ? TEN_MINUTES : 60_000), retry: 1,
  })
  useEffect(() => {
    if (!data?.symbol) return
    setLast(data)
    try { localStorage.setItem(LAST, JSON.stringify({ at: dataUpdatedAt, weather: data })) } catch { /* full or blocked: only this page keeps it */ }
  }, [data, dataUpdatedAt])
  return data?.symbol ? data : last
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
