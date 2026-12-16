<script setup lang="ts">
import { ref, computed, watch } from 'vue'
import BottomSheet from '@/components/common/BottomSheet.vue'
import { Button } from '@/components/ui/button'
import MoneyInput from '@/components/common/MoneyInput.vue'
import { Banknote, QrCode, ArrowLeftRight, CreditCard, Loader2 } from 'lucide-vue-next'
import { formatRupiah } from '@/lib/money'
import { useSettingsStore } from '@/stores/settings'
import { makeDynamicPayload, encodeQrToDataUrl } from '@/lib/qris'
import type { PaymentAllocation } from '@/db/types'

const settings = useSettingsStore()

const props = defineProps<{ open: boolean; total: number; busy?: boolean }>()
const emit = defineEmits<{
  'update:open': [value: boolean]
  confirm: [payload: { paid: number; paymentMethod: string; paymentAllocations?: PaymentAllocation[]; evidence?: { photo: File; paymentMethod?: 'qris' | 'transfer' | 'edc'; amount?: number; merchantReference?: string } }]
}>()

const evidencePhoto = ref<File | undefined>()
const merchantReference = ref('')
const evidenceTender = ref<'qris' | 'transfer' | 'edc'>('qris')
const evidenceError = ref('')
function selectEvidence(event: Event) {
  const file = (event.target as HTMLInputElement).files?.[0]
  evidenceError.value = ''
  evidencePhoto.value = undefined
  if (!file) return
  if (!['image/jpeg', 'image/png', 'image/webp'].includes(file.type) || file.size > 4 * 1024 * 1024 || file.size === 0) {
    evidenceError.value = 'Foto harus JPEG, PNG, atau WebP dan maksimal 4 MiB.'
    ;(event.target as HTMLInputElement).value = ''
    return
  }
  evidencePhoto.value = file
}

type Method = 'cash' | 'qris' | 'transfer' | 'edc'
const METHODS: Array<{ id: Method; label: string; icon: typeof Banknote }> = [
  { id: 'cash', label: 'Tunai', icon: Banknote },
  { id: 'qris', label: 'QRIS', icon: QrCode },
  { id: 'transfer', label: 'Transfer', icon: ArrowLeftRight },
  { id: 'edc', label: 'EDC', icon: CreditCard },
]
const availableMethods = computed(() => METHODS.filter((item) => settings.checkoutSettings.payment_methods[item.id]))

const method = ref<Method>('cash')
const paid = ref(0)
const mixed = ref(false)
const amounts = ref<Record<Method, number>>({ cash: 0, qris: 0, transfer: 0, edc: 0 })
const allocations = computed<PaymentAllocation[]>(() => availableMethods.value
  .filter((item) => amounts.value[item.id] > 0)
  .map((item) => ({ method: item.id, amount: amounts.value[item.id] })))
const mixedPaid = computed(() => allocations.value.reduce((sum, item) => sum + item.amount, 0))
const mixedChange = computed(() => Math.max(0, mixedPaid.value - props.total))
const mixedValid = computed(() => allocations.value.length >= 2
  && allocations.value.every((item) => Number.isSafeInteger(item.amount))
  && Number.isSafeInteger(mixedPaid.value) && mixedPaid.value >= props.total
  && mixedChange.value <= amounts.value.cash)
const nonCashTenders = computed(() => allocations.value.filter((item): item is PaymentAllocation & { method: 'qris' | 'transfer' | 'edc' } => item.method !== 'cash'))
const evidenceAllocation = computed(() => nonCashTenders.value.find((item) => item.method === evidenceTender.value))
const qrisAmount = computed(() => mixed.value ? amounts.value.qris : props.total)

// QRIS: QR di-generate saat metode QRIS dipilih & QRIS statis sudah di-upload.
// - dinamis aktif → payload di-inject nominal tagihan (scan langsung jumlah pas)
// - dinamis mati  → tampilkan QRIS statis apa adanya (pembeli ketik nominal)
const qrDataUrl = ref<string | null>(null)
const qrLoading = ref(false)
const hasQris = computed(() => !!settings.qrisPayload)
const qrisDynamicReady = computed(() => settings.qrisDynamic && hasQris.value)
const showQris = computed(() => (mixed.value ? amounts.value.qris > 0 : method.value === 'qris') && hasQris.value)

// Reset tiap kali dialog dibuka.
watch(
  () => props.open,
  (v) => {
    if (v) {
      method.value = availableMethods.value[0]?.id ?? 'cash'
      paid.value = 0
      mixed.value = false
      amounts.value = { cash: 0, qris: 0, transfer: 0, edc: 0 }
      evidencePhoto.value = undefined
      evidenceTender.value = 'qris'
      merchantReference.value = ''
      evidenceError.value = ''
    }
  },
)

// Generate QR dinamis tiap metode QRIS aktif / total berubah / dialog dibuka.
watch([method, mixed, qrisAmount, () => props.total, () => props.open], () => {
  if (props.open) void genQr()
})

async function genQr() {
  qrDataUrl.value = null
  if (!showQris.value) return
  qrLoading.value = true
  try {
    // Dinamis: suntik nominal. Statis: pakai payload apa adanya.
    const payload =
      qrisDynamicReady.value && qrisAmount.value > 0
        ? makeDynamicPayload(settings.qrisPayload!, qrisAmount.value)
        : settings.qrisPayload!
    qrDataUrl.value = await encodeQrToDataUrl(payload)
  } catch {
    qrDataUrl.value = null
  } finally {
    qrLoading.value = false
  }
}

function cancel() {
  emit('update:open', false)
}

// Saran nominal tunai: uang pas + pembulatan ke atas.
const quickAmounts = computed(() => {
  const t = props.total
  const set = new Set<number>([t])
  for (const step of [5000, 10000, 20000, 50000, 100000]) {
    set.add(Math.ceil(t / step) * step)
  }
  return Array.from(set)
    .filter((n) => n >= t)
    .sort((a, b) => a - b)
    .slice(0, 6)
})

const effectivePaid = computed(() => mixed.value ? mixedPaid.value : (method.value === 'cash' ? paid.value : props.total))
const change = computed(() => Math.max(0, effectivePaid.value - props.total))
const canConfirm = computed(
  () => !props.busy && (mixed.value ? mixedValid.value && (!evidencePhoto.value || !!evidenceAllocation.value) : method.value !== 'cash' || paid.value >= props.total),
)

watch(nonCashTenders, (available) => {
  if (!available.some((item) => item.method === evidenceTender.value) && available[0]) {
    evidenceTender.value = available[0].method
  }
}, { deep: true })

function confirm() {
  if (!canConfirm.value) return
  emit('confirm', {
    paid: effectivePaid.value,
    paymentMethod: mixed.value ? 'mixed' : method.value,
    ...(mixed.value ? { paymentAllocations: allocations.value } : {}),
    ...((mixed.value ? !!evidenceAllocation.value : method.value !== 'cash') && evidencePhoto.value
      ? { evidence: {
          photo: evidencePhoto.value,
          ...(mixed.value && evidenceAllocation.value
            ? { paymentMethod: evidenceAllocation.value.method, amount: evidenceAllocation.value.amount }
            : {}),
          ...(merchantReference.value.trim() ? { merchantReference: merchantReference.value.trim() } : {}),
        } }
      : {}),
  })
}
</script>

<template>
  <BottomSheet :open="open" title="Pembayaran" @update:open="emit('update:open', $event)">
    <div class="space-y-5 p-5">
      <!-- Total tagihan -->
      <div class="rounded-2xl bg-primary/10 p-4 text-center">
        <p class="text-xs font-medium text-muted-foreground">Total Tagihan</p>
        <p class="mt-1 text-3xl font-bold text-primary">{{ formatRupiah(total) }}</p>
      </div>

      <label v-if="availableMethods.length > 1" class="flex min-h-12 items-center gap-3 rounded-xl border border-border px-3 text-sm font-medium">
        <input v-model="mixed" type="checkbox" class="size-5 accent-primary" :disabled="busy" />
        Bagi pembayaran ke beberapa metode
      </label>

      <!-- Metode -->
      <div v-if="!mixed" class="grid grid-cols-2 gap-2 sm:grid-cols-4">
        <button
          v-for="m in availableMethods"
          :key="m.id"
          type="button"
          class="flex min-h-12 flex-col items-center gap-1.5 rounded-xl border p-3 transition"
          :class="method === m.id ? 'border-primary bg-primary/5 text-primary' : 'border-border text-muted-foreground'"
          @click="method = m.id"
        >
          <component :is="m.icon" class="size-5" />
          <span class="text-xs font-medium">{{ m.label }}</span>
        </button>
      </div>

      <div v-else class="space-y-3">
        <p class="text-sm font-medium">Nominal diterima per metode</p>
        <label v-for="m in availableMethods" :key="m.id" class="grid grid-cols-[90px_1fr] items-center gap-3 text-sm">
          <span class="flex items-center gap-1"><component :is="m.icon" class="size-4" aria-hidden="true" />{{ m.label }}</span>
          <MoneyInput v-model="amounts[m.id]" :aria-label="`Nominal ${m.label}`" class="h-12" />
        </label>
        <p class="text-xs text-muted-foreground">Isi minimal dua metode. Nominal non-tunai wajib diperiksa di aplikasi merchant; QRIS statis tidak mengonfirmasi dana otomatis.</p>
        <div class="rounded-xl bg-muted/50 p-3 text-sm">
          <div class="flex justify-between"><span>Total diterima</span><strong>{{ formatRupiah(mixedPaid) }}</strong></div>
          <div class="mt-1 flex justify-between"><span>Kurang bayar</span><strong>{{ formatRupiah(Math.max(0, total - mixedPaid)) }}</strong></div>
          <div class="mt-1 flex justify-between"><span>Kembalian dari tunai</span><strong>{{ formatRupiah(mixedChange) }}</strong></div>
        </div>
        <p v-if="mixedPaid >= total && mixedChange > amounts.cash" role="alert" class="text-xs text-destructive">Kembalian tidak boleh melebihi uang tunai diterima.</p>
      </div>

      <!-- Input tunai -->
      <template v-if="!mixed && method === 'cash'">
        <div class="space-y-2">
          <p class="text-xs font-medium text-muted-foreground">Uang diterima</p>
          <MoneyInput v-model="paid" class="h-12 text-lg font-semibold" />
          <div class="grid grid-cols-3 gap-2">
            <button
              v-for="amt in quickAmounts"
              :key="amt"
              type="button"
              class="rounded-lg border border-border py-2 text-xs font-medium transition active:scale-95"
              :class="paid === amt ? 'border-primary bg-primary/5 text-primary' : 'text-foreground'"
              @click="paid = amt"
            >
              {{ amt === total ? 'Uang pas' : formatRupiah(amt) }}
            </button>
          </div>
        </div>
      </template>
      <!-- QRIS: tampilkan QR untuk di-scan (statis apa adanya / dinamis nominal pas) -->
      <div v-else-if="showQris" class="space-y-3 text-center">
        <div class="mx-auto flex size-56 items-center justify-center rounded-2xl border border-border bg-white p-2">
          <Loader2 v-if="qrLoading" class="size-6 animate-spin text-muted-foreground" />
          <img v-else-if="qrDataUrl" :src="qrDataUrl" alt="QRIS" class="size-full object-contain" />
          <span v-else class="px-4 text-xs text-destructive">Gagal membuat QR. Cek QRIS di setelan.</span>
        </div>
        <p v-if="qrisDynamicReady" class="text-xs text-muted-foreground">
          Pembeli scan QR ini — nominal sudah terkunci
          <span class="font-semibold text-foreground">{{ formatRupiah(qrisAmount) }}</span>.
        </p>
        <p v-else class="text-xs text-muted-foreground">
          Pembeli scan QR ini lalu masukkan nominal
          <span class="font-semibold text-foreground">{{ formatRupiah(qrisAmount) }}</span> manual.
        </p>
      </div>
      <p v-else-if="!mixed" class="text-center text-xs text-muted-foreground">
        Periksa pembayaran di aplikasi merchant sebelum menandai lunas.
      </p>

      <p v-if="mixed" class="text-xs text-warning-foreground">Periksa setiap metode non-tunai di aplikasi merchant. Foto opsional hanya untuk satu metode; foto bukan bukti dana diterima otomatis.</p>

      <div v-if="(mixed && nonCashTenders.length) || (!mixed && method !== 'cash')" class="space-y-2">
        <label v-if="mixed" for="evidence-tender" class="block text-xs font-medium">Metode untuk bukti foto (satu tender)</label>
        <select v-if="mixed" id="evidence-tender" v-model="evidenceTender" class="min-h-12 w-full rounded-lg border border-border bg-background px-3 text-sm">
          <option v-for="tender in nonCashTenders" :key="tender.method" :value="tender.method">{{ METHODS.find((item) => item.id === tender.method)?.label }} · {{ formatRupiah(tender.amount) }}</option>
        </select>
        <label for="payment-reference" class="block text-xs font-medium">Referensi pembayaran (opsional)</label>
        <input id="payment-reference" v-model="merchantReference" type="text" maxlength="120" autocomplete="off" class="w-full rounded-lg border border-border bg-background p-2 text-sm" />
        <label for="payment-photo" class="block text-xs font-medium">Bukti foto (opsional)</label>
        <input id="payment-photo" type="file" accept="image/jpeg,image/png,image/webp" :disabled="busy" class="w-full text-xs" @change="selectEvidence" />
        <p v-if="evidencePhoto" class="text-xs">{{ evidencePhoto.name }}</p>
        <p v-if="evidenceError" role="alert" class="text-xs text-destructive">{{ evidenceError }}</p>
        <p class="text-xs text-muted-foreground">JPEG, PNG, WebP · maksimal 4 MiB. Foto akan disimpan lokal lalu dikirim setelah sinkronisasi.</p>
      </div>

      <!-- Kembalian -->
      <div v-if="!mixed && method === 'cash'" class="flex items-center justify-between px-1">
        <span class="text-sm text-muted-foreground">Kembalian</span>
        <span class="text-lg font-bold" :class="change > 0 ? 'text-success' : ''">
          {{ formatRupiah(change) }}
        </span>
      </div>

      <!-- QRIS: pembeli scan dulu, kasir konfirmasi "Sudah Bayar" / batal -->
      <div v-if="showQris" class="grid grid-cols-2 gap-2">
        <Button variant="outline" class="h-12 text-base" :disabled="busy" @click="cancel">
          Batal
        </Button>
        <Button class="h-12 gap-2 text-base" :disabled="!canConfirm" @click="confirm">
          <Loader2 v-if="busy" class="size-4 animate-spin" />
          {{ busy ? 'Memproses…' : 'Sudah Bayar' }}
        </Button>
      </div>
      <Button v-else class="h-12 w-full gap-2 text-base" :disabled="!canConfirm" @click="confirm">
        <Loader2 v-if="busy" class="size-4 animate-spin" />
        {{ busy ? 'Memproses…' : 'Selesaikan Pembayaran' }}
      </Button>
    </div>
  </BottomSheet>
</template>
