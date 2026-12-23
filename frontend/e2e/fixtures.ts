import { test as base, expect, type APIRequestContext, type Page } from '@playwright/test'
import { API_URL, PASSWORD, USERS, type E2eUser } from './env.ts'

const tokens = new Map<E2eUser, string>()

/** A token for a seeded account, asked once per run (login is rate limited). */
export async function tokenFor(request: APIRequestContext, who: E2eUser): Promise<string> {
  const cached = tokens.get(who)
  if (cached) return cached
  const res = await request.post(`${API_URL}/api/login`, {
    data: { username: USERS[who], password: PASSWORD },
    headers: { Accept: 'application/json' },
  })
  expect(res.ok(), `login ${USERS[who]}: HTTP ${res.status()}`).toBeTruthy()
  const token = (await res.json()).token as string
  tokens.set(who, token)
  return token
}

/** Signs the page in as a seeded account without the login form (the SPA keeps its token in localStorage). */
export async function signIn(page: Page, who: E2eUser) {
  const token = await tokenFor(page.request, who)
  await page.addInitScript((t) => window.localStorage.setItem('stockwise_token', t), token)
}

/** The API as a seeded account, for setting up data quicker than through the screens. */
export async function apiAs(request: APIRequestContext, who: E2eUser) {
  const headers = { Authorization: `Bearer ${await tokenFor(request, who)}`, Accept: 'application/json' }
  return {
    get: (url: string) => request.get(`${API_URL}/api${url}`, { headers }),
    post: (url: string, data?: unknown) => request.post(`${API_URL}/api${url}`, { headers, data }),
    put: (url: string, data?: unknown) => request.put(`${API_URL}/api${url}`, { headers, data }),
  }
}

export const test = base
export { expect }
