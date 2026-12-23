import path from 'node:path'
import { fileURLToPath } from 'node:url'

/**
 * Where the e2e run lives. Its own backend (port 8002) on its own database, never the live
 * server on :8001 nor the live database `stockwise`: every run wipes and reseeds the database.
 */
export const BACKEND_DIR = path.resolve(path.dirname(fileURLToPath(import.meta.url)), '../../backend')

export const API_PORT = Number(process.env.E2E_API_PORT ?? 8002)
export const WEB_PORT = Number(process.env.E2E_WEB_PORT ?? 5174)
export const API_URL = `http://127.0.0.1:${API_PORT}`
export const WEB_URL = process.env.E2E_BASE_URL ?? `http://127.0.0.1:${WEB_PORT}`

/** stockwise_test by default: already disposable (the backend tests wipe it too). Create stockwise_e2e to keep them apart. */
export const DB_NAME = process.env.E2E_DB_DATABASE ?? 'stockwise_test'

/** Only these database names may be wiped. */
export function assertDisposableDatabase(name: string) {
  if (!/_(test|e2e)$/.test(name)) {
    throw new Error(`E2E refuses database "${name}": its name must end in _test or _e2e (the live one is "stockwise").`)
  }
}

/** The environment of every backend process of the run: artisan and the e2e server. */
export function backendEnv(): Record<string, string> {
  assertDisposableDatabase(DB_NAME)
  return {
    DB_DATABASE: DB_NAME,
    APP_URL: API_URL,
    // the live server keeps its cache in files under storage/: the e2e server keeps its own in its database
    CACHE_STORE: 'database',
    // its own log file, beside the live laravel.log
    LOG_CHANNEL: 'single',
    LOG_SINGLE_PATH: path.join(BACKEND_DIR, 'storage/logs/e2e.log'),
    MAIL_MAILER: 'log',
    QUEUE_CONNECTION: 'sync',
    // integration.spec.ts plays the other system on this machine's own network address
    INTEGRATION_INTERNAL_NETWORKS: '127.0.0.0/8,10.0.0.0/8,172.16.0.0/12,192.168.0.0/16',
  }
}

export const PASSWORD = 'Password@26'

/** Seeded accounts (backend/database/seeders/UserSeeder.php and E2eSeeder.php). */
export const USERS = {
  superadmin: 'superadmin',
  gudang: 'admingudang',
  purchasing: 'purchasing',
  direktur: 'bos',
  karyawan: 'kariawan',
  keuangan: 'e2e.keuangan',
} as const

export type E2eUser = keyof typeof USERS
