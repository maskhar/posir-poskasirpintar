import type { Db } from './types'
import { nowMs } from '@/lib/datetime'
import { seedDefaultCashflowCategories } from './seedCashflow'
import { protectLegacyCashflowDefaults } from './migrations/protectLegacyCashflowDefaults'

interface Migration {
  version: number
  name: string
  up: (db: Db) => Promise<void>
}

/** Kolom sync standar yang ditempel ke tiap tabel bisnis. */
const SYNC_COLS = `
  created_at INTEGER NOT NULL,
  updated_at INTEGER NOT NULL,
  deleted_at INTEGER,
  dirty INTEGER NOT NULL DEFAULT 1,
  sync_version INTEGER NOT NULL DEFAULT 0,
  remote_id TEXT
`

const migrations: Migration[] = [
  {
    version: 1,
    name: 'initial-schema',
    up: async (db) => {
      await db.execute(`
        CREATE TABLE IF NOT EXISTS categories (
          id TEXT PRIMARY KEY NOT NULL,
          name TEXT NOT NULL,
          sort_order INTEGER NOT NULL DEFAULT 0,
          color TEXT,
          ${SYNC_COLS}
        );

        CREATE TABLE IF NOT EXISTS products (
          id TEXT PRIMARY KEY NOT NULL,
          category_id TEXT,
          name TEXT NOT NULL,
          sku TEXT,
          barcode TEXT,
          price INTEGER NOT NULL DEFAULT 0,
          cost INTEGER NOT NULL DEFAULT 0,
          track_stock INTEGER NOT NULL DEFAULT 0,
          stock INTEGER NOT NULL DEFAULT 0,
          image_path TEXT,
          active INTEGER NOT NULL DEFAULT 1,
          ${SYNC_COLS}
        );

        CREATE TABLE IF NOT EXISTS cashier_sessions (
          id TEXT PRIMARY KEY NOT NULL,
          opened_at INTEGER NOT NULL,
          closed_at INTEGER,
          opening_cash INTEGER NOT NULL DEFAULT 0,
          expected_cash INTEGER NOT NULL DEFAULT 0,
          counted_cash INTEGER,
          difference INTEGER,
          status TEXT NOT NULL DEFAULT 'open',
          opened_by TEXT,
          note TEXT,
          ${SYNC_COLS}
        );

        CREATE TABLE IF NOT EXISTS sales (
          id TEXT PRIMARY KEY NOT NULL,
          session_id TEXT,
          number TEXT NOT NULL,
          subtotal INTEGER NOT NULL DEFAULT 0,
          discount INTEGER NOT NULL DEFAULT 0,
          tax INTEGER NOT NULL DEFAULT 0,
          total INTEGER NOT NULL DEFAULT 0,
          paid INTEGER NOT NULL DEFAULT 0,
          change_due INTEGER NOT NULL DEFAULT 0,
          payment_method TEXT NOT NULL DEFAULT 'cash',
          status TEXT NOT NULL DEFAULT 'completed',
          open_bill_label TEXT,
          opened_at INTEGER,
          origin_device_id TEXT,
          sold_at INTEGER,
          ${SYNC_COLS}
        );

        CREATE TABLE IF NOT EXISTS sale_items (
          id TEXT PRIMARY KEY NOT NULL,
          sale_id TEXT NOT NULL,
          product_id TEXT,
          name_snapshot TEXT NOT NULL,
          price_snapshot INTEGER NOT NULL DEFAULT 0,
          qty INTEGER NOT NULL DEFAULT 1,
          discount INTEGER NOT NULL DEFAULT 0,
          line_total INTEGER NOT NULL DEFAULT 0,
          ${SYNC_COLS}
        );

        CREATE TABLE IF NOT EXISTS cashflow_categories (
          id TEXT PRIMARY KEY NOT NULL,
          name TEXT NOT NULL,
          type TEXT NOT NULL DEFAULT 'expense',
          is_system INTEGER NOT NULL DEFAULT 0,
          sort_order INTEGER NOT NULL DEFAULT 0,
          ${SYNC_COLS}
        );

        CREATE TABLE IF NOT EXISTS cashflow_entries (
          id TEXT PRIMARY KEY NOT NULL,
          category_id TEXT,
          session_id TEXT,
          direction TEXT NOT NULL DEFAULT 'debit',
          amount INTEGER NOT NULL DEFAULT 0,
          source TEXT NOT NULL DEFAULT 'manual',
          source_ref TEXT,
          note TEXT,
          occurred_at INTEGER NOT NULL,
          ${SYNC_COLS}
        );

        CREATE TABLE IF NOT EXISTS settings (
          key TEXT PRIMARY KEY NOT NULL,
          value TEXT,
          updated_at INTEGER NOT NULL,
          dirty INTEGER NOT NULL DEFAULT 1,
          sync_version INTEGER NOT NULL DEFAULT 0
        );

        CREATE TABLE IF NOT EXISTS outbox (
          id TEXT PRIMARY KEY NOT NULL,
          entity TEXT NOT NULL,
          entity_id TEXT NOT NULL,
          op TEXT NOT NULL,
          payload TEXT NOT NULL,
          created_at INTEGER NOT NULL,
          attempts INTEGER NOT NULL DEFAULT 0,
          last_error TEXT,
          status TEXT NOT NULL DEFAULT 'pending'
        );

        CREATE TABLE IF NOT EXISTS sync_state (
          entity TEXT PRIMARY KEY NOT NULL,
          last_pulled_at INTEGER NOT NULL DEFAULT 0,
          last_pushed_at INTEGER NOT NULL DEFAULT 0
        );

        CREATE INDEX IF NOT EXISTS idx_products_category ON products(category_id);
        CREATE INDEX IF NOT EXISTS idx_products_dirty ON products(dirty);
        CREATE INDEX IF NOT EXISTS idx_sale_items_sale ON sale_items(sale_id);
        CREATE INDEX IF NOT EXISTS idx_sales_session ON sales(session_id, sold_at);
        CREATE INDEX IF NOT EXISTS idx_sales_open ON sales(status, opened_at);
        CREATE INDEX IF NOT EXISTS idx_sales_origin_device ON sales(origin_device_id);
        CREATE INDEX IF NOT EXISTS idx_cashflow_cat ON cashflow_entries(category_id, occurred_at);
        CREATE INDEX IF NOT EXISTS idx_cashflow_session ON cashflow_entries(session_id);
        CREATE INDEX IF NOT EXISTS idx_outbox_status ON outbox(status, created_at);
      `)
    },
  },
  {
    version: 2,
    name: 'seed-defaults',
    up: async (db) => {
      // Kategori cashflow bawaan (idempotent, sumber tunggal di seedCashflow.ts).
      // Tetap dipanggil tiap boot & setelah reset — lihat initDb/resetLocalBusinessData.
      await seedDefaultCashflowCategories(db)
    },
  },
  {
    version: 3,
    name: 'media-table',
    up: async (db) => {
      // Simpan byte gambar terpisah dari row bisnis. products.image_path cuma
      // nyimpen ref 'media://<id>' → row produk & payload outbox tetap ringan.
      // Media = SyncEntity → ikut mekanisme outbox → sync otomatis.
      await db.execute(`
        CREATE TABLE IF NOT EXISTS media (
          id TEXT PRIMARY KEY NOT NULL,
          mime TEXT NOT NULL DEFAULT 'image/jpeg',
          width INTEGER,
          height INTEGER,
          bytes INTEGER,
          hash TEXT,
          data TEXT,
          remote_url TEXT,
          ${SYNC_COLS}
        );

        CREATE INDEX IF NOT EXISTS idx_media_hash ON media(hash);
        CREATE INDEX IF NOT EXISTS idx_media_dirty ON media(dirty);
      `)
    },
  },
  {
    version: 4,
    name: 'product-barcode-type',
    up: async (db) => {
      // Simbologi barcode per produk — dipakai JsBarcode buat render & validasi.
      // NOT NULL wajib punya DEFAULT di ALTER TABLE SQLite; 'EAN13' = standar
      // barcode produk ritel, jadi default yang paling sering benar.
      // Index barcode buat lookup mode scan kasir.
      await db.execute(`
        ALTER TABLE products ADD COLUMN barcode_type TEXT NOT NULL DEFAULT 'EAN13';
        CREATE INDEX IF NOT EXISTS idx_products_barcode ON products(barcode);
      `)
    },
  },
  {
    version: 5,
    name: 'sales-open-bills',
    up: async (db) => {
      // SQLite tidak bisa menghapus NOT NULL dari sold_at secara langsung.
      // Rebuild menjaga data dan tombstone lama sambil menambah lifecycle Open Bill.
      await db.execute(`
        ALTER TABLE sales RENAME TO sales_legacy;
        DROP INDEX IF EXISTS idx_sales_session;

        CREATE TABLE sales (
          id TEXT PRIMARY KEY NOT NULL,
          session_id TEXT,
          number TEXT NOT NULL,
          subtotal INTEGER NOT NULL DEFAULT 0,
          discount INTEGER NOT NULL DEFAULT 0,
          tax INTEGER NOT NULL DEFAULT 0,
          total INTEGER NOT NULL DEFAULT 0,
          paid INTEGER NOT NULL DEFAULT 0,
          change_due INTEGER NOT NULL DEFAULT 0,
          payment_method TEXT NOT NULL DEFAULT 'cash',
          status TEXT NOT NULL DEFAULT 'completed',
          open_bill_label TEXT,
          opened_at INTEGER,
          origin_device_id TEXT,
          sold_at INTEGER,
          ${SYNC_COLS}
        );

        INSERT INTO sales (
          id, session_id, number, subtotal, discount, tax, total, paid,
          change_due, payment_method, status, open_bill_label, opened_at,
          origin_device_id, sold_at, created_at, updated_at, deleted_at,
          dirty, sync_version, remote_id
        )
        SELECT
          id, session_id, number, subtotal, discount, tax, total, paid,
          change_due, payment_method, status, NULL, NULL, NULL, sold_at,
          created_at, updated_at, deleted_at, dirty, sync_version, remote_id
        FROM sales_legacy;

        DROP TABLE sales_legacy;
        CREATE INDEX IF NOT EXISTS idx_sales_session ON sales(session_id, sold_at);
        CREATE INDEX IF NOT EXISTS idx_sales_open ON sales(status, opened_at);
        CREATE INDEX IF NOT EXISTS idx_sales_origin_device ON sales(origin_device_id);
      `)
    },
  },
  protectLegacyCashflowDefaults,
  {
    version: 7,
    name: 'private-payment-evidence-queue',
    up: async (db) => {
      await db.execute(`
        CREATE TABLE IF NOT EXISTS payment_evidence_queue (
          id TEXT PRIMARY KEY NOT NULL,
          sale_id TEXT NOT NULL UNIQUE,
          payment_method TEXT NOT NULL,
          amount INTEGER NOT NULL,
          merchant_reference TEXT,
          mime TEXT NOT NULL,
          photo TEXT NOT NULL,
          store_id TEXT NOT NULL,
          device_id TEXT NOT NULL,
          status TEXT NOT NULL DEFAULT 'pending',
          evidence_id TEXT,
          server_status TEXT,
          created_at INTEGER NOT NULL
        );
        CREATE INDEX IF NOT EXISTS idx_payment_evidence_pending
          ON payment_evidence_queue(status, created_at);
      `)
    },
  },
  {
    version: 8,
    name: 'product-modifiers',
    up: async (db) => {
      await db.execute(`
        CREATE TABLE IF NOT EXISTS modifier_groups (
          id TEXT PRIMARY KEY NOT NULL,
          name TEXT NOT NULL,
          sort_order INTEGER NOT NULL DEFAULT 0,
          active INTEGER NOT NULL DEFAULT 1,
          ${SYNC_COLS}
        );
        CREATE TABLE IF NOT EXISTS modifier_options (
          id TEXT PRIMARY KEY NOT NULL,
          group_id TEXT NOT NULL,
          name TEXT NOT NULL,
          price_delta INTEGER NOT NULL DEFAULT 0,
          sort_order INTEGER NOT NULL DEFAULT 0,
          active INTEGER NOT NULL DEFAULT 1,
          ${SYNC_COLS}
        );
        CREATE TABLE IF NOT EXISTS product_modifier_groups (
          id TEXT PRIMARY KEY NOT NULL,
          product_id TEXT NOT NULL,
          modifier_group_id TEXT NOT NULL,
          required INTEGER NOT NULL DEFAULT 0,
          min_select INTEGER NOT NULL DEFAULT 0,
          max_select INTEGER NOT NULL DEFAULT 1,
          sort_order INTEGER NOT NULL DEFAULT 0,
          ${SYNC_COLS}
        );
        CREATE INDEX IF NOT EXISTS idx_modifier_options_group ON modifier_options(group_id, sort_order);
        CREATE INDEX IF NOT EXISTS idx_product_modifier_groups_product ON product_modifier_groups(product_id, sort_order);
        ALTER TABLE sale_items ADD COLUMN modifiers_snapshot TEXT NOT NULL DEFAULT '[]';
        ALTER TABLE sale_items ADD COLUMN modifier_total_snapshot INTEGER NOT NULL DEFAULT 0;
      `)
    },
  },
  {
    version: 9,
    name: 'manual-cart-items-and-customer-name',
    up: async (db) => {
      // Upgrade-safe: retain sales, sale items, outbox and all prior settings.
      await db.execute(`
        ALTER TABLE sales ADD COLUMN customer_name TEXT;
        ALTER TABLE sale_items ADD COLUMN origin TEXT NOT NULL DEFAULT 'catalog';
      `)
    },
  },
  {
    version: 10,
    name: 'sale-void-audit-summary',
    up: async (db) => {
      await db.execute(`
        ALTER TABLE sales ADD COLUMN void_reason TEXT;
        ALTER TABLE sales ADD COLUMN voided_at TEXT;
        ALTER TABLE sales ADD COLUMN void_approval_method TEXT;
        ALTER TABLE sales ADD COLUMN voided_by_name_snapshot TEXT;
        ALTER TABLE sales ADD COLUMN void_approver_name_snapshot TEXT;
      `)
    },
  },
  {
    version: 11,
    name: 'void-cash-return-amount',
    up: async (db) => {
      await db.execute('ALTER TABLE sales ADD COLUMN cash_returned_amount INTEGER NOT NULL DEFAULT 0;')
    },
  },
  {
    version: 12,
    name: 'sale-payment-allocations',
    up: async (db) => {
      // Nullable: legacy sales keep their single-method payment semantics.
      await db.execute('ALTER TABLE sales ADD COLUMN payment_allocations TEXT;')
    },
  },
  {
    version: 13,
    name: 'outbox-source-store-binding',
    up: async (db) => {
      await db.execute('ALTER TABLE outbox ADD COLUMN source_store_id TEXT;')

      // Existing versions kept one local database and recorded only the last
      // active/previous outlet. Bind legacy queue to that known origin; if no
      // origin exists, leave NULL so the sync engine fails closed for recovery.
      const rows = await db.query<{ key: string; value: string | null }>(
        "SELECT key, value FROM settings WHERE key IN ('account_store_id', 'account_previous_store_id')",
      )
      const values = new Map(rows.map((row) => [row.key, row.value?.trim() ?? '']))
      const knownOrigins = new Set(
        [values.get('account_store_id'), values.get('account_previous_store_id')]
          .filter((value): value is string => !!value),
      )
      if (knownOrigins.size === 1) {
        const [sourceStoreId] = knownOrigins
        await db.run(
          'UPDATE outbox SET source_store_id = ? WHERE source_store_id IS NULL',
          [sourceStoreId!],
        )
      }
      await db.execute('CREATE INDEX IF NOT EXISTS idx_outbox_source_status ON outbox(source_store_id, status, created_at);')
    },
  },
  {
    version: 14,
    name: 'sale-checkout-pricing-snapshots',
    up: async (db) => {
      await db.execute(`
        ALTER TABLE sales ADD COLUMN discount_mode TEXT NOT NULL DEFAULT 'amount';
        ALTER TABLE sales ADD COLUMN discount_value INTEGER NOT NULL DEFAULT 0;
        ALTER TABLE sales ADD COLUMN voucher_code TEXT;
        ALTER TABLE sales ADD COLUMN voucher_discount INTEGER NOT NULL DEFAULT 0;
        ALTER TABLE sales ADD COLUMN tax_type TEXT;
        ALTER TABLE sales ADD COLUMN tax_rate_bps INTEGER NOT NULL DEFAULT 0;
        ALTER TABLE sales ADD COLUMN rounding_amount INTEGER NOT NULL DEFAULT 0;
      `)
    },
  },
]

/** Jalanin migrasi yang belum di-apply, berurutan, tiap satu dalam transaksi. */
export async function runMigrations(db: Db): Promise<void> {
  await db.execute(`
    CREATE TABLE IF NOT EXISTS schema_migrations (
      version INTEGER PRIMARY KEY NOT NULL,
      name TEXT NOT NULL,
      applied_at INTEGER NOT NULL
    );
  `)

  const applied = await db.query<{ version: number }>(
    'SELECT version FROM schema_migrations',
  )
  const done = new Set(applied.map((r) => r.version))

  for (const m of migrations.sort((a, b) => a.version - b.version)) {
    if (done.has(m.version)) continue
    await db.transaction(async (tx) => {
      await m.up(tx)
      await tx.run(
        'INSERT INTO schema_migrations (version, name, applied_at) VALUES (?, ?, ?)',
        [m.version, m.name, nowMs()],
      )
    })
  }
}
