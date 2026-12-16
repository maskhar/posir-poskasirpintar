<script setup lang="ts">
import { computed, ref } from 'vue'
import { useForm } from '@inertiajs/vue3'
import { ArrowLeft, Ban } from '@lucide/vue'
import AppLayout from '@/Layouts/AppLayout.vue'
import Button from '@/Components/ui/Button.vue'
import Card from '@/Components/ui/Card.vue'
import Badge from '@/Components/ui/Badge.vue'
import Modal from '@/Components/ui/Modal.vue'
import { formatDateTime, formatNumber, formatRupiah } from '@/lib/utils'
import type { Sale, SaleItem } from '@/types'

const props = defineProps<{
  sale: Sale
  items: SaleItem[]
  can_void: boolean
  void_audit?: {
    reason: string
    actor_name_snapshot: string
    approver_name_snapshot: string | null
    approval_method: string | null
    voided_at: number | string | null
    cash_returned_amount?: number
  } | null
  refunds: Array<{
    id: string
    amount: number
    method: string
    reason: string
    actor_name_snapshot: string
    refunded_at: number
    stock_restored: boolean
  }>
}>()

const confirming = ref(false)
const isOpenBill = computed(() => props.sale.status === 'open')
const voidForm = useForm({ reason: '', cash_returned_amount: 0 })
const hasAllocationPayload = computed(() => props.sale.payment_allocations != null)
const verifiedAllocations = computed(() => {
  const allocations = props.sale.payment_allocations
  if (!Array.isArray(allocations) || allocations.length === 0) return null
  if (allocations.some((row) => !['cash', 'qris', 'transfer', 'edc'].includes(row.method)
    || !Number.isSafeInteger(row.amount) || row.amount <= 0)) return null
  if (new Set(allocations.map((row) => row.method)).size !== allocations.length) return null
  const gross = allocations.reduce((amount, row) => amount + row.amount, 0)
  const cash = allocations.filter((row) => row.method === 'cash').reduce((amount, row) => amount + row.amount, 0)
  const nonCash = allocations.filter((row) => row.method !== 'cash').reduce((amount, row) => amount + row.amount, 0)
  const expectedChange = Math.max(0, props.sale.paid - props.sale.total)
  const expectedMethod = allocations.length > 1 ? 'mixed' : allocations[0]?.method
  if (gross !== props.sale.paid || props.sale.change_due !== expectedChange
    || props.sale.change_due > cash || nonCash > props.sale.total
    || props.sale.payment_method !== expectedMethod) return null
  return allocations
})
const maxCashReturn = computed(() => {
  if (verifiedAllocations.value) {
    const cash = verifiedAllocations.value.filter((row) => row.method === 'cash')
      .reduce((amount, row) => amount + row.amount, 0)
    return Math.max(0, Math.min(props.sale.total, cash - props.sale.change_due))
  }
  if (hasAllocationPayload.value) return 0
  if (props.sale.payment_method !== 'cash') return 0
  return Math.max(0, Math.min(props.sale.total, props.sale.paid - Math.max(0, props.sale.change_due)))
})
const canReturnCash = computed(() => maxCashReturn.value > 0 || (!hasAllocationPayload.value && props.sale.payment_method === 'cash'))

const METHOD_LABELS: Record<string, string> = {
  cash: 'Tunai',
  qris: 'QRIS',
  transfer: 'Transfer',
  card: 'Kartu',
  edc: 'EDC',
  mixed: 'Campuran',
}

function voidSale() {
  if (!canReturnCash.value) voidForm.cash_returned_amount = 0
  voidForm.post(route('sales.void', props.sale.id), {
    preserveScroll: true,
    onSuccess: () => {
      confirming.value = false
      voidForm.reset()
    },
  })
}

function originDevicePrefix(deviceId: string | null): string {
  return deviceId ? deviceId.slice(0, 8) : '—'
}

function formatTimestamp(value: number | string | null | undefined): string {
  const milliseconds = typeof value === 'number' ? value : value ? Date.parse(value) : null
  return formatDateTime(milliseconds)
}

const approvalLabel = computed(() => {
  const method = props.void_audit?.approval_method
  if (method === 'owner_confirmation') return 'Konfirmasi Owner'
  if (method === 'owner_password') return 'Password Owner'
  return method ?? 'Tidak dicatat'
})
</script>

<template>
  <AppLayout
    :title="`Struk ${sale.number}`"
    :subtitle="formatDateTime(isOpenBill ? sale.opened_at : sale.sold_at)"
  >
    <template #actions>
      <Button as="link" :href="route('sales.index')" variant="ghost" size="sm">
          <ArrowLeft class="size-4" />
          Kembali
      </Button>
      <Button v-if="can_void" variant="danger" size="sm" @click="confirming = true">
        <Ban class="size-4" />
        Void transaksi
      </Button>
    </template>

    <div class="grid gap-4 lg:grid-cols-3">
      <Card flush class="lg:col-span-2">
        <table class="w-full border-collapse text-sm">
          <thead>
            <tr class="border-b border-border">
              <th scope="col" class="px-5 py-3 text-left text-xs font-medium tracking-wide text-ink-muted uppercase">
                Item
              </th>
              <th scope="col" class="px-5 py-3 text-right text-xs font-medium tracking-wide text-ink-muted uppercase">
                Qty
              </th>
              <th scope="col" class="px-5 py-3 text-right text-xs font-medium tracking-wide text-ink-muted uppercase">
                Harga
              </th>
              <th scope="col" class="px-5 py-3 text-right text-xs font-medium tracking-wide text-ink-muted uppercase">
                Subtotal
              </th>
            </tr>
          </thead>
          <tbody>
            <tr v-for="item in items" :key="item.id" class="border-b border-border last:border-0">
              <td class="px-5 py-3 text-ink">
                <span>{{ item.name_snapshot }}</span>
                <Badge class="ml-2 align-middle" :tone="item.origin === 'manual' ? 'warning' : 'neutral'">
                  {{ item.origin === 'manual' ? 'Input manual' : 'Produk katalog' }}
                </Badge>
              </td>
              <td class="px-5 py-3 text-right text-ink-muted tabular-nums">{{ formatNumber(item.qty) }}</td>
              <td class="px-5 py-3 text-right text-ink-muted tabular-nums">
                {{ formatRupiah(item.price_snapshot) }}
              </td>
              <td class="px-5 py-3 text-right font-medium text-ink tabular-nums">
                {{ formatRupiah(item.line_total) }}
              </td>
            </tr>
          </tbody>
        </table>
      </Card>

      <Card title="Ringkasan">
        <dl class="space-y-2 text-sm">
          <div class="flex justify-between gap-3">
            <dt class="text-ink-muted">Status</dt>
            <dd>
              <Badge :tone="isOpenBill ? 'warning' : (sale.status === 'void' ? 'danger' : 'success')">
                {{ isOpenBill ? 'Open Bill' : (sale.status === 'void' ? 'Void' : 'Selesai') }}
              </Badge>
            </dd>
          </div>
          <div v-if="isOpenBill" class="flex justify-between gap-3">
            <dt class="text-ink-muted">Label Open Bill</dt>
            <dd class="text-right text-ink">{{ sale.open_bill_label ?? '—' }}</dd>
          </div>
          <div v-if="isOpenBill" class="flex justify-between gap-3">
            <dt class="text-ink-muted">Ditahan sejak</dt>
            <dd class="text-right text-ink tabular-nums">{{ formatDateTime(sale.opened_at) }}</dd>
          </div>
          <div v-if="isOpenBill" class="flex justify-between gap-3">
            <dt class="text-ink-muted">Perangkat asal</dt>
            <dd class="text-ink tabular-nums">{{ originDevicePrefix(sale.origin_device_id) }}</dd>
          </div>
          <div v-if="sale.customer_name" class="flex justify-between gap-3">
            <dt class="text-ink-muted">Nama pemesan</dt>
            <dd class="text-right text-ink">{{ sale.customer_name }}</dd>
          </div>
          <div v-if="!isOpenBill" class="flex justify-between gap-3">
            <dt class="text-ink-muted">Metode bayar</dt>
            <dd class="text-ink">{{ METHOD_LABELS[sale.payment_method] ?? sale.payment_method }}</dd>
          </div>
          <template v-if="!isOpenBill && verifiedAllocations">
            <div v-for="(allocation, index) in verifiedAllocations" :key="`${allocation.method}-${index}`" class="flex justify-between gap-3 pl-3">
              <dt class="text-ink-muted">{{ METHOD_LABELS[allocation.method] ?? allocation.method }} diterima</dt>
              <dd class="text-ink tabular-nums">{{ formatRupiah(allocation.amount) }}</dd>
            </div>
            <div v-if="sale.change_due > 0" class="flex justify-between gap-3 pl-3">
              <dt class="text-ink-muted">Tunai bersih setelah kembalian</dt>
              <dd class="text-ink tabular-nums">{{ formatRupiah(maxCashReturn) }}</dd>
            </div>
          </template>
          <div v-else-if="!isOpenBill && (sale.payment_method === 'mixed' || hasAllocationPayload)" class="rounded-xl bg-warning/5 p-3 text-xs text-ink-muted">
            Alokasi pembayaran belum dapat diverifikasi. Pengembalian tunai belum dapat dicatat dari halaman ini.
          </div>
          <div class="flex justify-between gap-3">
            <dt class="text-ink-muted">Subtotal</dt>
            <dd class="text-ink tabular-nums">{{ formatRupiah(sale.subtotal) }}</dd>
          </div>
          <div v-if="sale.discount" class="flex justify-between gap-3">
            <dt class="text-ink-muted">Diskon</dt>
            <dd class="text-ink tabular-nums">−{{ formatRupiah(sale.discount) }}</dd>
          </div>
          <div v-if="sale.voucher_code" class="flex justify-between gap-3"><dt class="text-ink-muted">Voucher {{ sale.voucher_code }}</dt><dd class="text-ink tabular-nums">−{{ formatRupiah(sale.voucher_discount) }}</dd></div>
          <div v-if="sale.tax" class="flex justify-between gap-3">
            <dt class="text-ink-muted">{{ sale.tax_type ? sale.tax_type.toUpperCase() : 'Pajak' }} <span v-if="sale.tax_rate_bps">({{ (sale.tax_rate_bps/100).toFixed(2) }}%)</span></dt>
            <dd class="text-ink tabular-nums">{{ formatRupiah(sale.tax) }}</dd>
          </div>
          <div v-if="sale.rounding_amount" class="flex justify-between gap-3"><dt class="text-ink-muted">Pembulatan</dt><dd class="text-ink tabular-nums">{{ formatRupiah(sale.rounding_amount) }}</dd></div>
          <div class="flex justify-between gap-3 border-t border-border pt-2">
            <dt class="font-medium text-ink">Total</dt>
            <dd class="text-base font-semibold text-ink tabular-nums">{{ formatRupiah(sale.total) }}</dd>
          </div>
          <div v-if="!isOpenBill" class="flex justify-between gap-3">
            <dt class="text-ink-muted">Dibayar</dt>
            <dd class="text-ink tabular-nums">{{ formatRupiah(sale.paid) }}</dd>
          </div>
          <div v-if="!isOpenBill" class="flex justify-between gap-3">
            <dt class="text-ink-muted">Kembalian</dt>
            <dd class="text-ink tabular-nums">{{ formatRupiah(sale.change_due) }}</dd>
          </div>
        </dl>
        <p v-if="isOpenBill" class="mt-4 rounded-xl border border-border bg-surface-sunken p-3 text-sm text-ink-muted">
          Penyelesaian atau pembatalan Open Bill dilakukan dari perangkat kasir asal.
        </p>
      </Card>
    </div>

    <Card v-if="sale.status === 'void' && void_audit" title="Audit Void" class="mt-4">
      <dl class="grid gap-x-6 gap-y-3 text-sm sm:grid-cols-2">
        <div><dt class="text-xs text-ink-muted">Alasan</dt><dd class="mt-1 text-ink">{{ void_audit.reason }}</dd></div>
        <div><dt class="text-xs text-ink-muted">Dibatalkan oleh</dt><dd class="mt-1 text-ink">{{ void_audit.actor_name_snapshot }}</dd></div>
        <div><dt class="text-xs text-ink-muted">Persetujuan</dt><dd class="mt-1 text-ink">{{ approvalLabel }}</dd></div>
        <div><dt class="text-xs text-ink-muted">Pengembalian tunai</dt><dd class="mt-1 text-ink">{{ formatRupiah(void_audit.cash_returned_amount ?? 0) }}</dd></div>
        <div v-if="void_audit.approver_name_snapshot"><dt class="text-xs text-ink-muted">Owner yang menyetujui</dt><dd class="mt-1 text-ink">{{ void_audit.approver_name_snapshot }}</dd></div>
        <div><dt class="text-xs text-ink-muted">Waktu</dt><dd class="mt-1 text-ink">{{ formatTimestamp(void_audit.voided_at) }}</dd></div>
      </dl>
      <p class="mt-4 rounded-xl border border-warning/30 bg-warning/5 p-3 text-xs leading-5 text-ink-muted">
        Catatan Void tidak menghapus transaksi asal. Pengembalian dana QRIS, transfer, dan EDC tetap harus diproses serta dicatat melalui kanal pembayaran terkait.
      </p>
    </Card>

    <Card v-if="refunds.length" title="Riwayat refund terdahulu" description="Catatan historis tetap disimpan; pembatalan baru menggunakan Void." class="mt-4">
      <ul class="divide-y divide-border text-sm">
        <li v-for="item in refunds" :key="item.id" class="grid gap-1 py-3 first:pt-0 last:pb-0 sm:grid-cols-[1fr_auto]">
          <div>
            <p class="font-medium text-ink">{{ formatRupiah(item.amount) }} · {{ METHOD_LABELS[item.method] ?? item.method }}</p>
            <p class="text-ink-muted">{{ item.reason }}</p>
            <p class="text-xs text-ink-subtle">Riwayat lama · stok tidak dikembalikan otomatis.</p>
          </div>
          <p class="text-xs text-ink-muted sm:text-right">{{ formatDateTime(item.refunded_at) }}<br />{{ item.actor_name_snapshot }}</p>
        </li>
      </ul>
    </Card>

    <Modal v-model:open="confirming" title="Void transaksi">
      <form id="void-form" class="space-y-4" @submit.prevent="voidSale">
        <p class="text-sm text-ink-muted">
          Transaksi <span class="font-medium text-ink">{{ sale.number }}</span> tetap disimpan sebagai catatan Void. Stok dan koreksi kas dicatat agar laporan dan rekonsiliasi tetap dapat diaudit.
        </p>
        <label class="block space-y-1 text-sm font-medium text-ink">
          <span>Alasan Void *</span>
          <textarea v-model="voidForm.reason" minlength="3" maxlength="2000" required rows="3"
            class="w-full rounded-xl border border-border-strong bg-surface-raised p-3 text-ink focus:border-brand focus:outline-none"
            :aria-invalid="!!voidForm.errors.reason" />
          <span v-if="voidForm.errors.reason" role="alert" class="block text-xs text-danger">{{ voidForm.errors.reason }}</span>
        </label>
        <label v-if="canReturnCash" class="block space-y-1 text-sm font-medium text-ink">
          <span>Tunai yang benar-benar dikembalikan (Rp)</span>
          <input v-model.number="voidForm.cash_returned_amount" type="number" min="0" :max="maxCashReturn" step="1" inputmode="numeric"
            class="h-10 w-full rounded-xl border border-border-strong bg-surface-raised px-3 text-ink focus:border-brand focus:outline-none"
            :aria-invalid="voidForm.cash_returned_amount < 0 || voidForm.cash_returned_amount > maxCashReturn"
            aria-describedby="void-cash-return-help" />
          <span id="void-cash-return-help" class="block text-xs font-normal text-ink-muted">
            Isi nominal yang benar-benar diserahkan. Maksimal {{ formatRupiah(maxCashReturn) }}; biarkan 0 jika belum dikembalikan.
          </span>
          <span v-if="voidForm.errors.cash_returned_amount" role="alert" class="block text-xs text-danger">{{ voidForm.errors.cash_returned_amount }}</span>
        </label>
        <div v-else class="rounded-xl border border-warning/30 bg-warning/5 p-3 text-xs leading-5 text-ink-muted">
          Metode transaksi {{ METHOD_LABELS[sale.payment_method] ?? sale.payment_method }}. Nominal pengembalian tunai dicatat 0; pengembalian non-tunai harus diproses di kanal pembayaran terkait dan dicatat terpisah. Transaksi campuran tanpa alokasi terverifikasi belum dapat mencatat pengembalian tunai.
        </div>
      </form>
      <template #footer>
        <Button variant="ghost" size="sm" @click="confirming = false">Tidak jadi</Button>
        <Button type="submit" form="void-form" variant="danger" size="sm" :disabled="voidForm.processing || voidForm.reason.trim().length < 3 || voidForm.cash_returned_amount < 0 || voidForm.cash_returned_amount > maxCashReturn">
          {{ voidForm.processing ? 'Memproses…' : 'Konfirmasi Void' }}
        </Button>
      </template>
    </Modal>
  </AppLayout>
</template>
