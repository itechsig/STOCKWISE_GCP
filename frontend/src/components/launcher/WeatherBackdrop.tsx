import { type CSSProperties, useEffect, useRef } from 'react'
import { Cloud } from 'lucide-react'
import type { Scene } from '@/components/launcher/weather'

/** The sky of a scene: its base, the four drifting blobs, and what falls or floats in it. */
interface Sky { base: string; blobs: [string, string, string, string]; opacity: number; clouds?: { n: number; color: string; opacity: number }; fall?: { kind: 'rain' | 'snow'; n: number; color: string }; sun?: boolean; stars?: boolean; fog?: boolean; flash?: boolean }

const DAY: Record<Scene['kind'], Sky> = {
  clear: { base: 'linear-gradient(#7cc4fb, #d3ecff 55%, #fff6d6)', blobs: ['#5bb8f8', '#fde047', '#bae6fd', '#e0f2fe'], opacity: 0.45, sun: true },
  partly: { base: 'linear-gradient(#8ecbf8, #dceefd 60%, #f4f9fe)', blobs: ['#7dc0f5', '#fde68a', '#bfdbfe', '#e0f2fe'], opacity: 0.45, sun: true, clouds: { n: 5, color: '#ffffff', opacity: 0.95 } },
  cloudy: { base: 'linear-gradient(#a3b1c2, #d3dbe5 60%, #e8edf2)', blobs: ['#94a3b8', '#a8b5c5', '#b8c4d2', '#cbd5e1'], opacity: 0.5, clouds: { n: 8, color: '#eef2f6', opacity: 0.95 } },
  fog: { base: 'linear-gradient(#b9c3ce, #dfe5eb 60%, #eef1f4)', blobs: ['#aab6c3', '#c3ccd6', '#cbd5e1', '#e2e8f0'], opacity: 0.6, fog: true },
  rain: { base: 'linear-gradient(#8aa3bf, #b9cbdd 55%, #d5e1ec)', blobs: ['#7f9cbd', '#8b9fb8', '#8fb4d3', '#a9bacd'], opacity: 0.5, clouds: { n: 8, color: '#75889f', opacity: 0.9 }, fall: { kind: 'rain', n: 230, color: '41 78 130' } },
  storm: { base: 'linear-gradient(#141b2d, #323d59)', blobs: ['#1e293b', '#4c3d7a', '#1e3a5f', '#334155'], opacity: 0.6, clouds: { n: 8, color: '#3d4a61', opacity: 0.95 }, fall: { kind: 'rain', n: 320, color: '186 208 235' }, flash: true },
  snow: { base: 'linear-gradient(#a9c6e3, #dbe8f5 60%, #f8fbff)', blobs: ['#93c5fd', '#c7d2fe', '#dbeafe', '#ffffff'], opacity: 0.5, clouds: { n: 5, color: '#f1f5f9', opacity: 0.9 }, fall: { kind: 'snow', n: 150, color: '255 255 255' } },
}
const NIGHT_BLOBS: Sky['blobs'] = ['#1e3a8a', '#4c1d95', '#164e63', '#1e40af']
const night = (sky: Sky): Sky => ({
  ...sky, base: 'linear-gradient(#0b1226, #1c2744)', blobs: NIGHT_BLOBS, opacity: 0.4, sun: false,
  clouds: sky.clouds && { ...sky.clouds, color: '#334155', opacity: 0.75 },
  fall: sky.fall && { ...sky.fall, color: '186 208 235' },
})

/** dark sky: the launcher's words turn light (the page takes the .dark class) */
export const isDarkScene = (s: Scene | null) => !!s && (s.night || s.kind === 'storm')

function skyOf(scene: Scene): Sky {
  const sky = DAY[scene.kind]
  if (!scene.night) return scene.heavy && sky.fall ? { ...sky, fall: { ...sky.fall, n: 340 } } : sky
  return { ...night(sky), stars: scene.kind === 'clear' || scene.kind === 'partly' }
}

interface Splash { x: number; y: number; t: number; r: number }
interface Bead { x: number; y: number; r: number; hold: number; v: number; trail: number }

/**
 * Rain or snow on a canvas behind the icons. Rain splashes where it lands (on an icon, at the bottom) and some of it
 * hangs on the screen as beads that swell and run down. Still for who asked the system for less motion.
 */
function Fall({ kind, n, color }: { kind: 'rain' | 'snow'; n: number; color: string }) {
  const canvas = useRef<HTMLCanvasElement>(null)
  useEffect(() => {
    const cv = canvas.current
    const ctx = typeof window.matchMedia === 'function' ? cv?.getContext('2d') : null
    if (!cv || !ctx) return
    const still = window.matchMedia('(prefers-reduced-motion: reduce)').matches
    // a small screen has less sky
    const share = Math.min(1, Math.max(0.35, window.innerWidth / 1440))
    const drops = Array.from({ length: Math.round(n * share) }, () => ({ x: Math.random(), y: Math.random(), z: 0.4 + Math.random() * 0.6, sway: Math.random() * 6.28 }))
    const bead = (y = Math.random()): Bead => ({ x: Math.random() * window.innerWidth, y: y * window.innerHeight, r: 2 + Math.random() * 3, hold: 1 + Math.random() * 9, v: 0, trail: 0 })
    const beads = kind === 'rain' ? Array.from({ length: Math.round(34 * share) }, () => bead()) : []
    const splashes: Splash[] = []
    let icons: DOMRect[] = []
    let frame = 0, last = 0, looked = -1

    const drawBead = (b: Bead) => {
      if (b.trail > 2) {
        const g = ctx.createLinearGradient(0, b.y - b.trail, 0, b.y)
        g.addColorStop(0, 'rgb(255 255 255 / 0)'); g.addColorStop(1, 'rgb(255 255 255 / .4)')
        ctx.strokeStyle = g; ctx.lineWidth = b.r * 0.9
        ctx.beginPath(); ctx.moveTo(b.x, b.y - b.trail); ctx.lineTo(b.x, b.y); ctx.stroke()
      }
      ctx.fillStyle = 'rgb(255 255 255 / .38)'
      ctx.strokeStyle = `rgb(${color} / .5)`; ctx.lineWidth = 0.9
      ctx.beginPath(); ctx.ellipse(b.x, b.y, b.r, b.r * (b.v ? 1.45 : 1.15), 0, 0, 6.29); ctx.fill(); ctx.stroke()
      ctx.fillStyle = 'rgb(255 255 255 / .95)'
      ctx.beginPath(); ctx.arc(b.x - b.r * 0.32, b.y - b.r * 0.4, b.r * 0.28, 0, 6.29); ctx.fill()
    }
    const drawSplash = (p: Splash) => {
      const f = p.t / 0.38
      ctx.strokeStyle = `rgb(${color} / ${(0.6 * (1 - f)).toFixed(2)})`; ctx.lineWidth = 1.2
      ctx.beginPath(); ctx.ellipse(p.x, p.y, p.r * (0.4 + f), p.r * 0.3 * (0.4 + f), 0, 0, 6.29); ctx.stroke()
      ctx.fillStyle = `rgb(${color} / ${(0.75 * (1 - f)).toFixed(2)})`
      for (const side of [-1, 0.2, 1]) {
        ctx.beginPath(); ctx.arc(p.x + side * p.r * f * 1.3, p.y - Math.sin(f * Math.PI) * p.r * (1.3 - Math.abs(side) * 0.4), 1.4, 0, 6.29); ctx.fill()
      }
    }

    const draw = (dt: number, t: number) => {
      const w = cv.width, h = cv.height
      ctx.clearRect(0, 0, w, h)
      ctx.lineCap = 'round'
      // where the icons are, asked again now and then (the page scrolls, an icon is dragged)
      if (kind === 'rain' && (looked < 0 || t - looked > 500)) { icons = [...document.querySelectorAll('[data-tile] .sw-tilt > span')].map((e) => e.getBoundingClientRect()); looked = t }
      for (const d of drops) {
        const x = d.x * w, y = d.y * h
        if (kind === 'rain') {
          ctx.strokeStyle = `rgb(${color} / ${(0.6 * d.z).toFixed(2)})`
          ctx.lineWidth = 2 * d.z
          ctx.beginPath(); ctx.moveTo(x, y); ctx.lineTo(x + 4 * d.z, y - 30 * d.z); ctx.stroke()
          const step = dt * 900 * d.z
          // only the near drops land on an icon
          const roof = d.z > 0.65 ? icons.find((r) => x > r.left + 6 && x < r.right - 6 && y <= r.top && y + step >= r.top) : undefined
          if ((roof || (y + step >= h - 6 && d.z > 0.6)) && splashes.length < 90) splashes.push({ x, y: roof ? roof.top : h - 4 - Math.random() * 14, t: 0, r: 4 + d.z * 6 })
          d.y += step / h
          d.x -= (step * 0.13) / w
          if (roof) d.y = 1.1
        } else {
          ctx.fillStyle = `rgb(${color} / ${(0.95 * d.z).toFixed(2)})`
          ctx.beginPath(); ctx.arc(x, y, 4 * d.z, 0, 6.29); ctx.fill()
          d.sway += dt
          d.y += (dt * 60 * d.z) / h
          d.x += (Math.sin(d.sway) * dt * 18) / w
        }
        if (d.y > 1.02) { d.y = -0.04; d.x = Math.random() * 1.1 }
        if (d.x < -0.02) d.x += 1.04
      }
      for (let i = splashes.length - 1; i >= 0; i--) {
        splashes[i].t += dt
        if (splashes[i].t >= 0.38) splashes.splice(i, 1)
        else drawSplash(splashes[i])
      }
      for (const b of beads) {
        b.hold -= dt
        if (b.hold > 0) b.r = Math.min(6, b.r + dt * 0.25)
        else { b.v = Math.min(260, b.v + dt * 190); b.y += b.v * dt; b.trail = Math.min(70, b.trail + b.v * dt * 0.7) }
        if (b.y > h + 10) Object.assign(b, bead(Math.random() * 0.8))
        drawBead(b)
      }
    }
    const resize = () => { cv.width = window.innerWidth; cv.height = window.innerHeight; looked = -1; draw(0, 0) }
    const tick = (t: number) => { draw(Math.min(0.05, last ? (t - last) / 1000 : 0), t); last = t; frame = requestAnimationFrame(tick) }
    resize()
    window.addEventListener('resize', resize)
    if (!still) frame = requestAnimationFrame(tick)
    return () => { window.removeEventListener('resize', resize); cancelAnimationFrame(frame) }
  }, [kind, n, color])
  return <canvas ref={canvas} className="absolute inset-0 size-full" />
}

// fixed places, so the clouds do not jump at each render: left %, top %, size (vmax), seconds
const CLOUDS = [[-3, 3, 23, 46], [74, 2, 26, 58], [16, -3, 15, 40], [89, 26, 17, 52], [-7, 36, 18, 62], [58, -4, 14, 44], [79, 58, 15, 66], [5, 66, 14, 54]]
const STARS = Array.from({ length: 46 }, (_, i) => [(i * 37.7) % 100, (i * 23.3) % 72, 1 + (i % 3) * 0.6, (i % 7) * 0.6])

/** The launcher's backdrop follows the weather outside; without weather it keeps its own soft colours. */
export function WeatherBackdrop({ scene }: { scene: Scene | null }) {
  if (!scene) return <div aria-hidden className="sw-aurora"><i /><i /><i /><i /></div>
  const sky = skyOf(scene)
  return (
    <div aria-hidden className="sw-aurora sw-sky" data-scene={scene.kind} data-night={scene.night || undefined}
      style={{ background: sky.base, '--blob': sky.opacity, '--c1': sky.blobs[0], '--c2': sky.blobs[1], '--c3': sky.blobs[2], '--c4': sky.blobs[3] } as CSSProperties}>
      <i /><i /><i /><i />
      {sky.stars && STARS.map(([x, y, r, d]) => <span key={`${x}-${y}`} className="sw-star" style={{ left: `${x}%`, top: `${y}%`, width: r * 1.6, height: r * 1.6, animationDelay: `${d}s` }} />)}
      {sky.stars && <span className="sw-moon" />}
      {sky.sun && <span className="sw-sun" />}
      {sky.clouds && CLOUDS.slice(0, sky.clouds.n).map(([x, y, s, t]) => (
        <Cloud key={x} strokeWidth={0} fill={sky.clouds!.color} className="sw-cloud" style={{ left: `${x}%`, top: `${y}%`, width: `${s}vmax`, height: `${s}vmax`, opacity: sky.clouds!.opacity, animationDuration: `${t}s` }} />
      ))}
      {sky.fog && <><span className="sw-fog" style={{ top: '18%' }} /><span className="sw-fog" style={{ top: '46%', animationDelay: '-9s' }} /><span className="sw-fog" style={{ top: '72%', animationDelay: '-17s' }} /></>}
      {sky.fall && <Fall {...sky.fall} />}
      {sky.flash && <span className="sw-flash" />}
    </div>
  )
}
