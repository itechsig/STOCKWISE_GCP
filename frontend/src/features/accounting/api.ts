import { money } from '@/lib/money'
import { keepPreviousData, useMutation, useQuery, useQueryClient } from '@tanstack/react-query'
import { api } from '@/lib/api'
import type { Paginated } from '@/types/inventory'

/** Accounting step 1 (docs/accounting-flow.html): chart of accounts, automatic accounts, stock valuation, journals, reports. */

export type AccountType = 'ASSET' | 'LIABILITY' | 'EQUITY' | 'INCOME' | 'COGS' | 'EXPENSE'

export const ACCOUNT_TYPES: Record<AccountType, string> = {
  ASSET: 'Asset', LIABILITY: 'Liability', EQUITY: 'Equity', INCOME: 'Income', COGS: 'Cost of sales', EXPENSE: 'Expense',
}

export interface Account {
  id: number; code: string; name: string; type: AccountType; parent_id: number | null
  is_header: boolean; is_active: boolean; description: string | null; lines?: number
}

export type AccountBody = Omit<Account, 'id' | 'lines'>

export interface AccountingStatus {
  ready: boolean; started_at?: string | null; accounts?: number; missing_roles?: string[]
  items_valued?: number; items_without_cost?: number; inventory_value?: number; journals?: number
}

export interface RoleSetting { role: string; label: string; hint: string; account_id: number | null }

export interface CategorySetting {
  id: number; parent_id: number | null; name: string; level: number; path: string | null; is_active: boolean
  inventory_account_id: number | null; expense_account_id: number | null; cogs_account_id: number | null
}

export interface Settings { roles: RoleSetting[]; categories: CategorySetting[] }

export type CostSource = 'PO' | 'PI' | 'ARSIP' | 'MANUAL' | 'NONE'

export const COST_SOURCES: Record<CostSource, string> = { PO: 'Last PO price', PI: 'Purchase Information', ARSIP: 'Old data archive', MANUAL: 'Typed / pasted', NONE: 'No price' }

export interface OpeningRow { item_id: number; code: string | null; description: string | null; unit: string | null; qty: number; cost: number; source: CostSource; value: number }

export interface OpeningPreview { started_at: string | null; sources: string[]; items: number; by_source: Partial<Record<CostSource, number>>; total: number; rows: OpeningRow[] }

export interface ValuedItem {
  item_id: number; code: string; description: string; unit: string | null; category: string | null
  qty: number; avg_cost: number; value: number; opening_source: CostSource | null; updated_at: string | null
}

export type JournalSource = 'STOCK' | 'OPENING' | 'REVALUE' | 'MANUAL' | 'REVERSAL'

export const JOURNAL_SOURCES: Record<JournalSource, { label: string; variant: 'default' | 'success' | 'warning' | 'neutral' | 'danger' }> = {
  STOCK: { label: 'Stock movement', variant: 'default' },
  OPENING: { label: 'Opening', variant: 'success' },
  REVALUE: { label: 'Revaluation', variant: 'warning' },
  MANUAL: { label: 'General journal', variant: 'neutral' },
  REVERSAL: { label: 'Reversal', variant: 'danger' },
}

export interface Journal {
  id: number; number: string; date: string; source: JournalSource; description: string | null; total: number
  reference: { label: string; to: string | null } | null; reversal_of_id: number | null; reversed_by_id: number | null
  created_by: string | null; created_at: string | null
}

export interface JournalLine { id: number; account_id: number; account: string | null; debit: number; credit: number; item: string | null; dimension: string | null; memo: string | null }

export interface JournalDetail extends Journal { reversal_of: string | null; reversed_by: string | null; lines: JournalLine[]; can_reverse: boolean }

export interface JournalBody { date: string; description: string; lines: { account_id: number; debit: number; credit: number; memo: string | null }[] }

export interface TrialRow { account_id: number; code: string; name: string; type: AccountType; is_header: boolean; parent_id: number | null; opening: number; debit: number; credit: number; closing: number }

export interface TrialBalance { from: string; to: string; rows: TrialRow[]; debit: number; credit: number }

export interface LedgerLine { journal_id: number; number: string; date: string; source: JournalSource; description: string | null; item: string | null; dimension: string | null; memo: string | null; debit: number; credit: number; balance: number }

export interface Ledger { account: Account; from: string; to: string; opening: number; closing: number; lines: LedgerLine[] }

const KEY = ['accounting']

export function useAccountingStatus() {
  return useQuery({ queryKey: [...KEY, 'status'], queryFn: async () => (await api.get<{ data: AccountingStatus }>('/api/accounting/status')).data.data })
}

export function useAccounts() {
  return useQuery({ queryKey: [...KEY, 'accounts'], staleTime: 60_000, queryFn: async () => (await api.get<{ data: Account[] }>('/api/accounting/accounts')).data.data })
}

function useInvalidate() {
  const qc = useQueryClient()
  return () => void qc.invalidateQueries({ queryKey: KEY })
}

export function useSaveAccount() {
  const done = useInvalidate()
  return useMutation({
    mutationFn: async ({ id, body }: { id?: number; body: AccountBody }) =>
      (id ? await api.put<{ data: Account }>(`/api/accounting/accounts/${id}`, body) : await api.post<{ data: Account }>('/api/accounting/accounts', body)).data.data,
    meta: { successMessage: 'Account saved.' },
    onSuccess: done,
  })
}

export function useDeleteAccount() {
  const done = useInvalidate()
  return useMutation({
    mutationFn: async (id: number) => (await api.delete(`/api/accounting/accounts/${id}`)).data,
    meta: { successMessage: 'Account deleted.' },
    onSuccess: done,
  })
}

export function useSettings() {
  return useQuery({ queryKey: [...KEY, 'settings'], queryFn: async () => (await api.get<{ data: Settings }>('/api/accounting/settings')).data.data })
}

export function useSaveSettings() {
  const done = useInvalidate()
  return useMutation({
    mutationFn: async (body: { roles?: Record<string, number | null>; categories?: { category_id: number; inventory_account_id: number | null; expense_account_id: number | null; cogs_account_id: number | null }[] }) =>
      (await api.put<{ data: Settings }>('/api/accounting/settings', body)).data.data,
    meta: { successMessage: 'Automatic accounts saved.' },
    onSuccess: done,
  })
}

export function useOpeningPreview(sources: string[], enabled: boolean) {
  return useQuery({
    queryKey: [...KEY, 'preview', sources],
    enabled,
    placeholderData: keepPreviousData,
    queryFn: async () => (await api.get<{ data: OpeningPreview }>('/api/accounting/valuation/preview', { params: { sources } })).data.data,
  })
}

export function useStartValuation() {
  const done = useInvalidate()
  return useMutation({
    mutationFn: async (body: { date: string; sources: string[]; overrides: Record<number, number> }) =>
      (await api.post<{ data: { started_at: string; journal_number: string | null } }>('/api/accounting/valuation/start', body)).data.data,
    meta: { successMessage: 'Valuation started.' },
    onSuccess: done,
  })
}

export function useValuedItems(params: { search?: string; without_cost?: number; page?: number }) {
  return useQuery({
    queryKey: [...KEY, 'inventory', params],
    placeholderData: keepPreviousData,
    queryFn: async () => (await api.get<Paginated<ValuedItem> & { meta: { value: number } }>('/api/accounting/inventory', { params })).data,
  })
}

export function useRevalue() {
  const done = useInvalidate()
  return useMutation({
    mutationFn: async ({ item, cost, reason }: { item: number; cost: number; reason: string }) =>
      (await api.post<{ data: { journal_number: string | null } }>(`/api/accounting/inventory/${item}/revalue`, { cost, reason })).data.data,
    meta: { successMessage: 'Average cost changed.' },
    onSuccess: done,
  })
}

export function useRevalueBulk() {
  const done = useInvalidate()
  return useMutation({
    mutationFn: async (body: { reason: string; rows: { code: string; cost: number }[] }) =>
      (await api.post<{ data: { changed: number; unknown: string[]; journal_number: string | null } }>('/api/accounting/inventory/revalue-bulk', body)).data.data,
    meta: { successMessage: false },
    onSuccess: done,
  })
}

/**
 * Rows pasted from Excel: the first cell is the item code, the LAST column the price (an empty last column is no
 * price, so a quantity is never read as one). Cells are split by tab (Excel) or semicolon, else by spaces when there
 * are only two. A header row reads as no price. 1.234.567,89 / 1,234,567.89 / 1234567 are read.
 */
export function parsePastedCosts(text: string): { code: string; cost: number | null; raw: string }[] {
  return text.split(/\r?\n/).filter((line) => line.trim() !== '').map((line) => {
    const cells = (line.includes('\t') ? line.split('\t') : line.includes(';') ? line.split(';') : line.trim().split(/\s+/)).map((c) => c.trim())
    const code = cells[0] ?? ''
    return { code, cost: cells.length > 1 ? parseAmount(cells[cells.length - 1]) : null, raw: line.trim() }
  }).filter((r) => r.code !== '')
}

export function parseAmount(v: string): number | null {
  let s = v.replace(/rp\.?/i, '').replace(/\s/g, '')
  if (!/\d/.test(s) || /[^0-9.,-]/.test(s)) return null
  const lastDot = s.lastIndexOf('.'); const lastComma = s.lastIndexOf(',')
  if (lastDot >= 0 && lastComma >= 0) s = lastComma > lastDot ? s.replace(/\./g, '').replace(',', '.') : s.replace(/,/g, '')
  else if (lastComma >= 0) s = /^-?\d{1,3}(,\d{3})+$/.test(s) ? s.replace(/,/g, '') : s.replace(',', '.')
  else if (lastDot >= 0 && /^-?\d{1,3}(\.\d{3})+$/.test(s)) s = s.replace(/\./g, '')
  const n = Number(s)
  return Number.isFinite(n) && n >= 0 ? n : null
}

/** Copies rows to the clipboard as tab-separated text, ready to paste into Excel. */
export async function copyTable(header: string[], rows: (string | number | null)[][]): Promise<boolean> {
  const text = [header, ...rows].map((r) => r.map((c) => String(c ?? '').replace(/[\t\n]/g, ' ')).join('\t')).join('\n')
  try { await navigator.clipboard.writeText(text); return true } catch { return false }
}

export interface JournalFilters { search?: string; source?: string; account_id?: string; from?: string; to?: string; page?: number }

export function useJournals(params: JournalFilters) {
  return useQuery({
    queryKey: [...KEY, 'journals', params],
    placeholderData: keepPreviousData,
    queryFn: async () => (await api.get<Paginated<Journal>>('/api/accounting/journals', { params })).data,
  })
}

export function useJournal(id: number | null) {
  return useQuery({ queryKey: [...KEY, 'journal', id], enabled: !!id, queryFn: async () => (await api.get<{ data: JournalDetail }>(`/api/accounting/journals/${id}`)).data.data })
}

export function useCreateJournal() {
  const done = useInvalidate()
  return useMutation({
    mutationFn: async (body: JournalBody) => (await api.post<{ data: JournalDetail }>('/api/accounting/journals', body)).data.data,
    meta: { successMessage: 'Journal posted.' },
    onSuccess: done,
  })
}

export function useReverseJournal() {
  const done = useInvalidate()
  return useMutation({
    mutationFn: async ({ id, reason }: { id: number; reason: string }) => (await api.post<{ data: JournalDetail }>(`/api/accounting/journals/${id}/reverse`, { reason })).data.data,
    meta: { successMessage: 'Journal reversed.' },
    onSuccess: done,
  })
}

export function useTrialBalance(from: string, to: string) {
  return useQuery({
    queryKey: [...KEY, 'trial', from, to],
    placeholderData: keepPreviousData,
    queryFn: async () => (await api.get<{ data: TrialBalance }>('/api/accounting/trial-balance', { params: { from, to } })).data.data,
  })
}

export function useLedger(accountId: number | null, from: string, to: string) {
  return useQuery({
    queryKey: [...KEY, 'ledger', accountId, from, to],
    enabled: !!accountId,
    queryFn: async () => (await api.get<{ data: Ledger }>('/api/accounting/ledger', { params: { account_id: accountId, from, to } })).data.data,
  })
}

/** 1.234.567,00: no symbol; a dash for zero when asked */
export const fmtMoney = (n: number | null | undefined, dashZero = false) =>
  n == null || (dashZero && Math.abs(n) < 0.005) ? '–' : money(n)

export const fmtQty = (n: number | null | undefined) => (n == null ? '–' : n.toLocaleString('id-ID', { maximumFractionDigits: 2 }))

/** today as YYYY-MM-DD in local time */
export const today = () => { const d = new Date(); return `${d.getFullYear()}-${String(d.getMonth() + 1).padStart(2, '0')}-${String(d.getDate()).padStart(2, '0')}` }

export const monthStart = () => today().slice(0, 8) + '01'

/** "1310 Persediaan barang" options of the accounts a line may use (not headers, active) */
export const postableOptions = (accounts: Account[] | undefined) =>
  (accounts ?? []).filter((a) => !a.is_header && a.is_active).map((a) => ({ value: String(a.id), label: `${a.code} ${a.name}` }))
