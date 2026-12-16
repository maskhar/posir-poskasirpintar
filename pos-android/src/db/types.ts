/**
 * Kontrak sync — SEMUA tabel bisnis punya kolom ini sejak hari 1.
 * Ini yang bikin app siap sync ke cloud POSIR tanpa migrasi besar.
 */
export interface SyncEntity {
  id: string // UUID v4 (client-generated)
  created_at: number // epoch ms
  updated_at: number // epoch ms — di-bump tiap write, jadi cursor pull + last-write-wins
  deleted_at: number | null // soft delete
  dirty: number // 1 = ada perubahan lokal belum ke-push
  sync_version: number // revisi dari server (buat deteksi konflik)
  remote_id: string | null // key server kalau beda dari UUID
}

/** Hasil operasi write. */
export interface RunResult {
  changes: number
  lastId?: number
}

/** Abstraksi DB — repository & service HANYA kenal interface ini, gak pernah
 *  nyentuh plugin SQLite langsung. Implementasinya ada di sqlite.ts. */
export interface Db {
  query<T = Record<string, unknown>>(sql: string, params?: unknown[]): Promise<T[]>
  run(sql: string, params?: unknown[]): Promise<RunResult>
  /** Untuk DDL multi-statement (migrations). */
  execute(sql: string): Promise<void>
  /** Jalanin fn dalam 1 transaksi atomic. Reentrant: kalau sudah di dalam
   *  transaksi, fn ikut transaksi yang sedang berjalan (gak nested-commit). */
  transaction<T>(fn: (tx: Db) => Promise<T>): Promise<T>
  /** True kalau instance ini adalah handle transaksi yang sedang aktif.
   *  Dipakai repo buat nunda persist() sampai commit terluar (persist di
   *  tengah transaksi bikin transaksi keburu tertutup). */
  readonly inTransaction: boolean
}

// ── Row types ────────────────────────────────────────────────────────────────

export interface Category extends SyncEntity {
  name: string
  sort_order: number
  color: string | null
}

export interface Product extends SyncEntity {
  category_id: string | null
  name: string
  sku: string | null
  barcode: string | null
  barcode_type: string // simbologi JsBarcode: EAN13 | CODE128 | … (default EAN13)
  price: number // minor units
  cost: number
  track_stock: number // 0/1
  stock: number
  image_path: string | null
  active: number // 0/1
}

export interface ModifierGroup extends SyncEntity {
  name: string
  sort_order: number
  active: number
}

export interface ModifierOption extends SyncEntity {
  group_id: string
  name: string
  price_delta: number
  sort_order: number
  active: number
}

export interface ProductModifierGroup extends SyncEntity {
  product_id: string
  modifier_group_id: string
  required: number
  min_select: number
  max_select: number
  sort_order: number
}

export interface ModifierSnapshotItem {
  group_id: string
  group_name: string
  option_id: string
  option_name: string
  price_delta: number
}

export interface Media extends SyncEntity {
  mime: string // mis. 'image/jpeg'
  width: number | null
  height: number | null
  bytes: number | null // ukuran biner (perkiraan) buat info/limit
  hash: string | null // SHA-256 hex dari base64 → dedup + deteksi perubahan
  data: string | null // base64 (tanpa prefix data:) — null saat remote_url terisi (future)
  remote_url: string | null // diisi layanan POSIR nanti; kalau ada, data boleh di-drop
}

export interface CashierSession extends SyncEntity {
  opened_at: number
  closed_at: number | null
  opening_cash: number
  expected_cash: number
  counted_cash: number | null
  difference: number | null
  status: 'open' | 'closed'
  opened_by: string | null
  note: string | null
}

export interface PaymentAllocation {
  method: 'cash' | 'qris' | 'transfer' | 'edc'
  /** Gross tender, before cash change is returned. Integer rupiah. */
  amount: number
}

export interface Sale extends SyncEntity {
  session_id: string | null
  number: string
  subtotal: number
  discount: number
  discount_mode?: 'amount' | 'percentage'
  discount_value?: number
  voucher_code?: string | null
  voucher_discount?: number
  tax: number
  tax_type?: 'ppn' | 'pb1' | null
  tax_rate_bps?: number
  rounding_amount?: number
  total: number
  paid: number
  change_due: number
  payment_method: string
  /** SQLite JSON text; null for legacy single-method transactions. */
  payment_allocations: string | null
  status: 'open' | 'completed' | 'void'
  open_bill_label: string | null
  customer_name: string | null
  void_reason: string | null
  voided_at: string | null
  void_approval_method: 'owner_confirmation' | 'owner_password' | null
  voided_by_name_snapshot: string | null
  void_approver_name_snapshot: string | null
  cash_returned_amount: number
  opened_at: number | null
  origin_device_id: string | null
  sold_at: number | null
}

export interface SaleItem extends SyncEntity {
  sale_id: string
  product_id: string | null
  /** How item entered checkout; immutable historical report provenance. */
  origin: 'catalog' | 'manual'
  name_snapshot: string
  price_snapshot: number
  qty: number
  discount: number
  line_total: number
  modifiers_snapshot: string
  modifier_total_snapshot: number
}

export interface CashflowCategory extends SyncEntity {
  name: string
  type: 'income' | 'expense'
  is_system: number // 0/1 — kategori 'Penjualan' gak bisa dihapus
  sort_order: number
}

export interface CashflowEntry extends SyncEntity {
  category_id: string | null
  session_id: string | null
  direction: 'debit' | 'credit' // debit = uang masuk, credit = uang keluar
  amount: number
  source: 'manual' | 'sale'
  source_ref: string | null // sales.id kalau dari checkout
  note: string | null
  occurred_at: number
}

export interface SettingRow {
  key: string
  value: string
  updated_at: number
  dirty: number
  sync_version: number
}

export type OutboxOp = 'insert' | 'update' | 'delete'
export type OutboxStatus = 'pending' | 'sent' | 'failed'

export interface OutboxRow {
  id: string
  entity: string
  entity_id: string
  op: OutboxOp
  payload: string // JSON
  /** Outlet yang memiliki perubahan ketika baris dibuat; null berarti asal belum terverifikasi. */
  source_store_id: string | null
  created_at: number
  attempts: number
  last_error: string | null
  status: OutboxStatus
}

export interface PaymentEvidenceQueueRow {
  id: string
  sale_id: string
  payment_method: 'qris' | 'transfer' | 'edc'
  amount: number
  merchant_reference: string | null
  mime: string
  photo: string // base64, private DB only; never included in shared outbox
  store_id: string
  device_id: string
  status: 'pending' | 'uploaded'
  evidence_id: string | null
  server_status: string | null
  created_at: number
}

export interface SyncStateRow {
  entity: string
  last_pulled_at: number
  last_pushed_at: number
}
