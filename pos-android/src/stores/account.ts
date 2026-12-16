import { defineStore } from 'pinia'
import { ref, computed } from 'vue'
import { Capacitor } from '@capacitor/core'
import { getDb } from '@/db/sqlite'
import { resetLocalBusinessData } from '@/db/reset'
import { currentSyncOriginStoreId } from '@/db/syncOrigin'
import { SettingsRepository } from '@/repositories/settings.repo'
import { OutboxRepository } from '@/repositories/outbox.repo'
import { SyncStateRepository } from '@/repositories/syncState.repo'
import { useSettingsStore } from '@/stores/settings'
import { useMediaStore } from '@/stores/media'
import {
  ApiClient,
  ApiError,
  type ApiContext,
  type AccountUser,
  type AccountStore,
  type AuthPayload,
} from '@/services/api/client'
import { ENV_API_BASE_URL } from '@/services/api/config'
import { signInWithGoogle, signOutGoogle } from '@/services/auth/google'
import {
  clearAccountCredential,
  loadAccountCredential,
  persistAccountCredential,
  type AccountCredentialStorage,
  LegacyCredentialRemovalError,
  SecureCredentialUnavailableError,
} from '@/services/auth/accountCredentials'
import { androidSecureCredentialStore } from '@/services/auth/androidSecureCredentials'
import {
  classifyAccountRecovery,
  isFirstCloudAttachment,
  mayClearKnownStoreCache,
  shouldResumeSourceOutlet,
  type AccountRecoveryReason,
} from '@/services/auth/onboardingAccess'
import { SYNC_ENTITIES } from '@/services/sync/applyPull'
import { SyncEngine } from '@/services/sync/SyncEngine'

/** Semua device-local (disimpan di tabel settings, tidak ikut sync). */
const KEYS = {
  baseUrl: 'account_base_url',
  token: 'account_token',
  user: 'account_user',
  stores: 'account_stores',
  storeId: 'account_store_id',
  onboarding: 'account_onboarding',
  storeSelectionRequired: 'account_store_selection_required',
  restrictedMode: 'account_restricted_device_mode',
  previousStoreId: 'account_previous_store_id',
  previousUserId: 'account_previous_user_id',
  recoveryReason: 'account_recovery_reason',
} as const
const AUTH_TRANSITION_MARKER = 'auth_transition'

const UNRESOLVED_OUTBOX_ERROR =
  'Perubahan belum aman disinkronkan. Selesaikan sinkronisasi atau gunakan Coba lagi untuk perubahan gagal sebelum pindah outlet.'

/**
 * Akun cloud POSIR: sumber tunggal token bearer + toko aktif. Beda dengan
 * `stores/auth.ts` (kunci PIN lokal). Di Android, token disimpan melalui
 * Android Keystore; browser mempertahankan penyimpanan settings yang ada.
 */
export const useAccountStore = defineStore('account', () => {
  const settings = useSettingsStore()

  const baseUrl = ref(ENV_API_BASE_URL)
  const token = ref<string | null>(null)
  const user = ref<AccountUser | null>(null)
  const onboarding = ref<import('@/services/api/client').OnboardingState | null>(null)
  const stores = ref<AccountStore[]>([])
  const currentStoreId = ref<string | null>(null)
  const storeSelectionRequired = ref(false)
  const previousStoreId = ref<string | null>(null)
  const previousUserId = ref<string | null>(null)
  const recoveryReason = ref<AccountRecoveryReason | null>(null)
  // Tetap aktif setelah logout/401 sampai Owner berhasil masuk pada perangkat ini.
  const restrictedDeviceMode = ref(false)
  const status = ref<'idle' | 'loading'>('idle')
  const error = ref<string | null>(null)
  const onboardingErrors = ref<Record<string, string>>({})

  const isAuthenticated = computed(() => !!token.value)
  const isRecoveryRequired = computed(() => recoveryReason.value !== null)
  const onboardingStatus = computed<'pending' | 'completed'>(
    () => user.value?.onboarding_status ?? onboarding.value?.status ?? 'completed',
  )
  const isOnboardingPending = computed(() => isAuthenticated.value && onboardingStatus.value === 'pending')
  const currentStore = computed(
    () => stores.value.find((s) => String(s.id) === currentStoreId.value) ?? null,
  )

  function repo() {
    return new SettingsRepository(getDb())
  }

  function credentialStorage(): AccountCredentialStorage {
    const legacy = {
      read: () => repo().get(KEYS.token),
      write: (value: string) => repo().set(KEYS.token, value),
      remove: () => repo().set(KEYS.token, ''),
    }

    if (Capacitor.getPlatform() === 'android') {
      return { kind: 'android', legacy, secure: androidSecureCredentialStore }
    }
    return { kind: 'browser', legacy }
  }

  // Header dinamis untuk ApiClient (di-resolve tiap request).
  const context: ApiContext = {
    baseUrl: () => baseUrl.value,
    token: () => token.value,
    deviceId: () => settings.deviceId,
    storeId: () => currentStoreId.value,
    onUnauthorized: () => void clearSessionAfterUnauthorized(),
  }
  const api = new ApiClient(context)

  async function load(): Promise<void> {
    const all = await repo().getAll()
    baseUrl.value = all[KEYS.baseUrl] || ENV_API_BASE_URL
    restrictedDeviceMode.value = all[KEYS.restrictedMode] === '1'
    const storedStoreId = all[KEYS.storeId] || null
    const storedPreviousStoreId = all[KEYS.previousStoreId] || null
    const storeMetadataConflict = !!storedStoreId && !!storedPreviousStoreId && storedStoreId !== storedPreviousStoreId
    previousStoreId.value = storeMetadataConflict ? null : storedPreviousStoreId || storedStoreId
    previousUserId.value = all[KEYS.previousUserId] || null

    const credential = await loadAccountCredential(credentialStorage())
    if (credential.kind === 'secure-unavailable') {
      token.value = null
      user.value = null
      stores.value = []
      currentStoreId.value = null
      error.value = 'Penyimpanan kredensial aman Android tidak tersedia. Silakan masuk kembali.'
      return
    }
    if (credential.kind === 'migration-incomplete') {
      token.value = null
      user.value = null
      stores.value = []
      currentStoreId.value = null
      error.value =
        'Token lama belum dapat dihapus. Coba lagi untuk menyelesaikan migrasi keamanan sebelum masuk kembali.'
      return
    }

    token.value = credential.kind === 'loaded' ? credential.value : null
    const savedRecoveryReason = all[KEYS.recoveryReason]
    recoveryReason.value = token.value && savedRecoveryReason === AUTH_TRANSITION_MARKER
      ? 'incomplete_transition' : token.value && (
      savedRecoveryReason === 'different_account'
      || savedRecoveryReason === 'store_unavailable'
      || savedRecoveryReason === 'owner_required'
      || savedRecoveryReason === 'unknown_source'
      || savedRecoveryReason === 'incomplete_transition'
    ) ? savedRecoveryReason : null
    user.value = token.value && all[KEYS.user] ? (JSON.parse(all[KEYS.user]) as AccountUser) : null
    stores.value = token.value && all[KEYS.stores] ? (JSON.parse(all[KEYS.stores]) as AccountStore[]) : []
    onboarding.value = token.value && all[KEYS.onboarding]
      ? JSON.parse(all[KEYS.onboarding]) as import('@/services/api/client').OnboardingState
      : null
    currentStoreId.value = token.value && !storeMetadataConflict ? storedStoreId : null
    storeSelectionRequired.value = !!token.value && (all[KEYS.storeSelectionRequired] === '1' || storeMetadataConflict)
    if (token.value && storeMetadataConflict) {
      recoveryReason.value = 'unknown_source'
      await repo().set(KEYS.recoveryReason, 'unknown_source')
    }
    if (storeSelectionRequired.value) currentStoreId.value = null
    if (isRecoveryRequired.value) currentStoreId.value = null
    if (!token.value && !previousUserId.value && !savedRecoveryReason && all[KEYS.user]) {
      try {
        const legacyUser = JSON.parse(all[KEYS.user]) as {
          id?: string | number
          current_store_id?: string | number | null
        }
        if (legacyUser.id != null) previousUserId.value = String(legacyUser.id)
        if (previousStoreId.value === null && legacyUser.current_store_id != null) {
          previousStoreId.value = String(legacyUser.current_store_id)
        }
      } catch {
        // Old user metadata is advisory only; never block app startup on it.
      }
    }
    if (user.value?.id != null && !recoveryReason.value) previousUserId.value = String(user.value.id)
    if (token.value && currentStore.value?.role === 'cashier') {
      restrictedDeviceMode.value = true
      await repo().set(KEYS.restrictedMode, '1')
    }
  }

  async function setBaseUrl(url: string): Promise<void> {
    baseUrl.value = url.trim().replace(/\/+$/, '')
    await repo().set(KEYS.baseUrl, baseUrl.value)
  }

  async function applyAuth(p: AuthPayload): Promise<void> {
    // Hold every sync cycle from identity preflight through credential and
    // store metadata commit. Releasing this barrier after reset alone allows
    // the next cycle to run with a new token and the previous outlet data.
    await SyncEngine.duringOutletTransition(() => applyAuthWithinBarrier(p))
  }

  async function applyAuthWithinBarrier(p: AuthPayload): Promise<void> {
    const sourceStoreId = await currentSyncOriginStoreId(getDb())
    const sourceUserId = recoveryReason.value
      ? previousUserId.value
      : user.value?.id != null ? String(user.value.id) : previousUserId.value
    const incomingUserId = String(p.user.id)
    const hasLocalData = await hasLocalBusinessData()
    const outbox = new OutboxRepository(getDb())
    await outbox.recoverMissingDirty(SYNC_ENTITIES)
    const hasUnresolvedOutbox = (await outbox.countUnresolved()) > 0
    const evidenceRows = await getDb().query<{ n: number }>(
      "SELECT COUNT(*) AS n FROM payment_evidence_queue WHERE status != 'uploaded'",
    )
    const hasPaymentEvidenceQueue = (evidenceRows[0]?.n ?? 0) > 0
    const syncStateRows = await getDb().query<{ n: number }>('SELECT COUNT(*) AS n FROM sync_state')
    const hasSyncedBefore = (syncStateRows[0]?.n ?? 0) > 0
    const hasUnsentLocalChanges = hasUnresolvedOutbox || hasPaymentEvidenceQueue
    const requestedStoreId =
      (p.user.current_store_id != null ? String(p.user.current_store_id) : null) ??
      (p.stores[0] ? String(p.stores[0].id) : null)

    // If account has several outlets and server's default changed, resume the
    // source outlet first so its outbox cannot be sent with another X-Store-ID.
    const sourceStoreStillAccessible = !!sourceStoreId
      && sourceUserId === incomingUserId
      && p.stores.some((store) => String(store.id) === sourceStoreId)
    const sourceOutletRole = p.stores.find((store) => String(store.id) === sourceStoreId)?.role
    const autoResumeSourceOutlet = shouldResumeSourceOutlet({
      sourceStoreId,
      sourceUserId,
      incomingUserId,
      sourceOutletAccessible: sourceStoreStillAccessible,
      sourceOutletRole,
      hasUnsentLocalChanges,
    })
    const nextStoreId = hasUnsentLocalChanges && sourceStoreStillAccessible
      ? sourceStoreId
      : requestedStoreId
    const nextRole = p.stores.find((store) => String(store.id) === nextStoreId)?.role
    const ownerMustChooseStore = p.stores.some((store) => store.role === 'owner' || store.role === 'superadmin')

    const recovery = classifyAccountRecovery({
      sourceStoreId,
      sourceUserId,
      nextStoreId,
      nextUserId: incomingUserId,
      nextRole,
      restrictedDeviceMode: restrictedDeviceMode.value,
      hasLocalData,
      hasUnresolvedOutbox,
      hasPaymentEvidenceQueue,
      hasSyncedBefore,
    })

    if (recovery) {
      // Keep login recoverable, but do not set a store or allow sync/POS. The
      // old SQLite and outbox remain untouched until the source identity logs in.
      await repo().set(KEYS.recoveryReason, AUTH_TRANSITION_MARKER)
      await persistAccountCredential(credentialStorage(), p.token)
      token.value = p.token
      user.value = p.user
      stores.value = p.stores
      onboarding.value = p.onboarding ?? null
      currentStoreId.value = null
      storeSelectionRequired.value = false
      recoveryReason.value = recovery
      await repo().setMany({
        [KEYS.user]: JSON.stringify(p.user),
        [KEYS.stores]: JSON.stringify(p.stores),
        [KEYS.storeId]: '',
        [KEYS.onboarding]: onboarding.value ? JSON.stringify(onboarding.value) : '',
        [KEYS.previousStoreId]: sourceStoreId ?? '',
        [KEYS.previousUserId]: sourceUserId ?? '',
        [KEYS.restrictedMode]: restrictedDeviceMode.value ? '1' : '0',
        [KEYS.recoveryReason]: recovery,
      })
      return
    }

    // Defer all store switching/reset decisions until explicit selection.
    // This keeps the local source tenant intact while the user is choosing.
    if (!ownerMustChooseStore && nextStoreId !== sourceStoreId) {
      // A cashier can only access one assigned outlet. On a device formerly
      // used by another store, remove only a fully-synced local cache.
      if (hasUnsentLocalChanges) throw new Error(UNRESOLVED_OUTBOX_ERROR)
      if (!mayClearKnownStoreCache({
        sourceStoreId,
        targetStoreId: nextStoreId ?? '',
        hasLocalData,
        hasSyncedBefore,
        hasUnresolvedOutbox,
        hasUnuploadedPaymentEvidence: hasPaymentEvidenceQueue,
      })) {
        throw new Error('Perangkat menyimpan data outlet yang belum terverifikasi. Masuk kembali dengan akun dan outlet asal; data lokal tidak dihapus.')
      }
      if (nextStoreId) await settings.activateStoreScope(sourceStoreId, nextStoreId)
      await resetLocalBusinessData()
      useMediaStore().clear()
    }
    // Crash-safe: if app stops between secure token save and session metadata,
    // next boot remains in recovery with no active store.
    await repo().set(KEYS.recoveryReason, AUTH_TRANSITION_MARKER)
    recoveryReason.value = 'incomplete_transition'
    await persistAccountCredential(credentialStorage(), p.token)
    token.value = p.token
    user.value = p.user
    stores.value = p.stores
    onboarding.value = p.onboarding ?? {
      status: p.user.onboarding_status ?? 'completed',
      draft: onboarding.value?.draft ?? {
        owner_name: null,
        owner_phone: null,
        business_name: null,
        business_type: null,
        store_name: null,
        store_address: null,
        store_phone: null,
      },
    }
    // Owners normally confirm destination. When their known source outlet has
    // unresolved changes, resume that same outlet so regular login starts its
    // sync; choosing a different outlet remains blocked until queue ACKs.
    currentStoreId.value = autoResumeSourceOutlet ? sourceStoreId : ownerMustChooseStore ? null : nextStoreId
    storeSelectionRequired.value = ownerMustChooseStore && !autoResumeSourceOutlet
    // Hanya autentikasi Owner yang boleh melepas pembatasan perangkat.
    restrictedDeviceMode.value = !!nextStoreId && nextRole !== 'owner' && nextRole !== 'superadmin'
    await repo().setMany({
      [KEYS.user]: JSON.stringify(p.user),
      [KEYS.stores]: JSON.stringify(p.stores),
      [KEYS.storeId]: currentStoreId.value ?? '',
      [KEYS.onboarding]: JSON.stringify(onboarding.value),
      [KEYS.storeSelectionRequired]: storeSelectionRequired.value ? '1' : '0',
      ...(currentStoreId.value ? {
        [KEYS.previousStoreId]: currentStoreId.value,
        [KEYS.previousUserId]: String(p.user.id),
      } : {}),
      [KEYS.restrictedMode]: restrictedDeviceMode.value ? '1' : '0',
      [KEYS.recoveryReason]: '',
    })
    recoveryReason.value = null
  }

  async function hasLocalBusinessData(): Promise<boolean> {
    const rows = await getDb().query<{ n: number }>(
      'SELECT (SELECT COUNT(*) FROM products) + (SELECT COUNT(*) FROM categories) + (SELECT COUNT(*) FROM modifier_groups) + (SELECT COUNT(*) FROM modifier_options) + (SELECT COUNT(*) FROM product_modifier_groups) + (SELECT COUNT(*) FROM sales) + (SELECT COUNT(*) FROM sale_items) + (SELECT COUNT(*) FROM cashier_sessions) + (SELECT COUNT(*) FROM cashflow_entries) + (SELECT COUNT(*) FROM cashflow_categories WHERE dirty = 1) + (SELECT COUNT(*) FROM media) AS n',
    )
    return (rows[0]?.n ?? 0) > 0
  }

  function blockDuringRecovery(): boolean {
    if (!isRecoveryRequired.value) return false
    error.value = 'Data lokal masih dalam pemulihan. Keluar lalu masuk dengan akun dan toko asal sebelum mengubah toko.'
    return true
  }

  async function withLogin(fn: () => Promise<AuthPayload>): Promise<boolean> {
    status.value = 'loading'
    error.value = null
    try {
      await applyAuth(await fn())
      return true
    } catch (e) {
      error.value =
        e instanceof ApiError ? e.message : e instanceof Error ? e.message : String(e)
      return false
    } finally {
      status.value = 'idle'
    }
  }

  function loginEmail(email: string, password: string): Promise<boolean> {
    return withLogin(() => api.loginEmail(email, password))
  }

  function registerEmail(name: string, email: string, password: string): Promise<boolean> {
    return withLogin(() => api.registerEmail(name, email, password))
  }

  function loginGoogle(): Promise<boolean> {
    return withLogin(async () => api.loginGoogle(await signInWithGoogle()))
  }

  async function refreshOnboarding(): Promise<boolean> {
    error.value = null
    try {
      const response = await api.onboarding()
      if (response.status === 'completed' && !currentStoreId.value && token.value) {
        const current = await api.me()
        await applyAuth({ ...current, token: token.value })
        return true
      }
      onboarding.value = response
      if (user.value) user.value = { ...user.value, onboarding_status: response.status }
      await repo().setMany({
        [KEYS.onboarding]: JSON.stringify(response),
        [KEYS.user]: user.value ? JSON.stringify(user.value) : '',
      })
      return true
    } catch (e) {
      error.value = e instanceof ApiError && e.status === 404
        ? 'Fitur setup toko belum tersedia di server. Backend perlu diperbarui sebelum akun ini dapat memakai POS.'
        : e instanceof Error ? e.message : String(e)
      return false
    }
  }

  async function saveOnboarding(draft: Partial<import('@/services/api/client').OnboardingDraft>): Promise<boolean> {
    status.value = 'loading'
    error.value = null
    onboardingErrors.value = {}
    try {
      const response = await api.saveOnboarding(draft)
      onboarding.value = response
      await repo().set(KEYS.onboarding, JSON.stringify(response))
      return true
    } catch (e) {
      error.value = e instanceof ApiError ? e.message : e instanceof Error ? e.message : String(e)
      if (e instanceof ApiError && e.errors) {
        onboardingErrors.value = Object.fromEntries(Object.entries(e.errors).map(([key, messages]) => [key, messages[0] ?? 'Tidak valid.']))
      }
      return false
    } finally {
      status.value = 'idle'
    }
  }

  async function completeOnboarding(): Promise<boolean> {
    status.value = 'loading'
    error.value = null
    try {
      const result = await api.completeOnboarding()
      if (!user.value || !token.value) throw new Error('Sesi akun tidak tersedia. Silakan masuk kembali.')
      await applyAuth({ token: token.value, ...result })
      if (onboardingStatus.value === 'completed' && (isRecoveryRequired.value || (stores.value.length > 0 && storeSelectionRequired.value))) return true
      throw new Error('Setup belum selesai di server. Muat ulang dan coba kembali.')
    } catch (e) {
      error.value = e instanceof ApiError ? e.message : e instanceof Error ? e.message : String(e)
      return false
    } finally {
      status.value = 'idle'
    }
  }

  /**
   * Pindah outlet aktif. Karena SQLite lokal single-tenant, data outlet lama
   * dibuang (`resetLocalBusinessData`) + cache media dikosongkan supaya tidak
   * bocor ke outlet baru; siklus sync berikutnya menarik ulang data outlet baru
   * dari nol. Antrean outbox pending sebaiknya sudah di-push sebelum ini
   * (ConnectPage menjalankan sync normal dulu). Guard ini tetap melindungi
   * pemanggil lain agar outbox pending/gagal tidak ikut terhapus.
   */
  async function setCurrentStore(id: string, sourceAlreadySynced = false): Promise<boolean> {
    if (blockDuringRecovery()) return false
    if (id === currentStoreId.value) return true
    if (!sourceAlreadySynced && currentStoreId.value && !(await flushActiveOutlet())) return false
    return SyncEngine.duringOutletTransition(async () => {
      if (!(await canTransitionOutlets())) return false
      const sourceEvidence = await readLocalSyncEvidence()
      if (!mayClearKnownStoreCache({
        sourceStoreId: sourceEvidence.sourceStoreId,
        targetStoreId: id,
        hasLocalData: await hasLocalBusinessData(),
        hasSyncedBefore: sourceEvidence.hasSyncedBefore,
        hasUnresolvedOutbox: sourceEvidence.hasUnresolvedOutbox,
        hasUnuploadedPaymentEvidence: sourceEvidence.hasUnuploadedPaymentEvidence,
      })) {
        error.value = 'Data outlet asal belum terbukti tersinkron lengkap. Outlet asal tetap aktif dan data tidak dihapus; selesaikan pemulihan sebelum pindah outlet.'
        return false
      }
      await api.selectStore(id)
      const settings = useSettingsStore()
      await settings.activateStoreScope(currentStoreId.value, id)
      const scopeVersion = settings.storeScopeVersion
      await resetAndActivateStore(id)
      try {
        const cloud = await api.posSettings(id)
        if (String(cloud.store_id) === id && currentStoreId.value === id && settings.storeScopeVersion === scopeVersion) {
          await settings.applyCloudQris(cloud.qris_payload, scopeVersion)
          await settings.applyCloudReceipt(cloud.receipt_settings, scopeVersion)
          await settings.applyCloudReceiptLogo(cloud.receipt_logo_url, scopeVersion)
          await settings.applyCloudCheckout(cloud.checkout_settings, cloud.active_vouchers, scopeVersion)
        }
      } catch { /* Use this outlet's cached QRIS while offline or before settings API deploy. */ }
      return true
    })
  }

  /** Confirm destination after login/onboarding; never uploads legacy rows to a new store implicitly. */
  async function selectStore(id: string): Promise<boolean> {
    if (!storeSelectionRequired.value) {
      if (currentStoreId.value && currentStoreId.value !== String(id)) {
        if (!(await flushActiveOutlet())) return false
      }
      return setCurrentStore(id, true)
    }
    if (blockDuringRecovery()) return false
    const target = stores.value.find((store) => String(store.id) === String(id))
    if (!target) {
      error.value = 'Toko ini tidak ada pada akses akun. Muat ulang daftar toko atau hubungi Owner.'
      return false
    }
    error.value = null

    const sourceEvidence = await readLocalSyncEvidence()
    const sourceStoreId = sourceEvidence.sourceStoreId
    const sourceUserId = previousUserId.value
    const incomingUserId = String(user.value?.id ?? '')
    const ownerFirstAttachment = target.role === 'owner'
      && isFirstCloudAttachment(sourceStoreId, sourceUserId, incomingUserId)
    const sameStore = sourceStoreId === String(id)
    const hasLocalData = await hasLocalBusinessData()
    if (ownerFirstAttachment && hasLocalData) {
      error.value = 'Perangkat berisi data lokal yang perlu diimpor secara terverifikasi. Data tetap aman; gunakan Pemulihan data sebelum sinkronisasi biasa.'
      recoveryReason.value = 'unknown_source'
      await repo().set(KEYS.recoveryReason, 'unknown_source')
      return false
    }
    const hasUnresolvedLocalChanges = sourceEvidence.hasUnresolvedOutbox
      || sourceEvidence.hasUnuploadedPaymentEvidence
    // Restore and flush source before taking the destination transition
    // barrier. SyncEngine is paused while that barrier is held.
    if (!sameStore && !ownerFirstAttachment && sourceStoreId
      && stores.value.some((store) => String(store.id) === sourceStoreId)
      && (hasUnresolvedLocalChanges || (hasLocalData && sourceUserId === incomingUserId))) {
      if (!(await selectStore(sourceStoreId))) return false
      if (!(await flushActiveOutlet(true))) return false
      return setCurrentStore(String(id), true)
    }

    return SyncEngine.duringOutletTransition(async () => {
      const sourceEvidence = await readLocalSyncEvidence()
      const sourceStoreId = sourceEvidence.sourceStoreId
      const sourceUserId = previousUserId.value
      const incomingUserId = String(user.value?.id ?? '')
      const ownerFirstAttachment = target.role === 'owner'
        && isFirstCloudAttachment(sourceStoreId, sourceUserId, incomingUserId)
      const sameStore = sourceStoreId === String(id)
      const sameSource = sameStore && sourceUserId === incomingUserId
      const hasLocalData = await hasLocalBusinessData()
      if (ownerFirstAttachment && hasLocalData) {
        error.value = 'Perangkat berisi data lokal yang perlu diimpor secara terverifikasi. Data tetap aman; gunakan Pemulihan data sebelum sinkronisasi biasa.'
        recoveryReason.value = 'unknown_source'
        await repo().set(KEYS.recoveryReason, 'unknown_source')
        return false
      }

      if (!sameStore && !ownerFirstAttachment && !(await canTransitionOutlets())) return false
      if (!sameStore && !ownerFirstAttachment) {
        if (!mayClearKnownStoreCache({
          sourceStoreId,
          targetStoreId: String(id),
          hasLocalData,
          hasSyncedBefore: sourceEvidence.hasSyncedBefore,
          hasUnresolvedOutbox: sourceEvidence.hasUnresolvedOutbox,
          hasUnuploadedPaymentEvidence: sourceEvidence.hasUnuploadedPaymentEvidence,
        })) {
          error.value = 'Data lokal belum terbukti sebagai cache outlet yang sudah tersinkron lengkap. Pilih outlet asal atau jalankan Pemulihan Owner; data tetap tersimpan.'
          return false
        }
        await resetLocalBusinessData()
        useMediaStore().clear()
      }
      const previousActiveStoreId = currentStoreId.value ?? sourceStoreId
      const storeSettings = useSettingsStore()
      if (sameSource && restrictedDeviceMode.value && (target.role === 'owner' || target.role === 'superadmin')) {
        const state = new SyncStateRepository(getDb())
        await state.setLastPulledAt('cashflow_categories', 0)
        await state.setLastPulledAt('cashflow_entries', 0)
      }
      const selected = await api.selectStore(id)
      // Advance local settings scope only after server accepts selection, even
      // for a first empty-store attach. This prevents cross-outlet settings and
      // preserves the previous scope if network selection fails.
      await storeSettings.activateStoreScope(previousActiveStoreId, String(id))
      const scopeVersion = storeSettings.storeScopeVersion
      stores.value = selected.stores
      await persistStores()
      currentStoreId.value = String(id)
      previousStoreId.value = String(id)
      previousUserId.value = user.value?.id != null ? String(user.value.id) : null
      storeSelectionRequired.value = false
      restrictedDeviceMode.value = target.role !== 'owner' && target.role !== 'superadmin'
      await repo().setMany({
        [KEYS.storeId]: String(id),
        [KEYS.previousStoreId]: String(id),
        [KEYS.previousUserId]: previousUserId.value ?? '',
        [KEYS.storeSelectionRequired]: '0',
        [KEYS.restrictedMode]: restrictedDeviceMode.value ? '1' : '0',
      })
      try {
        const cloud = await api.posSettings(id)
        if (String(cloud.store_id) === String(id) && currentStoreId.value === String(id) && storeSettings.storeScopeVersion === scopeVersion) {
          await storeSettings.applyCloudQris(cloud.qris_payload, scopeVersion)
          await storeSettings.applyCloudReceipt(cloud.receipt_settings, scopeVersion)
          await storeSettings.applyCloudReceiptLogo(cloud.receipt_logo_url, scopeVersion)
          await storeSettings.applyCloudCheckout(cloud.checkout_settings, cloud.active_vouchers, scopeVersion)
        }
      } catch { /* Keep outlet-scoped cache if offline or endpoint is not deployed yet. */ }
      return true
    })
  }

  async function canTransitionOutlets(): Promise<boolean> {
    if (blockDuringRecovery()) return false
    const outbox = new OutboxRepository(getDb())
    await outbox.recoverMissingDirty(SYNC_ENTITIES)
    const evidenceRows = await getDb().query<{ n: number }>(
      "SELECT COUNT(*) AS n FROM payment_evidence_queue WHERE status != 'uploaded'",
    )
    if ((await outbox.countUnresolved()) > 0 || (evidenceRows[0]?.n ?? 0) > 0) {
      error.value = UNRESOLVED_OUTBOX_ERROR
      return false
    }
    return true
  }

  async function flushActiveOutlet(forceSync = false): Promise<boolean> {
    if (!isAuthenticated.value || !currentStoreId.value || isRecoveryRequired.value) {
      error.value = 'Pilih akun dan outlet asal sebelum menyinkronkan antrean perangkat ini. Data lokal tidak dihapus.'
      return false
    }
    try {
      const { useSyncStore } = await import('@/stores/sync')
      await useSyncStore().flushPending({ forceSync })
      return true
    } catch (e) {
      error.value = e instanceof Error ? e.message : String(e)
      return false
    }
  }

  async function readLocalSyncEvidence(): Promise<{
    sourceStoreId: string | null
    hasSyncedBefore: boolean
    hasUnresolvedOutbox: boolean
    hasUnuploadedPaymentEvidence: boolean
  }> {
    const outbox = new OutboxRepository(getDb())
    await outbox.recoverMissingDirty(SYNC_ENTITIES)
    const [unresolvedOutbox, evidenceRows, syncStateRows] = await Promise.all([
      outbox.countUnresolved(),
      getDb().query<{ n: number }>("SELECT COUNT(*) AS n FROM payment_evidence_queue WHERE status != 'uploaded'"),
      getDb().query<{ n: number }>('SELECT COUNT(*) AS n FROM sync_state'),
    ])
    return {
      sourceStoreId: await currentSyncOriginStoreId(getDb()),
      hasSyncedBefore: (syncStateRows[0]?.n ?? 0) > 0,
      hasUnresolvedOutbox: unresolvedOutbox > 0,
      hasUnuploadedPaymentEvidence: (evidenceRows[0]?.n ?? 0) > 0,
    }
  }

  async function resetAndActivateStore(id: string): Promise<void> {
    await resetLocalBusinessData()
    useMediaStore().clear()
    currentStoreId.value = id
    previousStoreId.value = id
    previousUserId.value = user.value?.id != null ? String(user.value.id) : null
    await repo().setMany({
      [KEYS.storeId]: id,
      [KEYS.previousStoreId]: id,
      [KEYS.previousUserId]: previousUserId.value ?? '',
    })
  }

  async function persistStores(): Promise<void> {
    await repo().set(KEYS.stores, JSON.stringify(stores.value))
  }

  async function refreshStores(): Promise<boolean> {
    try {
      stores.value = (await api.stores()).stores
      await persistStores()
      return true
    } catch (e) {
      error.value = e instanceof ApiError ? e.message : e instanceof Error ? e.message : String(e)
      return false
    }
  }

  /** Activate the explicitly imported target only after the server confirms the full snapshot. */
  async function completeLegacyImport(id: string | number): Promise<boolean> {
    const target = stores.value.find((store) => String(store.id) === String(id))
    if (!target || target.role !== 'owner') {
      error.value = 'Pemulihan data hanya dapat diselesaikan oleh Owner pada toko tujuan.'
      return false
    }
    try {
      const sourceStoreId = previousStoreId.value
      const selected = await api.selectStore(id)
      const storeSettings = useSettingsStore()
      await storeSettings.activateStoreScope(sourceStoreId, String(id))
      const scopeVersion = storeSettings.storeScopeVersion
      stores.value = selected.stores
      currentStoreId.value = String(id)
      previousStoreId.value = String(id)
      previousUserId.value = user.value?.id != null ? String(user.value.id) : null
      storeSelectionRequired.value = false
      recoveryReason.value = null
      restrictedDeviceMode.value = false
      await repo().setMany({
        [KEYS.user]: JSON.stringify(selected.user),
        [KEYS.stores]: JSON.stringify(selected.stores),
        [KEYS.storeId]: String(id),
        [KEYS.previousStoreId]: String(id),
        [KEYS.previousUserId]: previousUserId.value ?? '',
        [KEYS.storeSelectionRequired]: '0',
        [KEYS.recoveryReason]: '',
        [KEYS.restrictedMode]: '0',
      })
      user.value = selected.user
      await persistStores()
      try {
        const cloud = await api.posSettings(id)
        if (String(cloud.store_id) === String(id)
          && currentStoreId.value === String(id)
          && storeSettings.storeScopeVersion === scopeVersion) {
          await storeSettings.applyCloudQris(cloud.qris_payload, scopeVersion)
          await storeSettings.applyCloudReceipt(cloud.receipt_settings, scopeVersion)
          await storeSettings.applyCloudReceiptLogo(cloud.receipt_logo_url, scopeVersion)
          await storeSettings.applyCloudCheckout(cloud.checkout_settings, cloud.active_vouchers, scopeVersion)
        }
      } catch { /* Imported business rows stay intact if settings are unavailable. */ }
      return true
    } catch (e) {
      error.value = e instanceof ApiError ? e.message : e instanceof Error ? e.message : String(e)
      return false
    }
  }

  async function createStoreDuringRecovery(name: string, address: string, phone = ''): Promise<boolean> {
    if (!isAuthenticated.value || !isRecoveryRequired.value || !name.trim() || !address.trim()) return false
    status.value = 'loading'
    error.value = null
    try {
      const result = await api.createStore({ name: name.trim(), address: address.trim(), phone: phone.trim() })
      stores.value = result.stores
      await persistStores()
      return true
    } catch (e) {
      error.value = e instanceof ApiError ? e.message : e instanceof Error ? e.message : String(e)
      return false
    } finally {
      status.value = 'idle'
    }
  }

  /** Buat outlet baru → minta Owner memilih toko secara eksplisit setelah dibuat. */
  async function createStore(name: string, address = '', phone = ''): Promise<boolean> {
    if (blockDuringRecovery()) return false
    if (currentStoreId.value && !(await flushActiveOutlet())) return false
    status.value = 'loading'
    error.value = null
    try {
      return await SyncEngine.duringOutletTransition(async () => {
        if (!(await canTransitionOutlets())) return false
        const res = await api.createStore({ name, address, phone })
        stores.value = res.stores
        await persistStores()
        currentStoreId.value = null
        storeSelectionRequired.value = true
        await repo().setMany({ [KEYS.storeId]: '', [KEYS.storeSelectionRequired]: '1' })
        return true
      })
    } catch (e) {
      error.value = e instanceof Error ? e.message : String(e)
      return false
    } finally {
      status.value = 'idle'
    }
  }

  /** Ganti nama outlet (khusus owner). Balik true kalau sukses. */
  async function renameStore(id: string | number, name: string): Promise<boolean> {
    if (blockDuringRecovery()) return false
    error.value = null
    try {
      const res = await api.renameStore(id, name)
      const i = stores.value.findIndex((s) => String(s.id) === String(id))
      if (i !== -1) stores.value[i] = { ...stores.value[i], ...res.store }
      await persistStores()
      return true
    } catch (e) {
      error.value = e instanceof Error ? e.message : String(e)
      return false
    }
  }

  /** Ubah metadata outlet di server dan perbarui salinan akun lokal. */
  async function updateStoreInfo(id: string | number, input: { name: string; address: string | null; phone: string | null }): Promise<boolean> {
    if (blockDuringRecovery()) return false
    error.value = null
    try {
      const res = await api.updateStore(id, input)
      const i = stores.value.findIndex((s) => String(s.id) === String(id))
      if (i !== -1) stores.value[i] = { ...stores.value[i], ...res.store }
      await persistStores()
      return true
    } catch (e) {
      error.value = e instanceof Error ? e.message : String(e)
      return false
    }
  }

  async function clearSession(): Promise<void> {
    // A recovery-only login is not the owner of this device's local outbox.
    // Never replace source IDs with the temporary account being logged out.
    if (!isRecoveryRequired.value) {
      if (currentStoreId.value) {
        previousStoreId.value = currentStoreId.value
        await repo().set(KEYS.previousStoreId, currentStoreId.value)
      }
      if (user.value?.id != null) {
        previousUserId.value = String(user.value.id)
        await repo().set(KEYS.previousUserId, previousUserId.value)
      }
    }
    await clearAccountCredential(credentialStorage())
    token.value = null
    user.value = null
    onboarding.value = null
    stores.value = []
    currentStoreId.value = null
    recoveryReason.value = null
    await repo().setMany({
      [KEYS.user]: '',
      [KEYS.stores]: '',
      [KEYS.storeId]: '',
      [KEYS.storeSelectionRequired]: '0',
      [KEYS.onboarding]: '',
      [KEYS.recoveryReason]: '',
    })
  }

  function clearSessionAfterUnauthorized(): void {
    void clearSession().catch((e: unknown) => {
      if (e instanceof SecureCredentialUnavailableError) {
        error.value = e.message
        return
      }
      if (e instanceof LegacyCredentialRemovalError) {
        error.value = e.message
        return
      }
      error.value = 'Gagal membersihkan sesi lokal.'
    })
  }

  async function logout(): Promise<void> {
    try {
      await api.logout()
    } catch {
      /* token mungkin sudah invalid — tetap bersihkan lokal */
    }
    try {
      await signOutGoogle()
    } finally {
      await clearSession()
    }
  }

  return {
    baseUrl,
    token,
    user,
    stores,
    currentStoreId,
    storeSelectionRequired,
    status,
    error,
    onboardingErrors,
    isAuthenticated,
    onboarding,
    onboardingStatus,
    isOnboardingPending,
    currentStore,
    restrictedDeviceMode,
    previousStoreId,
    previousUserId,
    recoveryReason,
    isRecoveryRequired,
    api,
    load,
    setBaseUrl,
    loginEmail,
    registerEmail,
    loginGoogle,
    refreshOnboarding,
    saveOnboarding,
    completeOnboarding,
    setCurrentStore,
    selectStore,
    refreshStores,
    completeLegacyImport,
    createStoreDuringRecovery,
    createStore,
    renameStore,
    updateStoreInfo,
    logout,
  }
})
