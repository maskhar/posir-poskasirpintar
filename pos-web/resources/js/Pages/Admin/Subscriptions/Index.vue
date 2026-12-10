<script setup lang="ts">
import { computed, ref } from 'vue'
import { router, useForm } from '@inertiajs/vue3'
import { watchDebounced } from '@vueuse/core'
import { CircleDollarSign, History, Search, ShieldCheck, Store, Users, X } from '@lucide/vue'
import AdminLayout from '@/Layouts/AdminLayout.vue'
import Badge from '@/Components/ui/Badge.vue'
import Button from '@/Components/ui/Button.vue'
import Card from '@/Components/ui/Card.vue'
import EmptyState from '@/Components/ui/EmptyState.vue'
import FormField from '@/Components/ui/FormField.vue'
import Input from '@/Components/ui/Input.vue'
import Modal from '@/Components/ui/Modal.vue'
import Pagination from '@/Components/ui/Pagination.vue'
import { formatIsoDateTime, formatNumber, formatRupiah } from '@/lib/utils'
import type { Paginated } from '@/types'

interface Grant {
  id: number
  slots: number
  starts_at: string | null
  ends_at: string | null
  status: 'active' | 'expired' | 'revoked' | string
  reason: string | null
  active_slots: number
  created_at: string | null
}

interface OwnerRow {
  id: number
  name: string
  email: string
  active_outlets_count: number
  free_outlet_limit: number
  paid_slots_active: number
  allowed_outlets: number
  can_create_outlet: boolean
  grants: Grant[]
}

interface AuditRow {
  id: number
  actor: { id: number; name: string; email: string } | null
  owner: { id: number; name: string; email: string } | null
  grant_id: number | null
  action: string
  before_state: Record<string, unknown> | null
  after_state: Record<string, unknown> | null
  reason: string | null
  occurred_at: string | null
}

const props = defineProps<{
  annual_price: number
  annual_term_months: number
  owners: Paginated<OwnerRow>
  filters: { q: string }
  audit_logs?: Paginated<AuditRow>
}>()

const search = ref(props.filters.q ?? '')
const selectedOwner = ref<OwnerRow | null>(null)
const editingGrant = ref<Grant | null>(null)
const grantModalOpen = ref(false)
const revokeModalOpen = ref(false)
const revokingGrant = ref<Grant | null>(null)
const actionNotice = ref('')

const priceForm = useForm<{ annual_price: number; reason: string }>({ annual_price: props.annual_price, reason: '' })
const grantForm = useForm<{ slots: number; starts_at: string; ends_at: string; reason: string }>({
  slots: 1,
  starts_at: todayInput(),
  ends_at: plusMonthsInput(12),
  reason: '',
})
const revokeForm = useForm<{ reason: string }>({ reason: '' })

const grantTitle = computed(() => editingGrant.value ? 'Ubah akses outlet tambahan' : 'Berikan akses outlet tambahan')
const activeOwnerCount = computed(() => props.owners.data.filter((owner) => owner.paid_slots_active > 0).length)

function todayInput(date = new Date()): string {
  const year = date.getFullYear()
  const month = String(date.getMonth() + 1).padStart(2, '0')
  const day = String(date.getDate()).padStart(2, '0')
  return `${year}-${month}-${day}`
}

function plusMonthsInput(months: number, start = new Date()): string {
  const date = new Date(start)
  const day = date.getDate()
  date.setDate(1)
  date.setMonth(date.getMonth() + months)
  const lastDay = new Date(date.getFullYear(), date.getMonth() + 1, 0).getDate()
  date.setDate(Math.min(day, lastDay))
  return todayInput(date)
}

watchDebounced(search, () => {
  router.get(route('admin.subscriptions.index'), { q: search.value || undefined }, {
    preserveState: true, preserveScroll: true, replace: true,
  })
}, { debounce: 350 })

function saveAnnualPrice() {
  actionNotice.value = ''
  priceForm.put(route('admin.subscriptions.price'), {
    preserveScroll: true,
    onSuccess: () => { actionNotice.value = 'Harga langganan tahunan berhasil disimpan.'; priceForm.reset('reason') },
    onError: () => { actionNotice.value = 'Harga belum tersimpan. Periksa nilai dan pesan kesalahan.' },
  })
}

function openGrant(owner: OwnerRow) {
  selectedOwner.value = owner
  editingGrant.value = null
  grantForm.reset()
  grantForm.clearErrors()
  grantForm.slots = 1
  grantForm.starts_at = todayInput()
  grantForm.ends_at = plusMonthsInput(props.annual_term_months)
  grantForm.reason = ''
  grantModalOpen.value = true
}

function openEdit(owner: OwnerRow, grant: Grant) {
  selectedOwner.value = owner
  editingGrant.value = grant
  grantForm.clearErrors()
  grantForm.slots = grant.slots
  grantForm.starts_at = datePart(grant.starts_at) || todayInput()
  grantForm.ends_at = datePart(grant.ends_at) || plusMonthsInput(props.annual_term_months)
  grantForm.reason = grant.reason ?? ''
  grantModalOpen.value = true
}

function datePart(value: string | null): string {
  return value ? value.slice(0, 10) : ''
}

function closeGrant() {
  if (grantForm.processing) return
  grantModalOpen.value = false
  editingGrant.value = null
  selectedOwner.value = null
  grantForm.clearErrors()
}

function saveGrant() {
  const owner = selectedOwner.value
  if (!owner) return
  actionNotice.value = ''
  const options = {
    preserveScroll: true,
    onSuccess: () => { grantModalOpen.value = false; editingGrant.value = null; selectedOwner.value = null },
    onError: () => { actionNotice.value = 'Perubahan akses belum tersimpan. Periksa isian yang ditandai.' },
  }
  const grantId = editingGrant.value?.id
  if (grantId) grantForm.patch(route('admin.subscriptions.grants.update', grantId), options)
  else grantForm.post(route('admin.subscriptions.grants.store', owner.id), options)
}

function openRevoke(owner: OwnerRow, grant: Grant) {
  selectedOwner.value = owner
  revokingGrant.value = grant
  revokeForm.reset()
  revokeForm.clearErrors()
  revokeModalOpen.value = true
}

function closeRevoke() {
  if (revokeForm.processing) return
  revokeModalOpen.value = false
  revokingGrant.value = null
  selectedOwner.value = null
  revokeForm.reset()
  revokeForm.clearErrors()
}

function revokeGrant() {
  const grant = revokingGrant.value
  if (!grant) return
  actionNotice.value = ''
  revokeForm.post(route('admin.subscriptions.grants.revoke', grant.id), {
    preserveScroll: true,
    onSuccess: () => closeRevoke(),
    onError: () => { actionNotice.value = 'Akses belum dicabut. Periksa alasan pencabutan.' },
  })
}

function statusLabel(status: string): string {
  if (status === 'active') return 'Aktif'
  if (status === 'scheduled') return 'Terjadwal'
  if (status === 'expired') return 'Kedaluwarsa'
  if (status === 'revoked') return 'Dicabut'
  return status
}

function statusTone(status: string): 'success' | 'warning' | 'danger' | 'neutral' | 'brand' {
  if (status === 'active') return 'success'
  if (status === 'scheduled') return 'brand'
  if (status === 'expired') return 'warning'
  if (status === 'revoked') return 'danger'
  return 'neutral'
}

function actionLabel(action: string): string {
  const labels: Record<string, string> = {
    price_updated: 'Harga tahunan diubah',
    grant_created: 'Akses outlet diberikan',
    grant_updated: 'Akses outlet diubah',
    grant_revoked: 'Akses outlet dicabut',
  }
  return labels[action] ?? action.replaceAll('_', ' ')
}

function snapshot(state: Record<string, unknown> | null): string {
  if (!state) return '—'
  try { return JSON.stringify(state) } catch { return 'Perubahan tercatat' }
}
</script>

<template>
  <AdminLayout title="Langganan" subtitle="Kelola kuota outlet tambahan dan akses Owner">
    <div v-if="actionNotice" role="status" aria-live="polite" class="mb-4 rounded-xl border border-warning/40 bg-warning/10 px-4 py-3 text-sm text-ink">
      {{ actionNotice }}
    </div>

    <div class="mb-5 grid gap-3 sm:grid-cols-2 xl:grid-cols-3">
      <Card>
        <div class="flex items-start gap-3">
          <span class="flex size-10 shrink-0 items-center justify-center rounded-xl bg-brand-soft text-brand"><CircleDollarSign class="size-5" aria-hidden="true" /></span>
          <div><p class="text-xs text-ink-muted">Harga paket tahunan</p><p class="mt-1 text-lg font-semibold text-ink">{{ formatRupiah(annual_price) }}</p><p class="text-xs text-ink-subtle">per 1 outlet tambahan · {{ annual_term_months }} bulan</p></div>
        </div>
      </Card>
      <Card>
        <div class="flex items-start gap-3">
          <span class="flex size-10 shrink-0 items-center justify-center rounded-xl bg-success/12 text-success"><Users class="size-5" aria-hidden="true" /></span>
          <div><p class="text-xs text-ink-muted">Owner dengan slot berbayar aktif</p><p class="mt-1 text-lg font-semibold text-ink">{{ formatNumber(activeOwnerCount) }}</p><p class="text-xs text-ink-subtle">dari Owner pada halaman ini</p></div>
        </div>
      </Card>
      <Card class="sm:col-span-2 xl:col-span-1">
        <div class="flex items-start gap-3">
          <span class="flex size-10 shrink-0 items-center justify-center rounded-xl bg-warning/15 text-warning"><ShieldCheck class="size-5" aria-hidden="true" /></span>
          <p class="text-sm leading-6 text-ink">Setiap Owner mendapat 1 outlet gratis. Slot berbayar memberi kuota untuk outlet tambahan.</p>
        </div>
      </Card>
    </div>

    <div class="mb-5 rounded-2xl border border-warning/40 bg-warning/10 p-4 text-sm text-ink" role="note">
      Jika langganan kedaluwarsa atau dicabut, Owner tidak bisa membuat outlet tambahan sampai akses aktif kembali. Outlet yang sudah ada, transaksi, dan data tetap bisa digunakan; tidak ada data yang dihapus.
    </div>

    <div class="grid gap-5 xl:grid-cols-[minmax(0,0.85fr)_minmax(0,1.15fr)]">
      <Card title="Pengaturan harga" description="Paket aktif saat ini hanya tahunan. Periode lain belum tersedia sampai harganya ditetapkan.">
        <form class="space-y-4" @submit.prevent="saveAnnualPrice">
          <FormField label="Harga per slot outlet tambahan" :error="priceForm.errors.annual_price" hint="Rupiah, berlaku untuk 12 bulan. Rentang yang diizinkan: Rp1.000–Rp100.000.000." required>
            <Input v-model.number="priceForm.annual_price" type="number" min="1000" max="100000000" step="1000" required :invalid="!!priceForm.errors.annual_price" />
          </FormField>
          <FormField label="Alasan perubahan harga" :error="priceForm.errors.reason" hint="Minimal 10 karakter. Alasan ini masuk ke log audit." required>
            <textarea v-model="priceForm.reason" rows="2" maxlength="1000" required class="w-full rounded-xl border border-border-strong bg-surface-raised px-3 py-2 text-sm text-ink focus:border-brand focus:outline-none" placeholder="Contoh: penyesuaian harga paket tahunan" />
          </FormField>
          <div class="flex flex-wrap items-center justify-between gap-3">
            <p class="text-xs text-ink-muted">Harga sekarang: <strong class="text-ink">{{ formatRupiah(annual_price) }}</strong> / tahun</p>
            <Button type="submit" :disabled="priceForm.processing || priceForm.annual_price < 1000 || priceForm.annual_price > 100000000">
              {{ priceForm.processing ? 'Menyimpan…' : 'Simpan harga' }}
            </Button>
          </div>
          <p v-if="priceForm.errors.annual_price" class="text-xs text-danger" role="alert">{{ priceForm.errors.annual_price }}</p>
        </form>
      </Card>

      <Card title="Akses Owner" description="Periksa kuota outlet dan kelola akses tambahan secara manual.">
        <div class="mb-4 max-w-sm">
          <label for="subscription-owner-search" class="mb-1.5 block text-xs font-medium text-ink">Cari Owner</label>
          <div class="relative">
            <Search class="pointer-events-none absolute top-1/2 left-3 size-4 -translate-y-1/2 text-ink-subtle" aria-hidden="true" />
            <Input id="subscription-owner-search" v-model="search" type="search" placeholder="Nama atau email Owner" class="pl-9" />
          </div>
        </div>

        <EmptyState v-if="!owners.data.length" :icon="Store" title="Owner tidak ditemukan" description="Ubah kata pencarian, lalu coba lagi." />

        <div v-else class="space-y-3">
          <article v-for="owner in owners.data" :key="owner.id" class="rounded-xl border border-border p-4">
            <div class="flex flex-wrap items-start justify-between gap-3">
              <div class="min-w-0">
                <h3 class="truncate text-sm font-semibold text-ink">{{ owner.name }}</h3>
                <p class="break-all text-xs text-ink-muted">{{ owner.email }}</p>
              </div>
              <Button size="sm" @click="openGrant(owner)">
                {{ owner.paid_slots_active ? 'Tambah slot' : 'Berikan akses' }}
              </Button>
            </div>

            <dl class="mt-4 grid grid-cols-2 gap-2 sm:grid-cols-4">
              <div class="rounded-lg bg-surface-sunken p-2.5"><dt class="text-[11px] text-ink-subtle">Outlet aktif</dt><dd class="mt-0.5 text-sm font-semibold text-ink">{{ formatNumber(owner.active_outlets_count) }}</dd></div>
              <div class="rounded-lg bg-surface-sunken p-2.5"><dt class="text-[11px] text-ink-subtle">Gratis</dt><dd class="mt-0.5 text-sm font-semibold text-ink">{{ formatNumber(owner.free_outlet_limit) }}</dd></div>
              <div class="rounded-lg bg-surface-sunken p-2.5"><dt class="text-[11px] text-ink-subtle">Slot berbayar aktif</dt><dd class="mt-0.5 text-sm font-semibold text-ink">{{ formatNumber(owner.paid_slots_active) }}</dd></div>
              <div class="rounded-lg bg-surface-sunken p-2.5"><dt class="text-[11px] text-ink-subtle">Kuota outlet</dt><dd class="mt-0.5 text-sm font-semibold text-ink">{{ formatNumber(owner.allowed_outlets) }}</dd></div>
            </dl>

            <p class="mt-3 text-xs" :class="owner.can_create_outlet ? 'text-success' : 'text-ink-muted'">
              {{ owner.can_create_outlet ? 'Masih dapat membuat outlet sesuai kuota.' : 'Kuota sudah digunakan; pembuatan outlet baru memerlukan slot aktif.' }}
            </p>

            <details class="mt-3 border-t border-border pt-3">
              <summary class="cursor-pointer rounded text-xs font-medium text-brand focus-visible:outline-2 focus-visible:outline-brand">Riwayat akses outlet ({{ owner.grants.length }})</summary>
              <div v-if="owner.grants.length" class="mt-3 space-y-2">
                <div v-for="grant in owner.grants" :key="grant.id" class="rounded-lg border border-border bg-surface p-3">
                  <div class="flex flex-wrap items-center justify-between gap-2">
                    <div class="flex flex-wrap items-center gap-2"><Badge :tone="statusTone(grant.status)">{{ statusLabel(grant.status) }}</Badge><span class="text-xs text-ink">{{ grant.slots }} slot outlet tambahan</span><span class="text-xs text-ink-muted">{{ grant.active_slots }} aktif</span></div>
                    <div class="flex gap-2">
                      <Button size="sm" variant="outline" :disabled="!['active', 'scheduled'].includes(grant.status)" @click="openEdit(owner, grant)">Ubah</Button>
                      <Button size="sm" variant="danger" :disabled="!['active', 'scheduled'].includes(grant.status)" @click="openRevoke(owner, grant)">Cabut</Button>
                    </div>
                  </div>
                  <p class="mt-2 text-xs text-ink-muted">{{ formatIsoDateTime(grant.starts_at) }} – {{ formatIsoDateTime(grant.ends_at) }}</p>
                  <p v-if="grant.reason" class="mt-1 text-xs text-ink-muted">Alasan: {{ grant.reason }}</p>
                </div>
              </div>
              <p v-else class="mt-3 text-xs text-ink-muted">Belum ada riwayat akses tambahan.</p>
            </details>
          </article>
          <Pagination :meta="owners" />
        </div>
      </Card>
    </div>

    <Card class="mt-5" title="Log perubahan langganan" description="Catatan audit berisi siapa yang melakukan perubahan, Owner terkait, perubahan sebelum/sesudah, alasan, dan waktu.">
      <EmptyState v-if="!audit_logs?.data?.length" :icon="History" title="Belum ada catatan perubahan" description="Perubahan harga dan akses manual akan tercatat di sini." />
      <div v-else class="space-y-3">
        <article v-for="entry in audit_logs.data" :key="entry.id" class="rounded-xl border border-border p-3 sm:p-4">
          <div class="flex flex-wrap items-start justify-between gap-2">
            <div><p class="text-sm font-medium text-ink">{{ actionLabel(entry.action) }}</p><p class="mt-0.5 text-xs text-ink-muted">{{ entry.actor?.name ?? 'Sistem' }} · untuk {{ entry.owner?.name ?? (entry.action === 'price_updated' ? 'Pengaturan harga' : 'Owner tidak tersedia') }}</p></div>
            <time class="text-xs text-ink-subtle">{{ formatIsoDateTime(entry.occurred_at) }}</time>
          </div>
          <p v-if="entry.reason" class="mt-2 text-xs text-ink-muted">Alasan: {{ entry.reason }}</p>
          <div class="mt-2 grid gap-2 sm:grid-cols-2">
            <div class="min-w-0 rounded-lg bg-surface-sunken p-2"><p class="text-[10px] font-semibold uppercase tracking-wide text-ink-subtle">Sebelum</p><pre class="mt-1 whitespace-pre-wrap break-all text-[11px] text-ink-muted">{{ snapshot(entry.before_state) }}</pre></div>
            <div class="min-w-0 rounded-lg bg-surface-sunken p-2"><p class="text-[10px] font-semibold uppercase tracking-wide text-ink-subtle">Sesudah</p><pre class="mt-1 whitespace-pre-wrap break-all text-[11px] text-ink-muted">{{ snapshot(entry.after_state) }}</pre></div>
          </div>
        </article>
        <Pagination v-if="audit_logs" :meta="audit_logs" />
      </div>
    </Card>

    <Modal v-model:open="grantModalOpen" :title="grantTitle" size="lg">
      <form class="space-y-4" @submit.prevent="saveGrant">
        <p v-if="selectedOwner" class="text-sm text-ink-muted">Owner: <strong class="text-ink">{{ selectedOwner.name }}</strong> · {{ selectedOwner.email }}</p>
        <div class="rounded-xl border border-warning/40 bg-warning/10 p-3 text-xs leading-5 text-ink">Masa akses berakhir setelah tanggal yang dipilih. Outlet yang sudah ada tetap aktif dan datanya tidak dihapus.</div>
        <div class="grid gap-4 sm:grid-cols-2">
          <FormField label="Jumlah slot outlet tambahan" :error="grantForm.errors.slots" hint="Satu slot menambah kuota satu outlet." required>
            <Input v-model.number="grantForm.slots" type="number" min="1" max="100" required :invalid="!!grantForm.errors.slots" />
          </FormField>
          <div class="rounded-xl bg-surface-sunken p-3 text-xs text-ink-muted"><p class="font-medium text-ink">Harga paket acuan</p><p class="mt-1">{{ formatRupiah(annual_price) }} per slot / {{ annual_term_months }} bulan.</p><p class="mt-1">Pemberian di sini bersifat manual dan tidak memproses pembayaran.</p></div>
          <FormField label="Mulai berlaku" :error="grantForm.errors.starts_at" required>
            <Input v-model="grantForm.starts_at" type="date" required :invalid="!!grantForm.errors.starts_at" />
          </FormField>
          <FormField label="Berakhir" :error="grantForm.errors.ends_at" required>
            <Input v-model="grantForm.ends_at" type="date" required :invalid="!!grantForm.errors.ends_at" />
          </FormField>
          <div class="sm:col-span-2">
            <FormField label="Alasan / catatan audit" :error="grantForm.errors.reason" hint="Minimal 10 karakter. Catatan ini tersimpan pada log perubahan." required>
              <textarea v-model="grantForm.reason" rows="3" maxlength="1000" required class="w-full rounded-xl border border-border-strong bg-surface-raised px-3 py-2 text-sm text-ink focus:border-brand focus:outline-none" placeholder="Contoh: kompensasi layanan / pembayaran diterima manual" />
            </FormField>
          </div>
        </div>
        <div v-if="Object.keys(grantForm.errors).length" role="alert" class="rounded-xl border border-danger/30 bg-danger-soft px-3 py-2 text-sm text-danger">Periksa kembali input yang memiliki pesan kesalahan.</div>
        <div class="flex flex-wrap justify-end gap-2 border-t border-border pt-4">
          <Button type="button" variant="ghost" :disabled="grantForm.processing" @click="closeGrant">Batal</Button>
          <Button type="submit" :disabled="grantForm.processing">{{ grantForm.processing ? 'Menyimpan…' : editingGrant ? 'Simpan perubahan' : 'Berikan akses' }}</Button>
        </div>
      </form>
    </Modal>

    <Modal v-model:open="revokeModalOpen" title="Cabut akses outlet tambahan">
      <form class="space-y-4" @submit.prevent="revokeGrant">
        <div class="rounded-xl border border-warning/40 bg-warning/10 p-3 text-sm leading-6 text-ink">
          Pencabutan akan menghentikan pembuatan outlet baru setelah slot aktif habis. Outlet yang sudah berjalan, transaksi, dan data tidak akan dihapus atau dikunci.
        </div>
        <p v-if="selectedOwner && revokingGrant" class="text-sm text-ink-muted">{{ selectedOwner.name }} · {{ revokingGrant.slots }} slot outlet</p>
        <FormField label="Alasan pencabutan" :error="revokeForm.errors.reason" hint="Minimal 10 karakter. Tersimpan pada log audit." required>
          <textarea v-model="revokeForm.reason" rows="3" maxlength="1000" required class="w-full rounded-xl border border-border-strong bg-surface-raised px-3 py-2 text-sm text-ink focus:border-brand focus:outline-none" placeholder="Tuliskan alasan pencabutan" />
        </FormField>
        <div v-if="revokeForm.errors.reason" role="alert" class="text-xs text-danger">{{ revokeForm.errors.reason }}</div>
        <div class="flex flex-wrap justify-end gap-2 border-t border-border pt-4">
          <Button type="button" variant="ghost" :disabled="revokeForm.processing" @click="closeRevoke"><X class="size-4" aria-hidden="true" />Batal</Button>
          <Button type="submit" variant="danger" :disabled="revokeForm.processing || revokeForm.reason.trim().length < 10">{{ revokeForm.processing ? 'Memproses…' : 'Cabut akses' }}</Button>
        </div>
      </form>
    </Modal>
  </AdminLayout>
</template>
