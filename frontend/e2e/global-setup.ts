import { execFileSync } from 'node:child_process'
import fs from 'node:fs'
import path from 'node:path'
import { API_URL, BACKEND_DIR, DB_NAME, PASSWORD, USERS, assertDisposableDatabase, backendEnv } from './env.ts'

/**
 * Before every run: prove the backend talks to the e2e database, wipe and reseed it
 * (E2eSeeder), then prove the e2e server on API_URL reads that same database.
 * E2E_SKIP_RESET=1 keeps the data of the last run (quicker while writing a test).
 */
export default async function globalSetup() {
  assertDisposableDatabase(DB_NAME)

  // a cached config ignores the environment, so artisan would reach the live database
  if (fs.existsSync(path.join(BACKEND_DIR, 'bootstrap/cache/config.php'))) {
    throw new Error('backend/bootstrap/cache/config.php exists (php artisan config:cache): E2E cannot choose its database. Run php artisan config:clear first.')
  }

  const env = { ...process.env, ...backendEnv() }
  const artisan = (...args: string[]) =>
    execFileSync('php', ['artisan', ...args], { cwd: BACKEND_DIR, env, encoding: 'utf8', stdio: ['ignore', 'pipe', 'pipe'] })

  const seen = artisan('tinker', '--execute=echo "DB=".DB::connection()->getDatabaseName();').match(/DB=(\S+)/)?.[1]
  if (seen !== DB_NAME) throw new Error(`artisan reached database "${seen}", expected "${DB_NAME}". Nothing was wiped.`)

  if (!process.env.E2E_SKIP_RESET) {
    const started = Date.now()
    artisan('migrate:fresh', '--seed', '--seeder=E2eSeeder', '--force')
    console.log(`[e2e] ${DB_NAME} wiped and seeded in ${((Date.now() - started) / 1000).toFixed(1)}s`)
  }

  // the marker account exists only in the e2e data: a server on the live database refuses it
  const res = await fetch(`${API_URL}/api/login`, {
    method: 'POST',
    headers: { Accept: 'application/json', 'Content-Type': 'application/json' },
    body: JSON.stringify({ username: USERS.keuangan, password: PASSWORD }),
  })
  if (!res.ok) throw new Error(`The e2e server on ${API_URL} does not know ${USERS.keuangan} (HTTP ${res.status}): it is not on ${DB_NAME}.`)
}
