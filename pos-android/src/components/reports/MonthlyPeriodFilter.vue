<script setup lang="ts">
import { computed, ref, watch } from 'vue'
import { ChevronLeft, ChevronRight, CalendarDays } from 'lucide-vue-next'
import { Button } from '@/components/ui/button'
import { Input } from '@/components/ui/input'
import { calendarMonthRange, customRange, type DateRange } from '@/lib/dateRange'
import { dayKey, endOfDay, formatDate, formatMonth, nowMs, startOfDay } from '@/lib/datetime'

const props = defineProps<{ modelValue: DateRange }>()
const emit = defineEmits<{ 'update:modelValue': [value: DateRange] }>()

function keyFromTime(time: number): string {
  return dayKey(time).slice(0, 7)
}

const selectedMonth = ref(keyFromTime(props.modelValue.from))
const showCustom = ref(props.modelValue.preset === 'custom')
const fromDay = ref(dayKey(props.modelValue.from))
const toDay = ref(dayKey(props.modelValue.to))
const currentMonth = keyFromTime(nowMs())
const dateRangeLabel = computed(() => `${formatDate(props.modelValue.from)} – ${formatDate(props.modelValue.to)}`)
const monthLabel = computed(() => formatMonth(calendarMonthRange(selectedMonth.value).from))

watch(() => props.modelValue.from, (value) => {
  selectedMonth.value = keyFromTime(value)
  fromDay.value = dayKey(props.modelValue.from)
  toDay.value = dayKey(props.modelValue.to)
})

function applyMonth(value = selectedMonth.value) {
  selectedMonth.value = value
  showCustom.value = false
  emit('update:modelValue', calendarMonthRange(value))
}

function shiftMonth(delta: number) {
  const [year, month] = selectedMonth.value.split('-').map(Number)
  const next = new Date(year, month - 1 + delta, 1)
  const key = `${next.getFullYear()}-${String(next.getMonth() + 1).padStart(2, '0')}`
  if (key <= currentMonth) applyMonth(key)
}

function showDateRange() {
  showCustom.value = !showCustom.value
  if (showCustom.value) {
    fromDay.value = dayKey(props.modelValue.from)
    toDay.value = dayKey(props.modelValue.to)
  }
}

function applyCustom() {
  if (!fromDay.value || !toDay.value) return
  const [from, to] = fromDay.value <= toDay.value ? [fromDay.value, toDay.value] : [toDay.value, fromDay.value]
  const range = customRange(from, to)
  emit('update:modelValue', {
    from: startOfDay(range.from),
    to: endOfDay(range.to),
    preset: 'custom',
  })
}
</script>

<template>
  <section class="space-y-3 border-b border-border bg-background px-4 py-3" aria-label="Periode laporan">
    <div class="flex flex-wrap items-center justify-between gap-2">
      <div class="flex items-center gap-2 text-sm font-semibold text-foreground">
        <CalendarDays class="size-4 text-primary" aria-hidden="true" />
        <span>Periode laporan</span>
      </div>
      <span class="text-xs text-muted-foreground">{{ dateRangeLabel }}</span>
    </div>

    <div class="grid grid-cols-[48px_minmax(0,1fr)_48px] gap-2">
      <Button type="button" variant="outline" class="min-h-12" aria-label="Bulan sebelumnya" @click="shiftMonth(-1)">
        <ChevronLeft class="size-5" aria-hidden="true" />
      </Button>
      <label class="sr-only" for="report-month">Pilih bulan laporan</label>
      <Input
        id="report-month"
        v-model="selectedMonth"
        type="month"
        :max="currentMonth"
        class="h-12 text-center text-sm font-semibold"
        @change="applyMonth()"
      />
      <Button type="button" variant="outline" class="min-h-12" aria-label="Bulan berikutnya" :disabled="selectedMonth >= currentMonth" @click="shiftMonth(1)">
        <ChevronRight class="size-5" aria-hidden="true" />
      </Button>
    </div>

    <div class="flex flex-wrap items-center justify-between gap-2">
      <p class="text-sm font-medium text-muted-foreground">{{ monthLabel }}</p>
      <Button type="button" variant="ghost" class="min-h-11 px-3 text-sm" @click="showDateRange">
        {{ showCustom ? 'Pilih bulan' : 'Pilih rentang tanggal' }}
      </Button>
    </div>

    <div v-if="showCustom" class="space-y-2 rounded-xl border border-border bg-card p-3">
      <div class="grid grid-cols-2 gap-3">
        <label class="space-y-1 text-xs text-muted-foreground">
          <span>Dari tanggal</span>
          <Input v-model="fromDay" type="date" class="min-h-11" />
        </label>
        <label class="space-y-1 text-xs text-muted-foreground">
          <span>Sampai tanggal</span>
          <Input v-model="toDay" type="date" class="min-h-11" />
        </label>
      </div>
      <Button type="button" class="min-h-11 w-full" :disabled="!fromDay || !toDay" @click="applyCustom">
        Terapkan rentang
      </Button>
    </div>
  </section>
</template>
