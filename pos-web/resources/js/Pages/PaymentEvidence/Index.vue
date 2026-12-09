<script setup lang="ts">
import { ref } from 'vue'
import { Link, router, useForm } from '@inertiajs/vue3'
import { Check, Image, TriangleAlert, X } from '@lucide/vue'
import AppLayout from '@/Layouts/AppLayout.vue'
import Button from '@/Components/ui/Button.vue'
import Card from '@/Components/ui/Card.vue'
import Badge from '@/Components/ui/Badge.vue'
import { formatRupiah } from '@/lib/utils'

interface PaymentEvidence {
  id: string
  sale_id: string
  sale_number: string
  uploaded_by_user_id: number
  payment_method: string
  amount: number
  merchant_reference: string | null
  mime_type: string
  bytes: number
  status: 'pending' | 'verified' | 'rejected'
  verified_by_user_id: number | null
  verified_at: string | null
  verification_note: string | null
  uploaded_at: string | null
  photo_url: string
}

const props = defineProps<{
  evidences: {
    data: PaymentEvidence[]
    prev_page_url: string | null
    next_page_url: string | null
    total: number
  }
  filters: { status: 'pending' | 'verified' | 'rejected' | 'all' }
}>()

const selected = ref<PaymentEvidence | null>(null)
const form = useForm({ decision: 'verified' as 'verified' | 'rejected', verification_note: '', confirm: false })

const STATUS_LABELS: Record<PaymentEvidence['status'], string> = {
  pending: 'Menunggu pemeriksaan',
  verified: 'Sudah diperiksa Owner',
  rejected: 'Ditolak Owner',
}

const METHOD_LABELS: Record<string, string> = {
  cash: 'Tunai',
  qris: 'QRIS',
  transfer: 'Transfer',
  edc: 'EDC',
  card: 'Kartu',
}

function filter(status: string) {
  router.get(route('payment-evidence.index'), { status }, { preserveState: true, preserveScroll: true, replace: true })
}

function beginReview(evidence: PaymentEvidence, decision: 'verified' | 'rejected') {
  selected.value = evidence
  form.reset()
  form.decision = decision
}

function review() {
  if (!selected.value) return

  form.post(route('payment-evidence.review', selected.value.id), {
    preserveScroll: true,
    onSuccess: () => {
      selected.value = null
      form.reset()
    },
  })
}

function bytesLabel(bytes: number): string {
  return bytes < 1024 * 1024 ? `${Math.max(1, Math.round(bytes / 1024))} KB` : `${(bytes / 1024 / 1024).toFixed(1)} MB`
}
</script>

<template>
  <AppLayout title="Bukti pembayaran" subtitle="Periksa dana masuk di aplikasi merchant sebelum mencatat hasil pemeriksaan">
    <div class="mb-5 rounded-xl border border-warning/40 bg-warning/10 p-4 text-sm text-ink">
      <div class="flex items-start gap-3">
        <TriangleAlert class="mt-0.5 size-5 shrink-0 text-warning" aria-hidden="true" />
        <p>Foto, tangkapan layar, atau pesan grup bukan bukti settlement. Cocokkan transaksi dan nominal di aplikasi merchant bank (mis. BRI Merchant atau BCA Merchant), lalu catat hasil pemeriksaan di sini.</p>
      </div>
    </div>

    <Card flush>
      <div class="flex flex-wrap gap-2 border-b border-border px-5 py-4" aria-label="Filter status bukti">
        <Button
          v-for="option in [{ value: 'pending', label: 'Menunggu' }, { value: 'verified', label: 'Sudah diperiksa' }, { value: 'rejected', label: 'Ditolak' }, { value: 'all', label: 'Semua' }]"
          :key="option.value"
          type="button"
          size="sm"
          :variant="filters.status === option.value ? 'primary' : 'outline'"
          class="min-h-11"
          @click="filter(option.value)"
        >
          {{ option.label }}
        </Button>
        <span class="ml-auto self-center text-xs text-ink-muted">{{ evidences.total }} bukti</span>
      </div>

      <p v-if="!evidences.data.length" class="px-5 py-10 text-center text-sm text-ink-muted">
        Tidak ada bukti pembayaran pada filter ini.
      </p>

      <article v-for="evidence in evidences.data" :key="evidence.id" class="grid gap-5 border-b border-border p-5 last:border-b-0 lg:grid-cols-[minmax(0,1fr)_14rem]">
        <div class="min-w-0">
          <div class="flex flex-wrap items-center gap-2">
            <Link :href="route('sales.show', evidence.sale_id)" class="font-semibold text-brand hover:underline">
              Struk {{ evidence.sale_number }}
            </Link>
            <Badge :tone="evidence.status === 'pending' ? 'warning' : (evidence.status === 'verified' ? 'success' : 'danger')">
              {{ STATUS_LABELS[evidence.status] }}
            </Badge>
          </div>
          <dl class="mt-3 grid gap-x-6 gap-y-2 text-sm sm:grid-cols-2">
            <div><dt class="text-xs text-ink-muted">Metode</dt><dd class="mt-0.5 text-ink">{{ METHOD_LABELS[evidence.payment_method] ?? evidence.payment_method }}</dd></div>
            <div><dt class="text-xs text-ink-muted">Nominal bukti</dt><dd class="mt-0.5 font-semibold tabular-nums text-ink">{{ formatRupiah(evidence.amount) }}</dd></div>
            <div><dt class="text-xs text-ink-muted">Diunggah</dt><dd class="mt-0.5 text-ink">{{ evidence.uploaded_at ?? '—' }}</dd></div>
            <div><dt class="text-xs text-ink-muted">Kasir ID</dt><dd class="mt-0.5 text-ink">{{ evidence.uploaded_by_user_id }}</dd></div>
            <div v-if="evidence.merchant_reference"><dt class="text-xs text-ink-muted">Referensi merchant</dt><dd class="mt-0.5 break-all text-ink">{{ evidence.merchant_reference }}</dd></div>
          </dl>

          <div v-if="evidence.verification_note" class="mt-4 rounded-xl bg-surface-sunken p-3 text-sm text-ink-muted">
            Catatan Owner: {{ evidence.verification_note }}<span v-if="evidence.verified_at"> · {{ evidence.verified_at }}</span>
          </div>

          <div v-if="evidence.status === 'pending'" class="mt-4 flex flex-wrap gap-2">
            <Button type="button" size="sm" class="min-h-11" @click="beginReview(evidence, 'verified')">
              <Check class="size-4" aria-hidden="true" />
              Dana terlihat di merchant
            </Button>
            <Button type="button" variant="outline" size="sm" class="min-h-11" @click="beginReview(evidence, 'rejected')">
              <X class="size-4" aria-hidden="true" />
              Tolak bukti
            </Button>
          </div>

          <form v-if="selected?.id === evidence.id" class="mt-4 space-y-3 rounded-xl border border-border p-4" @submit.prevent="review">
            <p class="text-sm font-medium text-ink">{{ form.decision === 'verified' ? 'Catat dana masuk sudah terlihat' : 'Catat bukti tidak cocok' }}</p>
            <label :for="`evidence-note-${evidence.id}`" class="block text-sm font-medium text-ink">Catatan pemeriksaan (wajib)</label>
            <textarea
              :id="`evidence-note-${evidence.id}`"
              v-model="form.verification_note"
              required
              minlength="5"
              maxlength="2000"
              rows="3"
              class="w-full rounded-xl border border-border bg-surface px-3 py-2 text-sm text-ink"
              :placeholder="form.decision === 'verified' ? 'Contoh: dana Rp sesuai terlihat di mutasi merchant pukul 14:32' : 'Contoh: nominal tidak cocok atau transaksi tidak ditemukan di merchant'"
            />
            <p v-if="form.errors.verification_note" class="text-sm text-danger">{{ form.errors.verification_note }}</p>
            <label class="flex items-start gap-2 text-sm text-ink">
              <input v-model="form.confirm" type="checkbox" required class="mt-1" />
              {{ form.decision === 'verified' ? 'Saya sudah memeriksa transaksi ini di aplikasi merchant bank; foto saja tidak menjadi dasar verifikasi.' : 'Saya sudah memeriksa bukti dan memasukkan alasan penolakan.' }}
            </label>
            <p v-if="form.errors.confirm" class="text-sm text-danger">{{ form.errors.confirm }}</p>
            <div class="flex flex-wrap gap-2">
              <Button type="submit" class="min-h-11" :variant="form.decision === 'verified' ? 'primary' : 'danger'" :disabled="form.processing || !form.confirm || form.verification_note.trim().length < 5">
                {{ form.processing ? 'Menyimpan…' : 'Simpan pemeriksaan' }}
              </Button>
              <Button type="button" variant="ghost" class="min-h-11" :disabled="form.processing" @click="selected = null; form.reset()">Batal</Button>
            </div>
          </form>
        </div>

        <a :href="evidence.photo_url" target="_blank" rel="noreferrer" class="group block self-start rounded-xl border border-border bg-surface-sunken p-2" :aria-label="`Buka foto bukti struk ${evidence.sale_number}`">
          <img :src="evidence.photo_url" :alt="`Bukti pembayaran struk ${evidence.sale_number}`" loading="lazy" class="aspect-[4/3] w-full rounded-lg object-contain" />
          <span class="mt-2 flex items-center gap-2 text-xs text-ink-muted"><Image class="size-4" aria-hidden="true" /> {{ evidence.mime_type }} · {{ bytesLabel(evidence.bytes) }} <span class="ml-auto text-brand">Buka foto</span></span>
        </a>
      </article>

      <div v-if="evidences.prev_page_url || evidences.next_page_url" class="flex justify-between border-t border-border px-5 py-4 text-sm">
        <Link v-if="evidences.prev_page_url" :href="evidences.prev_page_url" class="text-brand hover:underline">Sebelumnya</Link>
        <span v-else />
        <Link v-if="evidences.next_page_url" :href="evidences.next_page_url" class="text-brand hover:underline">Berikutnya</Link>
      </div>
    </Card>
  </AppLayout>
</template>
