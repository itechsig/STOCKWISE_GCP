import { useMutation, useQuery, useQueryClient } from '@tanstack/react-query'
import { api } from '@/lib/api'

/** Desain Cetakan: print designs per document type, drawn in mm on a sheet (see backend App\Support\Printing). */
export type DocType = 'DO' | 'PR' | 'PO' | 'RI' | 'SQ' | 'SO' | 'SD' | 'OPNAME' | 'ADJUSTMENT' | 'TRANSFER' | 'RETURN'
  | 'REQ' | 'PRDRAFT' | 'PI' | 'MO' | 'BOM' | 'DSA' | 'IR'
export type Paper = 'A3' | 'A4' | 'A5' | 'CUSTOM'
export type Orientation = 'portrait' | 'landscape'
export type Show = 'all' | 'first' | 'last' | 'notlast'
export type Align = 'left' | 'center' | 'right'
export type Dash = 'solid' | 'dashed' | 'dotted'

interface Base { id: string; x: number; y: number; w: number; h: number; show: Show; visibleIf?: string; name?: string; locked?: boolean }
export interface FontProps { size: number; font: string; color: string }
export interface TextEl extends Base, FontProps {
  type: 'text'; text: string; bold: boolean; italic: boolean; underline: boolean; align: Align | 'justify'
  valign: 'top' | 'middle' | 'bottom'; border: boolean; fill: string | null
  borderWidth?: number; borderColor?: string; nowrap?: boolean; rotate?: number; spacing?: number
}
/** src: 'logo' | 'field:<path>' (e.g. a user's signature) | an uploaded data:image */
export interface ImageEl extends Base { type: 'image'; src: string; fit?: 'contain' | 'stretch'; align?: Align }
export interface LineEl extends Base { type: 'line'; thickness: number; color: string; dash?: Dash }
export interface RectEl extends Base { type: 'rect'; thickness: number; color: string; fill: string | null; radius: number; dash?: Dash }
export interface BarcodeEl extends Base { type: 'barcode'; value: string; kind: 'code128' | 'qr'; showText: boolean; size?: number }
/** a column shows a line field, or a formula (a text with {{ }}); footer: the total row's text */
export interface TableColumn { field: string; expr?: string; header: string; w: number; align: Align; footer?: string }
/** a cell of a row the designer makes: text with {{ }}, spanning `span` columns (the cells it covers are not printed) */
export interface Cell { text: string; span: number; align: Align; bold?: boolean; fill?: string | null }
export interface CellRow { h?: number; bold: boolean; fill: string | null; visibleIf: string; cells: Cell[] }
/** a free table: columns by width, rows made in the designer */
export interface GridEl extends Base, FontProps {
  type: 'grid'; cols: number[]; rows: CellRow[]; border: 'grid' | 'rows' | 'outer' | 'none'; lineWidth?: number; lineColor?: string
  valign?: 'top' | 'middle' | 'bottom'; wrap?: boolean
}
export interface TableEl extends Base, FontProps {
  type: 'table'; rowHeight: number; headerHeight: number; border: 'grid' | 'rows' | 'outer' | 'none'; headerFill: string | null; fillEmpty: boolean
  columns: TableColumn[]
  sortBy?: string; sortDir?: 'asc' | 'desc'; rowFilter?: string; wrap?: boolean; zebra?: string | null; lineWidth?: number; lineColor?: string
  headerColor?: string | null; footerFill?: string | null; valign?: 'top' | 'middle' | 'bottom'
  /** rows after the items, on the last page: subtotal, discount, notes… */
  extraRows?: CellRow[]
}
export type El = TextEl | ImageEl | LineEl | RectEl | TableEl | BarcodeEl | GridEl

export interface Layout {
  page: { size: Paper; orientation: Orientation; width: number; height: number }
  elements: El[]
}

export interface TemplateRow {
  id: number; name: string; doc_type: DocType; doc_label?: string; paper: string; is_default: boolean; is_active: boolean
  roles: string[]; updated_at: string | null; updated_by: string | null
}
export interface TemplateDetail extends TemplateRow { layout: Layout }

export interface Field { key: string; label: string; type: 'text' | 'date' | 'datetime' | 'number' | 'money' | 'bool' | 'image' }
/** a "feature" (the document, its vendor, who made it…) and its columns; key is the path prefix ('' = the document) */
export interface FieldGroup { key: string; label: string; fields: Field[] }
export interface Fn { name: string; args: string; description: string; example: string }
export interface Catalog {
  types: { key: DocType; label: string; title: string; fields: { groups: FieldGroup[]; lines: FieldGroup[] } }[]
  functions: Fn[]
  roles: { slug: string; name: string }[]
  fonts: string[]
  papers: Record<'A3' | 'A4' | 'A5', [number, number]>
}

const KEY = ['print-templates']

export function useTemplates() {
  return useQuery({ queryKey: [...KEY, 'list'], queryFn: async () => (await api.get<{ data: TemplateRow[] }>('/api/print-templates')).data.data })
}

export function useCatalog() {
  return useQuery({ queryKey: [...KEY, 'catalog'], staleTime: 10 * 60_000, queryFn: async () => (await api.get<{ data: Catalog }>('/api/print-templates/catalog')).data.data })
}

export function useTemplate(id: number) {
  return useQuery({ queryKey: [...KEY, id], enabled: id > 0, queryFn: async () => (await api.get<{ data: TemplateDetail }>(`/api/print-templates/${id}`)).data.data })
}

export function useSamples(type: DocType | undefined) {
  return useQuery({
    queryKey: [...KEY, 'samples', type], enabled: !!type,
    queryFn: async () => (await api.get<{ data: { id: number; label: string }[] }>(`/api/print-templates/samples/${type}`)).data.data,
  })
}

export interface NewTemplate {
  name: string; doc_type: DocType; start: 'standard' | 'blank' | 'copy'; copy_id?: number | null
  size?: 'A3' | 'A4' | 'A5'; orientation?: Orientation; roles?: string[]
}

export function useCreateTemplate() {
  const qc = useQueryClient()
  return useMutation({
    mutationFn: async (body: NewTemplate) => (await api.post<{ data: TemplateDetail }>('/api/print-templates', body)).data.data,
    onSuccess: () => qc.invalidateQueries({ queryKey: KEY }),
  })
}

export interface TemplatePatch { name?: string; layout?: Layout; is_default?: boolean; is_active?: boolean; roles?: string[] | null }

export function useUpdateTemplate(id: number) {
  const qc = useQueryClient()
  return useMutation({
    mutationFn: async (body: TemplatePatch) => (await api.put<{ data: TemplateDetail }>(`/api/print-templates/${id}`, body)).data.data,
    onSuccess: (t) => { qc.setQueryData([...KEY, id], t); void qc.invalidateQueries({ queryKey: [...KEY, 'list'] }) },
  })
}

/** For the list: change one row (default / active) without opening it. */
export function usePatchTemplate() {
  const qc = useQueryClient()
  return useMutation({
    mutationFn: async ({ id, ...body }: TemplatePatch & { id: number }) => (await api.put<{ data: TemplateDetail }>(`/api/print-templates/${id}`, body)).data.data,
    onSuccess: () => qc.invalidateQueries({ queryKey: KEY }),
  })
}

export function useDuplicateTemplate() {
  const qc = useQueryClient()
  return useMutation({
    mutationFn: async (id: number) => (await api.post<{ data: TemplateDetail }>(`/api/print-templates/${id}/duplicate`)).data.data,
    onSuccess: () => qc.invalidateQueries({ queryKey: KEY }),
  })
}

export function useDeleteTemplate() {
  const qc = useQueryClient()
  return useMutation({
    mutationFn: async (id: number) => api.delete(`/api/print-templates/${id}`),
    onSuccess: () => qc.invalidateQueries({ queryKey: KEY }),
  })
}

export async function previewHtml(docType: DocType, layout: Layout, docId: number | null): Promise<string> {
  return (await api.post('/api/print-templates/preview', { doc_type: docType, layout, doc_id: docId }, { responseType: 'text' })).data as string
}

/** Printing a document: the designs its user may use (id 0 = the standard one, when none was made). */
export function usePrintChoices(type: DocType, id: number, enabled: boolean) {
  return useQuery({
    queryKey: [...KEY, 'choices', type, id], enabled: enabled && id > 0,
    queryFn: async () => (await api.get<{ data: { id: number; name: string; is_default: boolean; paper: string }[] }>(`/api/print/${type}/${id}/templates`)).data.data,
  })
}
