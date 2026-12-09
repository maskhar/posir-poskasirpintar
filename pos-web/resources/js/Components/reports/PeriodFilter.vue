<script setup lang="ts">
import { computed, ref, watch } from 'vue'
import { router } from '@inertiajs/vue3'
import { CalendarDays, ChevronLeft, ChevronRight } from '@lucide/vue'
import { cn } from '@/lib/utils'
import type { ReportPeriod } from '@/types/reports'

// `routeName` ada supaya filter yang sama bisa dipakai halaman impor/ekspor —
// rentangnya ikut masuk ke tautan unduhan di sana.
const props = withDefaults(
  defineProps<{ period: ReportPeriod; routeName?: string }>(),
  { routeName: 'reports.index' },
)

// Satu filter men-scope SELURUH halaman: semua panel dihitung ulang dari
// rentang yang sama, jadi KPI dan grafik tidak pernah bercerita beda.
const PRESETS = [
  { value: 'month', label: 'Bulan ini' },
  { value: 'last_month', label: 'Bulan lalu' },
  { value: 'today', label: 'Hari ini' },
  { value: '7d', label: '7 hari' },
  { value: '30d', label: '30 hari' },
  { value: '90d', label: '90 hari' },
] as const

const custom = ref(props.period.preset === 'custom')
const from = ref(props.period.from)
const to = ref(props.period.to)
const selectedMonth = ref(props.period.from.slice(0, 7))
const timezone = computed(() => props.period.timezone ?? 'Asia/Jakarta')

watch(
  () => props.period,
  (value) => {
    from.value = value.from
    to.value = value.to
    selectedMonth.value = value.from.slice(0, 7)
    custom.value = value.preset === 'custom'
  },
)

function go(query: Record<string, string>) {
  router.get(route(props.routeName), query, {
    preserveState: true,
    preserveScroll: true,
    replace: true,
  })
}

function pick(preset: string) {
  custom.value = false
  if (preset === 'month') {
    applyMonth(outletToday().slice(0, 7))
    return
  }

  go({ preset })
}

function outletToday(): string {
  const parts = new Intl.DateTimeFormat('en-CA', {
    year: 'numeric', month: '2-digit', day: '2-digit', timeZone: timezone.value,
  }).format(new Date())
  return parts
}

function applyMonth(month: string) {
  const [year, monthNumber] = month.split('-').map(Number)
  if (!year || !monthNumber || monthNumber < 1 || monthNumber > 12) return

  const first = `${year}-${String(monthNumber).padStart(2, '0')}-01`
  const daysInMonth = new Date(year, monthNumber, 0).getDate()
  const last = `${year}-${String(monthNumber).padStart(2, '0')}-${String(daysInMonth).padStart(2, '0')}`
  const today = outletToday()
  const end = month === today.slice(0, 7) ? today : last
  custom.value = false
  selectedMonth.value = month
  go({ preset: 'month', from: first, to: end })
}

function shiftMonth(offset: number) {
  const [year, month] = selectedMonth.value.split('-').map(Number)
  const next = new Date(year, month - 1 + offset, 1)
  const value = `${next.getFullYear()}-${String(next.getMonth() + 1).padStart(2, '0')}`
  if (value > outletToday().slice(0, 7)) return
  applyMonth(value)
}

const selectedMonthLabel = computed(() => {
  const [year, month] = selectedMonth.value.split('-').map(Number)
  if (!year || !month) return ''
  return new Intl.DateTimeFormat('id-ID', { month: 'long', year: 'numeric', timeZone: timezone.value })
    .format(new Date(Date.UTC(year, month - 1, 15, 12)))
})

function applyCustom() {
  if (!from.value || !to.value) return

  go({ preset: 'custom', from: from.value, to: to.value })
}
</script>

<template>
  <div class="flex flex-wrap items-center gap-2">
    <div class="flex flex-wrap items-center gap-1 rounded-xl border border-border bg-surface-raised p-1">
      <button
        v-for="preset in PRESETS"
        :key="preset.value"
        type="button"
        :aria-pressed="!custom && period.preset === preset.value"
        :class="
          cn(
            'min-h-11 rounded-lg px-3 text-xs font-medium transition',
            !custom && period.preset === preset.value
              ? 'bg-brand-soft text-brand'
              : 'text-ink-muted hover:text-ink',
          )
        "
        @click="pick(preset.value)"
      >
        {{ preset.label }}
      </button>
      <button
        type="button"
        :aria-pressed="custom"
        :class="
          cn(
            'h-8 rounded-lg px-3 text-xs font-medium transition',
            custom ? 'bg-brand-soft text-brand' : 'text-ink-muted hover:text-ink',
          )
        "
        @click="custom = true"
      >
        Rentang
      </button>
    </div>

    <div v-if="['month', 'last_month'].includes(period.preset) && !custom" class="flex items-center gap-1 rounded-xl border border-border bg-surface-raised p-1">
      <button type="button" class="inline-flex h-11 w-11 items-center justify-center rounded-lg text-ink-muted hover:bg-surface-sunken hover:text-ink" aria-label="Bulan sebelumnya" @click="shiftMonth(-1)">
        <ChevronLeft class="size-4" />
      </button>
      <label class="inline-flex h-11 items-center gap-2 px-1 text-xs font-medium text-ink">
        <CalendarDays class="size-4 text-brand" aria-hidden="true" />
        <span class="sr-only">Pilih bulan</span>
        <input
          v-model="selectedMonth"
          type="month"
          :max="outletToday().slice(0, 7)"
          aria-label="Pilih bulan laporan"
          class="w-[8.5rem] border-0 bg-transparent p-0 text-xs font-medium text-ink focus:outline-none focus:ring-0"
          @change="applyMonth(selectedMonth)"
        />
        <span class="sr-only">{{ selectedMonthLabel }}</span>
      </label>
      <button type="button" class="inline-flex h-11 w-11 items-center justify-center rounded-lg text-ink-muted hover:bg-surface-sunken hover:text-ink disabled:cursor-not-allowed disabled:opacity-40" aria-label="Bulan berikutnya" :disabled="selectedMonth >= outletToday().slice(0, 7)" @click="shiftMonth(1)">
        <ChevronRight class="size-4" />
      </button>
    </div>

    <div v-if="custom" class="flex items-center gap-2">
      <input
        v-model="from"
        type="date"
        aria-label="Dari tanggal"
        class="h-11 rounded-xl border border-border-strong bg-surface-raised px-3 text-sm text-ink focus:border-brand focus:outline-none"
        @change="applyCustom"
      />
      <span class="text-xs text-ink-subtle">s/d</span>
      <input
        v-model="to"
        type="date"
        aria-label="Sampai tanggal"
        class="h-11 rounded-xl border border-border-strong bg-surface-raised px-3 text-sm text-ink focus:border-brand focus:outline-none"
        @change="applyCustom"
      />
    </div>

    <p v-else class="text-xs text-ink-subtle">{{ period.from }} s/d {{ period.to }} · {{ period.days }} hari</p>
  </div>
</template>
