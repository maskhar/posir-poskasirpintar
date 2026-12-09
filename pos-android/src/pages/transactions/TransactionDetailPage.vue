<script setup lang="ts">
import { computed, onMounted, onUnmounted, ref } from 'vue'
import { useRoute, useRouter } from 'vue-router'
import AppHeader from '@/components/layout/AppHeader.vue'
import { Button } from '@/components/ui/button'
import { Badge } from '@/components/ui/badge'
import { Printer, Receipt, Loader2, CircleSlash, RefreshCw } from 'lucide-vue-next'
import { useSalesStore } from '@/stores/sales'
import { useSettingsStore } from '@/stores/settings'
import { useCashierStore } from '@/stores/cashier'
import { usePrinterStore } from '@/stores/printer'
import { capabilities } from '@/services/capabilities/registry'
import type { PrinterCapability } from '@/services/capabilities/registry'
import { buildReceipt } from '@/lib/receipt'
import { formatRupiah } from '@/lib/money'
import { formatDateTime, formatSafeDateTime } from '@/lib/datetime'
import { VOID_NON_CASH_RETURN_GUIDANCE } from '@/lib/voidReturnGuidance'
import { netCashForSale, settledTenderAmounts } from '@/services/paymentAllocations'
import type { Sale, SaleItem } from '@/db/types'
import { useAccountStore } from '@/stores/account'
import { useSyncStore } from '@/stores/sync'
import { Network } from '@capacitor/network'
import type { SaleVoidAudit, VoidApprovalRequest } from '@/services/api/client'
import { SaleRepository } from '@/repositories/sale.repo'
import { getDb } from '@/db/sqlite'
import { uuid } from '@/lib/uuid'
import { Input } from '@/components/ui/input'
import { Label } from '@/components/ui/label'
import { isSaleSyncVerified, saleNeedsSync } from '@/services/saleSyncStatus'

const route = useRoute()
const sales = useSalesStore()
const settings = useSettingsStore()
const account = useAccountStore()
const cashier = useCashierStore()
const sync = useSyncStore()
const router = useRouter()

const sale = ref<Sale | null>(null)
const items = ref<SaleItem[]>([])
const loading = ref(true)
const voidReason = ref('')
const ownerPassword = ref('')
const cashReturnedAmount = ref('0')
const approvalMode = ref<'owner_request' | 'owner_password'>('owner_request')
const approvalRequest = ref<VoidApprovalRequest | null>(null)
const pendingApprovals = ref<VoidApprovalRequest[]>([])
const voidPending = ref(false)
const voidPreflightBusy = ref(false)
const voidError = ref('')
const voidSuccess = ref('')
const voidAudit = ref<SaleVoidAudit | null>(null)
const online = ref(false)
const saleOutboxCount = ref(0)
const relatedSyncPendingCount = ref(0)
const saleSyncCheckError = ref('')
const saleSyncFailed = ref(false)
const saleSyncFailure = ref('')
const saleSyncBusy = ref(false)
let networkListener: { remove: () => Promise<void> } | null = null
let approvalPoll: ReturnType<typeof setInterval> | null = null
const isOnline = computed(() => online.value && navigator.onLine)
const saleSyncStatus = computed(() => ({
  saleDirty: sale.value?.dirty,
  saleOutboxCount: saleOutboxCount.value,
  relatedPendingCount: relatedSyncPendingCount.value,
  checkError: saleSyncCheckError.value,
}))
const saleSyncVerified = computed(() => !!sale.value && isSaleSyncVerified(saleSyncStatus.value))
const needsSaleSync = computed(() => !!sale.value && saleNeedsSync(saleSyncStatus.value))
const actorRole = computed(() => account.currentStore?.role ?? '')
const canVoid = computed(() => account.isAuthenticated && ['owner', 'cashier'].includes(actorRole.value))
const voidApprovalMethod = computed(() => actorRole.value === 'cashier' ? 'owner_password' as const : 'owner_confirmation' as const)
const isCashier = computed(() => actorRole.value === 'cashier')
const cashTenderAmount = computed(() => sale.value ? netCashForSale(sale.value) : null)
const pureCashVoid = computed(() => (cashTenderAmount.value ?? 0) > 0)
const maxCashReturn = computed(() => cashTenderAmount.value ?? 0)
const cashReturnValue = computed(() => Number(cashReturnedAmount.value))
const cashReturnValid = computed(() => Number.isSafeInteger(cashReturnValue.value) && cashReturnValue.value >= 0 && (pureCashVoid.value ? cashReturnValue.value <= maxCashReturn.value : cashReturnValue.value === 0))
const paymentAllocations = computed(() => sale.value ? settledTenderAmounts(sale.value) : null)
const voidRequestKey = computed(() => `posir:void-request:${account.currentStoreId}:${route.params.id}`)

const PAY_LABEL: Record<string, string> = { cash: 'Tunai', qris: 'QRIS', transfer: 'Transfer', edc: 'EDC', mixed: 'Pembayaran campuran', split: 'Pembayaran campuran' }

function modifierNames(snapshot: string): string {
  try { return (JSON.parse(snapshot || '[]') as { option_name?: string }[]).map((item) => item.option_name).filter(Boolean).join(', ') }
  catch { return '' }
}

function activityTime(value: Sale): number {
  if (value.status === 'open') return value.opened_at ?? value.created_at
  return value.sold_at ?? value.created_at
}

async function refreshSaleSyncState() {
  const id = sale.value?.id
  if (!id) return
  try {
    const rows = await getDb().query<{ status: 'pending' | 'failed'; last_error: string | null }>(
      `SELECT status, last_error FROM outbox
       WHERE entity = 'sales' AND entity_id = ? AND status IN ('pending', 'failed')`,
      [id],
    )
    saleOutboxCount.value = rows.length
    // ACK for the sale header is insufficient: backend pushes entities
    // independently. A sale can be accepted while items or its stock ledger
    // are still pending/rejected. Block Void until every related sync is clean.
    const related = await getDb().query<{ count: number }>(
      `SELECT
         (SELECT COUNT(*) FROM sale_items si
          WHERE si.sale_id = ? AND (si.dirty <> 0 OR EXISTS (
            SELECT 1 FROM outbox o WHERE o.entity = 'sale_items' AND o.entity_id = si.id AND o.status IN ('pending', 'failed')
          )))
         + (SELECT COUNT(*) FROM cashflow_entries cf
            WHERE cf.source = 'sale' AND cf.source_ref = ? AND cf.deleted_at IS NULL
              AND (cf.dirty <> 0 OR EXISTS (
                SELECT 1 FROM outbox o WHERE o.entity = 'cashflow_entries' AND o.entity_id = cf.id AND o.status IN ('pending', 'failed')
              )))
         + (SELECT COUNT(*) FROM products p
            WHERE p.id IN (SELECT DISTINCT si.product_id FROM sale_items si WHERE si.sale_id = ? AND si.product_id IS NOT NULL)
              AND (p.dirty <> 0 OR EXISTS (
                SELECT 1 FROM outbox o WHERE o.entity = 'products' AND o.entity_id = p.id AND o.status IN ('pending', 'failed')
              ))) AS count`,
      [id, id, id],
    )
    relatedSyncPendingCount.value = Number(related[0]?.count ?? 1)
    const failed = rows.find((row) => row.status === 'failed')
    saleSyncFailed.value = !!failed
    saleSyncFailure.value = failed?.last_error?.slice(0, 240) ?? ''
    saleSyncCheckError.value = ''
  } catch {
    saleSyncCheckError.value = 'Status antrean transaksi tidak dapat dibaca. Void ditahan demi keamanan.'
    saleOutboxCount.value = 1
    relatedSyncPendingCount.value = 1
    saleSyncFailed.value = false
    saleSyncFailure.value = ''
  }
}

async function reloadSale() {
  const res = await sales.getWithItems(String(route.params.id))
  sale.value = res.sale
  items.value = res.items
  await refreshSaleSyncState()
}

async function syncSaleBeforeVoid() {
  if (!sale.value || saleSyncBusy.value) return
  if (saleSyncFailed.value) {
    await router.push('/connect')
    return
  }
  if (!isOnline.value) {
    voidError.value = 'Hubungkan perangkat ke internet sebelum menyinkronkan transaksi.'
    return
  }
  if (!account.isAuthenticated || !account.currentStoreId) {
    voidError.value = 'Login dan pilih outlet asal sebelum menyinkronkan transaksi.'
    return
  }
  const storeId = account.currentStoreId
  saleSyncBusy.value = true
  voidError.value = ''
  voidSuccess.value = ''
  try {
    await sync.syncNow()
    if (account.currentStoreId !== storeId) throw new Error('Outlet berubah saat sinkronisasi. Buka ulang transaksi dari outlet asal.')
    await reloadSale()
    if (saleSyncVerified.value && sync.status === 'idle') {
      voidSuccess.value = 'Transaksi sudah diterima server. Periksa alasan dan nominal, lalu konfirmasi Void.'
    } else if (saleSyncFailed.value) {
      voidError.value = `Server menolak sinkronisasi transaksi${saleSyncFailure.value ? `: ${saleSyncFailure.value}` : ''}. Buka Sinkronisasi untuk memeriksa dan mencoba ulang.`
    } else if (sync.lastError) {
      voidError.value = `Sinkronisasi gagal: ${sync.lastError}`
    } else {
      voidError.value = 'Transaksi belum mendapat konfirmasi server. Periksa koneksi dan status Sinkronisasi.'
    }
  } catch (error) {
    try { await reloadSale() } catch { /* Keep the original sync error visible. */ }
    voidError.value = error instanceof Error ? `Sinkronisasi gagal: ${error.message}` : 'Sinkronisasi transaksi gagal.'
  } finally {
    saleSyncBusy.value = false
  }
}

onMounted(async () => {
  await reloadSale()
  await cashier.load()
  if (sale.value?.status === 'void' && account.isAuthenticated && (await Network.getStatus()).connected) {
    try {
      const audit = await account.api.saleVoid(sale.value.id)
      if (audit.sale_id === sale.value.id && audit.status === 'void') voidAudit.value = audit.void
    } catch { /* Keep transaction detail visible when audit endpoint is temporarily unavailable. */ }
  }
  if (sale.value?.status === 'completed' && account.isAuthenticated && (await Network.getStatus()).connected) {
    if (isCashier.value) {
      const requestId = localStorage.getItem(voidRequestKey.value)
      if (requestId) {
        try {
          approvalRequest.value = await account.api.voidApprovalRequest(requestId)
          if (approvalRequest.value.status !== 'pending') localStorage.removeItem(voidRequestKey.value)
        } catch { localStorage.removeItem(voidRequestKey.value) }
      }
    } else if (actorRole.value === 'owner') {
      await loadPendingApprovals()
    }
  }
  loading.value = false
  online.value = (await Network.getStatus()).connected
  networkListener = await Network.addListener('networkStatusChange', ({ connected }) => { online.value = connected })
  if (isCashier.value && approvalRequest.value?.status === 'pending') approvalPoll = setInterval(() => { void refreshApprovalRequest() }, 5000)
})

onUnmounted(() => { void networkListener?.remove(); if (approvalPoll) clearInterval(approvalPoll) })

async function refreshApprovalRequest() {
  if (!approvalRequest.value || !isOnline.value) return
  try {
    const updated = await account.api.voidApprovalRequest(approvalRequest.value.id)
    approvalRequest.value = updated
    if (updated.status === 'pending') return
    localStorage.removeItem(voidRequestKey.value)
    if (updated.status === 'approved' && sale.value) {
      const audit = await account.api.saleVoid(sale.value.id)
      if (audit.sale_id === sale.value.id && audit.status === 'void') {
        const persisted = await new SaleRepository(getDb()).applyVerifiedVoid(audit)
        voidAudit.value = audit.void
        sale.value = persisted
        voidSuccess.value = 'Void disetujui Owner dan tercatat di server.'
        await sales.load()
      }
    } else {
      voidSuccess.value = 'Permintaan Void ditolak Owner.'
    }
    if (approvalPoll) clearInterval(approvalPoll)
  } catch { /* Polling retries while the screen remains open. */ }
}

async function submitVoid() {
  if (!sale.value || voidPending.value || voidPreflightBusy.value || saleSyncBusy.value || sale.value.status !== 'completed') return
  voidError.value = ''
  voidSuccess.value = ''
  if (!isOnline.value) {
    voidError.value = 'Void perlu koneksi internet agar persetujuan dan pencatatan server terverifikasi.'
    return
  }
  if (!canVoid.value) {
    voidError.value = 'Akun ini tidak memiliki akses Void pada outlet aktif.'
    return
  }
  voidPreflightBusy.value = true
  try { await reloadSale() }
  catch {
    voidError.value = 'Status transaksi dan antrean lokal tidak dapat dibaca. Void ditahan demi keamanan.'
    return
  } finally { voidPreflightBusy.value = false }
  if (!sale.value || sale.value.status !== 'completed' || !saleSyncVerified.value) {
    voidError.value = 'Transaksi belum terkonfirmasi server atau masih memiliki antrean sinkronisasi. Sinkronkan sebelum Void.'
    return
  }
  const reason = voidReason.value.trim()
  if (reason.length < 3) {
    voidError.value = 'Alasan Void wajib diisi minimal 3 karakter.'
    return
  }
  if (isCashier.value && approvalMode.value === 'owner_request') {
    voidPending.value = true
    try {
      if (!cashReturnValid.value) throw new Error('Nominal uang tunai dikembalikan tidak valid.')
      const result = await account.api.requestVoidApproval(sale.value.id, { reason, idempotency_key: uuid(), cash_returned_amount: cashReturnValue.value })
      approvalRequest.value = result
      localStorage.setItem(voidRequestKey.value, result.id)
      voidSuccess.value = result.status === 'pending' ? 'Permintaan persetujuan terkirim ke Owner.' : `Permintaan sudah ${result.status}.`
      if (result.status === 'pending' && !approvalPoll) approvalPoll = setInterval(() => { void refreshApprovalRequest() }, 5000)
    } catch (e) {
      voidError.value = e instanceof Error ? e.message : 'Permintaan persetujuan gagal dikirim.'
    } finally { voidPending.value = false }
    return
  }
  if (voidApprovalMethod.value === 'owner_password' && approvalMode.value === 'owner_password' && !ownerPassword.value) {
    voidError.value = 'Masukkan password Owner untuk menyetujui Void.'
    return
  }
  if (!cashReturnValid.value) {
    voidError.value = pureCashVoid.value ? `Nominal maksimal Rp${maxCashReturn.value.toLocaleString('id-ID')}.` : 'Pengembalian tunai hanya tersedia untuk transaksi Tunai; nominal harus 0 untuk metode lain atau campuran.'
    return
  }
  voidPending.value = true
  try {
    const result = await account.api.voidSale(sale.value.id, {
      reason,
      approval_method: voidApprovalMethod.value,
      cash_returned_amount: cashReturnValue.value,
      ...(voidApprovalMethod.value === 'owner_password' ? { owner_password: ownerPassword.value } : {}),
    })
    if (result.sale_id !== sale.value.id || result.status !== 'void' || result.void?.reason !== reason) {
      throw new Error('Respons Void server tidak cocok dengan transaksi ini.')
    }
    const persisted = await new SaleRepository(getDb()).applyVerifiedVoid(result)
    voidAudit.value = result.void
    sale.value = persisted
    voidSuccess.value = 'Void terverifikasi server. Transaksi asal tetap tersimpan untuk audit dan laporan.'
    ownerPassword.value = ''
    await sales.load()
  } catch (e) {
    voidError.value = e instanceof Error ? e.message : 'Void gagal. Periksa koneksi dan status transaksi.'
  } finally {
    voidPending.value = false
  }
}

async function loadPendingApprovals() {
  try {
    const result = await account.api.voidApprovalRequests('pending')
    const rows = Array.isArray(result) ? result : result.requests
    pendingApprovals.value = rows.filter((request) => request.sale_id === sale.value?.id)
  } catch { /* Keep transaction accessible when approval inbox is unavailable. */ }
}

async function decideApproval(requestId: string, decision: 'approve' | 'reject', amount?: number) {
  if (!isOnline.value || voidPending.value || voidPreflightBusy.value || saleSyncBusy.value) return
  if (decision === 'approve') {
    voidPreflightBusy.value = true
    try { await reloadSale() }
    catch {
      voidError.value = 'Status transaksi dan antrean lokal tidak dapat dibaca. Persetujuan Void ditahan.'
      return
    } finally { voidPreflightBusy.value = false }
    if (!sale.value || sale.value.status !== 'completed' || !saleSyncVerified.value) {
      voidError.value = 'Transaksi belum terkonfirmasi server. Sinkronkan dahulu sebelum menyetujui Void.'
      return
    }
  }
  voidPending.value = true
  voidError.value = ''
  try {
    const result = await account.api.decideVoidApproval(requestId, decision, amount)
    const request = 'request' in result ? result.request : result
    pendingApprovals.value = pendingApprovals.value.filter((row) => row.id !== requestId)
    if (decision === 'approve' && 'void' in result && result.void && sale.value && result.void.sale_id === sale.value.id) {
      const persisted = await new SaleRepository(getDb()).applyVerifiedVoid(result.void)
      voidAudit.value = result.void.void
      sale.value = persisted
      voidSuccess.value = 'Void disetujui dan tercatat di server.'
      await sales.load()
    } else if (request.status === 'rejected') {
      voidSuccess.value = 'Permintaan Void ditolak.'
    } else if (decision === 'approve') {
      await loadPendingApprovals()
      voidSuccess.value = 'Permintaan Void disetujui.'
    }
  } catch (e) {
    voidError.value = e instanceof Error ? e.message : 'Keputusan Owner gagal disimpan.'
  } finally { voidPending.value = false }
}

async function printReceipt() {
  if (!sale.value) return
  const printer = capabilities.get<PrinterCapability>('printer')
  if (!printer) return
  await printer.print(
    buildReceipt(sale.value, items.value, {
      storeName: settings.storeName,
      storeOwner: settings.storeOwner,
      storeAddress: account.currentStore?.address,
      storePhone: account.currentStore?.phone,
      cashierName: account.user?.name,
      width: usePrinterStore().paperWidth,
      logo: settings.receiptLogo,
      header: settings.receiptHeader,
      footer: settings.receiptFooter,
      compact: settings.receiptCompact,
      oneLine: settings.receiptOneLine,
      showBrand: settings.receiptShowBrand,
      showStoreAddress: settings.receiptShowAddress,
      showStorePhone: settings.receiptShowPhone,
      showCashierName: settings.receiptShowCashier,
      showCustomerName: settings.receiptShowCustomer,
      showPaymentMethod: settings.receiptShowPaymentMethod,
      showDiscount: settings.receiptShowDiscount,
      showTax: settings.receiptShowTax,
    }),
  )
}
</script>

<template>
  <div>
    <AppHeader title="Detail Transaksi" :subtitle="sale?.number" back />

    <div v-if="loading" class="p-8 text-center text-sm text-muted-foreground">Memuat…</div>

    <div v-else-if="!sale" class="flex flex-col items-center gap-2 p-12 text-center text-muted-foreground">
      <Receipt class="size-10" />
      <p class="text-sm">Transaksi tidak ditemukan.</p>
    </div>

    <div v-else class="space-y-4 p-4">
      <!-- Info -->
      <div class="rounded-2xl border border-border bg-card p-4">
        <div class="flex items-center justify-between text-sm">
          <span class="text-muted-foreground">Nomor</span>
          <span class="font-medium">{{ sale.number }}</span>
        </div>
        <div class="mt-1.5 flex items-center justify-between text-sm">
          <span class="text-muted-foreground">{{ sale.status === 'open' ? 'Ditahan' : 'Waktu' }}</span>
          <span>{{ formatDateTime(activityTime(sale)) }}</span>
        </div>
        <div v-if="sale.status === 'open'" class="mt-1.5 flex items-center justify-between gap-3 text-sm">
          <span class="text-muted-foreground">Label</span>
          <span class="truncate text-right font-medium">{{ sale.open_bill_label ?? 'Tanpa label' }}</span>
        </div>
        <div v-if="sale.status !== 'open'" class="mt-1.5 flex items-center justify-between text-sm">
          <span class="text-muted-foreground">Metode</span>
          <span>{{ PAY_LABEL[sale.payment_method] ?? sale.payment_method }}</span>
        </div>
        <div v-if="sale.status !== 'open' && (sale.payment_method === 'mixed' || (paymentAllocations?.length ?? 0) > 1)" class="mt-1.5 space-y-1 rounded-lg bg-muted/40 p-2 text-xs">
          <div v-for="tender in paymentAllocations" :key="tender.method" class="flex justify-between"><span>{{ tender.method === 'cash' ? 'Tunai bersih (setelah kembalian)' : PAY_LABEL[tender.method] }}</span><span>{{ formatRupiah(tender.amount) }}</span></div>
          <p v-if="!paymentAllocations?.length" class="text-warning-foreground">Alokasi metode lama tidak tersedia; bagian tunai tidak dapat dipastikan.</p>
        </div>
        <div v-if="sale.customer_name" class="mt-1.5 flex items-center justify-between gap-3 text-sm">
          <span class="text-muted-foreground">Pelanggan</span>
          <span class="truncate text-right font-medium">{{ sale.customer_name }}</span>
        </div>
        <div v-if="sale.status === 'void' && sale.void_reason" class="mt-2 rounded-lg bg-destructive/10 p-3 text-xs">
          <p class="font-semibold text-destructive">VOID · {{ sale.void_reason }}</p>
          <p v-if="sale.voided_by_name_snapshot || sale.void_approver_name_snapshot" class="mt-1 text-muted-foreground">{{ sale.voided_by_name_snapshot ?? 'Kasir' }} · disetujui {{ sale.void_approver_name_snapshot ?? 'Owner' }}<span v-if="sale.voided_at"> · {{ formatSafeDateTime(sale.voided_at) }}</span></p>
        </div>
        <div v-if="sale.status === 'open'" class="mt-3">
          <Badge variant="warning">Open Bill</Badge>
        </div>
      </div>

      <!-- Item -->
      <div class="overflow-hidden rounded-2xl border border-border bg-card">
        <div class="divide-y divide-border">
          <div v-for="it in items" :key="it.id" class="flex items-start gap-3 p-3">
            <span class="mt-0.5 min-w-8 text-sm font-semibold tabular-nums text-muted-foreground">{{ it.qty }}×</span>
            <div class="min-w-0 flex-1">
              <p class="text-sm font-medium">{{ it.name_snapshot }}</p>
              <p v-if="it.origin === 'manual'" class="text-xs font-semibold text-warning-foreground">Input manual</p>
              <p v-if="it.modifier_total_snapshot" class="text-xs text-muted-foreground">{{ formatRupiah(it.price_snapshot + it.modifier_total_snapshot) }} termasuk variasi</p>
              <p v-else class="text-xs text-muted-foreground">{{ formatRupiah(it.price_snapshot) }}</p>
              <p v-if="modifierNames(it.modifiers_snapshot)" class="text-xs text-muted-foreground">{{ modifierNames(it.modifiers_snapshot) }}</p>
            </div>
            <span class="text-sm font-semibold">{{ formatRupiah(it.line_total) }}</span>
          </div>
        </div>
        <!-- Total -->
        <div class="space-y-1.5 border-t border-border bg-muted/30 p-4">
          <div class="flex justify-between text-sm">
            <span class="text-muted-foreground">Subtotal</span>
            <span>{{ formatRupiah(sale.subtotal) }}</span>
          </div>
          <div v-if="sale.discount > 0" class="flex justify-between text-sm">
            <span class="text-muted-foreground">Diskon</span>
            <span>-{{ formatRupiah(sale.discount) }}</span>
          </div>
          <div class="flex justify-between text-base font-bold">
            <span>Total</span>
            <span>{{ formatRupiah(sale.total) }}</span>
          </div>
          <div v-if="sale.status !== 'open'" class="flex justify-between text-sm">
            <span class="text-muted-foreground">Bayar</span>
            <span>{{ formatRupiah(sale.paid) }}</span>
          </div>
          <div v-if="sale.status !== 'open' && sale.change_due > 0" class="flex justify-between text-sm">
            <span class="text-muted-foreground">Kembalian</span>
            <span class="font-semibold text-success">{{ formatRupiah(sale.change_due) }}</span>
          </div>
        </div>
      </div>

      <Button v-if="sale.status !== 'open'" variant="outline" class="w-full gap-2" @click="printReceipt">
        <Printer class="size-4" /> Cetak Ulang Struk
      </Button>

      <section v-if="sale.status === 'completed' || sale.status === 'void'" class="space-y-4 rounded-2xl border border-border bg-card p-4">
        <div>
          <h2 class="flex items-center gap-2 font-semibold"><CircleSlash class="size-4 text-destructive" /> Void transaksi</h2>
          <p class="mt-1 text-xs leading-relaxed text-muted-foreground">Void membatalkan transaksi untuk pencatatan. Transaksi asal dan audit Void tetap tersimpan di laporan. {{ VOID_NON_CASH_RETURN_GUIDANCE }}</p>
        </div>
        <div v-if="voidAudit" class="space-y-1 rounded-xl border border-warning/40 bg-warning/10 p-3 text-sm" role="status">
          <p class="font-semibold">Void tercatat · {{ formatSafeDateTime(voidAudit.voided_at) }}</p>
          <p>Alasan: {{ voidAudit.reason }}</p>
          <p>Uang tunai dikembalikan: Rp{{ (voidAudit.cash_returned_amount ?? 0).toLocaleString('id-ID') }}</p>
          <p class="text-xs text-muted-foreground">Dilakukan {{ voidAudit.actor_name_snapshot }} · disetujui {{ voidAudit.approver_name_snapshot }} · {{ voidAudit.approval_method === 'owner_password' ? 'password Owner' : 'konfirmasi Owner' }}</p>
        </div>
        <p v-if="voidSuccess" class="text-sm text-success" role="status">{{ voidSuccess }}</p>
        <p v-if="voidError" class="text-sm text-destructive" role="alert">{{ voidError }}</p>
        <template v-if="sale.status === 'completed' && canVoid">
          <p v-if="!isOnline" class="text-sm text-warning-foreground">Void hanya dapat disahkan saat online.</p>
        <div v-if="needsSaleSync" class="space-y-2 rounded-xl border border-warning/40 bg-warning/10 p-3" role="status">
            <p class="text-sm text-warning-foreground">{{ saleSyncCheckError || (saleSyncFailed ? 'Sinkronisasi transaksi gagal. Periksa penyebabnya sebelum Void.' : 'Transaksi belum tersinkron. Kirim ke server sebelum Void.') }}</p>
            <Button variant="outline" class="min-h-12 w-full gap-2" :disabled="saleSyncBusy || (!isOnline && !saleSyncFailed)" @click="syncSaleBeforeVoid">
              <Loader2 v-if="saleSyncBusy" class="size-4 animate-spin" aria-hidden="true" />
              <RefreshCw v-else class="size-4" aria-hidden="true" />
              {{ saleSyncFailed ? 'Buka Sinkronisasi' : saleSyncBusy ? 'Menyinkronkan transaksi…' : 'Sinkronkan transaksi sekarang' }}
            </Button>
          </div>
          <div class="space-y-2"><Label for="void-reason">Alasan Void</Label><textarea id="void-reason" v-model="voidReason" rows="2" maxlength="2000" class="w-full rounded-lg border border-input bg-background p-3 text-sm" placeholder="Contoh: pesanan salah input" :disabled="voidPending" /></div>
        <div class="space-y-1.5"><Label for="void-cash-return">Uang tunai yang benar-benar dikembalikan (Rp)</Label><Input id="void-cash-return" v-model="cashReturnedAmount" type="number" min="0" :max="pureCashVoid ? maxCashReturn : 0" step="1" :disabled="voidPending || !pureCashVoid" /><p class="text-xs text-muted-foreground">{{ pureCashVoid ? `Maksimal kas dari alokasi tunai (setelah kembalian): Rp${maxCashReturn.toLocaleString('id-ID')}. Isi 0 bila belum ada uang yang dikembalikan.` : sale.payment_method === 'mixed' ? `Alokasi tunai transaksi lama tidak tersedia; wajib 0 agar tidak menebak uang yang kembali.` : `Transaksi tanpa tender tunai wajib Rp0. ${VOID_NON_CASH_RETURN_GUIDANCE}` }}</p></div>
          <div v-if="isCashier" class="space-y-2">
            <Label for="void-approval-mode">Persetujuan Owner</Label>
            <select id="void-approval-mode" v-model="approvalMode" class="h-11 w-full rounded-lg border border-input bg-background px-3 text-sm" :disabled="voidPending">
              <option value="owner_request">Minta persetujuan Owner</option>
              <option value="owner_password">Gunakan password Owner</option>
            </select>
          </div>
          <div v-if="isCashier && approvalMode === 'owner_password'" class="space-y-2"><Label for="owner-password">Password Owner</Label><Input id="owner-password" v-model="ownerPassword" type="password" autocomplete="current-password" :disabled="voidPending" /></div>
          <p v-if="isCashier && approvalMode === 'owner_password'" class="text-xs text-muted-foreground">Password dikirim untuk verifikasi backend dan tidak disimpan di perangkat.</p>
          <p v-else-if="!isCashier" class="rounded-xl bg-muted/50 p-3 text-xs text-muted-foreground">Persetujuan memakai akun Owner yang sedang login.</p>
          <div v-if="approvalRequest" class="rounded-xl border border-border bg-muted/40 p-3 text-sm" role="status">
            <p class="font-medium">Permintaan Owner: {{ approvalRequest.status === 'pending' ? 'Menunggu persetujuan' : approvalRequest.status === 'approved' ? 'Disetujui' : 'Ditolak' }}</p>
            <p class="mt-1 text-xs text-muted-foreground">{{ approvalRequest.requester_name_snapshot }} · {{ approvalRequest.reason }}</p>
            <Button v-if="approvalRequest.status === 'pending'" variant="outline" size="sm" class="mt-2" :disabled="!isOnline || voidPending" @click="refreshApprovalRequest">Perbarui Status</Button>
          </div>
          <Button class="min-h-12 w-full gap-2" variant="destructive" :disabled="voidPending || voidPreflightBusy || saleSyncBusy || !isOnline || !saleSyncVerified || voidReason.trim().length < 3 || !cashReturnValid || (isCashier && approvalMode === 'owner_password' && !ownerPassword) || (!!approvalRequest && approvalRequest.status === 'pending')" @click="submitVoid"><Loader2 v-if="voidPending || voidPreflightBusy" class="size-4 animate-spin" /><CircleSlash v-else class="size-4" />{{ voidPending ? 'Memproses…' : voidPreflightBusy ? 'Memeriksa transaksi…' : isCashier && approvalMode === 'owner_request' ? 'Kirim Permintaan Void' : 'Konfirmasi Void' }}</Button>
          <div v-if="!isCashier" class="space-y-2 rounded-xl border border-warning/40 bg-warning/5 p-3">
            <div class="flex items-center justify-between gap-2"><p class="text-sm font-semibold">Permintaan menunggu persetujuan</p><Button variant="outline" size="sm" :disabled="!isOnline || voidPending" @click="loadPendingApprovals">Muat ulang</Button></div>
            <p v-if="!pendingApprovals.length" class="text-xs text-muted-foreground">Tidak ada permintaan untuk transaksi ini.</p>
            <p v-for="request in pendingApprovals" :key="request.id" class="text-xs text-muted-foreground">{{ request.requester_name_snapshot }} · {{ request.reason }} · Tunai dikembalikan Rp{{ (request.cash_returned_amount ?? 0).toLocaleString('id-ID') }}</p>
            <div v-for="request in pendingApprovals" :key="`${request.id}-actions`" class="grid grid-cols-2 gap-2">
              <Button variant="destructive" :disabled="voidPending || !isOnline" @click="decideApproval(request.id, 'reject')">Tolak</Button>
              <Button :disabled="voidPending || voidPreflightBusy || saleSyncBusy || !isOnline || !saleSyncVerified" @click="decideApproval(request.id, 'approve', request.cash_returned_amount ?? 0)">Setujui Void</Button>
            </div>
          </div>
        </template>
        <p v-else-if="sale.status === 'void' && !voidAudit" class="text-sm text-muted-foreground">Transaksi ini sudah berstatus Void. Rincian audit lengkap tersedia setelah dimuat dari server.</p>
        <p v-else-if="sale.status === 'completed'" class="text-sm text-muted-foreground">Akun ini belum memiliki akses Void di outlet aktif.</p>
      </section>
    </div>
  </div>
</template>
