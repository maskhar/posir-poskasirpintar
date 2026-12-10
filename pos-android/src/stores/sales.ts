import { defineStore } from 'pinia'
import { ref, computed } from 'vue'
import { getDb } from '@/db/sqlite'
import { SaleRepository, type DatedSale } from '@/repositories/sale.repo'
import { SaleItemRepository } from '@/repositories/saleItem.repo'
import {
  CheckoutService,
  type CheckoutInput,
  type CheckoutResult,
  type CompleteOpenBillInput,
  type HoldOpenBillInput,
  type OpenBillAccessInput,
  type ReholdOpenBillInput,
} from '@/services/checkout.service'
import type { Sale, SaleItem } from '@/db/types'
import { presetRange, type DateRange } from '@/lib/dateRange'
import { formatDateTime } from '@/lib/datetime'
import type { ExportSheet } from '@/lib/xlsx'
import { useAccountStore } from '@/stores/account'
import { useSyncStore } from '@/stores/sync'
import { settledTenderAmounts } from '@/services/paymentAllocations'

export const useSalesStore = defineStore('sales', () => {
  const recent = ref<DatedSale[]>([])
  const openBills = ref<Sale[]>([])
  const loading = ref(false)
  // Default: bulan berjalan. Semua isi `recent` selalu dalam rentang ini.
  const range = ref<DateRange>(presetRange('month'))

  function saleRepo() {
    return new SaleRepository(getDb())
  }
  function itemRepo() {
    return new SaleItemRepository(getDb())
  }

  function checkoutService() {
    const account = useAccountStore()
    const cashier = account.restrictedDeviceMode || (account.isAuthenticated && account.currentStore?.role === 'cashier')
    // Sesi Cloud yang pernah sah boleh checkout offline selama lease valid.
    // Saat online, callback wajib sukses; PIN lokal tidak pernah membuat token Cloud.
    return new CheckoutService(getDb(), !cashier, cashier && account.isAuthenticated && account.currentStoreId ? async () => {
      const sync = useSyncStore()
      await sync.syncNow()
      return sync.status === 'idle'
    } : undefined)
  }

  // Ringkasan atas = agregat rentang aktif (recent sudah ter-filter rentang).
  const summary = computed(() => {
    const rows = recent.value.filter((s) => s.status === 'completed')
    return {
      count: rows.length,
      total: rows.reduce((sum, s) => sum + s.total, 0),
    }
  })

  async function load() {
    loading.value = true
    const [datedSales, open] = await Promise.all([
      saleRepo().listBetween(range.value.from, range.value.to),
      saleRepo().listOpenBills(),
    ])
    recent.value = datedSales
    openBills.value = open
    loading.value = false
  }

  function syncCommittedChanges(): void {
    const account = useAccountStore()
    if (!account.isAuthenticated || !account.currentStoreId || account.isRecoveryRequired) return
    const sync = useSyncStore()
    void sync.refreshPending()
      .then(() => sync.syncNow())
      .catch(() => sync.syncNow().catch(() => {}))
  }

  async function setRange(r: DateRange) {
    range.value = r
    await load()
  }

  async function getWithItems(
    id: string,
  ): Promise<{ sale: Sale | null; items: SaleItem[] }> {
    const sale = await saleRepo().findById(id)
    const items = sale ? await itemRepo().bySale(id) : []
    return { sale, items }
  }

  async function checkout(input: CheckoutInput): Promise<CheckoutResult> {
    const res = await checkoutService().checkout(input)
    await load()
    syncCommittedChanges()
    return res
  }

  async function hold(input: HoldOpenBillInput): Promise<CheckoutResult> {
    const res = await checkoutService().hold(input)
    await load()
    syncCommittedChanges()
    return res
  }

  function resume(input: OpenBillAccessInput): Promise<CheckoutResult> {
    return checkoutService().resume(input)
  }

  async function rehold(input: ReholdOpenBillInput): Promise<CheckoutResult> {
    const res = await checkoutService().rehold(input)
    await load()
    syncCommittedChanges()
    return res
  }

  async function discard(input: OpenBillAccessInput): Promise<void> {
    await checkoutService().discard(input)
    await load()
    syncCommittedChanges()
  }

  async function completeOpenBill(input: CompleteOpenBillInput): Promise<CheckoutResult> {
    const res = await checkoutService().completeOpenBill(input)
    await load()
    syncCommittedChanges()
    return res
  }

  // Bangun sheet Excel untuk rentang (independen dari `range` halaman).
  async function buildExport(r: DateRange): Promise<ExportSheet[]> {
    const sales = await saleRepo().listBetween(r.from, r.to, 100000)
    const items = await itemRepo().listBetween(r.from, r.to)
    const txRows = sales.map((s) => ({
      Tanggal: formatDateTime(s.sold_at),
      'No Struk': s.number,
      Pelanggan: s.customer_name ?? '',
      Metode: s.payment_method,
      'Rincian metode': settledTenderAmounts(s)?.map(({ method, amount }) => `${method}: ${amount}`).join('; ') ?? 'Alokasi tidak tersedia',
      Status: s.status === 'completed' ? 'Selesai' : 'Void',
      Subtotal: s.subtotal,
      Diskon: s.discount,
      Pajak: s.tax,
      Total: s.total,
      Bayar: s.paid,
      Kembali: s.change_due,
    }))
    const itemRows = items.map((it) => ({
      Tanggal: formatDateTime(it.sold_at),
      'No Struk': it.number,
      Produk: it.name_snapshot,
      Keterangan: it.origin === 'manual' ? 'Input manual' : 'Produk katalog',
      Harga: it.price_snapshot,
      Qty: it.qty,
      Diskon: it.discount,
      Subtotal: it.line_total,
    }))
    return [
      { name: 'Transaksi', rows: txRows },
      { name: 'Item', rows: itemRows },
    ]
  }

  return {
    recent,
    openBills,
    loading,
    range,
    summary,
    load,
    setRange,
    getWithItems,
    checkout,
    hold,
    resume,
    rehold,
    discard,
    completeOpenBill,
    buildExport,
  }
})
