<script setup lang="ts">
import { computed } from 'vue'
import ChartCard from '@/Components/charts/ChartCard.vue'
import BaseChart from '@/Components/charts/BaseChart.vue'
import { CATEGORICAL, TOKENS } from '@/charts/theme'
import { compactRupiah, money, tooltipRow, tooltipTitle } from '@/charts/format'
import { theme } from '@/lib/theme'
import { formatNumber } from '@/lib/utils'
import type { MonthlyReportSummary } from '@/types/reports'

const props = defineProps<{ report: MonthlyReportSummary }>()
const rows = computed(() => props.report.daily)
const empty = computed(() => rows.value.every((row) => row.gross === 0 && row.refunds_confirmed === 0))

const option = computed(() => {
  const mode = theme.value
  const palette = CATEGORICAL[mode]
  const token = TOKENS[mode]

  return {
    grid: { left: 8, right: 16, top: 16, bottom: 8, containLabel: true },
    tooltip: {
      trigger: 'axis',
      axisPointer: { type: 'shadow' },
      formatter: (params: Array<{ dataIndex: number }>) => {
        const row = rows.value[params[0]?.dataIndex ?? 0]
        if (!row) return ''

        return [
          tooltipTitle(row.date),
          tooltipRow(palette[2], 'Penjualan bersih', money(row.net)),
          tooltipRow(palette[0], 'Total penjualan', money(row.gross)),
          tooltipRow(palette[1], 'Refund terkonfirmasi', money(row.refunds_confirmed)),
        ].join('')
      },
    },
    xAxis: {
      type: 'category',
      data: rows.value.map((row) => row.date.slice(8, 10)),
      axisLabel: { hideOverlap: true },
    },
    yAxis: { type: 'value', axisLabel: { formatter: (value: number) => compactRupiah(value) } },
    series: [{
      name: 'Penjualan bersih',
      type: 'bar',
      data: rows.value.map((row) => row.net),
      barMaxWidth: 18,
      itemStyle: {
        color: (params: { value: number }) => params.value < 0 ? palette[1] : palette[2],
        borderRadius: [4, 4, 0, 0],
        borderColor: token.surface,
        borderWidth: 1,
      },
    }],
  }
})

function dateLabel(value: string): string {
  return new Intl.DateTimeFormat('id-ID', { day: 'numeric', month: 'short', timeZone: 'UTC' })
    .format(new Date(`${value}T12:00:00Z`))
}
</script>

<template>
  <ChartCard
    title="Penjualan bersih harian"
    description="Total penjualan dikurangi refund terkonfirmasi. Void tidak menambah penjualan."
    :empty="empty"
    empty-text="Belum ada penjualan atau refund pada periode ini."
  >
    <BaseChart :option="option" :height="260" />

    <template #table>
      <div class="md:hidden divide-y divide-border">
        <details v-for="row in rows" :key="row.date" class="group px-4 py-3">
          <summary class="flex min-h-11 cursor-pointer list-none items-center justify-between gap-3 text-sm marker:hidden">
            <span class="font-medium text-ink">{{ dateLabel(row.date) }}</span>
            <span class="text-right">
              <span class="block font-semibold tabular-nums text-ink">{{ money(row.net) }}</span>
              <span class="text-xs text-ink-subtle">{{ formatNumber(row.completed_orders) }} transaksi · {{ row.void_count }} Void</span>
            </span>
          </summary>
          <dl class="grid grid-cols-2 gap-x-4 gap-y-2 border-t border-border pt-3 text-xs">
            <dt class="text-ink-muted">Total penjualan</dt><dd class="text-right tabular-nums text-ink">{{ money(row.gross) }}</dd>
            <dt class="text-ink-muted">Refund terkonfirmasi</dt><dd class="text-right tabular-nums text-ink">{{ money(row.refunds_confirmed) }}</dd>
            <dt class="text-ink-muted">Nilai Void</dt><dd class="text-right tabular-nums text-ink">{{ money(row.void_total) }}</dd>
          </dl>
        </details>
      </div>

      <div class="hidden overflow-x-auto md:block">
        <table class="w-full border-collapse text-sm">
          <thead class="sticky top-0 bg-surface-raised">
            <tr class="border-b border-border">
              <th scope="col" class="px-5 py-2 text-left text-xs font-medium uppercase text-ink-muted">Tanggal</th>
              <th scope="col" class="px-5 py-2 text-right text-xs font-medium uppercase text-ink-muted">Total penjualan</th>
              <th scope="col" class="px-5 py-2 text-right text-xs font-medium uppercase text-ink-muted">Refund</th>
              <th scope="col" class="px-5 py-2 text-right text-xs font-medium uppercase text-ink-muted">Penjualan bersih</th>
              <th scope="col" class="px-5 py-2 text-right text-xs font-medium uppercase text-ink-muted">Transaksi</th>
              <th scope="col" class="px-5 py-2 text-right text-xs font-medium uppercase text-ink-muted">Void</th>
            </tr>
          </thead>
          <tbody>
            <tr v-for="row in rows" :key="row.date" class="border-b border-border last:border-0">
              <td class="px-5 py-2 text-ink">{{ dateLabel(row.date) }}</td>
              <td class="px-5 py-2 text-right tabular-nums text-ink">{{ money(row.gross) }}</td>
              <td class="px-5 py-2 text-right tabular-nums text-ink">{{ money(row.refunds_confirmed) }}</td>
              <td class="px-5 py-2 text-right font-medium tabular-nums text-ink">{{ money(row.net) }}</td>
              <td class="px-5 py-2 text-right tabular-nums text-ink">{{ formatNumber(row.completed_orders) }}</td>
              <td class="px-5 py-2 text-right tabular-nums text-ink">{{ row.void_count }} · {{ money(row.void_total) }}</td>
            </tr>
          </tbody>
          <tfoot>
            <tr class="border-t border-border-strong font-semibold">
              <td class="px-5 py-3 text-ink">Total periode</td>
              <td class="px-5 py-3 text-right tabular-nums text-ink">{{ money(report.summary.gross) }}</td>
              <td class="px-5 py-3 text-right tabular-nums text-ink">{{ money(report.summary.refunds_confirmed) }}</td>
              <td class="px-5 py-3 text-right tabular-nums text-ink">{{ money(report.summary.net) }}</td>
              <td class="px-5 py-3 text-right tabular-nums text-ink">{{ formatNumber(report.summary.completed_orders) }}</td>
              <td class="px-5 py-3 text-right tabular-nums text-ink">{{ report.summary.void_count }} · {{ money(report.summary.void_total) }}</td>
            </tr>
          </tfoot>
        </table>
      </div>
    </template>
  </ChartCard>
</template>
