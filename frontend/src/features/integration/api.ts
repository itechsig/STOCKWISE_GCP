import { keepPreviousData, useMutation, useQuery, useQueryClient } from '@tanstack/react-query'
import { api } from '@/lib/api'

/** API & Integration Management (docs/api-integration-plan.md). A stored secret never comes back from the server. */

export type Status = 'DRAFT' | 'ACTIVE' | 'INACTIVE'
export type Method = 'GET' | 'POST' | 'PUT' | 'PATCH' | 'DELETE'
export type AuthType = 'NONE' | 'API_KEY' | 'BEARER' | 'BASIC' | 'OAUTH2' | 'CUSTOM'
export type Json = unknown

export const METHODS: Method[] = ['GET', 'POST', 'PUT', 'PATCH', 'DELETE']
export const AUTH_TYPES: Record<AuthType, string> = {
  NONE: 'No authentication', API_KEY: 'API key', BEARER: 'Bearer token', BASIC: 'Basic (username & password)', OAUTH2: 'OAuth 2.0 (client credentials)', CUSTOM: 'Custom headers',
}

export interface IntegrationHead {
  id: number; uuid: string; name: string; system_name: string | null; description: string | null; connector: string; base_url: string | null; status: Status
  settings: { timeout?: number | null; verify_ssl?: boolean | null; rate_limit?: number | null }
  last_test_status: 'OK' | 'FAILED' | null; last_test_message: string | null; last_test_at: string | null; created_at: string
}
export interface IntegrationRow extends IntegrationHead { active_keys: number; scopes_count: number; endpoints_count: number; webhooks_count: number; syncs_count: number; last_activity_at: string | null }

export interface ApiKeyRow { id: number; name: string; prefix: string; state: 'ACTIVE' | 'EXPIRED' | 'REVOKED'; rotated: boolean; expires_at: string | null; last_used_at: string | null; last_used_ip: string | null; created_at: string }
export interface IpRule { cidr: string; action: 'ALLOW' | 'DENY'; note: string | null }

export interface EndpointOptions {
  timeout?: number; retries?: number; records_path?: string; id_path?: string; required_fields?: string[]; since_param?: string; send_as?: 'RECORD' | 'BATCH'; batch_path?: string
  pagination?: { type?: 'NONE' | 'PAGE' | 'OFFSET' | 'CURSOR'; param?: string; size_param?: string; next_path?: string }
}
export interface EndpointBody { name: string; method: Method; path: string; headers: Record<string, string> | null; query: Record<string, string> | null; body: Json | null; options: EndpointOptions | null }
export interface Endpoint extends EndpointBody { id: number }

export interface Transform { fn: string; [arg: string]: unknown }
export interface FieldMap {
  source_path: string | null; target_field: string; data_type: string; transforms: Transform[] | null; static_value: string | null; default_value: string | null
  is_required: boolean; condition: { path: string; op: string; value?: string | null } | null
}
export interface MappingBody { name: string; direction: 'IN' | 'OUT'; entity: string; is_active: boolean; fields: FieldMap[] }
export interface Mapping extends MappingBody { id: number }

export interface Integration extends IntegrationHead {
  scopes: string[]; ip_rules: IpRule[]; keys: ApiKeyRow[]; credential: { auth_type: AuthType; hint: Record<string, unknown>; updated_at: string } | null; endpoints: Endpoint[]; mappings: Mapping[]
}

export interface CatalogField { path: string; type: string; required?: boolean; label?: string }
export interface CatalogEntity { key: string; label: string; scope?: string; fields: CatalogField[] }
export interface Catalog {
  scopes: Record<string, string>; scope_groups: { label: string; scopes: string[] }[]; events: { type: string; label: string; scope: string }[]; connectors: Record<string, string>; in_entities: CatalogEntity[]; out_entities: CatalogEntity[]
  types: string[]; functions: { fn: string; label: string; args: string[] }[]; operators: string[]
}

export interface TryResult {
  ok: boolean; status: number | null; error: string | null; duration_ms: number; request_id: string; body: Json; is_json: boolean; records: number | null; records_path_found: boolean
  missing_fields: string[]; sample: Record<string, unknown> | null; paths: string[]
}

export interface Webhook {
  id: number; integration_id: number; integration: string; integration_status: Status; direction: 'IN' | 'OUT'; name: string; events: string[] | null; url: string; mapping_id: number | null; is_active: boolean
  options: { scheme?: string; signature_header?: string; event_id_path?: string; required_fields?: string[]; records_path?: string; conflict_rule?: string; sync_id?: number }
  done: number; waiting: number; failed: number
}
export interface Delivery {
  id: number; status: string; event_id: string; error: string | null; payload: Json; created_at: string
  attempts?: number; response_status?: number | null; type?: string; subject?: string | null; next_attempt_at?: string | null; delivered_at?: string | null
}

export interface SyncRun { id: number; sync_id: number; trigger: 'MANUAL' | 'SCHEDULE' | 'EVENT'; mode: string; status: 'RUNNING' | 'SUCCESS' | 'PARTIAL' | 'FAILED'; page: number; created: number; updated: number; skipped: number; conflicts: number; failed: number; message: string | null; started_at: string; finished_at: string | null }
export interface SyncBody { integration_id: number; name: string; endpoint_id: number; mapping_id: number; mode: 'FULL' | 'INCREMENTAL'; every_minutes: number | null; events: string[] | null; batch_size: number; retry_minutes: number; conflict_rule: string; is_active: boolean }
export interface Sync extends SyncBody { id: number; integration: string; integration_status: Status; endpoint: string; mapping: string; direction: 'IN' | 'OUT'; entity: string; last_run: SyncRun | null; next_run_at: string | null }
export interface SyncError { id: number; kind: 'ERROR' | 'CONFLICT' | 'RESOLVED'; external_id: string | null; message: string; payload: Json }

export interface LogRow {
  id: number; request_id: string; integration_id: number | null; integration: string | null; direction: 'IN' | 'OUT'; kind: string; method: string; endpoint: string | null; path: string; status: number | null; ok: boolean
  duration_ms: number; ip: string | null; request_size: number; response_size: number; retry_count: number; error: string | null; created_at: string
}
export interface LogDetail extends LogRow { request_body: Json; response_body: Json; diagnosis: string | null; can_retry: boolean }

export type Health = 'HEALTHY' | 'WARNING' | 'DOWN' | 'OFF' | 'NO_TRAFFIC'
export interface Dashboard {
  connections: number; active: number; inactive: number; failing: number; requests: number; successful: number; failed: number; avg_ms: number | null; last_sync_at: string | null; unknown_callers: number
  waiting_deliveries: number; running_syncs: number; worker: { needed: boolean; seen_at: string | null; alive: boolean }; trend: { date: string; ok: number; failed: number }[]
  integrations: { id: number; name: string; system_name: string | null; status: Status; requests: number; failed: number; avg_ms: number | null; last_sync_at: string | null; health: Health }[]
}
export interface PublishedEndpoint { endpoint: string; method: Method; path: string; scope: string; group: string; summary: string; is_enabled: boolean; rate_limit: number | null; requests: number; failed: number }

export interface Page<T> { data: T[]; meta: { page: number; last_page: number; total: number; per_page?: number } }

const URL = '/api/integrations'
const KEY = 'integrations'
const get = async <T,>(path: string, params?: object) => (await api.get<{ data: T }>(`${URL}${path}`, { params })).data.data

export const useIntegrationStatus = () => useQuery({ queryKey: [KEY, 'status'], queryFn: () => get<{ ready: boolean }>('/status'), staleTime: 60_000 })
export const useCatalog = () => useQuery({ queryKey: [KEY, 'catalog'], queryFn: () => get<Catalog>('/catalog'), staleTime: 600_000 })
export const useIntegrations = () => useQuery({ queryKey: [KEY, 'list'], queryFn: () => get<IntegrationRow[]>('') })
export const useIntegration = (id: number | null) => useQuery({ queryKey: [KEY, 'one', id], queryFn: () => get<Integration>(`/${id}`), enabled: !!id })
export const useIntegrationDashboard = (days: number) => useQuery({ queryKey: [KEY, 'dashboard', days], queryFn: () => get<Dashboard>('/dashboard', { days }), placeholderData: keepPreviousData, refetchInterval: 60_000 })
export const usePublished = () => useQuery({ queryKey: [KEY, 'published'], queryFn: async () => (await api.get<{ data: PublishedEndpoint[]; meta: { default_rate_limit: number } }>(`${URL}/published`)).data })
export const useWebhooks = (integrationId?: number) => useQuery({ queryKey: [KEY, 'webhooks', integrationId ?? 0], queryFn: () => get<Webhook[]>('/webhooks', { integration_id: integrationId }) })
export const useDeliveries = (id: number, page: number) => useQuery({ queryKey: [KEY, 'deliveries', id, page], queryFn: async () => (await api.get<Page<Delivery>>(`${URL}/webhooks/${id}/deliveries`, { params: { page } })).data, placeholderData: keepPreviousData })
export const useSyncs = (integrationId?: number) => useQuery({
  queryKey: [KEY, 'syncs', integrationId ?? 0], queryFn: () => get<Sync[]>('/syncs', { integration_id: integrationId }),
  refetchInterval: (q) => (q.state.data?.some((s) => s.last_run?.status === 'RUNNING') ? 5000 : false),
})
export const useSyncRuns = (id: number, page: number) => useQuery({ queryKey: [KEY, 'runs', id, page], queryFn: async () => (await api.get<Page<SyncRun>>(`${URL}/syncs/${id}/runs`, { params: { page } })).data, placeholderData: keepPreviousData })
export const useSyncErrors = (runId: number | null) => useQuery({ queryKey: [KEY, 'run-errors', runId], queryFn: () => get<SyncError[]>(`/runs/${runId}/errors`), enabled: !!runId })
export const useLogs = (params: Record<string, unknown>) => useQuery({ queryKey: [KEY, 'logs', params], queryFn: async () => (await api.get<Page<LogRow>>(`${URL}/logs`, { params })).data, placeholderData: keepPreviousData })
export const useLog = (id: number | null) => useQuery({ queryKey: [KEY, 'log', id], queryFn: () => get<LogDetail>(`/logs/${id}`), enabled: !!id })
export const useOpenApi = () => useQuery({ queryKey: [KEY, 'openapi'], queryFn: async () => (await api.get<object>(`${URL}/openapi`)).data, staleTime: 600_000 })

export async function downloadLogs(params: Record<string, unknown>) {
  const res = await api.get(`${URL}/logs/export`, { params, responseType: 'blob' })
  save(res.data as Blob, `api-logs-${new Date().toISOString().slice(0, 10)}.csv`)
}
export async function exportIntegration(i: { id: number; name: string }) {
  const { data } = await api.get(`${URL}/${i.id}/export`)
  save(new Blob([JSON.stringify(data, null, 2)], { type: 'application/json' }), `integration-${i.name.replace(/[^\w-]+/g, '-').toLowerCase()}.json`)
}
function save(blob: Blob, name: string) {
  const a = document.createElement('a')
  a.href = window.URL.createObjectURL(blob)
  a.download = name
  a.click()
  setTimeout(() => window.URL.revokeObjectURL(a.href), 1000)
}

/** One call that changes something: `send({ method, path, body })`; every list of the module is read again after it. */
export interface Change { method?: 'post' | 'put' | 'delete'; path: string; body?: unknown }
export function useChange<T = unknown>(successMessage: string | false = 'Saved.') {
  const qc = useQueryClient()
  return useMutation({
    mutationFn: async ({ method = 'post', path, body }: Change) => (await api.request<T>({ method, url: `${URL}${path}`, data: body })).data,
    onSettled: () => qc.invalidateQueries({ queryKey: [KEY], predicate: (q) => q.queryKey[1] !== 'catalog' && q.queryKey[1] !== 'openapi' }),
    meta: { successMessage },
  })
}

/** The last answer of a request, kept while the app is open: the mapping editor offers its fields. */
export const sampleKey = (integrationId: number) => ['integration-sample', integrationId]
