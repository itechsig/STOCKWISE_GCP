import { useEffect, useRef } from 'react'

// a short trail: few bubbles, each lives under a second
const MAX_BUBBLES = 14
const MAX_COLORFUL = 24
const SPAWN_EVERY_PX = 14
const POP_FRAMES = 16

type Bubble = { x: number; y: number; r: number; vx: number; vy: number; life: number; wobble: number; hue?: number }
type Pop = { x: number; y: number; r: number; t: number; drops: { a: number; d: number }[] }

/** a soap bubble: clear inside, a light rim, a white gleam at its top left */
function drawBubble(ctx: CanvasRenderingContext2D, b: Bubble) {
  const a = Math.min(1, b.life * 1.6)
  // its own colour on the login page, the launcher's blue otherwise
  const tint = (rgb: string, alpha: number) => b.hue === undefined ? `rgb(${rgb} / ${(alpha * a).toFixed(3)})` : `hsl(${b.hue} 90% 62% / ${(Math.min(1, alpha * 1.4) * a).toFixed(3)})`
  const g = ctx.createRadialGradient(b.x, b.y, b.r * 0.2, b.x, b.y, b.r)
  g.addColorStop(0, 'rgb(255 255 255 / 0)')
  g.addColorStop(0.7, tint('147 197 253', 0.12))
  g.addColorStop(1, tint('99 102 241', 0.4))
  ctx.fillStyle = g
  ctx.beginPath()
  ctx.arc(b.x, b.y, b.r, 0, Math.PI * 2)
  ctx.fill()
  ctx.strokeStyle = tint('129 140 248', 0.55)
  ctx.lineWidth = 1
  ctx.stroke()
  ctx.fillStyle = `rgb(255 255 255 / ${(0.85 * a).toFixed(3)})`
  ctx.beginPath()
  ctx.ellipse(b.x - b.r * 0.38, b.y - b.r * 0.4, b.r * 0.22, b.r * 0.13, -Math.PI / 4, 0, Math.PI * 2)
  ctx.fill()
}

/** a burst: the rim flies apart as a fading ring with a few droplets */
function drawPop(ctx: CanvasRenderingContext2D, p: Pop) {
  const f = p.t / POP_FRAMES
  const a = 1 - f
  ctx.strokeStyle = `rgb(129 140 248 / ${(0.6 * a).toFixed(3)})`
  ctx.lineWidth = 1.2 * a + 0.3
  ctx.setLineDash([3, 4])
  ctx.beginPath()
  ctx.arc(p.x, p.y, p.r * (1 + f * 0.9), 0, Math.PI * 2)
  ctx.stroke()
  ctx.setLineDash([])
  ctx.fillStyle = `rgb(99 102 241 / ${(0.7 * a).toFixed(3)})`
  for (const d of p.drops) {
    const dist = p.r + d.d * f
    ctx.beginPath()
    ctx.arc(p.x + Math.cos(d.a) * dist, p.y + Math.sin(d.a) * dist, 1.4 * a + 0.4, 0, Math.PI * 2)
    ctx.fill()
  }
}

/**
 * The App Launcher's cursor: a soft light and a short trail of bubbles behind the icons; a bubble that
 * touches an icon pops. The icon under the pointer tilts toward it with a shine where the pointer is
 * (vars --rx/--ry/--gx/--gy on its [data-tile]); the backdrop drifts a little against it (--px/--py on
 * the page). Only with a mouse, never with reduced motion.
 * colorful (the login page): more and bigger bubbles, each in the next colour of the rainbow.
 */
export function LauncherCursor({ colorful = false }: { colorful?: boolean }) {
  const root = useRef<HTMLDivElement>(null)
  const canvas = useRef<HTMLCanvasElement>(null)

  useEffect(() => {
    const el = root.current
    const cv = canvas.current
    if (!el || !cv || typeof window.matchMedia !== 'function') return
    if (!window.matchMedia('(pointer: fine)').matches || window.matchMedia('(prefers-reduced-motion: reduce)').matches) return
    const ctx = cv.getContext('2d')
    if (!ctx) return
    const page = el.parentElement

    let dpr = 1
    const resize = () => {
      dpr = Math.min(window.devicePixelRatio || 1, 2)
      cv.width = window.innerWidth * dpr
      cv.height = window.innerHeight * dpr
    }
    resize()

    let tx = window.innerWidth / 2, ty = window.innerHeight / 2
    let x = tx, y = ty, lx = tx, ly = ty, frame = 0, hue = 200
    let tile: HTMLElement | null = null
    const bubbles: Bubble[] = []
    const pops: Pop[] = []

    // the icons' squares, where a bubble pops
    const iconRects = () => Array.from(document.querySelectorAll<HTMLElement>('[data-tile] .sw-tilt > span')).map((n) => n.getBoundingClientRect())
    const touches = (b: Bubble, r: DOMRect) => {
      const cx = Math.max(r.left, Math.min(b.x, r.right))
      const cy = Math.max(r.top, Math.min(b.y, r.bottom))
      return (b.x - cx) ** 2 + (b.y - cy) ** 2 < b.r * b.r
    }

    const tick = () => {
      // the light eases toward the pointer, so it trails it
      x += (tx - x) * 0.12
      y += (ty - y) * 0.12
      el.style.setProperty('--mx', `${x}px`)
      el.style.setProperty('--my', `${y}px`)
      page?.style.setProperty('--px', (x / window.innerWidth - 0.5).toFixed(3))
      page?.style.setProperty('--py', (y / window.innerHeight - 0.5).toFixed(3))

      const rects = bubbles.length ? iconRects() : []
      ctx.setTransform(dpr, 0, 0, dpr, 0, 0)
      ctx.clearRect(0, 0, window.innerWidth, window.innerHeight)
      for (let i = bubbles.length - 1; i >= 0; i--) {
        const b = bubbles[i]
        b.wobble += 0.15
        b.x += b.vx + Math.sin(b.wobble) * 0.25
        b.y += b.vy
        b.vy -= 0.012 // they float up a little
        b.r += 0.05
        b.life -= 0.028
        const hit = rects.some((r) => touches(b, r))
        if (hit || b.life <= 0) {
          bubbles.splice(i, 1)
          if (hit) pops.push({ x: b.x, y: b.y, r: b.r, t: 0, drops: Array.from({ length: 6 }, (_, k) => ({ a: (k / 6) * Math.PI * 2 + Math.random() * 0.5, d: 6 + Math.random() * 8 })) })
          continue
        }
        drawBubble(ctx, b)
      }
      for (let i = pops.length - 1; i >= 0; i--) {
        const p = pops[i]
        p.t += 1
        if (p.t > POP_FRAMES) { pops.splice(i, 1); continue }
        drawPop(ctx, p)
      }

      frame = Math.abs(tx - x) + Math.abs(ty - y) > 0.4 || bubbles.length || pops.length ? requestAnimationFrame(tick) : 0
    }
    const run = () => { if (!frame) frame = requestAnimationFrame(tick) }

    const setTile = (next: HTMLElement | null) => {
      if (next === tile) return
      if (tile) {
        delete tile.dataset.hot
        for (const v of ['--rx', '--ry', '--gx', '--gy']) tile.style.removeProperty(v)
      }
      tile = next
      if (tile) tile.dataset.hot = '1'
    }

    const move = (e: PointerEvent) => {
      if (e.pointerType !== 'mouse') return
      tx = e.clientX
      ty = e.clientY
      el.dataset.on = '1'

      // the app under the pointer leans toward it
      const t = e.target instanceof Element ? e.target.closest<HTMLElement>('[data-tile]') : null
      setTile(t)
      if (t) {
        const r = t.getBoundingClientRect()
        const px = Math.max(0, Math.min(1, (tx - r.left) / r.width))
        const py = Math.max(0, Math.min(1, (ty - r.top) / r.height))
        t.style.setProperty('--rx', `${((0.5 - py) * 18).toFixed(2)}deg`)
        t.style.setProperty('--ry', `${((px - 0.5) * 20).toFixed(2)}deg`)
        t.style.setProperty('--gx', `${(px * 100).toFixed(1)}%`)
        t.style.setProperty('--gy', `${(py * 100).toFixed(1)}%`)
      }

      // a new bubble every few pixels, not while on an app (it would pop at once)
      const dist = Math.hypot(tx - lx, ty - ly)
      if (dist > SPAWN_EVERY_PX) {
        lx = tx
        ly = ty
        if (!t) {
          hue = (hue + 24) % 360
          bubbles.push({
            x: tx + (Math.random() - 0.5) * 6, y: ty + (Math.random() - 0.5) * 6,
            r: colorful ? 6 + Math.random() * 12 : 4 + Math.random() * 7, vx: (Math.random() - 0.5) * 0.6, vy: -0.2 - Math.random() * 0.4,
            life: 1, wobble: Math.random() * Math.PI * 2, hue: colorful ? hue : undefined,
          })
          if (bubbles.length > (colorful ? MAX_COLORFUL : MAX_BUBBLES)) bubbles.shift()
        }
      }
      run()
    }
    const leave = () => { delete el.dataset.on; setTile(null); run() }

    window.addEventListener('pointermove', move, { passive: true })
    window.addEventListener('resize', resize)
    document.documentElement.addEventListener('pointerleave', leave)
    return () => {
      window.removeEventListener('pointermove', move)
      window.removeEventListener('resize', resize)
      document.documentElement.removeEventListener('pointerleave', leave)
      cancelAnimationFrame(frame)
      setTile(null)
    }
  }, [colorful])

  return (
    <div ref={root} aria-hidden className="sw-cursor">
      <div className="sw-cursor-spot" />
      <canvas ref={canvas} className="sw-cursor-trail" />
    </div>
  )
}
