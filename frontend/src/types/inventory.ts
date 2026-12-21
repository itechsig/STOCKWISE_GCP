export interface Paginated<T> {
  data: T[]
  meta: {
    page: number; per_page: number; total: number; last_page: number
    /** Master Barang Smart Search: the brands found among all the matches */
    search?: { brands: string[] } | null
  }
  links?: { next: string | null; prev: string | null }
}

export type StockStatus = 'AMAN' | 'TIDAK_AMAN' | 'BEP'
export type PriorityLevel = 'LOW' | 'MEDIUM' | 'HIGH'

export interface ItemAnalysis {
  actual: number
  reserved: number
  available: number
  stock_known: boolean
  safety_stock: number
  selisih: number
  status: StockStatus
  deficit: number
  priority_score: number
  priority_level: PriorityLevel
  recommendation: string | null
  recommended_qty: number
}

export interface Item {
  /** Smart Search only: why this item matched (Exact code, Same size, All words, Similar …) and its brand when clear */
  search_relevance?: string | null
  search_brand?: string | null
  id: number
  code: string
  description: string
  item_type: string
  /** Master Produk: BARANG (goods, has stock) / JASA (service, no stock) */
  product_kind: 'BARANG' | 'JASA' | 'LIQUID'
  needs_blueprint: boolean
  /** Accurate MANAGESN: goes in / out one serial number per unit */
  manage_sn?: boolean
  lead_time_days: number | null
  is_active: boolean
  source?: string | null
  accurate_synced_at?: string | null
  accurate_qty_onhand?: number | null
  accurate_qty_onorder?: number | null
  /** Qty aktual sekarang + qty yang sedang dipesan di PO terbuka (Accurate "Qty On Order"). */
  /** the warehouse stock in STOCKWISE (Accurate's + STOCKWISE RI / NPBG) */
  stock_qty?: number | null
  /** coming in and approved: PPB DISETUJUI without PO, approved / sent POs not received yet */
  incoming?: { ppb: number; po: number; total: number; docs: string[] } | null
  forecast_qty?: number | null
  category: { id: number; name: string; path: string } | null
  category_breakdown?: { induk: string | null; anak_1: string | null; anak_2: string | null; anak_3: string | null } | null
  unit: { id: number; code: string; name: string } | null
  default_warehouse_id?: number | null
  default_warehouse?: { id: number; code: string; name: string } | null
  default_location_id?: number | null
  default_location?: { id: number; code: string } | null
  blueprint_img_path?: string | null
  blueprint_pdf_path?: string | null
  blueprint_3d_ref?: string | null
  alias_name?: string
  aliases?: string[]
  /** its other names: technical, vendor, warehouse */
  names?: ItemName[]
  safety_stock?: number | null
  min_pr?: number | null
  analysis?: ItemAnalysis | null
}

export interface NewItemPayload {
  code: string
  description: string
  category_id?: number | null
  unit_id?: number | null
  needs_blueprint?: boolean
  lead_time_days?: number | null
  default_warehouse_id?: number | null
  default_location_id?: number | null
  blueprint_3d_ref?: string | null
  is_active?: boolean
  /** Kategori Induk / Anak 1 / 2 / 3 — each from its fixed list (GET /api/items/options) */
  accurate_category_induk?: string | null
  accurate_category_anak_1?: string | null
  accurate_category_anak_2?: string | null
  accurate_category_anak_3?: string | null
}

/** The fixed choices of the item form. */
export interface ItemOptions {
  induk: string[]
  anak_1: string[]
  anak_2: string[]
  anak_3: string[]
  uom: { id: number; code: string; name: string; kind?: 'REFERENCE' | 'BIGGER' | 'SMALLER' | 'PER_ITEM' | null }[]
  /** Main Category => the units its items may use (in order) and the one a new item starts with */
  uom_rules?: Record<string, { unit_ids: number[]; default_unit_id?: number }>
  /** a Main Category without rules: the fixed list of before */
  uom_fixed?: number[]
}

export interface AnalysisRow {
  item: { id: number; code: string; description: string; unit: string | null }
  actual: number
  reserved: number
  available: number
  stock_known: boolean
  safety_stock: number
  min_pr: number | null
  avg_usage_1m: number | null
  avg_usage_3m: number | null
  avg_usage_6m: number | null
  avg_usage_12m: number | null
  lead_time_days: number | null
  selisih: number
  status: StockStatus
  deficit: number
  priority_score: number
  priority_level: PriorityLevel
  recommendation: string | null
  recommended_qty: number
  /** already on its way: open Draft PPB / PPB without PO / open PO lines (Restock only buys the rest) */
  on_order?: { draft: number; ppb: number; po: number; total: number; docs: string[] } | null
}

export interface AnalysisRun {
  lead_time_threshold: number
  median_deficit: number
  item_count: number
  tidak_aman_count: number
  computed_at: string
}

export interface Category {
  id: number
  parent_id: number | null
  name: string
  level: number
  path: string
}

export interface CategoryNode {
  id: number
  name: string
  level: number
  path: string
  children: CategoryNode[]
}

/** One more name an item goes by. */
export interface ItemName { id: number; kind: 'TEKNIS' | 'VENDOR' | 'GUDANG' | 'SALES'; name: string; vendor_id: number | null; vendor: string | null }
