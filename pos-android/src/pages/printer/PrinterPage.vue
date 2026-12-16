<script setup lang="ts">
import { computed, ref, onMounted, watch } from 'vue'
import { useSettingsStore } from '@/stores/settings'
import { downscale } from '@/lib/image'
import { Capacitor } from '@capacitor/core'
import AppHeader from '@/components/layout/AppHeader.vue'
import { Card, CardContent } from '@/components/ui/card'
import { Button } from '@/components/ui/button'
import { Badge } from '@/components/ui/badge'
import {
  Printer, CheckCircle2, XCircle, Bluetooth, Usb, Loader2, RefreshCw, Trash2, Check,
} from 'lucide-vue-next'
import { capabilities } from '@/services/capabilities/registry'
import type { PrinterCapability } from '@/services/capabilities/registry'
import { usePrinterStore } from '@/stores/printer'
import type { PrinterConnection, DiscoveredPrinter } from '@/services/capabilities/printers/transport'
import { formatDateTime, nowMs } from '@/lib/datetime'
import { storeToRefs } from 'pinia'
import { useAccountStore } from '@/stores/account'

const isNative = Capacitor.isNativePlatform()
const printer = usePrinterStore()
const settings = useSettingsStore()
const account = useAccountStore()
const canEditSharedReceipt = computed(() => !account.isAuthenticated || account.currentStore?.role === 'owner')
const logo = ref<string | null>(null)
const header = ref('')
const footer = ref('')
const compact = ref(false)
const oneLine = ref(false)
const showBrand = ref(true)
const showAddress = ref(true)
const showPhone = ref(true)
const showCashier = ref(true)
const showCustomer = ref(true)
const showPayment = ref(true)
const showDiscount = ref(true)
const showTax = ref(true)
const saving = ref(false)
const configMessage = ref('')
const receiptSyncState = ref<'local' | 'loading' | 'synced' | 'error'>('local')
const receiptSyncError = ref('')
let receiptSyncRequest = 0
const logoInput = ref<HTMLInputElement | null>(null)
const logoChanged = ref(false)
const removeLogo = ref(false)
const logoDraftStoreId = ref<string | null>(null)
const logoDraftScopeVersion = ref<number | null>(null)
const formStoreId = ref<string | null>(null)
const formScopeVersion = ref(0)
const formInitialized = ref(false)

function hydrateReceiptForm() {
  logo.value = settings.receiptLogo
  header.value = settings.receiptHeader
  footer.value = settings.receiptFooter
  compact.value = settings.receiptCompact
  oneLine.value = settings.receiptOneLine
  showBrand.value = settings.receiptShowBrand
  showAddress.value = settings.receiptShowAddress
  showPhone.value = settings.receiptShowPhone
  showCashier.value = settings.receiptShowCashier
  showCustomer.value = settings.receiptShowCustomer
  showPayment.value = settings.receiptShowPaymentMethod
  showDiscount.value = settings.receiptShowDiscount
  showTax.value = settings.receiptShowTax
}

watch(() => [account.isAuthenticated, account.currentStoreId, settings.storeScopeVersion] as const, ([authenticated, storeId]) => {
  if (!formInitialized.value) return
  // Switching outlet while this page stays mounted must discard the previous
  // outlet's unsaved form draft instead of saving it into the new outlet.
  formStoreId.value = storeId
  formScopeVersion.value = settings.storeScopeVersion
  hydrateReceiptForm()
  logoChanged.value = false
  removeLogo.value = false
  logoDraftStoreId.value = null
  logoDraftScopeVersion.value = null
  configMessage.value = ''
  void loadCloudReceiptSettings(authenticated, storeId)
})

function sameStoreScope(storeId: string, scopeVersion: number) {
  return account.currentStoreId === storeId && settings.storeScopeVersion === scopeVersion
}

function requireStoreScope(storeId: string, scopeVersion: number) {
  if (!sameStoreScope(storeId, scopeVersion)) {
    throw new Error('Outlet berubah saat menyimpan struk. Buka ulang pengaturan outlet tujuan.')
  }
}

async function loadCloudReceiptSettings(
  authenticated = account.isAuthenticated,
  storeId = account.currentStoreId,
) {
  const request = ++receiptSyncRequest
  const scopeVersion = settings.storeScopeVersion
  receiptSyncError.value = ''

  if (!authenticated) {
    receiptSyncState.value = 'local'
    return
  }
  if (!storeId) {
    receiptSyncState.value = 'error'
    receiptSyncError.value = 'Pilih outlet sebelum memuat pengaturan struk bersama.'
    return
  }

  receiptSyncState.value = 'loading'
  try {
    const cloud = await account.api.posSettings(storeId)
    if (request !== receiptSyncRequest) return
    requireStoreScope(storeId, scopeVersion)
    if (String(cloud.store_id) !== storeId) {
      throw new Error('Server mengirim pengaturan struk dari outlet berbeda. Data lokal tidak diubah.')
    }
    if (!(await settings.applyCloudQris(cloud.qris_payload, scopeVersion))) {
      requireStoreScope(storeId, scopeVersion)
    }
    if (!(await settings.applyCloudReceipt(cloud.receipt_settings, scopeVersion))) {
      requireStoreScope(storeId, scopeVersion)
    }
    if (!(await settings.applyCloudReceiptLogo(cloud.receipt_logo_url, scopeVersion))) {
      requireStoreScope(storeId, scopeVersion)
    }
    if (!(await settings.applyCloudCheckout(cloud.checkout_settings, cloud.active_vouchers, scopeVersion))) {
      requireStoreScope(storeId, scopeVersion)
    }
    requireStoreScope(storeId, scopeVersion)
    if (request !== receiptSyncRequest) return
    hydrateReceiptForm()
    receiptSyncState.value = 'synced'
  } catch (error) {
    if (request !== receiptSyncRequest || !sameStoreScope(storeId, scopeVersion)) return
    receiptSyncState.value = 'error'
    receiptSyncError.value = error instanceof Error
      ? error.message
      : 'Pengaturan struk belum berhasil dimuat dari cloud.'
  }
}

async function chooseLogo(event: Event) {
  const storeId = account.currentStoreId
  const scopeVersion = settings.storeScopeVersion
  const input = event.target as HTMLInputElement
  const file = input.files?.[0]
  input.value = ''
  if (!file) return
  if (!['image/png', 'image/jpeg'].includes(file.type) || file.size > 1024 * 1024) {
    configMessage.value = 'Pilih PNG/JPG maksimal 1 MB.'
    return
  }
  try {
    const url = await new Promise<string>((resolve, reject) => {
      const reader = new FileReader()
      reader.onload = () => resolve(String(reader.result))
      reader.onerror = () => reject(new Error('Gagal membaca logo'))
      reader.readAsDataURL(file)
    })
    const result = await downscale(url, { maxDim: 384, mime: 'image/png' })
    if (account.isAuthenticated && (!storeId || !sameStoreScope(storeId, scopeVersion))) {
      throw new Error('Outlet berubah saat memilih logo. Buka ulang pengaturan struk.')
    }
    logo.value = `data:${result.mime};base64,${result.data}`
    logoChanged.value = true
    logoDraftStoreId.value = storeId
    logoDraftScopeVersion.value = scopeVersion
    removeLogo.value = false
    configMessage.value = ''
  } catch (e) { configMessage.value = e instanceof Error ? e.message : 'Gagal memuat logo.' }
}

function clearLogoDraft() {
  logo.value = null
  logoChanged.value = true
  removeLogo.value = true
  logoDraftStoreId.value = account.currentStoreId
  logoDraftScopeVersion.value = settings.storeScopeVersion
}

async function saveReceipt() {
  const storeId = account.currentStoreId
  const scopeVersion = settings.storeScopeVersion
  const authenticated = account.isAuthenticated
  saving.value = true
  try {
    if (authenticated && !canEditSharedReceipt.value) throw new Error('Hanya Owner yang dapat menyimpan pengaturan struk outlet.')
    const receipt = {
        ...settings.cloudReceiptSettings(),
        show_store_address: showAddress.value,
        show_store_phone: showPhone.value,
        show_cashier_name: showCashier.value,
        show_customer_name: showCustomer.value,
        show_payment_method: showPayment.value,
        show_discount: showDiscount.value,
        show_tax: showTax.value,
        show_store_name: showBrand.value,
        compact: compact.value,
        one_line: oneLine.value,
        header_text: header.value.trim(),
        footer_text: footer.value.trim(),
    }
    if (authenticated) {
      if (!storeId) throw new Error('Pilih outlet sebelum menyimpan pengaturan struk.')
      requireStoreScope(storeId, scopeVersion)
      if (formStoreId.value !== storeId || formScopeVersion.value !== scopeVersion) {
        throw new Error('Outlet berubah. Formulir dimuat ulang; periksa pengaturan sebelum menyimpan.')
      }
      if (logoChanged.value && (logoDraftStoreId.value !== storeId || logoDraftScopeVersion.value !== scopeVersion)) {
        throw new Error('Outlet berubah setelah logo dipilih. Pilih ulang logo untuk outlet ini sebelum menyimpan.')
      }
      const cloud = await account.api.updatePosSettings({ receipt_settings: receipt }, storeId)
      requireStoreScope(storeId, scopeVersion)
      if (String(cloud.store_id) !== storeId) throw new Error('Respons struk berasal dari outlet yang berbeda.')
      if (!(await settings.applyCloudReceipt(cloud.receipt_settings, scopeVersion))) requireStoreScope(storeId, scopeVersion)
      if (!(await settings.applyCloudReceiptLogo(cloud.receipt_logo_url, scopeVersion))) requireStoreScope(storeId, scopeVersion)
      if (logoChanged.value) {
        requireStoreScope(storeId, scopeVersion)
        const image = removeLogo.value ? null : await fetch(logo.value!).then((response) => response.blob())
        requireStoreScope(storeId, scopeVersion)
        const uploaded = removeLogo.value
          ? await account.api.uploadStoreReceiptLogo({ removeImage: true }, storeId)
          : await account.api.uploadStoreReceiptLogo({ image: image!, filename: `receipt-logo-${storeId}.png` }, storeId)
        requireStoreScope(storeId, scopeVersion)
        if (String(uploaded.store_id) !== storeId) throw new Error('Respons logo berasal dari outlet yang berbeda.')
        if (!(await settings.applyCloudReceiptLogo(uploaded.receipt_logo_url, scopeVersion))) requireStoreScope(storeId, scopeVersion)
      }
      requireStoreScope(storeId, scopeVersion)
      logo.value = settings.receiptLogo
    } else {
      if (account.isAuthenticated !== authenticated) throw new Error('Akun berubah saat menyimpan struk. Buka ulang pengaturan.')
      if (!(await settings.applyCloudReceipt(receipt, scopeVersion))) throw new Error('Outlet berubah saat menyimpan struk. Ulangi pada outlet tujuan.')
      if (account.isAuthenticated !== authenticated || settings.storeScopeVersion !== scopeVersion) {
        throw new Error('Akun atau outlet berubah saat menyimpan struk. Buka ulang pengaturan.')
      }
      if (!(await settings.setReceiptOptions({ logo: logo.value, header: header.value.trim(), footer: footer.value.trim(), compact: compact.value, oneLine: oneLine.value, showBrand: showBrand.value }, scopeVersion))) {
        throw new Error('Outlet berubah saat menyimpan logo struk. Ulangi pada outlet tujuan.')
      }
    }
    logoChanged.value = false
    removeLogo.value = false
    logoDraftStoreId.value = null
    logoDraftScopeVersion.value = null
    configMessage.value = 'Pengaturan struk tersimpan.'
  } catch (e) { configMessage.value = e instanceof Error ? e.message : 'Gagal menyimpan struk.' }
  finally { saving.value = false }
}
const {
  connection, deviceName, paperWidth, devices, scanning, error,
  transportAvailable, supportedConnections, selected,
} = storeToRefs(printer)

const cap = ref<PrinterCapability | null>(null)
const canPrint = ref(false)
const printing = ref(false)
const message = ref('')

const CONN_META: Record<PrinterConnection, { label: string; icon: unknown }> = {
  bluetooth: { label: 'Bluetooth', icon: Bluetooth },
  usb: { label: 'USB', icon: Usb },
}

const activeConn = ref<PrinterConnection>('bluetooth')

onMounted(async () => {
  cap.value = capabilities.get<PrinterCapability>('printer')
  await printer.load()
  if (!settings.loaded) await settings.load()
  const storeId = account.currentStoreId
  const scopeVersion = settings.storeScopeVersion
  formStoreId.value = storeId
  formScopeVersion.value = scopeVersion
  hydrateReceiptForm()
  formInitialized.value = true
  await loadCloudReceiptSettings(account.isAuthenticated, storeId)
  if (supportedConnections.value.length) activeConn.value = supportedConnections.value[0]
  await refreshCanPrint()
})

async function refreshCanPrint() {
  canPrint.value = await capabilities.has('printer')
}

async function scan(conn: PrinterConnection) {
  activeConn.value = conn
  await printer.scan(conn)
}

async function pick(d: DiscoveredPrinter) {
  await printer.select(d)
  await refreshCanPrint()
}

async function forget() {
  await printer.clear()
  await refreshCanPrint()
}

async function testPrint() {
  if (!cap.value || printing.value) return
  printing.value = true
  message.value = ''
  const w = paperWidth.value
  try {
    await cap.value.print({
      title: 'Test Print',
      logo: settings.receiptLogo,
      lines: [
        ...(settings.receiptShowBrand ? [{ text: settings.storeName, align: 'center' as const, bold: true, size: 'large' as const }] : []),
        ...(settings.receiptHeader ? [{ text: settings.receiptHeader, align: 'center' as const }] : []),
        { text: 'Struk Percobaan', align: 'center' },
        { text: '' },
        { text: formatDateTime(nowMs()), align: 'center' },
        { text: '-'.repeat(w), align: 'center' },
        { text: 'Printer berfungsi', align: 'center' },
        ...(settings.receiptFooter ? [{ text: settings.receiptFooter, align: 'center' as const }] : []),
      ],
    })
    message.value = 'Perintah cetak terkirim.'
  } catch (e) {
    message.value = e instanceof Error ? e.message : 'Gagal mencetak.'
  } finally {
    printing.value = false
  }
}
</script>

<template>
  <div>
    <AppHeader title="Printer" back />
    <div class="space-y-4 p-4">
      <!-- Status -->
      <Card>
        <CardContent class="flex items-center gap-3 p-4">
          <div class="flex size-11 items-center justify-center rounded-xl bg-primary/10 text-primary">
            <Printer class="size-5" />
          </div>
          <div class="flex-1">
            <p class="text-sm font-semibold">
              {{ isNative ? 'Printer Thermal (ESC/POS)' : 'Preview Web Printer' }}
            </p>
            <p class="text-xs text-muted-foreground">
              {{ isNative ? (selected ? deviceName : 'Belum ada printer dipilih') : 'Cetak via dialog browser' }}
            </p>
          </div>
          <Badge :variant="canPrint ? 'success' : 'secondary'" class="gap-1">
            <CheckCircle2 v-if="canPrint" class="size-3" />
            <XCircle v-else class="size-3" />
            {{ canPrint ? 'Siap' : 'Belum siap' }}
          </Badge>
        </CardContent>
      </Card>

      <!-- Native: setup printer thermal -->
      <template v-if="isNative">
        <!-- Transport belum terpasang -->
        <Card v-if="!transportAvailable">
          <CardContent class="space-y-1 p-4">
            <p class="text-sm font-semibold">Transport printer belum terpasang</p>
            <p class="text-xs text-muted-foreground">
              Layer software (encoder ESC/POS + pemilihan device) sudah siap. Plugin
              koneksi Bluetooth/USB akan diaktifkan pada update berikutnya — setelah
              itu tombol pindai & cetak di sini langsung berfungsi tanpa ubah alur.
            </p>
          </CardContent>
        </Card>

        <template v-else>
          <!-- Pilih koneksi + pindai -->
          <div class="flex gap-2">
            <Button
              v-for="c in supportedConnections"
              :key="c"
              :variant="activeConn === c ? 'default' : 'outline'"
              size="sm"
              class="flex-1 gap-1.5"
              :disabled="scanning"
              @click="scan(c)"
            >
              <component :is="CONN_META[c].icon" class="size-4" />
              {{ CONN_META[c].label }}
            </Button>
            <Button variant="outline" size="sm" :disabled="scanning" @click="scan(activeConn)">
              <Loader2 v-if="scanning" class="size-4 animate-spin" />
              <RefreshCw v-else class="size-4" />
            </Button>
          </div>

          <p v-if="error" class="px-1 text-xs text-destructive">{{ error }}</p>

          <!-- Hasil pindai -->
          <div v-if="devices.length" class="overflow-hidden rounded-xl border border-border">
            <button
              v-for="d in devices"
              :key="d.id"
              type="button"
              class="flex w-full items-center gap-3 border-b border-border px-4 py-3 text-left last:border-0 transition active:bg-accent"
              @click="pick(d)"
            >
              <component :is="CONN_META[d.connection].icon" class="size-4 text-muted-foreground" />
              <div class="min-w-0 flex-1">
                <p class="truncate text-sm font-medium">{{ d.name }}</p>
                <p class="truncate text-xs text-muted-foreground">{{ d.id }}</p>
              </div>
              <Check v-if="selected?.id === d.id" class="size-4 text-primary" />
            </button>
          </div>

          <!-- Printer terpilih -->
          <Card v-if="selected">
            <CardContent class="flex items-center gap-3 p-4">
              <component :is="CONN_META[connection ?? 'bluetooth'].icon" class="size-5 text-primary" />
              <div class="min-w-0 flex-1">
                <p class="truncate text-sm font-medium">{{ deviceName }}</p>
                <p class="text-xs text-muted-foreground">{{ CONN_META[connection ?? 'bluetooth'].label }}</p>
              </div>
              <Button variant="ghost" size="sm" class="text-destructive" @click="forget">
                <Trash2 class="size-4" />
              </Button>
            </CardContent>
          </Card>

          <!-- Lebar kertas -->
          <div class="flex items-center gap-2">
            <span class="text-sm text-muted-foreground">Lebar kertas</span>
            <div class="ml-auto flex gap-1.5">
              <Button
                :variant="paperWidth === 32 ? 'default' : 'outline'"
                size="sm"
                @click="printer.setWidth(32)"
              >58mm</Button>
              <Button
                :variant="paperWidth === 48 ? 'default' : 'outline'"
                size="sm"
                @click="printer.setWidth(48)"
              >80mm</Button>
            </div>
          </div>
        </template>
      </template>

      <Card>
        <CardContent class="space-y-4 p-4">
          <h2 class="font-semibold">Atur Struk</h2>
          <p class="text-xs text-muted-foreground">Isi struk tersinkron per outlet. Perangkat printer dan lebar kertas tetap tersimpan lokal.</p>
          <div class="flex items-center gap-2" aria-live="polite">
            <Badge :variant="receiptSyncState === 'error' ? 'destructive' : 'secondary'">
              <Loader2 v-if="receiptSyncState === 'loading'" class="mr-1 size-3 animate-spin" />
              {{ receiptSyncState === 'loading' ? 'Memuat pengaturan outlet' : receiptSyncState === 'synced' ? 'Struk tersinkron' : receiptSyncState === 'error' ? 'Sinkronisasi struk gagal' : 'Pengaturan lokal' }}
            </Badge>
            <Button
              v-if="account.isAuthenticated"
              type="button"
              variant="outline"
              size="sm"
              class="ml-auto min-h-12"
              :disabled="receiptSyncState === 'loading'"
              @click="loadCloudReceiptSettings()"
            >
              <RefreshCw class="mr-1 size-4" :class="receiptSyncState === 'loading' && 'animate-spin'" />
              Muat ulang
            </Button>
          </div>
          <p v-if="receiptSyncState === 'error'" class="text-sm text-destructive" role="alert">{{ receiptSyncError }}</p>
          <p v-else-if="receiptSyncState === 'local'" class="text-xs text-muted-foreground" role="status">Belum masuk ke outlet cloud; pengaturan ini hanya berlaku di perangkat ini.</p>
          <p v-else-if="receiptSyncState === 'synced' && account.currentStore?.role !== 'owner'" class="text-xs text-muted-foreground" role="status">Format struk ini dikelola Owner dan digunakan bersama oleh seluruh kasir di outlet.</p>
          <div class="space-y-2">
            <label for="receipt-logo" class="block text-sm font-medium">Logo struk (PNG/JPG, maksimal 1 MB)</label>
            <input id="receipt-logo" ref="logoInput" type="file" accept="image/png,image/jpeg" class="sr-only" :disabled="!canEditSharedReceipt" @change="chooseLogo" />
            <div class="flex items-center gap-3">
              <img v-if="logo" :src="logo" alt="Logo struk terpilih" class="size-16 object-contain" />
              <Button variant="outline" size="sm" :disabled="!canEditSharedReceipt" @click="logoInput?.click()">{{ logo ? 'Ganti logo' : 'Unggah logo' }}</Button>
              <Button v-if="logo" variant="ghost" size="sm" :disabled="!canEditSharedReceipt" @click="clearLogoDraft">Hapus logo</Button>
            </div>
          </div>
          <div class="space-y-1"><label for="receipt-header" class="block text-sm font-medium">Teks tambahan header (opsional)</label><input id="receipt-header" v-model="header" maxlength="100" :disabled="!canEditSharedReceipt" class="w-full rounded-md border bg-background px-3 py-2 text-sm" /><span class="text-xs text-muted-foreground">{{ header.length }}/100</span></div>
          <div class="space-y-1"><label for="receipt-footer" class="block text-sm font-medium">Pesan footer (opsional)</label><textarea id="receipt-footer" v-model="footer" maxlength="100" rows="2" :disabled="!canEditSharedReceipt" class="w-full rounded-md border bg-background px-3 py-2 text-sm" /><span class="text-xs text-muted-foreground">{{ footer.length }}/100</span></div>
          <div class="space-y-2 rounded-xl border border-border p-3"><p class="text-sm font-medium">Informasi yang dicetak</p><label class="flex items-center gap-3 text-sm"><input v-model="showAddress" type="checkbox" class="size-4" :disabled="!canEditSharedReceipt" /> Alamat outlet</label><label class="flex items-center gap-3 text-sm"><input v-model="showPhone" type="checkbox" class="size-4" :disabled="!canEditSharedReceipt" /> Telepon outlet</label><label class="flex items-center gap-3 text-sm"><input v-model="showCashier" type="checkbox" class="size-4" :disabled="!canEditSharedReceipt" /> Nama kasir</label><label class="flex items-center gap-3 text-sm"><input v-model="showCustomer" type="checkbox" class="size-4" :disabled="!canEditSharedReceipt" /> Nama pelanggan</label><label class="flex items-center gap-3 text-sm"><input v-model="showPayment" type="checkbox" class="size-4" :disabled="!canEditSharedReceipt" /> Metode pembayaran</label><label class="flex items-center gap-3 text-sm"><input v-model="showDiscount" type="checkbox" class="size-4" :disabled="!canEditSharedReceipt" /> Diskon</label><label class="flex items-center gap-3 text-sm"><input v-model="showTax" type="checkbox" class="size-4" :disabled="!canEditSharedReceipt" /> Pajak</label></div>
          <label class="flex items-center gap-3 text-sm"><input v-model="showBrand" type="checkbox" class="size-4" :disabled="!canEditSharedReceipt" /> Tampilkan teks “POSIR - POS Kasir Pintar”</label>
          <label class="flex items-center gap-3 text-sm"><input v-model="compact" type="checkbox" class="size-4" :disabled="!canEditSharedReceipt" /> Struk ringkas</label>
          <label class="flex items-center gap-3 text-sm"><input v-model="oneLine" type="checkbox" class="size-4" :disabled="!canEditSharedReceipt" /> Batasi nama produk satu baris</label>
          <div class="mx-auto max-w-80 space-y-1 overflow-hidden rounded-md border bg-white p-4 font-mono text-xs text-black" aria-label="Pratinjau struk langsung">
            <img v-if="logo" :src="logo" alt="Logo pratinjau" class="mx-auto max-h-24 max-w-full object-contain" />
            <p v-if="showBrand" class="text-center font-bold">{{ settings.storeName }}</p><p v-if="header" class="break-words text-center">{{ header }}</p>
            <div v-if="!compact" class="h-2"></div><p class="border-b border-dashed"></p><p>No : CONTOH-001</p><p>{{ formatDateTime(nowMs()) }}</p><p class="border-b border-dashed"></p>
            <p :class="oneLine ? 'truncate' : 'break-words'">Contoh Nama Produk Panjang Sekali</p><p class="text-right">1 x Rp10.000</p><p class="border-b border-dashed"></p><p class="text-right font-bold">TOTAL Rp10.000</p><p v-if="footer" class="break-words text-center">{{ footer }}</p><p class="text-center">Terima kasih</p>
          </div>
          <Button class="w-full" :disabled="saving || !canEditSharedReceipt" @click="saveReceipt">{{ saving ? 'Menyimpan…' : 'Simpan Pengaturan Struk' }}</Button>
          <p v-if="configMessage" role="status" class="text-sm">{{ configMessage }}</p>
        </CardContent>
      </Card>

      <!-- Test print -->
      <Button class="w-full" size="lg" :disabled="!canPrint || printing" @click="testPrint">
        <Loader2 v-if="printing" class="mr-1.5 size-4 animate-spin" />
        Test Print Struk
      </Button>
      <p v-if="message" class="px-1 text-center text-xs text-muted-foreground">{{ message }}</p>

      <p v-if="!isNative" class="px-1 text-xs text-muted-foreground">
        Di Android, printer thermal (Bluetooth/USB) akan tampil di sini untuk
        dipindai & dipilih. Di web, cetak memakai dialog browser sebagai preview.
      </p>
    </div>
  </div>
</template>
