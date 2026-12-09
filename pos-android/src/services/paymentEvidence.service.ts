import type { Db, PaymentEvidenceQueueRow } from '@/db/types'
import { uuid } from '@/lib/uuid'
import { validateEvidenceMetadata } from '@/services/checkoutRules'
import { settledTenderAmounts } from '@/services/paymentAllocations'

const MAX_BYTES = 4 * 1024 * 1024

export interface PaymentEvidenceUploadResponse {
  id: string
  sale_id: string
  status: string
  payment_method: string
  amount: number
  merchant_reference: string | null
  created_at: string
}

export interface PaymentEvidenceApiError extends Error {
  status?: number
}

const MIME_EXT: Record<string, string> = {
  'image/jpeg': 'jpg',
  'image/png': 'png',
  'image/webp': 'webp',
}

export interface CreatePaymentEvidenceInput {
  saleId: string
  paymentMethod: 'qris' | 'transfer' | 'edc'
  amount: number
  merchantReference?: string
  photo: Blob
  filename?: string
  storeId: string
  deviceId: string
}

export interface PaymentEvidenceQueueResult {
  id: string
  saleId: string
  idempotencyKey: string
  status: 'pending' | 'uploaded'
}

export interface ProcessPaymentEvidenceResult {
  uploaded: number
  deferred: number
  errors: Array<{ saleId: string; message: string; status: number | null }>
}

/** Opens the Android share sheet only after an explicit cashier tap. */
export async function sharePaymentEvidence(saleId: string, db?: Db): Promise<void> {
  const { Capacitor } = await import('@capacitor/core')
  db ??= (await import('@/db/sqlite')).getDb()
  if (Capacitor.getPlatform() !== 'android') throw new Error('Berbagi foto bukti tersedia di Android.')
  const rows = await db.query<Pick<PaymentEvidenceQueueRow, 'id' | 'photo' | 'mime'>>(
    'SELECT id, photo, mime FROM payment_evidence_queue WHERE sale_id = ? ORDER BY created_at DESC LIMIT 1', [saleId],
  )
  const row = rows[0]
  if (!row) throw new Error('Foto bukti tidak tersimpan pada antrean lokal.')
  const ext = MIME_EXT[row.mime]
  if (!ext) throw new Error('Format foto antrean tidak valid.')
  const [{ Filesystem, Directory }, { Share }] = await Promise.all([
    import('@capacitor/filesystem'), import('@capacitor/share'),
  ])
  const file = await Filesystem.writeFile({
    path: `payment-evidence-share/${row.id}.${ext}`,
    data: row.photo,
    directory: Directory.Cache,
    recursive: true,
  })
  await Share.share({
    title: 'Bukti pembayaran',
    text: 'Bukti pembayaran untuk diperiksa manual di aplikasi merchant.',
    url: file.uri,
    dialogTitle: 'Bagikan bukti pembayaran',
  })
}

function fail(message: string): never { throw new Error(message) }

/** Validate and persist private photo before sale sync/upload. */
export async function createPaymentEvidence(
  input: CreatePaymentEvidenceInput,
  db?: Db,
  persistChanges?: () => Promise<void>,
): Promise<PaymentEvidenceQueueResult> {
  db ??= (await import('@/db/sqlite')).getDb()
  persistChanges ??= async () => (await import('@/db/sqlite')).persist()
  if (!input.saleId || !input.storeId || !input.deviceId) fail('Sale/store/device binding required.')
  if (!(input.paymentMethod === 'qris' || input.paymentMethod === 'transfer' || input.paymentMethod === 'edc')) fail('Unsupported payment method.')
  if (!Number.isSafeInteger(input.amount) || input.amount < 0) fail('Evidence amount must be integer minor units.')
  if (!MIME_EXT[input.photo.type] || input.photo.size === 0 || input.photo.size > MAX_BYTES) fail('Photo must be JPEG, PNG, or WebP and at most 4 MiB.')
  const saleRows = await db.query<{ total: number; payment_method: string; payment_allocations: string | null; paid: number; change_due: number; status: string; origin_device_id: string | null }>(
    'SELECT total, payment_method, payment_allocations, paid, change_due, status, origin_device_id FROM sales WHERE id = ?', [input.saleId],
  )
  const sale = saleRows[0]
  if (!sale || sale.status !== 'completed') fail('Evidence must match a completed sale.')
  const allocations = settledTenderAmounts(sale)
  const expectedAmount = sale.payment_method === 'mixed'
    ? allocations?.find((item) => item.method === input.paymentMethod)?.amount
    : sale.total
  const validation = validateEvidenceMetadata({
    mime: input.photo.type, size: input.photo.size, amount: input.amount,
    saleTotal: expectedAmount ?? -1, paymentMethod: input.paymentMethod,
    saleMethod: sale.payment_method === 'mixed' ? input.paymentMethod : sale.payment_method,
  })
  if (validation) fail(validation)
  if (sale.origin_device_id && sale.origin_device_id !== input.deviceId) fail('Sale belongs to another device.')
  const existing = await db.query<PaymentEvidenceQueueRow>('SELECT id, sale_id, status FROM payment_evidence_queue WHERE sale_id = ?', [input.saleId])
  if (existing.length) fail('Evidence already queued for sale.')
  const bytes = new Uint8Array(await input.photo.arrayBuffer())
  let binary = ''
  for (let i = 0; i < bytes.length; i += 0x8000) binary += String.fromCharCode(...bytes.subarray(i, i + 0x8000))
  const id = uuid()
  await db.run(`INSERT INTO payment_evidence_queue
    (id, sale_id, payment_method, amount, merchant_reference, mime, photo, store_id, device_id, status, created_at)
    VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, 'pending', ?)`,
    [id, input.saleId, input.paymentMethod, input.amount, input.merchantReference ?? null, input.photo.type, btoa(binary), input.storeId, input.deviceId, Date.now()])
  if (!db.inTransaction) await persistChanges()
  return { id, saleId: input.saleId, idempotencyKey: id, status: 'pending' }
}

/** Process pending queue after sync. Sale and its sale cashflow must both be clean/ACKed. */
export type EvidenceApi = { uploadPaymentEvidence: (saleId: string, fields: {
  photo: Blob; filename: string; paymentMethod: 'qris' | 'transfer' | 'edc'; amount: number;
  merchantReference?: string; idempotencyKey: string; storeId: string; deviceId: string
}) => Promise<PaymentEvidenceUploadResponse> }
let queueProcessing: Promise<ProcessPaymentEvidenceResult> | null = null

export async function processPaymentEvidenceQueue(
  api: EvidenceApi,
  db?: Db,
  persistChanges?: () => Promise<void>,
): Promise<ProcessPaymentEvidenceResult> {
  db ??= (await import('@/db/sqlite')).getDb()
  persistChanges ??= async () => (await import('@/db/sqlite')).persist()
  if (queueProcessing) return queueProcessing
  queueProcessing = processQueue(api, db, persistChanges)
  try { return await queueProcessing } finally { queueProcessing = null }
}

async function processQueue(api: EvidenceApi, db: Db, persistChanges: () => Promise<void>): Promise<ProcessPaymentEvidenceResult> {
  const result: ProcessPaymentEvidenceResult = { uploaded: 0, deferred: 0, errors: [] }
  const rows = await db.query<PaymentEvidenceQueueRow>("SELECT * FROM payment_evidence_queue WHERE status = 'pending' ORDER BY created_at ASC")
  for (const row of rows) {
    const sales = await db.query<{ total: number; payment_method: string; payment_allocations: string | null; paid: number; change_due: number; dirty: number; deleted_at: number | null; status: string }>(
      'SELECT total, payment_method, payment_allocations, paid, change_due, dirty, deleted_at, status FROM sales WHERE id = ?', [row.sale_id])
    const sale = sales[0]
    const cashflow = await db.query<{ id: string }>(
      `SELECT id FROM cashflow_entries WHERE source = 'sale' AND source_ref = ? AND dirty = 0 AND deleted_at IS NULL`, [row.sale_id])
    const pendingBusiness = await db.query<{ entity: string }>(
      `SELECT entity FROM outbox WHERE (entity = 'sales' AND entity_id = ?) OR (entity = 'cashflow_entries' AND entity_id IN
       (SELECT id FROM cashflow_entries WHERE source = 'sale' AND source_ref = ?))`, [row.sale_id, row.sale_id])
    const tenders = sale ? settledTenderAmounts(sale) : null
    const expectedAmount = sale?.payment_method === 'mixed'
      ? tenders?.find((item) => item.method === row.payment_method)?.amount
      : sale?.total
    if (!sale || sale.status !== 'completed' || sale.dirty !== 0 || sale.deleted_at !== null || expectedAmount !== row.amount || !cashflow.length || pendingBusiness.length) {
      result.deferred++
      continue
    }
    try {
      const binary = atob(row.photo)
      const bytes = new Uint8Array(binary.length)
      for (let i = 0; i < binary.length; i++) bytes[i] = binary.charCodeAt(i)
      const ext = MIME_EXT[row.mime]
      if (!ext || bytes.length > MAX_BYTES || bytes.length === 0) fail('Stored photo metadata invalid; retained.')
      const response = await api.uploadPaymentEvidence(row.sale_id, {
        photo: new Blob([bytes], { type: row.mime }), filename: `${row.id}.${ext}`,
        paymentMethod: row.payment_method, amount: row.amount,
        ...(row.merchant_reference ? { merchantReference: row.merchant_reference } : {}),
        idempotencyKey: row.id, storeId: row.store_id, deviceId: row.device_id,
      })
      if (!response || response.sale_id !== row.sale_id || response.payment_method !== row.payment_method || response.amount !== row.amount || (response.merchant_reference ?? null) !== (row.merchant_reference ?? null) || typeof response.id !== 'string' || !response.id.trim() || response.status !== 'pending' || typeof response.created_at !== 'string' || !Number.isFinite(Date.parse(response.created_at))) fail('Unrecognized evidence response; retained.')
      const update = await db.run(`UPDATE payment_evidence_queue SET status = 'uploaded', evidence_id = ?, server_status = ? WHERE id = ? AND status = 'pending'`, [response.id, response.status, row.id])
      if (update.changes !== 1) fail('Queue changed during upload; retained.')
      await persistChanges()
      result.uploaded++
    } catch (error) {
      const apiError = error as PaymentEvidenceApiError
      result.errors.push({ saleId: row.sale_id, message: error instanceof Error ? error.message : String(error), status: typeof apiError?.status === 'number' ? apiError.status : null })
    }
  }
  return result
}
