<script setup lang="ts">
import { router } from '@inertiajs/vue3'
import { ref } from 'vue'
import { ClipboardCheck, MapPin, UserRound } from '@lucide/vue'
import AppLayout from '@/Layouts/AppLayout.vue'
import Badge from '@/Components/ui/Badge.vue'
import Card from '@/Components/ui/Card.vue'
import DataTable from '@/Components/ui/DataTable.vue'
import EmptyState from '@/Components/ui/EmptyState.vue'
import FormField from '@/Components/ui/FormField.vue'
import Input from '@/Components/ui/Input.vue'
import Pagination from '@/Components/ui/Pagination.vue'
import { formatDate, formatDateTime, formatNumber } from '@/lib/utils'
import type { Paginated } from '@/types'

interface Member { id: number; name: string }
interface AttendanceRow {
  id: string
  employee_id: number | null
  employee_name: string
  employee_role: string
  work_date: string
  check_in_at: number | null
  check_out_at: number | null
  check_in_latitude: string | number | null
  check_in_longitude: string | number | null
  check_in_accuracy_m: string | number | null
  check_in_distance_m: string | number | null
  check_in_status: string | null
  check_in_photo_url: string | null
  check_out_latitude: string | number | null
  check_out_longitude: string | number | null
  check_out_accuracy_m: string | number | null
  check_out_distance_m: string | number | null
  check_out_status: string | null
  check_out_photo_url: string | null
}
interface StatusOption { value: string; label: string }

const props = defineProps<{
  store: { id: number; name: string }
  records: Paginated<AttendanceRow>
  members: Member[]
  filters: { from: string; to: string; employee_id: string | number; status: string }
  status_options: StatusOption[]
}>()

const photoDialog = ref<HTMLDialogElement | null>(null)
const selectedPhoto = ref<{ url: string; label: string } | null>(null)

const columns = [
  { key: 'employee', label: 'Karyawan' },
  { key: 'work_date', label: 'Tanggal' },
  { key: 'check_in', label: 'Masuk' },
  { key: 'check_out', label: 'Pulang' },
  { key: 'verification', label: 'Verifikasi' },
  { key: 'evidence', label: 'Bukti' },
]

function applyFilters(event: Event) {
  event.preventDefault()
  const form = new FormData(event.currentTarget as HTMLFormElement)
  router.get(route('reports.attendance'), {
    from: String(form.get('from') ?? ''),
    to: String(form.get('to') ?? ''),
    employee_id: String(form.get('employee_id') ?? ''),
    status: String(form.get('status') ?? ''),
  }, { preserveState: true, preserveScroll: true, replace: true })
}

function statusLabel(value: string | null): string {
  return props.status_options.find(option => option.value === value)?.label ?? (value ? 'Perlu diperiksa' : 'Belum absen')
}

function statusTone(value: string | null): 'success' | 'warning' | 'danger' | 'neutral' {
  if (value === 'verified') return 'success'
  if (value === 'outside_geofence') return 'danger'
  if (value === 'low_accuracy' || value === 'location_unverified') return 'warning'
  return 'neutral'
}

function measurement(value: string | number | null, suffix: string): string {
  if (value === null) return '—'
  return `${formatNumber(Number(value))} ${suffix}`
}

function openPhoto(url: string | null, label: string): void {
  if (!url) return
  selectedPhoto.value = { url, label }
  photoDialog.value?.showModal()
}

function closePhoto(): void {
  photoDialog.value?.close()
}
</script>

<template>
  <AppLayout title="Absensi" :subtitle="`Outlet ${store.name} · data absensi karyawan dan Kasir`">
    <Card title="Filter absensi" description="Riwayat hanya memuat anggota outlet aktif.">
      <form class="grid gap-3 md:grid-cols-2 xl:grid-cols-5" @submit="applyFilters">
        <FormField label="Dari tanggal">
          <Input name="from" type="date" :value="filters.from" required />
        </FormField>
        <FormField label="Sampai tanggal">
          <Input name="to" type="date" :value="filters.to" required />
        </FormField>
        <FormField label="Anggota">
          <select name="employee_id" :value="filters.employee_id" class="h-11 w-full rounded-xl border border-border-strong bg-surface-raised px-3 text-sm text-ink focus:border-brand focus:outline-none">
            <option value="">Semua anggota</option>
            <option v-for="member in members" :key="member.id" :value="member.id">{{ member.name }}</option>
          </select>
        </FormField>
        <FormField label="Status lokasi">
          <select name="status" :value="filters.status" class="h-11 w-full rounded-xl border border-border-strong bg-surface-raised px-3 text-sm text-ink focus:border-brand focus:outline-none">
            <option value="">Semua status</option>
            <option v-for="option in status_options" :key="option.value" :value="option.value">{{ option.label }}</option>
          </select>
        </FormField>
        <div class="flex items-end">
          <button type="submit" class="min-h-11 w-full rounded-xl bg-brand px-4 text-sm font-semibold text-brand-ink hover:opacity-90 focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-brand">Tampilkan</button>
        </div>
      </form>
    </Card>

    <Card class="mt-4" title="Riwayat kehadiran" :description="`${records.total.toLocaleString('id-ID')} catatan · status lokasi bukan pengenalan wajah`" flush>
      <EmptyState
        v-if="!records.data.length"
        :icon="ClipboardCheck"
        title="Belum ada data absensi"
        description="Data akan muncul setelah Kasir atau karyawan melakukan check-in dari aplikasi Android."
      />
      <DataTable v-else :columns="columns" :rows="records.data">
        <template #cell-employee="{ row }">
          <div class="flex items-center gap-2">
            <UserRound class="size-4 shrink-0 text-ink-subtle" aria-hidden="true" />
            <div class="min-w-0">
              <p class="truncate font-medium">{{ row.employee_name }}</p>
              <p class="text-xs text-ink-subtle">{{ row.employee_role === 'cashier' ? 'Kasir' : 'Karyawan' }}</p>
            </div>
          </div>
        </template>
        <template #cell-work_date="{ row }">
          <span class="whitespace-nowrap">{{ formatDate(new Date(`${row.work_date}T00:00:00+07:00`).getTime()) }}</span>
        </template>
        <template #cell-check_in="{ row }">
          <div class="min-w-36 space-y-1">
            <p class="font-medium tabular-nums">{{ formatDateTime(row.check_in_at) }}</p>
            <Badge :tone="statusTone(row.check_in_status)">{{ statusLabel(row.check_in_status) }}</Badge>
            <p v-if="row.check_in_distance_m !== null" class="flex items-center gap-1 text-xs text-ink-muted"><MapPin class="size-3" aria-hidden="true" />{{ measurement(row.check_in_distance_m, 'm') }} dari outlet · GPS ±{{ measurement(row.check_in_accuracy_m, 'm') }}</p>
          </div>
        </template>
        <template #cell-check_out="{ row }">
          <div class="min-w-36 space-y-1">
            <p class="font-medium tabular-nums">{{ formatDateTime(row.check_out_at) }}</p>
            <Badge v-if="row.check_out_at !== null" :tone="statusTone(row.check_out_status)">{{ statusLabel(row.check_out_status) }}</Badge>
            <p v-if="row.check_out_distance_m !== null" class="flex items-center gap-1 text-xs text-ink-muted"><MapPin class="size-3" aria-hidden="true" />{{ measurement(row.check_out_distance_m, 'm') }} dari outlet · GPS ±{{ measurement(row.check_out_accuracy_m, 'm') }}</p>
          </div>
        </template>
        <template #cell-verification="{ row }">
          <div class="space-y-1 text-xs">
            <p>Masuk: {{ statusLabel(row.check_in_status) }}</p>
            <p v-if="row.check_out_at !== null">Pulang: {{ statusLabel(row.check_out_status) }}</p>
          </div>
        </template>
        <template #cell-evidence="{ row }">
          <div class="flex flex-col items-start gap-2 text-xs">
            <button v-if="row.check_in_photo_url" type="button" class="min-h-11 inline-flex items-center text-brand underline focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-brand" :aria-label="`Lihat selfie masuk ${row.employee_name}`" aria-haspopup="dialog" @click="openPhoto(row.check_in_photo_url, `Selfie masuk · ${row.employee_name}`)">Selfie masuk</button>
            <button v-if="row.check_out_photo_url" type="button" class="min-h-11 inline-flex items-center text-brand underline focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-brand" :aria-label="`Lihat selfie pulang ${row.employee_name}`" aria-haspopup="dialog" @click="openPhoto(row.check_out_photo_url, `Selfie pulang · ${row.employee_name}`)">Selfie pulang</button>
            <span v-if="!row.check_in_photo_url && !row.check_out_photo_url" class="text-ink-subtle">—</span>
          </div>
        </template>
      </DataTable>
      <Pagination :meta="records" />
    </Card>

    <dialog
      ref="photoDialog"
      aria-labelledby="attendance-photo-title"
      class="m-auto w-[min(92vw,44rem)] max-w-none rounded-2xl border border-border bg-surface p-0 text-ink shadow-2xl backdrop:bg-black/70"
      @click.self="closePhoto"
    >
      <div v-if="selectedPhoto" class="space-y-4 p-4 sm:p-6">
        <div class="flex items-center justify-between gap-4">
          <h2 id="attendance-photo-title" class="text-base font-semibold">{{ selectedPhoto.label }}</h2>
          <button type="button" class="min-h-11 min-w-11 rounded-xl border border-border px-3 text-sm font-medium hover:bg-surface-raised focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-brand" aria-label="Tutup pratinjau selfie" @click="closePhoto">Tutup</button>
        </div>
        <div class="flex max-h-[78vh] justify-center overflow-auto rounded-xl bg-surface-raised p-2">
          <img :src="selectedPhoto.url" :alt="selectedPhoto.label" class="max-h-[74vh] max-w-full object-contain">
        </div>
      </div>
    </dialog>
  </AppLayout>
</template>
