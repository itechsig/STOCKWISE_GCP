import { useEffect, useRef } from 'react'

// the tail runs from blue at the pointer through indigo to violet at its tip
const TAIL = 26
const HEAD = [59, 130, 246]
const MID = [99, 102, 241]
const TIP = [168, 85, 247]

function mix(a: number[], b: number[], t: number) {
  return a.map((v, i) => Math.round(v + (b[i] - v) * t)).join(' ')
}

/** the colour of the tail at f (0 = at the pointer, 1 = its tip) */
function tailColor(f: number) {
  return f < 0.5 ? mix(HEAD, MID, f * 2) : mix(MID, TIP, (f - 0.5) * 2)
}

/**
 * The App Launcher's cursor: a soft light behind the icons and a glowing tail that follows the pointer
 * like a comet, thick and bright at the pointer, thinning and fading toward its tip. The icon under the
 * pointer tilts toward it with a shine where the pointer is (vars --rx/--ry/--gx/--gy on its [data-tile]);
 * the backdrop drifts a little against it (--px/--py on the page). Only with a mouse, never with reduced motion.
 */
export function LauncherCursor() {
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
    let x = tx, y = ty, frame = 0
    let tile: HTMLElement | null = null
    // each point of the tail eases toward the one before it, the first toward the pointer
    const tail = Array.from({ length: TAIL }, () => ({ x: tx, y: ty }))

    const tick = () => {
      // the light eases toward the pointer, so it trails it
      x += (tx - x) * 0.12
      y += (ty - y) * 0.12
      el.style.setProperty('--mx', `${x}px`)
      el.style.setProperty('--my', `${y}px`)
      page?.style.setProperty('--px', (x / window.innerWidth - 0.5).toFixed(3))
      page?.style.setProperty('--py', (y / window.innerHeight - 0.5).toFixed(3))

      let spread = 0
      for (let i = 0; i < TAIL; i++) {
        const lead = i === 0 ? { x: tx, y: ty } : tail[i - 1]
        const p = tail[i]
        const k = i === 0 ? 0.6 : 0.42
        p.x += (lead.x - p.x) * k
        p.y += (lead.y - p.y) * k
        spread += Math.abs(lead.x - p.x) + Math.abs(lead.y - p.y)
      }

      ctx.setTransform(dpr, 0, 0, dpr, 0, 0)
      ctx.clearRect(0, 0, window.innerWidth, window.innerHeight)
      if (el.dataset.on) {
        // one smooth ribbon per layer (a wide faint glow, then a bright core): no beads where pieces meet
        const pts = tail.filter((p, i) => i === 0 || Math.abs(p.x - tail[i - 1].x) + Math.abs(p.y - tail[i - 1].y) > 0.3)
        if (pts.length > 2) {
          const tip = pts[pts.length - 1]
          for (const [width, alpha] of [[20, 0.16], [7, 0.75]] as const) {
            const left: { x: number; y: number }[] = [], right: { x: number; y: number }[] = []
            pts.forEach((p, i) => {
              const a = pts[Math.max(0, i - 1)], b = pts[Math.min(pts.length - 1, i + 1)]
              const len = Math.hypot(a.x - b.x, a.y - b.y) || 1
              const nx = -(a.y - b.y) / len, ny = (a.x - b.x) / len
              const w = (width / 2) * (1 - (i / (pts.length - 1)) * 0.96)
              left.push({ x: p.x + nx * w, y: p.y + ny * w })
              right.push({ x: p.x - nx * w, y: p.y - ny * w })
            })
            const grad = ctx.createLinearGradient(pts[0].x, pts[0].y, tip.x, tip.y)
            grad.addColorStop(0, `rgb(${tailColor(0)} / ${alpha})`)
            grad.addColorStop(0.5, `rgb(${tailColor(0.5)} / ${(alpha * 0.55).toFixed(3)})`)
            grad.addColorStop(1, `rgb(${tailColor(1)} / 0)`)
            ctx.beginPath()
            ctx.moveTo(left[0].x, left[0].y)
            for (const q of left.slice(1)) ctx.lineTo(q.x, q.y)
            for (const q of right.reverse()) ctx.lineTo(q.x, q.y)
            ctx.closePath()
            ctx.fillStyle = grad
            ctx.fill()
          }
        }
        // the head: a small bright glow right on the pointer
        const h = tail[0]
        const g = ctx.createRadialGradient(h.x, h.y, 0, h.x, h.y, 11)
        g.addColorStop(0, 'rgb(255 255 255 / .95)')
        g.addColorStop(0.35, `rgb(${tailColor(0)} / .7)`)
        g.addColorStop(1, `rgb(${tailColor(0)} / 0)`)
        ctx.fillStyle = g
        ctx.beginPath()
        ctx.arc(h.x, h.y, 11, 0, Math.PI * 2)
        ctx.fill()
      }

      frame = Math.abs(tx - x) + Math.abs(ty - y) > 0.4 || spread > 0.5 ? requestAnimationFrame(tick) : 0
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
      if (!el.dataset.on) {
        // coming back in: the tail starts at the pointer, not where it was left
        for (const p of tail) { p.x = tx; p.y = ty }
        el.dataset.on = '1'
      }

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
  }, [])

  return (
    <div ref={root} aria-hidden className="sw-cursor">
      <div className="sw-cursor-spot" />
      <canvas ref={canvas} className="sw-cursor-trail" />
    </div>
  )
}
