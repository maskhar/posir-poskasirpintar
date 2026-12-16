<script setup lang="ts">
import { computed, onBeforeUnmount, ref } from 'vue'
import { watchDebounced } from '@vueuse/core'
import { Link } from '@inertiajs/vue3'
import AdminLayout from '@/Layouts/AdminLayout.vue'
import Card from '@/Components/ui/Card.vue'
import StatTile from '@/Components/StatTile.vue'
import Badge from '@/Components/ui/Badge.vue'
import ChartCard from '@/Components/charts/ChartCard.vue'
import BaseChart from '@/Components/charts/BaseChart.vue'
import MonthlySeriesPanel from '@/Components/admin/MonthlySeriesPanel.vue'
import { CATEGORICAL } from '@/charts/theme'
import { monthLabel, tooltipRow, tooltipTitle } from '@/charts/format'
import { theme } from '@/lib/theme'
import { formatIsoDate, formatIsoDateTime, formatNumber, formatRupiah } from '@/lib/utils'
import { channelLabel, statusLabel, statusTone } from '@/lib/donation'

interface RecentStore {
  id: number
  name: string
  owner: string | null
  created_at: string | null
}

interface RecentDonation {
  id: number
  name: string
  amount: number
  channel: string
  status: string
  created_at: string | null
}

interface DashboardSearchUser {
  id: number
  name: string
  email: string
  active: boolean
  stores: Array<{ id: number; name: string; role: string }>
}

interface DashboardSearchStore {
  id: number
  name: string
  owner: { id: number; name: string; email: string } | null
  active: boolean
  member_count: number
}

interface DashboardSearchResults {
  query: string
  users: DashboardSearchUser[]
  stores: DashboardSearchStore[]
}

const props = defineProps<{
  kpi: {
    stores: number
    users: number
    products: number
    orders: number
    revenue: number
    donation_amount: number
    donation_count: number
  }
  growth: { months: string[]; stores: number[]; users: number[] }
  revenue: { months: string[]; values: number[] }
  donations: { months: string[]; values: number[] }
  recent_stores: RecentStore[]
  recent_donations: RecentDonation[]
  ops_health: {
    checked_at: string | null
    status: 'healthy' | 'degraded' | 'partial'
    components: Array<{
      key: string
      label: string
      status: 'healthy' | 'unavailable' | 'unknown'
      detail: string
    }>
  }
  subscription_summary: {
    annual_price: number
    active_outlets: number
    archived_outlets: number
    owners: number
    active_grants: number
    expiring_grants: number
    expired_grants: number
    granted_slots: number
  }
  followups: { pending_onboarding: number; accounts_without_outlet: number }
  recent_activity: Array<{
    id: string
    action: string
    actor: string | null
    subject: string
    occurred_at: string | null
    status?: string
  }>
}>()

const growthEmpty = computed(
  () => props.growth.stores.every((v) => v === 0) && props.growth.users.every((v) => v === 0),
)

const searchQuery = ref('')
const searchResults = ref<DashboardSearchResults | null>(null)
const searchLoading = ref(false)
const searchError = ref('')
let searchRequest: AbortController | null = null

function clearSearch(): void {
  searchRequest?.abort()
  searchRequest = null
  searchLoading.value = false
  searchResults.value = null
  searchError.value = ''
}

async function runSearch(query: string): Promise<void> {
  const normalized = query.trim()
  if (normalized.length < 2) {
    clearSearch()
    return
  }

  searchRequest?.abort()
  const request = new AbortController()
  searchRequest = request
  searchLoading.value = true
  searchError.value = ''

  try {
    const response = await fetch(`${route('admin.dashboard.search')}?q=${encodeURIComponent(normalized)}`, {
      headers: { Accept: 'application/json', 'X-Requested-With': 'XMLHttpRequest' },
      credentials: 'same-origin',
      signal: request.signal,
    })
    if (!response.ok) throw new Error('Pencarian gagal dimuat. Coba lagi.')

    searchResults.value = (await response.json()) as DashboardSearchResults
  } catch (error) {
    if (!(error instanceof Error && error.name === 'AbortError')) {
      searchError.value = error instanceof Error ? error.message : 'Pencarian gagal dimuat. Coba lagi.'
      searchResults.value = null
    }
  } finally {
    if (searchRequest === request) {
      searchLoading.value = false
      searchRequest = null
    }
  }
}

watchDebounced(searchQuery, (value) => void runSearch(value), { debounce: 250, maxWait: 600 })
onBeforeUnmount(() => searchRequest?.abort())

const healthStatus = computed(() => ({
  healthy: { label: 'Berfungsi', tone: 'success' as const },
  degraded: { label: 'Perlu perhatian', tone: 'warning' as const },
  partial: { label: 'Pemeriksaan sebagian', tone: 'neutral' as const },
}))

function componentStatus(status: string): { label: string; tone: 'success' | 'warning' | 'danger' | 'neutral' } {
  if (status === 'healthy') return { label: 'Normal', tone: 'success' }
  if (status === 'unavailable') return { label: 'Tidak tersedia', tone: 'danger' }
  return { label: 'Belum diketahui', tone: 'neutral' }
}

function activityLabel(action: string): string {
  const labels: Record<string, string> = {
    grant_created: 'Akses outlet tambahan diberikan',
    grant_updated: 'Akses outlet tambahan diubah',
    grant_revoked: 'Akses outlet tambahan dicabut',
    price_updated: 'Harga langganan diubah',
    owner_created: 'Akun owner dibuat',
    user_status_changed: 'Status pengguna diubah',
    user_password_reset_sent: 'Tautan reset password dikirim',
    user_temporary_password_set: 'Password sementara diatur',
    user_superadmin_changed: 'Akses Superadmin pengguna diubah',
    user_deleted: 'Akun pengguna dihapus permanen',
    store_archived: 'Toko diarsipkan',
    store_recreated: 'Toko kosong baru dibuat',
    store_owner_transferred: 'Pemilik toko dialihkan',
    store_hard_reset: 'Toko di-reset',
    store_deleted: 'Toko dihapus permanen',
    store_imported: 'Data toko diimpor',
    store_import_previewed: 'Pratinjau impor dibuat',
    store_access_revoked: 'Akses anggota toko dicabut',
    store_cleanup_retried: 'Pembersihan data toko dicoba ulang',
    user_cleanup_retried: 'Pembersihan akun dicoba ulang',
    data_exported: 'Data sensitif diekspor',
    donation_reviewed: 'Donasi ditinjau',
    donation_settings_changed: 'Pengaturan donasi diubah',
  }

  return labels[action] ?? action.replaceAll('.', ' ').replaceAll('_', ' ')
}

// Dua seri, satuan sama (jumlah pendaftaran) → satu sumbu.
const growthOption = computed(() => {
  const palette = CATEGORICAL[theme.value]
  const labels = props.growth.months.map(monthLabel)

  return {
    grid: { left: 8, right: 16, top: 28, bottom: 8, containLabel: true },
    legend: { top: 0, left: 0, data: ['Toko baru', 'Pengguna baru'] },
    tooltip: {
      trigger: 'axis',
      formatter: (params: Array<{ dataIndex: number }>) => {
        const index = params[0]?.dataIndex ?? 0

        return [
          tooltipTitle(labels[index] ?? ''),
          tooltipRow(palette[0], 'Toko baru', formatNumber(props.growth.stores[index] ?? 0)),
          tooltipRow(palette[1], 'Pengguna baru', formatNumber(props.growth.users[index] ?? 0)),
        ].join('')
      },
    },
    xAxis: { type: 'category', data: labels, boundaryGap: false, axisLabel: { hideOverlap: true } },
    yAxis: { type: 'value', minInterval: 1 },
    series: [
      { name: 'Toko baru', type: 'line', data: props.growth.stores, color: palette[0] },
      { name: 'Pengguna baru', type: 'line', data: props.growth.users, color: palette[1] },
    ],
  }
})
</script>

<template>
  <AdminLayout title="Ringkasan platform" subtitle="Angka lintas toko, 12 bulan terakhir">
    <div class="space-y-6">
      <Card
        title="Pencarian global"
        description="Cari pengguna, email, atau nama toko di seluruh platform."
      >
        <label for="platform-global-search" class="mb-2 block text-sm font-medium text-ink">
          Pengguna atau toko
        </label>
        <div class="flex flex-col gap-3 sm:flex-row">
          <input
            id="platform-global-search"
            v-model="searchQuery"
            type="search"
            maxlength="100"
            autocomplete="off"
            placeholder="Minimal 2 karakter…"
            class="min-h-11 min-w-0 flex-1 rounded-xl border border-border-strong bg-surface-raised px-3 text-sm text-ink focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-brand"
            aria-describedby="platform-search-help"
            :aria-busy="searchLoading"
          />
          <Link
            :href="route('admin.users.index', { q: searchQuery.trim() || undefined })"
            class="inline-flex min-h-11 items-center justify-center rounded-xl border border-border px-4 text-sm font-medium text-ink hover:bg-surface-sunken focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-brand"
          >
            Buka daftar pengguna
          </Link>
        </div>
        <p id="platform-search-help" class="mt-2 text-xs text-ink-subtle">
          Hasil dibatasi agar pencarian tetap cepat. Tekan Tab untuk membuka hasil.
        </p>

        <p v-if="searchLoading" role="status" aria-live="polite" class="mt-4 text-sm text-ink-muted">
          Mencari…
        </p>
        <p v-else-if="searchError" role="alert" class="mt-4 flex flex-wrap items-center justify-between gap-2 rounded-xl bg-danger-soft px-3 py-2 text-sm text-danger">
          <span>{{ searchError }}</span>
          <button type="button" class="min-h-11 rounded-lg px-3 font-medium underline focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-danger" @click="runSearch(searchQuery)">
            Coba lagi
          </button>
        </p>
        <div v-else-if="searchQuery.trim().length >= 2 && searchResults" class="mt-4 grid gap-4 lg:grid-cols-2" aria-live="polite">
          <section aria-labelledby="search-users-heading" class="min-w-0">
            <h3 id="search-users-heading" class="mb-2 text-xs font-semibold tracking-wide text-ink-muted uppercase">
              Pengguna
            </h3>
            <ul v-if="searchResults.users.length" class="divide-y divide-border rounded-xl border border-border">
              <li v-for="user in searchResults.users" :key="user.id" class="flex min-w-0 items-center gap-3 px-3 py-3">
                <div class="min-w-0 flex-1">
                  <p class="truncate text-sm font-medium text-ink">{{ user.name }}</p>
                  <p class="truncate text-xs text-ink-muted">{{ user.email }}</p>
                  <p class="truncate text-xs text-ink-subtle">
                    {{ user.stores.length ? user.stores.map((store) => `${store.name} · ${store.role}`).join(', ') : 'Belum terhubung ke toko' }}
                  </p>
                </div>
                <Badge :tone="user.active ? 'success' : 'warning'">{{ user.active ? 'Aktif' : 'Nonaktif' }}</Badge>
                <Link
                  :href="route('admin.users.index', { q: user.email })"
                  class="rounded px-2 py-2 text-sm font-medium text-brand focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-brand"
                  :aria-label="`Buka daftar untuk pengguna ${user.name}`"
                >
                  Buka
                </Link>
              </li>
            </ul>
            <p v-else class="rounded-xl border border-dashed border-border px-3 py-4 text-sm text-ink-muted">
              Tidak ada pengguna yang cocok.
            </p>
          </section>

          <section aria-labelledby="search-stores-heading" class="min-w-0">
            <h3 id="search-stores-heading" class="mb-2 text-xs font-semibold tracking-wide text-ink-muted uppercase">
              Toko
            </h3>
            <ul v-if="searchResults.stores.length" class="divide-y divide-border rounded-xl border border-border">
              <li v-for="store in searchResults.stores" :key="store.id" class="flex min-w-0 items-center gap-3 px-3 py-3">
                <div class="min-w-0 flex-1">
                  <p class="truncate text-sm font-medium text-ink">{{ store.name }}</p>
                  <p class="truncate text-xs text-ink-muted">{{ store.owner?.name ?? 'Tanpa owner' }} · {{ formatNumber(store.member_count) }} anggota</p>
                </div>
                <Badge :tone="store.active ? 'success' : 'warning'">{{ store.active ? 'Aktif' : 'Arsip' }}</Badge>
                <Link
                  :href="route('admin.stores.show', store.id)"
                  class="rounded px-2 py-2 text-sm font-medium text-brand focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-brand"
                  :aria-label="`Buka toko ${store.name}`"
                >
                  Buka
                </Link>
              </li>
            </ul>
            <p v-else class="rounded-xl border border-dashed border-border px-3 py-4 text-sm text-ink-muted">
              Tidak ada toko yang cocok.
            </p>
          </section>
        </div>
        <p
          v-if="searchQuery.trim().length >= 2 && searchResults && !searchResults.users.length && !searchResults.stores.length"
          class="mt-3 text-sm text-ink-muted"
          role="status"
        >
          Tidak ada hasil. Coba nama toko, nama pengguna, atau email lain.
        </p>
        <p v-else-if="searchQuery.trim().length === 1" class="mt-4 text-sm text-ink-muted" role="status">
          Masukkan setidaknya 2 karakter untuk mencari.
        </p>
      </Card>

      <section aria-labelledby="platform-health-heading" class="space-y-3">
        <div class="flex flex-wrap items-end justify-between gap-2">
          <div>
            <h2 id="platform-health-heading" class="text-sm font-semibold text-ink">Diagnostik layanan</h2>
            <p class="text-xs text-ink-muted">Pemeriksaan backend, database, dan storage media saat dashboard merespons.</p>
          </div>
          <div class="flex flex-wrap items-center gap-2">
            <Badge :tone="healthStatus[ops_health.status].tone">{{ healthStatus[ops_health.status].label }}</Badge>
            <p class="text-xs text-ink-subtle">Diperiksa: {{ formatIsoDateTime(ops_health.checked_at) }}</p>
          </div>
        </div>
        <div class="grid gap-3 sm:grid-cols-2 xl:grid-cols-3">
          <article
            v-for="component in ops_health.components"
            :key="component.key"
            class="min-w-0 rounded-2xl border border-border bg-surface-raised p-4 shadow-sm"
          >
            <div class="flex flex-wrap items-center justify-between gap-2">
              <h3 class="text-sm font-semibold text-ink">{{ component.label }}</h3>
              <Badge :tone="componentStatus(component.status).tone">{{ componentStatus(component.status).label }}</Badge>
            </div>
            <p class="mt-2 break-words text-sm text-ink-muted">{{ component.detail }}</p>
          </article>
          <p v-if="!ops_health.components.length" class="rounded-xl border border-dashed border-border p-4 text-sm text-ink-muted">
            Status layanan belum tersedia.
          </p>
        </div>
        <p class="rounded-xl border border-border bg-surface-sunken px-3 py-2 text-xs text-ink-muted" role="note">
          Ini diagnostik dalam aplikasi, bukan pemantauan eksternal. Jika database mati total, dashboard juga mungkin tidak bisa dimuat. Konektivitas storage remote tidak diuji dengan menulis file.
        </p>
        <p class="sr-only" role="status">
          Status platform: {{ healthStatus[ops_health.status].label }}.
        </p>
      </section>

      <div class="grid gap-6 xl:grid-cols-2">
        <Card title="Langganan & outlet" description="Ringkasan kondisi akun owner dan outlet lintas platform">
          <div class="grid grid-cols-2 gap-3 sm:grid-cols-3">
            <div class="rounded-xl bg-surface-sunken p-3">
              <p class="text-xs text-ink-muted">Harga tahunan acuan</p>
              <p class="mt-1 text-lg font-semibold text-ink tabular-nums">{{ formatRupiah(subscription_summary.annual_price) }}</p>
            </div>
            <div class="rounded-xl bg-surface-sunken p-3">
              <p class="text-xs text-ink-muted">Owner</p>
              <p class="mt-1 text-xl font-semibold text-ink tabular-nums">{{ formatNumber(subscription_summary.owners) }}</p>
            </div>
            <div class="rounded-xl bg-surface-sunken p-3">
              <p class="text-xs text-ink-muted">Outlet aktif</p>
              <p class="mt-1 text-xl font-semibold text-ink tabular-nums">{{ formatNumber(subscription_summary.active_outlets) }}</p>
            </div>
            <div class="rounded-xl bg-surface-sunken p-3">
              <p class="text-xs text-ink-muted">Outlet arsip</p>
              <p class="mt-1 text-xl font-semibold text-ink tabular-nums">{{ formatNumber(subscription_summary.archived_outlets) }}</p>
            </div>
            <div class="rounded-xl bg-surface-sunken p-3">
              <p class="text-xs text-ink-muted">Grant aktif</p>
              <p class="mt-1 text-xl font-semibold text-ink tabular-nums">{{ formatNumber(subscription_summary.active_grants) }}</p>
            </div>
            <div class="rounded-xl bg-surface-sunken p-3">
              <p class="text-xs text-ink-muted">Slot outlet tambahan aktif</p>
              <p class="mt-1 text-xl font-semibold text-ink tabular-nums">{{ formatNumber(subscription_summary.granted_slots) }}</p>
            </div>
            <div class="rounded-xl bg-surface-sunken p-3">
              <p class="text-xs text-ink-muted">Grant kedaluwarsa</p>
              <p class="mt-1 text-xl font-semibold text-ink tabular-nums">{{ formatNumber(subscription_summary.expired_grants) }}</p>
            </div>
          </div>
          <div class="mt-4 flex flex-wrap items-center justify-between gap-3 border-t border-border pt-4">
            <p class="text-sm text-ink-muted">
              <span class="font-semibold text-ink">{{ formatNumber(subscription_summary.expiring_grants) }}</span>
              langganan akan berakhir dalam 30 hari.
            </p>
            <Link :href="route('admin.subscriptions.index')" class="min-h-11 rounded-lg px-3 py-2 text-sm font-medium text-brand hover:bg-brand-soft focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-brand">
              Kelola langganan
            </Link>
          </div>
          <p class="mt-3 text-xs text-ink-subtle">
            Grant manual menunjukkan hak akses outlet, bukan bukti pembayaran yang diterima.
          </p>
        </Card>

        <Card title="Perlu ditindaklanjuti" description="Akun atau alur yang masih menunggu penyelesaian">
          <ul class="divide-y divide-border">
            <li class="flex flex-wrap items-center justify-between gap-3 py-3 first:pt-0">
              <div class="min-w-0">
                <p class="text-sm font-medium text-ink">Onboarding tertunda</p>
                <p class="text-xs text-ink-muted">Akun owner belum menyelesaikan data awal.</p>
              </div>
              <div class="flex items-center gap-3">
                <Badge :tone="followups.pending_onboarding ? 'warning' : 'success'">{{ formatNumber(followups.pending_onboarding) }}</Badge>
                <Link :href="route('admin.users.index')" class="rounded px-2 py-2 text-sm font-medium text-brand focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-brand">Tinjau</Link>
              </div>
            </li>
            <li class="flex flex-wrap items-center justify-between gap-3 py-3 last:pb-0">
              <div class="min-w-0">
                <p class="text-sm font-medium text-ink">Akun tanpa akses outlet aktif</p>
                <p class="text-xs text-ink-muted">Akun selesai onboarding tanpa membership ke outlet aktif.</p>
              </div>
              <div class="flex items-center gap-3">
                <Badge :tone="followups.accounts_without_outlet ? 'warning' : 'success'">{{ formatNumber(followups.accounts_without_outlet) }}</Badge>
                <Link :href="route('admin.users.index')" class="rounded px-2 py-2 text-sm font-medium text-brand focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-brand">Tinjau</Link>
              </div>
            </li>
          </ul>
          <p v-if="!followups.pending_onboarding && !followups.accounts_without_outlet" class="mt-3 rounded-xl bg-success/10 px-3 py-2 text-sm text-success" role="status">
            Tidak ada tindak lanjut yang tertunda.
          </p>
        </Card>
      </div>

      <Card title="Aktivitas Superadmin terbaru" description="Audit baru mulai terekam setelah POSIR Web 0.3.0 aktif; riwayat lama tetap ada pada menu terkait." flush>
        <template #actions>
          <Link :href="route('admin.subscriptions.index')" class="text-xs font-medium text-brand">Riwayat langganan</Link>
        </template>
        <ul v-if="recent_activity.length" class="divide-y divide-border">
          <li v-for="activity in recent_activity" :key="activity.id" class="flex flex-col gap-1 px-5 py-3 sm:flex-row sm:items-center sm:gap-4">
            <div class="min-w-0 flex-1">
              <p class="text-sm font-medium text-ink">{{ activityLabel(activity.action) }}</p>
              <p class="truncate text-xs text-ink-muted">{{ activity.subject }} · oleh {{ activity.actor ?? 'Akun terhapus' }}</p>
            </div>
            <div class="flex items-center gap-3 sm:shrink-0">
              <Badge v-if="activity.status" :tone="activity.status === 'completed' ? 'success' : 'warning'">{{ activity.status }}</Badge>
              <time class="text-xs text-ink-subtle" :datetime="activity.occurred_at ?? undefined">{{ formatIsoDateTime(activity.occurred_at) }}</time>
            </div>
          </li>
        </ul>
        <p v-else class="px-5 py-8 text-center text-sm text-ink-subtle">
          Belum ada aktivitas Superadmin yang tercatat.
        </p>
      </Card>

      <div class="grid gap-4 sm:grid-cols-2 xl:grid-cols-4">
        <StatTile label="Toko" :value="formatNumber(kpi.stores)" :hint="`${formatNumber(kpi.users)} pengguna`" />
        <StatTile label="Produk" :value="formatNumber(kpi.products)" hint="Total lintas toko" />
        <StatTile
          label="Omzet platform"
          :value="formatRupiah(kpi.revenue)"
          :hint="`${formatNumber(kpi.orders)} transaksi selesai`"
        />
        <StatTile
          label="Donasi masuk"
          :value="formatRupiah(kpi.donation_amount)"
          :hint="`${formatNumber(kpi.donation_count)} dukungan`"
        />
      </div>

      <ChartCard
        title="Pertumbuhan toko & pengguna"
        description="Pendaftaran baru per bulan"
        :empty="growthEmpty"
      >
        <BaseChart :option="growthOption" :height="260" />

        <template #table>
          <table class="w-full border-collapse text-sm">
            <thead class="sticky top-0 bg-surface-raised">
              <tr class="border-b border-border">
                <th scope="col" class="px-5 py-2 text-left text-xs font-medium text-ink-muted uppercase">Bulan</th>
                <th scope="col" class="px-5 py-2 text-right text-xs font-medium text-ink-muted uppercase">Toko baru</th>
                <th scope="col" class="px-5 py-2 text-right text-xs font-medium text-ink-muted uppercase">Pengguna baru</th>
              </tr>
            </thead>
            <tbody>
              <tr v-for="(month, index) in growth.months" :key="month" class="border-b border-border last:border-0">
                <td class="px-5 py-2 text-ink">{{ monthLabel(month) }}</td>
                <td class="px-5 py-2 text-right text-ink tabular-nums">{{ formatNumber(growth.stores[index] ?? 0) }}</td>
                <td class="px-5 py-2 text-right text-ink tabular-nums">{{ formatNumber(growth.users[index] ?? 0) }}</td>
              </tr>
            </tbody>
          </table>
        </template>
      </ChartCard>

      <div class="grid gap-6 lg:grid-cols-2">
        <MonthlySeriesPanel
          title="Omzet seluruh toko"
          description="Transaksi selesai, per bulan"
          :months="revenue.months"
          :values="revenue.values"
          series-name="Omzet"
        />
        <MonthlySeriesPanel
          title="Donasi per bulan"
          description="Catatan manual + pembayaran online"
          :months="donations.months"
          :values="donations.values"
          series-name="Donasi"
          :hue="4"
        />
      </div>

      <div class="grid gap-6 lg:grid-cols-2">
        <Card title="Toko terbaru" flush>
          <template #actions>
            <Link :href="route('admin.stores.index')" class="text-xs font-medium text-brand">
              Lihat semua
            </Link>
          </template>
          <ul class="divide-y divide-border">
            <li v-for="store in recent_stores" :key="store.id" class="flex items-center gap-3 px-5 py-3">
              <div class="min-w-0 flex-1">
                <Link :href="route('admin.stores.show', store.id)" class="truncate text-sm font-medium text-ink hover:underline">
                  {{ store.name }}
                </Link>
                <p class="truncate text-xs text-ink-subtle">{{ store.owner ?? 'Tanpa pemilik' }}</p>
              </div>
              <p class="shrink-0 text-xs text-ink-muted">{{ formatIsoDate(store.created_at) }}</p>
            </li>
            <li v-if="!recent_stores.length" class="px-5 py-8 text-center text-sm text-ink-subtle">
              Belum ada toko.
            </li>
          </ul>
        </Card>

        <Card title="Donasi terbaru" flush>
          <template #actions>
            <Link :href="route('admin.donations.index')" class="text-xs font-medium text-brand">
              Lihat semua
            </Link>
          </template>
          <ul class="divide-y divide-border">
            <li v-for="donation in recent_donations" :key="donation.id" class="flex items-center gap-3 px-5 py-3">
              <div class="min-w-0 flex-1">
                <p class="truncate text-sm font-medium text-ink">{{ donation.name }}</p>
                <p class="truncate text-xs text-ink-subtle">
                  {{ formatIsoDate(donation.created_at) }} · {{ channelLabel(donation.channel) }}
                </p>
              </div>
              <p class="shrink-0 text-sm text-ink tabular-nums">{{ formatRupiah(donation.amount) }}</p>
              <Badge :tone="statusTone(donation.status)">{{ statusLabel(donation.status) }}</Badge>
            </li>
            <li v-if="!recent_donations.length" class="px-5 py-8 text-center text-sm text-ink-subtle">
              Belum ada donasi.
            </li>
          </ul>
        </Card>
      </div>
    </div>
  </AdminLayout>
</template>
