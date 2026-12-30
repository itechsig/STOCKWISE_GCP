import { useMutation, useQuery, useQueryClient } from '@tanstack/react-query'
import { api } from '@/lib/api'

/** Master Data · Data Pekerja: one person of the company (roster). */
export interface Employee {
  id: number
  name: string
  position: string | null
  education: string | null
  phone_wa: string | null
  phone_office: string | null
  department_id: number | null
  department: string | null
  /** the STOCKWISE account this person logs in with, if any */
  user_id: number | null
  user: { id: number; name: string; username: string } | null
  is_active: boolean
  needs_review: boolean
  source: string | null
}

export type EmployeeFilter = { search?: string; department_id?: string; is_active?: string }

export function useEmployees(params: EmployeeFilter = {}) {
  return useQuery({
    queryKey: ['employees', params],
    queryFn: async () => (await api.get<{ data: Employee[] }>('/api/employees', { params })).data.data,
  })
}

export function useEmployeeDepartments() {
  return useQuery({
    queryKey: ['employees', 'departments'],
    staleTime: 10 * 60_000,
    queryFn: async () => (await api.get<{ data: { id: number; name: string }[] }>('/api/employees/departments')).data.data,
  })
}

/** A new divisi (a name already there, in any case, is given back instead). */
export function useAddDepartment() {
  const qc = useQueryClient()
  return useMutation({
    mutationFn: async (name: string) => (await api.post<{ data: { id: number; name: string } }>('/api/employees/departments', { name })).data.data,
    meta: { successMessage: false },
    onSuccess: () => qc.invalidateQueries({ queryKey: ['employees', 'departments'] }),
  })
}

/** Accounts to link a worker to (only for who may manage the roster). */
export function useEmployeeUsers(enabled: boolean) {
  return useQuery({
    queryKey: ['employees', 'users'],
    enabled,
    staleTime: 10 * 60_000,
    queryFn: async () => (await api.get<{ data: { id: number; name: string; username: string }[] }>('/api/employees/users')).data.data,
  })
}

export type EmployeePayload = Partial<Pick<Employee, 'name' | 'position' | 'education' | 'phone_wa' | 'phone_office' | 'department_id' | 'user_id' | 'is_active'>> & { id?: number }

export function useSaveEmployee() {
  const qc = useQueryClient()
  return useMutation({
    mutationFn: async ({ id, ...body }: EmployeePayload) =>
      id ? (await api.put<{ data: Employee }>(`/api/employees/${id}`, body)).data.data : (await api.post<{ data: Employee }>('/api/employees', body)).data.data,
    meta: { successMessage: false },
    onSuccess: () => qc.invalidateQueries({ queryKey: ['employees'] }),
  })
}

async function download(url: string, name: string, params?: object) {
  const res = await api.get(url, { responseType: 'blob', params })
  const href = URL.createObjectURL(res.data as Blob)
  const a = document.createElement('a')
  a.href = href
  a.download = name
  a.click()
  setTimeout(() => URL.revokeObjectURL(href), 60_000)
}

export const downloadEmployeeTemplate = () => download('/api/employees/template', 'template-data-karyawan.xlsx')
/** The list as Excel, as it is filtered now. */
export const exportEmployees = (params: EmployeeFilter) => download('/api/employees/export', `data-karyawan-${new Date().toLocaleDateString('en-CA')}.xlsx`, params)

/** What an Excel file would do, row by row. */
export interface EmployeeImportPlan {
  sheet: string
  counts: Record<'NEW' | 'UPDATE' | 'SAME' | 'ERROR', number>
  new_departments: string[]
  warnings: string[]
  rows: { row: number; id: number | null; name: string; action: 'NEW' | 'UPDATE' | 'SAME' | 'ERROR'; changes: { field: string; from: string | null; to: string }[]; errors: string[] }[]
}

const send = async <T>(file: File, preview: boolean) => {
  const form = new FormData()
  form.append('file', file)
  if (preview) form.append('preview', '1')
  return (await api.post<{ data: T }>('/api/employees/import', form)).data.data
}

export const usePreviewEmployees = () => useMutation({ mutationFn: (file: File) => send<EmployeeImportPlan>(file, true), meta: { successMessage: false } })

export function useImportEmployees() {
  const qc = useQueryClient()
  return useMutation({
    mutationFn: (file: File) => send<{ created: number; updated: number; same: number }>(file, false),
    meta: { successMessage: false },
    onSuccess: () => qc.invalidateQueries({ queryKey: ['employees'] }),
  })
}
