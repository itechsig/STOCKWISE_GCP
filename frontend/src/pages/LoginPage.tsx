import { invalidTo } from '@/lib/notify'
import { useState, type FormEvent, type KeyboardEvent } from 'react'
import { Navigate, useLocation, useNavigate } from 'react-router-dom'
import { Loader2 } from 'lucide-react'
import { useAuth } from '@/auth/AuthContext'
import { apiErrorMessage } from '@/lib/api'
import { Button } from '@/components/ui/button'
import { Input } from '@/components/ui/input'
import { PasswordInput } from '@/components/ui/password-input'
import { LauncherCursor } from '@/components/launcher/LauncherCursor'
import logo from '@/assets/logo.png'
import { APPS_HOME } from '@/lib/navigation'

/** Sign in: the logo, two fields, one button; moving colours behind and bubbles after the cursor. */
export function LoginPage() {
  const { user, login } = useAuth()
  const navigate = useNavigate()
  const location = useLocation()
  const from = (location.state as { from?: { pathname: string } } | null)?.from?.pathname ?? APPS_HOME

  const [username, setUsername] = useState('')
  const [password, setPassword] = useState('')
  const [error, setError] = useState<string | null>(null)
  const [submitting, setSubmitting] = useState(false)
  const [capsLock, setCapsLock] = useState(false)

  if (user) return <Navigate to={from} replace />

  async function onSubmit(e: FormEvent) {
    e.preventDefault()
    setError(null)
    if (!username.trim() || !password) {
      invalidTo(setError, 'Fill in your username and password.', username.trim() ? 'password' : 'username')
      return
    }
    setSubmitting(true)
    try {
      await login(username.trim(), password)
      navigate(from, { replace: true })
    } catch (err) {
      setError(apiErrorMessage(err, 'Login failed.'))
    } finally {
      setSubmitting(false)
    }
  }

  const watchCaps = (e: KeyboardEvent<HTMLInputElement>) => setCapsLock(e.getModifierState?.('CapsLock') ?? false)

  return (
    <div className="sw-login relative isolate flex min-h-screen items-center justify-center overflow-hidden px-4 py-10">
      <div aria-hidden className="sw-aurora sw-aurora-vivid"><i /><i /><i /><i /><i /></div>
      <LauncherCursor colorful />

      <main className="sw-rise w-full max-w-[360px] rounded-3xl bg-white/90 p-8 shadow-2xl shadow-slate-900/10 dark:bg-slate-900/85">
        <div className="mb-7 flex flex-col items-center gap-3">
          <img src={logo} alt="" className="sw-float size-14 object-contain" />
          <h1 className="text-xl font-semibold tracking-tight text-slate-900 dark:text-white">STOCKWISE</h1>
        </div>

        <form onSubmit={onSubmit} className="space-y-3" noValidate>
          <Input id="username" aria-label="Username" className="h-12 rounded-xl px-4" autoComplete="username" autoFocus placeholder="Username"
            value={username} onChange={(e) => setUsername(e.target.value)} onKeyUp={watchCaps} required />
          <PasswordInput id="password" aria-label="Password" className="h-12 rounded-xl px-4" autoComplete="current-password" placeholder="Password"
            value={password} onChange={(e) => setPassword(e.target.value)} onKeyUp={watchCaps} required />
          {capsLock && <p className="text-xs font-medium text-amber-600 dark:text-amber-400">Caps Lock is on.</p>}
          {error && <p role="alert" className="text-sm text-destructive">{error}</p>}
          <Button type="submit" className="!mt-5 h-12 w-full rounded-xl text-sm font-semibold" disabled={submitting}>
            {submitting ? <><Loader2 className="size-4 animate-spin" /> Signing in…</> : 'Sign in'}
          </Button>
        </form>
      </main>
    </div>
  )
}
