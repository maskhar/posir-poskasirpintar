import { parsePushResult } from '@/services/sync/types'
import type { ChangeEnvelope, SyncPushEnvelope, PushResult, PullResult } from '@/services/sync/types'

/** Bentuk error standar Laravel `{ message, errors }`. */
export class ApiError extends Error {
  readonly status: number
  readonly errors?: Record<string, string[]>
  constructor(
    status: number,
    message: string,
    errors?: Record<string, string[]>,
  ) {
    super(message)
    this.name = 'ApiError'
    this.status = status
    this.errors = errors
  }
}

export interface AccountUser {
  id: string
  name: string
  email: string
  avatar_url: string | null
  current_store_id: string | number | null
  onboarding_status?: 'pending' | 'completed'
}

export interface OnboardingDraft {
  owner_name: string | null
  owner_phone: string | null
  business_name: string | null
  business_type: string | null
  store_name: string | null
  store_address: string | null
  store_phone: string | null
}

export interface OnboardingState {
  status: 'pending' | 'completed'
  draft: OnboardingDraft
}

export interface AccountStore {
  id: string | number
  name: string
  role: string
  address?: string | null
  phone?: string | null
}

export interface AuthPayload {
  token: string
  user: AccountUser
  stores: AccountStore[]
  onboarding?: OnboardingState
}

export interface PaymentEvidenceUploadResponse {
  id: string
  sale_id: string
  status: string
  payment_method: string
  amount: number
  merchant_reference: string | null
  created_at: string
}

export interface SaleRefundRecord {
  id: string
  sale_id: string
  amount: number
  method: 'cash' | 'qris' | 'transfer' | 'edc'
  reason: string
  refunded_at: string
  stock_restored: false
}

export interface SaleRefundResponse {
  refund: SaleRefundRecord
  remaining_refundable: number
  method_allocation_verified: false
  warning: string
}

export interface SaleVoidAudit {
  id: string
  reason: string
  actor_name_snapshot: string
  approver_name_snapshot: string
  approval_method: 'owner_confirmation' | 'owner_password'
  voided_at: string
  cash_returned_amount?: number
}

export interface SaleVoidResponse {
  sale_id: string
  status: 'void'
  void: SaleVoidAudit
}

export interface VoidApprovalRequest {
  id: string
  sale_id: string
  sale?: { id: string; number?: string; total: number; status: string; customer_name?: string | null }
  reason: string
  status: 'pending' | 'approved' | 'rejected'
  requester_name_snapshot: string
  approver_name_snapshot: string | null
  decided_at: string | null
  cash_returned_amount?: number
}

export interface VoidApprovalDecision {
  request: VoidApprovalRequest
  void?: SaleVoidResponse
  sale_id?: string
  status?: 'void'
}

export interface PosStoreSettings {
  store_id: string | number
  receipt_settings: {
    show_store_address: boolean
    show_store_phone: boolean
    show_cashier_name: boolean
    show_customer_name: boolean
    show_payment_method: boolean
    show_discount: boolean
    show_tax: boolean
    show_store_name: boolean
    compact: boolean
    one_line: boolean
    header_text: string
    footer_text: string
  }
  qris_payload: string | null
  qris_image_url: string | null
  receipt_logo_url: string | null
  checkout_settings?: PosCheckoutSettings
  active_vouchers?: PosVoucher[]
}

export interface PosCheckoutSettings {
  tax_enabled: boolean
  tax_type: 'ppn' | 'pb1'
  /** Basis points: 1100 = 11%, 1000 = 10%. */
  tax_rate_bps: number
  rounding_enabled: boolean
  rounding_unit: 10 | 100
  rounding_mode: 'up' | 'down'
  payment_methods: { cash: boolean; qris: boolean; transfer: boolean; edc: boolean }
}

export interface PosVoucher {
  code: string
  name: string
  discount_type: 'amount' | 'percentage'
  discount_value: number
  min_subtotal: number
  max_discount: number | null
  starts_at: number | null
  ends_at: number | null
  active: boolean
}

export interface StoreProfile {
  store_id: string | number
  name: string
  owner_name: string | null
  logo_url: string | null
  logo_configured: boolean
}

export type AttendanceVerificationStatus = 'verified' | 'outside_geofence' | 'low_accuracy' | 'location_unverified'

export interface AttendanceRecord {
  id: string
  store_id: string | number
  user_id: string | number
  work_date: string
  check_in_at: string | number
  check_out_at: string | number | null
  check_in_latitude: number | null
  check_in_longitude: number | null
  check_in_accuracy_m: number | null
  check_in_distance_m: number | null
  check_in_verification_status: AttendanceVerificationStatus
  check_out_latitude: number | null
  check_out_longitude: number | null
  check_out_accuracy_m: number | null
  check_out_distance_m: number | null
  check_out_verification_status: AttendanceVerificationStatus | null
}

export interface AttendanceResponse {
  attendance: AttendanceRecord | null
}

export interface AttendanceActionInput {
  idempotency_key: string
  latitude: number
  longitude: number
  accuracy_m: number
  device_recorded_at: number
  selfie: Blob
}

export interface SessionRefundReport {
  session_id: string
  refunds: Pick<SaleRefundRecord, 'id' | 'sale_id' | 'amount' | 'method' | 'refunded_at'>[]
  total_amount: number
  cash_amount: number
}

export interface CashierSessionReport {
  session: { id: string; status: 'open' | 'closed'; opened_at: string | number; closed_at: string | number | null }
  summary: {
    orders_count: number
    revenue: number
    expected_cash: number
    counted_cash: number | null
    difference: number | null
    /** NET tender receipt by method; change is deducted from cash tender. */
    payment_methods: Record<string, number>
  }
  transactions: Array<Record<string, unknown> & { id: string; status: string; total: number; cash_returned_amount?: number; void_audit?: null | {
    reason: string; actor_name_snapshot: string; approver_name_snapshot: string; approval_method: string; cash_returned_amount: number; voided_at: string
  } }>
  refunds: Array<{ id: string; sale_id: string; amount: number; method: string; reason: string; actor_name_snapshot: string; refunded_at: string }>
  voids: Array<{ id: string; sale_id: string; reason: string; actor_name_snapshot: string; approver_name_snapshot: string; approval_method: string; voided_at: string; amount: number; cash_returned_amount: number }>
  void_count: number
  void_total: number
  cash_returned_total: number
  post_close_void_corrections: Array<{ sale_id: string; amount: number; cash_returned_amount: number; voided_at: string; reason: string; message: string }>
  is_final: boolean
}

export interface MonthlyReportDailyRow {
  date: string
  gross: number
  refunds_confirmed: number
  net: number
  completed_orders: number
  void_count: number
  void_total?: number
}

export interface MonthlyReportResponse {
  period: { from: string; to: string; timezone?: string }
  summary: {
    gross: number
    refunds_confirmed: number
    refunds_pending?: number
    net: number
    completed_orders: number
    void_count: number
    void_total: number
  }
  daily: MonthlyReportDailyRow[]
  payment_mix: { method: string; count: number; total: number }[]
  cashflow: {
    income: number
    expense: number
    net: number
    daily?: { date: string; income: number; expense: number; net: number }[]
  }
  generated_at: string
}

export interface LegacyImportManifest {
  snapshot_id: string
  batch_index: number
  batch_count: number
  snapshot_entities: Record<string, number>
  batch_entities: Record<string, number>
  payment_evidence_count: number
  unsupported_count: number
}

export interface LegacyImportSource {
  user_id: number | null
  store_id: number | null
  had_previous_sync: boolean
}

export interface LegacyImportPreview {
  preview_token: string | null
  expires_at: string | null
  store: { id: string | number; name: string }
  provenance: 'verified_local_owner' | 'owner_attested'
  counts: { total: number; by_entity: Record<string, number>; already_imported?: number }
  /** Rows that match existing destination data exactly; commit may ACK them without overwriting. */
  identical?: { entity: string; id: string }[]
  conflicts: { entity: string; id: string }[]
  blocked: { id: string | null; reason: string }[]
  can_commit: boolean
}

export interface LegacyImportCommit {
  acked: string[]
  rejected: { id: string; reason: string }[]
  summary: { imported: number; already_imported: number; rejected: number; snapshot_complete?: boolean }
  snapshot_complete?: boolean
}

/** Sumber header dinamis (token/store/device) — di-resolve tiap request. */
export interface ApiContext {
  baseUrl(): string
  token(): string | null
  deviceId(): string
  storeId(): string | null
  /** Dipanggil saat server balikin 401 (token invalid/kadaluarsa). */
  onUnauthorized(): void
}

/**
 * Klien HTTP tipis ke backend POSIR (Laravel, `api/v1`). Semua endpoint di
 * kontrak `docs/api/carubra-pos-api-v1.md` dibungkus di sini. Header auth/device/
 * store di-resolve dari `ApiContext` tiap request sehingga selalu terkini.
 */
export class ApiClient {
  private readonly ctx: ApiContext

  constructor(ctx: ApiContext) {
    this.ctx = ctx
  }

  activeStoreId(): string | null {
    return this.ctx.storeId()
  }

  private async request<T>(
    method: string,
    path: string,
    body?: unknown,
    options: { readonly authenticated?: boolean; readonly storeId?: string | number | null } = {},
  ): Promise<T> {
    const headers: Record<string, string> = { Accept: 'application/json' }
    if (body !== undefined) headers['Content-Type'] = 'application/json'

    const authenticated = options.authenticated !== false
    const token = authenticated ? this.ctx.token() : null
    if (token) headers.Authorization = `Bearer ${token}`
    const device = this.ctx.deviceId()
    if (device) headers['X-Device-Id'] = device
    const store = authenticated ? (options.storeId ?? this.ctx.storeId()) : null
    if (store) headers['X-Store-Id'] = String(store)

    let res: Response
    try {
      res = await fetch(this.ctx.baseUrl() + path, {
        method,
        headers,
        body: body !== undefined ? JSON.stringify(body) : undefined,
      })
    } catch (e) {
      // Gagal jaringan (offline / server mati).
      throw new ApiError(0, `Tidak bisa terhubung ke server: ${String(e)}`)
    }

    if (res.status === 401 && authenticated) {
      this.ctx.onUnauthorized()
      throw new ApiError(401, 'Sesi berakhir, silakan masuk kembali.')
    }
    if (res.status === 204) return undefined as T

    let data: unknown = null
    const text = await res.text()
    if (text) {
      try {
        data = JSON.parse(text)
      } catch {
        data = { message: text }
      }
    }

    if (!res.ok) {
      const d = (data ?? {}) as { message?: string; errors?: Record<string, string[]> }
      throw new ApiError(res.status, d.message || (res.status === 401 ? 'Email atau kata sandi tidak valid.' : `Error ${res.status}`), d.errors)
    }
    return data as T
  }

  /** Upload private payment evidence. FormData boundary is generated by fetch. */
  uploadPaymentEvidence(
    saleId: string,
    fields: {
      photo: Blob
      filename: string
      paymentMethod: 'qris' | 'transfer' | 'edc'
      amount: number
      merchantReference?: string
      idempotencyKey: string
      storeId: string
      deviceId: string
    },
  ): Promise<PaymentEvidenceUploadResponse> {
    const headers: Record<string, string> = { Accept: 'application/json' }
    const token = this.ctx.token()
    const device = this.ctx.deviceId()
    const store = this.ctx.storeId()
    if (!token || !device || !store || device !== fields.deviceId || String(store) !== fields.storeId) {
      throw new Error('Akun/toko/perangkat bukti tidak cocok; upload ditahan.')
    }
    headers.Authorization = `Bearer ${token}`
    headers['X-Device-Id'] = device
    headers['X-Store-Id'] = String(store)
    const body = new FormData()
    body.append('photo', fields.photo, fields.filename)
    body.append('payment_method', fields.paymentMethod)
    body.append('amount', String(fields.amount))
    if (fields.merchantReference) body.append('merchant_reference', fields.merchantReference)
    body.append('idempotency_key', fields.idempotencyKey)
    return this.multipartRequest(`/sales/${encodeURIComponent(saleId)}/payment-evidence`, body, headers)
  }

  private async multipartRequest<T>(
    path: string,
    body: FormData,
    headers: Record<string, string>,
    storeId?: string | number | null,
  ): Promise<T> {
    const store = storeId ?? this.ctx.storeId()
    if (store != null && String(store).trim() !== '') headers['X-Store-Id'] = String(store)
    let response: Response
    try {
      response = await fetch(this.ctx.baseUrl() + path, { method: 'POST', headers, body })
    } catch (error) {
      throw new ApiError(0, `Tidak bisa terhubung ke server: ${String(error)}`)
    }
    if (response.status === 401) {
      this.ctx.onUnauthorized()
      throw new ApiError(401, 'Sesi berakhir, silakan masuk kembali.')
    }
    let data: unknown = null
    const text = await response.text()
    if (text) {
      try { data = JSON.parse(text) } catch { data = null }
    }
    if (response.status !== 200 && response.status !== 201) {
      const d = (data ?? {}) as { message?: string; errors?: Record<string, string[]> }
      throw new ApiError(response.status, d.message || `Error ${response.status}`, d.errors)
    }
    return data as T
  }

  /** Returns today's attendance record for the currently authenticated employee/cashier. */
  attendanceCurrent(): Promise<AttendanceResponse> {
    return this.request('GET', '/attendance/current')
  }

  private attendanceMutation(
    action: 'check-in' | 'check-out',
    input: AttendanceActionInput,
  ): Promise<AttendanceResponse> {
    const headers: Record<string, string> = { Accept: 'application/json' }
    const token = this.ctx.token()
    const device = this.ctx.deviceId()
    const store = this.ctx.storeId()
    if (!token || !device || !store) throw new Error('Login dan outlet aktif diperlukan untuk absensi.')
    headers.Authorization = `Bearer ${token}`
    headers['X-Device-Id'] = device
    headers['X-Store-Id'] = String(store)
    const body = new FormData()
    body.append('idempotency_key', input.idempotency_key)
    body.append('latitude', String(input.latitude))
    body.append('longitude', String(input.longitude))
    body.append('accuracy_m', String(input.accuracy_m))
    body.append('device_recorded_at', String(input.device_recorded_at))
    body.append('selfie', input.selfie, `attendance-${action}.jpg`)
    return this.multipartRequest(`/attendance/${action}`, body, headers, store)
  }

  attendanceCheckIn(input: AttendanceActionInput): Promise<AttendanceResponse> {
    return this.attendanceMutation('check-in', input)
  }

  attendanceCheckOut(input: AttendanceActionInput): Promise<AttendanceResponse> {
    return this.attendanceMutation('check-out', input)
  }

  // ── Auth ────────────────────────────────────────────────────────────────
  loginGoogle(idToken: string): Promise<AuthPayload> {
    return this.request('POST', '/auth/google', { id_token: idToken }, { authenticated: false })
  }

  loginEmail(email: string, password: string): Promise<AuthPayload> {
    return this.request('POST', '/auth/login', { email, password }, { authenticated: false })
  }

  registerEmail(name: string, email: string, password: string): Promise<AuthPayload> {
    return this.request('POST', '/auth/register', { name, email, password }, { authenticated: false })
  }

  me(): Promise<{ user: AccountUser; stores: AccountStore[]; onboarding?: OnboardingState }> {
    return this.request('GET', '/auth/me')
  }

  onboarding(): Promise<OnboardingState> {
    return this.request('GET', '/onboarding')
  }

  saveOnboarding(draft: Partial<OnboardingDraft>): Promise<OnboardingState> {
    return this.request('PUT', '/onboarding', draft)
  }

  completeOnboarding(): Promise<Omit<AuthPayload, 'token'>> {
    return this.request('POST', '/onboarding/complete')
  }

  logout(): Promise<void> {
    return this.request('POST', '/auth/logout')
  }

  stores(): Promise<{ stores: AccountStore[] }> {
    return this.request('GET', '/stores')
  }

  createStore(fields: { name: string; address: string; phone?: string }): Promise<{ store: AccountStore; stores: AccountStore[] }> {
    return this.request('POST', '/stores', fields)
  }

  selectStore(id: string | number): Promise<{ user: AccountUser; stores: AccountStore[]; onboarding?: OnboardingState }> {
    return this.request('POST', `/stores/${encodeURIComponent(String(id))}/select`)
  }

  legacyImportPreview(input: {
    store_id: string | number
    device_id: string
    source: LegacyImportSource
    attest_target: true
    password?: string
    id_token?: string
    manifest: LegacyImportManifest
    changes: ChangeEnvelope[]
  }): Promise<LegacyImportPreview> {
    return this.request('POST', '/sync/legacy/preview', input, { storeId: input.store_id })
  }

  legacyImportCommit(input: {
    preview_token: string
    confirmation_store_id: string | number
    device_id: string
    password?: string
    id_token?: string
    manifest: LegacyImportManifest
    changes: ChangeEnvelope[]
  }): Promise<LegacyImportCommit> {
    return this.request('POST', '/sync/legacy/commit', input, { storeId: input.confirmation_store_id })
  }

  updateStore(id: string | number, input: { name: string; address: string | null; phone: string | null }): Promise<{ store: AccountStore }> {
    return this.request('PATCH', `/stores/${encodeURIComponent(String(id))}`, input)
  }

  renameStore(id: string | number, name: string): Promise<{ store: AccountStore }> {
    return this.request('PATCH', `/stores/${encodeURIComponent(String(id))}`, { name })
  }

  refundSale(saleId: string, input: {
    amount: number
    method: SaleRefundRecord['method']
    reason: string
    idempotency_key: string
    session_id?: string | null
    password?: string
    id_token?: string
  }): Promise<SaleRefundResponse> {
    return this.request('POST', `/sales/${encodeURIComponent(saleId)}/refunds`, input)
  }

  voidSale(saleId: string, input: {
    reason: string
    approval_method: SaleVoidAudit['approval_method']
    cash_returned_amount: number
    owner_password?: string
  }): Promise<SaleVoidResponse> {
    return this.request('POST', `/sales/${encodeURIComponent(saleId)}/voids`, input)
  }

  saleVoid(saleId: string): Promise<SaleVoidResponse> {
    return this.request('GET', `/sales/${encodeURIComponent(saleId)}/voids`)
  }

  requestVoidApproval(saleId: string, input: { reason: string; idempotency_key: string; cash_returned_amount: number }): Promise<VoidApprovalRequest> {
    return this.request('POST', `/sales/${encodeURIComponent(saleId)}/void-approval-requests`, input)
  }

  voidApprovalRequests(status: 'pending' | 'approved' | 'rejected' = 'pending'): Promise<VoidApprovalRequest[] | { requests: VoidApprovalRequest[] }> {
    return this.request('GET', `/sales/void-approval-requests?status=${status}`)
  }

  voidApprovalRequest(requestId: string): Promise<VoidApprovalRequest> {
    return this.request('GET', `/sales/void-approval-requests/${encodeURIComponent(requestId)}`)
  }

  decideVoidApproval(requestId: string, decision: 'approve' | 'reject', cashReturnedAmount?: number): Promise<VoidApprovalDecision | VoidApprovalRequest> {
    return this.request('POST', `/sales/void-approval-requests/${encodeURIComponent(requestId)}/${decision}`, decision === 'approve' && cashReturnedAmount !== undefined ? { cash_returned_amount: cashReturnedAmount } : {})
  }

  posSettings(storeId?: string | number | null): Promise<PosStoreSettings> {
    return this.request('GET', '/pos/settings', undefined, { storeId })
  }

  storeProfile(storeId?: string | number | null): Promise<StoreProfile> {
    const store = storeId ?? this.ctx.storeId()
    if (!store) throw new Error('Login dan outlet aktif diperlukan untuk memuat profil toko.')
    return this.request('GET', `/stores/${encodeURIComponent(String(store))}/profile`, undefined, { storeId: store })
  }

  updateStoreProfile(
    input: { name: string; owner_name: string; logo?: Blob; filename?: string; removeLogo?: boolean },
    storeId?: string | number | null,
  ): Promise<StoreProfile> {
    const headers: Record<string, string> = { Accept: 'application/json' }
    const token = this.ctx.token()
    const device = this.ctx.deviceId()
    const store = storeId ?? this.ctx.storeId()
    if (!token || !device || !store) throw new Error('Login dan outlet aktif diperlukan untuk menyimpan profil toko.')
    headers.Authorization = `Bearer ${token}`
    headers['X-Device-Id'] = device
    const body = new FormData()
    // Laravel method spoof keeps multipart parsing reliable on PHP-FPM.
    body.append('_method', 'PUT')
    body.append('name', input.name)
    body.append('owner_name', input.owner_name)
    if (input.logo) body.append('logo', input.logo, input.filename || 'store-logo.png')
    if (input.removeLogo !== undefined) body.append('remove_logo', input.removeLogo ? '1' : '0')
    return this.multipartRequest(`/stores/${encodeURIComponent(String(store))}/profile`, body, headers, store)
  }

  updatePosSettings(
    input: { receipt_settings?: Partial<PosStoreSettings['receipt_settings']>; qris_payload?: string | null; checkout_settings?: PosCheckoutSettings },
    storeId?: string | number | null,
  ): Promise<PosStoreSettings> {
    return this.request('POST', '/pos/settings', input, { storeId })
  }

  uploadStoreQris(
    input: { payload: string | null; image?: Blob; filename?: string; removeImage?: boolean },
    storeId?: string | number | null,
  ): Promise<PosStoreSettings> {
    const headers: Record<string, string> = { Accept: 'application/json' }
    const token = this.ctx.token()
    const device = this.ctx.deviceId()
    const store = storeId ?? this.ctx.storeId()
    if (!token || !device || !store) throw new Error('Login dan outlet aktif diperlukan untuk mengatur QRIS.')
    headers.Authorization = `Bearer ${token}`
    headers['X-Device-Id'] = device
    const body = new FormData()
    if (input.payload !== undefined) body.append('qris_payload', input.payload ?? '')
    if (input.image) body.append('qris_image', input.image, input.filename || 'qris.png')
    if (input.removeImage !== undefined) body.append('remove_qris_image', input.removeImage ? '1' : '0')
    return this.multipartRequest('/pos/settings', body, headers, storeId)
  }

  uploadStoreReceiptLogo(
    input: { image?: Blob; filename?: string; removeImage?: boolean },
    storeId?: string | number | null,
  ): Promise<PosStoreSettings> {
    const headers: Record<string, string> = { Accept: 'application/json' }
    const token = this.ctx.token()
    const device = this.ctx.deviceId()
    const store = storeId ?? this.ctx.storeId()
    if (!token || !device || !store) throw new Error('Login dan outlet aktif diperlukan untuk mengatur logo struk.')
    headers.Authorization = `Bearer ${token}`
    headers['X-Device-Id'] = device
    const body = new FormData()
    if (input.image) body.append('receipt_logo', input.image, input.filename || 'receipt-logo.png')
    if (input.removeImage !== undefined) body.append('remove_receipt_logo', input.removeImage ? '1' : '0')
    return this.multipartRequest('/pos/settings', body, headers, storeId)
  }

  sessionRefunds(sessionId: string): Promise<SessionRefundReport> {
    return this.request('GET', `/cashier-sessions/${encodeURIComponent(sessionId)}/refunds`)
  }

  cashierSessionReport(sessionId: string): Promise<CashierSessionReport> {
    return this.request('GET', `/cashier-sessions/${encodeURIComponent(sessionId)}/report`)
  }

  monthlyReport(from: string, to: string): Promise<MonthlyReportResponse> {
    const query = new URLSearchParams({ from, to })
    return this.request('GET', `/reports/summary?${query.toString()}`)
  }

  // ── Sync ────────────────────────────────────────────────────────────────
  async syncPush(changes: SyncPushEnvelope[]): Promise<PushResult> {
    const response = await this.request<unknown>('POST', '/sync/push', { changes })
    return parsePushResult(response)
  }

  syncPull(entity: string, since: number): Promise<PullResult> {
    const q = `?entity=${encodeURIComponent(entity)}&since=${since}`
    return this.request('GET', '/sync/pull' + q)
  }

  health(): Promise<{ status: string; time: number; version: string }> {
    return this.request('GET', '/health')
  }
}
