import { defineStore } from 'pinia'
import { ref, computed } from 'vue'
import { getDb } from '@/db/sqlite'
import { SettingsRepository } from '@/repositories/settings.repo'
import { deviceUuid, devicePrefixOf } from '@/lib/uuid'
import type { PosCheckoutSettings, PosStoreSettings, PosVoucher, StoreProfile } from '@/services/api/client'

type ReceiptLogoResponse = Pick<Response, 'ok' | 'blob'>

export class SettingsScopeMutations {
  private tail: Promise<void> = Promise.resolve()

  run<T>(operation: () => Promise<T>): Promise<T> {
    const result = this.tail.then(operation, operation)
    this.tail = result.then(() => undefined, () => undefined)
    return result
  }

  apply<T>(
    expectedVersion: number,
    currentVersion: () => number,
    operation: () => Promise<T>,
  ): Promise<{ applied: false } | { applied: true; value: T }> {
    return this.run(async () => {
      if (expectedVersion !== currentVersion()) return { applied: false }
      return { applied: true, value: await operation() }
    })
  }
}

async function readReceiptLogo(blob: Blob): Promise<string> {
  return new Promise<string>((resolve, reject) => {
    const reader = new FileReader()
    reader.onload = () => resolve(String(reader.result))
    reader.onerror = () => reject(new Error('Gagal membaca logo struk outlet.'))
    reader.readAsDataURL(blob)
  })
}

/** Resolve image before replacing the cached URL so a failed download can retry. */
export async function resolveCloudReceiptLogo(
  url: string | null,
  currentUrl: string | null,
  currentData: string | null,
  fetcher: (url: string) => Promise<ReceiptLogoResponse> = (value) => fetch(value),
  readDataUrl: (blob: Blob) => Promise<string> = readReceiptLogo,
): Promise<{ url: string | null; data: string | null }> {
  if (!url) return { url: null, data: null }
  if (url === currentUrl && currentData) return { url: currentUrl, data: currentData }

  const response = await fetcher(url)
  if (!response.ok) throw new Error('Logo struk outlet belum dapat diunduh.')
  const data = await readDataUrl(await response.blob())
  return { url, data }
}

export type SplashBg = 'brand' | 'light' | 'dark'

const KEYS = {
  storeName: 'store_name',
  storeOwner: 'store_owner',
  storeLogo: 'store_logo',
  storeLogoUrl: 'store_logo_url',
  storeLogoConfigured: 'store_logo_configured',
  loginEnabled: 'login_enabled',
  pinHash: 'pin_hash',
  deviceId: 'device_id',
  theme: 'theme',
  splashEnabled: 'splash_enabled',
  splashBg: 'splash_bg',
  qrisPayload: 'qris_payload',
  qrisDynamic: 'qris_dynamic',
  receiptLogo: 'receipt_logo',
  receiptHeader: 'receipt_header',
  receiptFooter: 'receipt_footer',
  receiptLogoUrl: 'receipt_logo_url',
  receiptShowBrand: 'receipt_show_brand',
  receiptShowAddress: 'receipt_show_address',
  receiptShowPhone: 'receipt_show_phone',
  receiptShowCashier: 'receipt_show_cashier',
  receiptShowCustomer: 'receipt_show_customer',
  receiptShowPayment: 'receipt_show_payment',
  receiptShowDiscount: 'receipt_show_discount',
  receiptShowTax: 'receipt_show_tax',
  receiptCompact: 'receipt_compact',
  receiptOneLine: 'receipt_one_line',
  checkoutSettings: 'checkout_settings',
  activeVouchers: 'active_vouchers',
} as const

export const useSettingsStore = defineStore('settings', () => {
  const scopeMutations = new SettingsScopeMutations()
  const storeScopeVersion = ref(0)
  const loaded = ref(false)
  const storeName = ref('POSIR - POS Kasir Pintar')
  const storeOwner = ref('')
  const storeLogo = ref<string | null>(null) // ref media://<id>
  const storeLogoUrl = ref<string | null>(null)
  const storeLogoConfigured = ref(false)
  const loginEnabled = ref(false) // DEFAULT: tanpa login
  const pinHash = ref<string | null>(null)
  const deviceId = ref('')
  const theme = ref<'light' | 'dark'>('light')
  const splashEnabled = ref(false) // DEFAULT: splash mati
  const splashBg = ref<SplashBg>('brand') // DEFAULT: warna brand
  const qrisPayload = ref<string | null>(null) // string EMV QRIS statis hasil decode
  const qrisDynamic = ref(false) // DEFAULT: off — nominal QRIS di-inject otomatis
  const receiptLogo = ref<string | null>(null)
  const receiptLogoUrl = ref<string | null>(null)
  const receiptHeader = ref('')
  const receiptFooter = ref('')
  const receiptCompact = ref(false)
  const receiptOneLine = ref(false)
  const receiptShowBrand = ref(true)
  const receiptShowAddress = ref(true)
  const receiptShowPhone = ref(true)
  const receiptShowCashier = ref(true)
  const receiptShowCustomer = ref(true)
  const receiptShowPaymentMethod = ref(true)
  const receiptShowDiscount = ref(true)
  const receiptShowTax = ref(true)
  const defaultCheckoutSettings: PosCheckoutSettings = {
    tax_enabled: false, tax_type: 'ppn', tax_rate_bps: 1100,
    rounding_enabled: false, rounding_unit: 100, rounding_mode: 'down',
    payment_methods: { cash: true, qris: true, transfer: true, edc: true },
  }
  const checkoutSettings = ref<PosCheckoutSettings>({ ...defaultCheckoutSettings, payment_methods: { ...defaultCheckoutSettings.payment_methods } })
  const activeVouchers = ref<PosVoucher[]>([])

  const hasPin = computed(() => !!pinHash.value)
  // Prefix pendek nomor struk, diturunkan dari device UUID (biar struk tetap ringkas).
  const devicePrefix = computed(() => devicePrefixOf(deviceId.value))

  function repo() {
    return new SettingsRepository(getDb())
  }

  async function load() {
    const all = await repo().getAll()
    const savedName = all[KEYS.storeName]
    storeName.value = !savedName || savedName === 'Carubra POS'
      ? 'POSIR - POS Kasir Pintar'
      : savedName
    if (savedName === 'Carubra POS') {
      await repo().set(KEYS.storeName, storeName.value)
    }
    storeOwner.value = all[KEYS.storeOwner] || ''
    storeLogo.value = all[KEYS.storeLogo] || null
    storeLogoUrl.value = all[KEYS.storeLogoUrl] || null
    storeLogoConfigured.value = all[KEYS.storeLogoConfigured] === '1'
    loginEnabled.value = all[KEYS.loginEnabled] === '1'
    pinHash.value = all[KEYS.pinHash] || null
    theme.value = all[KEYS.theme] === 'dark' ? 'dark' : 'light'
    // Splash: default mati; aktif hanya bila di-set '1'. bg default 'brand'.
    splashEnabled.value = all[KEYS.splashEnabled] === '1'
    const bg = all[KEYS.splashBg]
    splashBg.value = bg === 'light' || bg === 'dark' ? bg : 'brand'
    qrisPayload.value = all[KEYS.qrisPayload] || null
    qrisDynamic.value = all[KEYS.qrisDynamic] === '1'
    receiptLogo.value = all[KEYS.receiptLogo] || null
    receiptLogoUrl.value = all[KEYS.receiptLogoUrl] || null
    receiptHeader.value = all[KEYS.receiptHeader] || ''
    receiptFooter.value = all[KEYS.receiptFooter] || ''
    receiptCompact.value = all[KEYS.receiptCompact] === '1'
    receiptOneLine.value = all[KEYS.receiptOneLine] === '1'
    receiptShowBrand.value = all[KEYS.receiptShowBrand] !== '0'
    receiptShowAddress.value = all[KEYS.receiptShowAddress] !== '0'
    receiptShowPhone.value = all[KEYS.receiptShowPhone] !== '0'
    receiptShowCashier.value = all[KEYS.receiptShowCashier] !== '0'
    receiptShowCustomer.value = all[KEYS.receiptShowCustomer] !== '0'
    receiptShowPaymentMethod.value = all[KEYS.receiptShowPayment] !== '0'
    receiptShowDiscount.value = all[KEYS.receiptShowDiscount] !== '0'
    receiptShowTax.value = all[KEYS.receiptShowTax] !== '0'
    try { checkoutSettings.value = normalizeCheckoutSettings(JSON.parse(all[KEYS.checkoutSettings] || 'null')) } catch { checkoutSettings.value = normalizeCheckoutSettings(null) }
    try { activeVouchers.value = normalizeVouchers(JSON.parse(all[KEYS.activeVouchers] || '[]')) } catch { activeVouchers.value = [] }
    receiptCompact.value = all[KEYS.receiptCompact] === '1'
    receiptOneLine.value = all[KEYS.receiptOneLine] === '1'
    receiptShowBrand.value = all[KEYS.receiptShowBrand] !== '0'

    // device_id dibuat sekali: UUID v7 (timestamp-based, unik lintas device).
    // Nilai lama yang pendek (< 36 char, sebelum v0.1 rilis) di-upgrade ke v7.
    deviceId.value = all[KEYS.deviceId] || ''
    if (!deviceId.value || deviceId.value.length < 36) {
      deviceId.value = deviceUuid()
      await repo().set(KEYS.deviceId, deviceId.value)
    }
    applyTheme()
    loaded.value = true
  }

  async function activateStoreScope(fromStoreId: string | null, toStoreId: string) {
    return scopeMutations.run(async () => {
      storeScopeVersion.value++
      const all = await repo().getAll()
      const scopedKeys = [KEYS.storeName, KEYS.storeOwner, KEYS.storeLogo, KEYS.storeLogoUrl, KEYS.storeLogoConfigured, KEYS.qrisPayload, KEYS.qrisDynamic,
        KEYS.receiptHeader, KEYS.receiptFooter, KEYS.receiptShowAddress, KEYS.receiptShowPhone,
        KEYS.receiptShowCashier, KEYS.receiptShowCustomer, KEYS.receiptShowPayment,
        KEYS.receiptShowDiscount, KEYS.receiptShowTax,
        KEYS.receiptCompact, KEYS.receiptOneLine, KEYS.receiptShowBrand,
        KEYS.receiptLogo, KEYS.receiptLogoUrl, KEYS.checkoutSettings, KEYS.activeVouchers] as const
      const patch: Record<string, string> = {}
      if (fromStoreId) for (const key of scopedKeys) {
        const value = all[key]
        if (value !== undefined) patch[`${key}:store:${fromStoreId}`] = value
      }
      if (Object.keys(patch).length) await repo().setMany(patch)
      const target = await repo().getAll()
      const scoped: Record<string, string> = {}
      for (const key of scopedKeys) {
        const value = target[`${key}:store:${toStoreId}`]
        scoped[key] = value ?? (key === KEYS.storeName ? 'POSIR - POS Kasir Pintar' : key === KEYS.checkoutSettings ? JSON.stringify(normalizeCheckoutSettings(null)) : key === KEYS.activeVouchers ? '[]' : '')
      }
      await repo().setMany(scoped)
      storeName.value = scoped[KEYS.storeName]
      storeOwner.value = scoped[KEYS.storeOwner]
      storeLogo.value = scoped[KEYS.storeLogo] || null
      storeLogoUrl.value = scoped[KEYS.storeLogoUrl] || null
      storeLogoConfigured.value = scoped[KEYS.storeLogoConfigured] === '1'
      qrisPayload.value = scoped[KEYS.qrisPayload] || null
      qrisDynamic.value = scoped[KEYS.qrisDynamic] === '1'
      receiptHeader.value = scoped[KEYS.receiptHeader]
      receiptFooter.value = scoped[KEYS.receiptFooter]
      receiptShowAddress.value = scoped[KEYS.receiptShowAddress] !== '0'
      receiptShowPhone.value = scoped[KEYS.receiptShowPhone] !== '0'
      receiptShowCashier.value = scoped[KEYS.receiptShowCashier] !== '0'
      receiptShowCustomer.value = scoped[KEYS.receiptShowCustomer] !== '0'
      receiptShowPaymentMethod.value = scoped[KEYS.receiptShowPayment] !== '0'
      receiptShowDiscount.value = scoped[KEYS.receiptShowDiscount] !== '0'
      receiptShowTax.value = scoped[KEYS.receiptShowTax] !== '0'
      receiptShowBrand.value = scoped[KEYS.receiptShowBrand] !== '0'
      receiptCompact.value = scoped[KEYS.receiptCompact] === '1'
      receiptOneLine.value = scoped[KEYS.receiptOneLine] === '1'
      receiptLogoUrl.value = target[`${KEYS.receiptLogoUrl}:store:${toStoreId}`] || null
      receiptLogo.value = target[`${KEYS.receiptLogo}:store:${toStoreId}`] || null
      checkoutSettings.value = normalizeCheckoutSettings(JSON.parse(scoped[KEYS.checkoutSettings]))
      activeVouchers.value = normalizeVouchers(JSON.parse(scoped[KEYS.activeVouchers]))
    })
  }

  async function applyCloudQris(payload: string | null, expectedVersion = storeScopeVersion.value): Promise<boolean> {
    const result = await scopeMutations.apply(expectedVersion, () => storeScopeVersion.value, async () => {
      const disableDynamic = !payload && qrisDynamic.value
      await repo().setMany({
        [KEYS.qrisPayload]: payload ?? '',
        ...(disableDynamic ? { [KEYS.qrisDynamic]: '0' } : {}),
      })
      qrisPayload.value = payload
      if (disableDynamic) qrisDynamic.value = false
    })
    return result.applied
  }

  function cloudReceiptSettings(): PosStoreSettings['receipt_settings'] {
    return {
      show_store_address: receiptShowAddress.value,
      show_store_phone: receiptShowPhone.value,
      show_cashier_name: receiptShowCashier.value,
      show_customer_name: receiptShowCustomer.value,
      show_payment_method: receiptShowPaymentMethod.value,
      show_discount: receiptShowDiscount.value,
      show_tax: receiptShowTax.value,
      show_store_name: receiptShowBrand.value,
      compact: receiptCompact.value,
      one_line: receiptOneLine.value,
      header_text: receiptHeader.value,
      footer_text: receiptFooter.value,
    }
  }

  async function applyCloudReceipt(value: PosStoreSettings['receipt_settings'], expectedVersion = storeScopeVersion.value): Promise<boolean> {
    const result = await scopeMutations.apply(expectedVersion, () => storeScopeVersion.value, async () => {
      await repo().setMany({
        [KEYS.receiptHeader]: value.header_text,
        [KEYS.receiptFooter]: value.footer_text,
        [KEYS.receiptShowAddress]: value.show_store_address ? '1' : '0',
        [KEYS.receiptShowPhone]: value.show_store_phone ? '1' : '0',
        [KEYS.receiptShowCashier]: value.show_cashier_name ? '1' : '0',
        [KEYS.receiptShowCustomer]: value.show_customer_name ? '1' : '0',
        [KEYS.receiptShowPayment]: value.show_payment_method ? '1' : '0',
        [KEYS.receiptShowDiscount]: value.show_discount ? '1' : '0',
        [KEYS.receiptShowTax]: value.show_tax ? '1' : '0',
        [KEYS.receiptShowBrand]: value.show_store_name ? '1' : '0',
        [KEYS.receiptCompact]: value.compact ? '1' : '0',
        [KEYS.receiptOneLine]: value.one_line ? '1' : '0',
      })
      receiptShowAddress.value = value.show_store_address
      receiptShowPhone.value = value.show_store_phone
      receiptShowCashier.value = value.show_cashier_name
      receiptShowCustomer.value = value.show_customer_name
      receiptShowPaymentMethod.value = value.show_payment_method
      receiptShowDiscount.value = value.show_discount
      receiptShowTax.value = value.show_tax
      receiptShowBrand.value = value.show_store_name
      receiptCompact.value = value.compact
      receiptOneLine.value = value.one_line
      receiptHeader.value = value.header_text
      receiptFooter.value = value.footer_text
    })
    return result.applied
  }

  async function applyCloudReceiptLogo(url: string | null, expectedVersion = storeScopeVersion.value): Promise<boolean> {
    const logo = await resolveCloudReceiptLogo(url, receiptLogoUrl.value, receiptLogo.value)
    const result = await scopeMutations.apply(expectedVersion, () => storeScopeVersion.value, async () => {
      if (logo.url === receiptLogoUrl.value && logo.data === receiptLogo.value) return
      // Persist URL + bytes together only after fetch/decode and scope check.
      await repo().setMany({
        [KEYS.receiptLogoUrl]: logo.url ?? '',
        [KEYS.receiptLogo]: logo.data ?? '',
      })
      receiptLogoUrl.value = logo.url
      receiptLogo.value = logo.data
    })
    return result.applied
  }

  function normalizeCheckoutSettings(value: unknown): PosCheckoutSettings {
    if (!value || typeof value !== 'object') return { ...defaultCheckoutSettings, payment_methods: { ...defaultCheckoutSettings.payment_methods } }
    const raw = value as Partial<PosCheckoutSettings>
    const methods = raw.payment_methods ?? defaultCheckoutSettings.payment_methods
    const payment_methods = { cash: !!methods.cash, qris: !!methods.qris, transfer: !!methods.transfer, edc: !!methods.edc }
    if (!Object.values(payment_methods).some(Boolean)) payment_methods.cash = true
    return {
      tax_enabled: !!raw.tax_enabled,
      tax_type: raw.tax_type === 'pb1' ? 'pb1' : 'ppn',
      tax_rate_bps: Number.isInteger(raw.tax_rate_bps) ? Math.max(0, Math.min(10000, raw.tax_rate_bps!)) : 1100,
      rounding_enabled: !!raw.rounding_enabled,
      rounding_unit: raw.rounding_unit === 10 ? 10 : 100,
      rounding_mode: raw.rounding_mode === 'up' ? 'up' : 'down',
      payment_methods,
    }
  }

  function normalizeVouchers(value: unknown): PosVoucher[] {
    if (!Array.isArray(value)) return []
    return value.filter((item): item is PosVoucher => !!item && typeof item === 'object' && typeof item.code === 'string' && typeof item.name === 'string' && (item.discount_type === 'amount' || item.discount_type === 'percentage') && Number.isSafeInteger(item.discount_value) && item.discount_value >= 0 && Number.isSafeInteger(item.min_subtotal) && item.min_subtotal >= 0 && typeof item.active === 'boolean')
  }

  async function applyCloudCheckout(value: PosStoreSettings['checkout_settings'], vouchers: PosVoucher[] | undefined, expectedVersion = storeScopeVersion.value): Promise<boolean> {
    const normalized = normalizeCheckoutSettings(value)
    const voucherSnapshot = normalizeVouchers(vouchers ?? [])
    const result = await scopeMutations.apply(expectedVersion, () => storeScopeVersion.value, async () => {
      await repo().setMany({ [KEYS.checkoutSettings]: JSON.stringify(normalized), [KEYS.activeVouchers]: JSON.stringify(voucherSnapshot) })
      checkoutSettings.value = normalized
      activeVouchers.value = voucherSnapshot
    })
    return result.applied
  }

  function applyTheme() {
    document.documentElement.classList.toggle('dark', theme.value === 'dark')
  }

  async function setProfile(name: string, owner: string) {
    return scopeMutations.run(async () => {
      await repo().setMany({ [KEYS.storeName]: name, [KEYS.storeOwner]: owner })
      storeName.value = name
      storeOwner.value = owner
    })
  }

  async function setLogo(ref_: string | null) {
    return scopeMutations.run(async () => {
      const remoteUrl = ref_ && /^https?:\/\//i.test(ref_) ? ref_ : ''
      await repo().setMany({
        [KEYS.storeLogo]: ref_ ?? '',
        [KEYS.storeLogoUrl]: remoteUrl,
      })
      storeLogo.value = ref_
      storeLogoUrl.value = remoteUrl || null
    })
  }

  async function applyCloudStoreProfile(profile: StoreProfile, expectedVersion = storeScopeVersion.value): Promise<boolean> {
    const result = await scopeMutations.apply(expectedVersion, () => storeScopeVersion.value, async () => {
      await repo().setMany({
        [KEYS.storeName]: profile.name,
        [KEYS.storeOwner]: profile.owner_name ?? '',
        [KEYS.storeLogoUrl]: profile.logo_url ?? '',
        [KEYS.storeLogoConfigured]: profile.logo_configured ? '1' : '0',
        ...(profile.logo_url ? { [KEYS.storeLogo]: profile.logo_url } : {}),
        ...(profile.logo_configured && !profile.logo_url ? { [KEYS.storeLogo]: '' } : {}),
      })
      storeName.value = profile.name
      storeOwner.value = profile.owner_name ?? ''
      storeLogoUrl.value = profile.logo_url
      storeLogoConfigured.value = profile.logo_configured
      if (profile.logo_url) storeLogo.value = profile.logo_url
      else if (profile.logo_configured) storeLogo.value = null
    })
    return result.applied
  }

  async function setSplash(opts: { enabled?: boolean; bg?: SplashBg }) {
    const patch: Record<string, string> = {}
    if (opts.enabled !== undefined) {
      splashEnabled.value = opts.enabled
      patch[KEYS.splashEnabled] = opts.enabled ? '1' : '0'
    }
    if (opts.bg !== undefined) {
      splashBg.value = opts.bg
      patch[KEYS.splashBg] = opts.bg
    }
    if (Object.keys(patch).length) await repo().setMany(patch)
  }

  async function setReceiptOptions(
    opts: { logo?: string | null; header?: string; footer?: string; compact?: boolean; oneLine?: boolean; showBrand?: boolean },
    expectedVersion = storeScopeVersion.value,
  ): Promise<boolean> {
    const patch: Record<string, string> = {}
    if (opts.logo !== undefined) patch[KEYS.receiptLogo] = opts.logo ?? ''
    if (opts.header !== undefined) patch[KEYS.receiptHeader] = opts.header.slice(0, 100)
    if (opts.footer !== undefined) patch[KEYS.receiptFooter] = opts.footer.slice(0, 100)
    if (opts.compact !== undefined) patch[KEYS.receiptCompact] = opts.compact ? '1' : '0'
    if (opts.oneLine !== undefined) patch[KEYS.receiptOneLine] = opts.oneLine ? '1' : '0'
    if (opts.showBrand !== undefined) patch[KEYS.receiptShowBrand] = opts.showBrand ? '1' : '0'
    if (!Object.keys(patch).length) return true
    const result = await scopeMutations.apply(expectedVersion, () => storeScopeVersion.value, async () => {
      await repo().setMany(patch)
      if (opts.logo !== undefined) receiptLogo.value = opts.logo
      if (opts.header !== undefined) receiptHeader.value = patch[KEYS.receiptHeader]!
      if (opts.footer !== undefined) receiptFooter.value = patch[KEYS.receiptFooter]!
      if (opts.compact !== undefined) receiptCompact.value = opts.compact
      if (opts.oneLine !== undefined) receiptOneLine.value = opts.oneLine
      if (opts.showBrand !== undefined) receiptShowBrand.value = opts.showBrand
    })
    return result.applied
  }

  async function setQris(payload: string | null) {
    return scopeMutations.run(async () => {
      const disableDynamic = !payload && qrisDynamic.value
      await repo().setMany({
        [KEYS.qrisPayload]: payload ?? '',
        ...(disableDynamic ? { [KEYS.qrisDynamic]: '0' } : {}),
      })
      qrisPayload.value = payload
      if (disableDynamic) qrisDynamic.value = false
    })
  }

  async function setQrisDynamic(enabled: boolean) {
    return scopeMutations.run(async () => {
      await repo().set(KEYS.qrisDynamic, enabled ? '1' : '0')
      qrisDynamic.value = enabled
    })
  }

  async function setLoginEnabled(enabled: boolean) {
    loginEnabled.value = enabled
    await repo().set(KEYS.loginEnabled, enabled ? '1' : '0')
  }

  async function setPinHash(hash: string | null) {
    pinHash.value = hash
    await repo().set(KEYS.pinHash, hash ?? '')
  }

  async function toggleTheme() {
    theme.value = theme.value === 'dark' ? 'light' : 'dark'
    applyTheme()
    await repo().set(KEYS.theme, theme.value)
  }

  return {
    loaded,
    storeName,
    storeOwner,
    storeLogo,
    storeLogoUrl,
    storeLogoConfigured,
    loginEnabled,
    pinHash,
    deviceId,
    theme,
    splashEnabled,
    splashBg,
    qrisPayload,
    qrisDynamic,
    checkoutSettings,
    activeVouchers,
    storeScopeVersion,
    receiptLogo,
    receiptHeader,
    receiptFooter,
    receiptCompact,
    receiptOneLine,
    receiptShowBrand,
    receiptShowAddress,
    receiptShowPhone,
    receiptShowCashier,
    receiptShowCustomer,
    receiptShowPaymentMethod,
    receiptShowDiscount,
    receiptShowTax,
    hasPin,
    devicePrefix,
    load,
    setProfile,
    setLogo,
    setSplash,
    setQris,
    setReceiptOptions,
    setQrisDynamic,
    activateStoreScope,
    applyCloudQris,
    applyCloudStoreProfile,
    applyCloudReceipt,
    applyCloudReceiptLogo,
    applyCloudCheckout,
    receiptLogoUrl,
    cloudReceiptSettings,
    setLoginEnabled,
    setPinHash,
    toggleTheme,
  }
})
