<script setup lang="ts">
import { computed } from 'vue'
import { AlertCircle, RotateCcw } from 'lucide-vue-next'
import { Button } from '@/components/ui/button'

type FailedChange = {
  readonly id: string
  readonly entity: string
  readonly entityId: string
  readonly lastError: string | null
}

const props = defineProps<{
  readonly changes: readonly FailedChange[]
  readonly failedCount: number
  readonly retrying: boolean
}>()

const emit = defineEmits<{ retry: [] }>()
const previewChanges = computed(() => props.changes.slice(0, 3))
const hasInvalidCashflowPayload = computed(() => props.changes.some((change) =>
  change.entity === 'cashflow_entries' && change.lastError === 'invalid_payload'))

function readableEntity(entity: string): string {
  switch (entity) {
    case 'categories': return 'Kategori'
    case 'products': return 'Produk'
    case 'media': return 'Media'
    case 'cashier_sessions': return 'Sesi kasir'
    case 'sales': return 'Penjualan'
    case 'sale_items': return 'Item penjualan'
    case 'cashflow_categories': return 'Kategori arus kas'
    case 'cashflow_entries': return 'Catatan arus kas'
    default: return entity.replaceAll('_', ' ')
  }
}

function readableError(reason: string | null, entity: string): string {
  switch (reason) {
    case 'invalid_payload':
      return entity === 'cashflow_entries'
        ? 'Format data arus kas ditolak server. Coba lagi akan membentuk payload hanya dari baris lokal yang valid. Jika belum aman, catatan tetap tertahan dan tidak dihapus.'
        : 'Format perubahan ditolak server. Data lokal tetap tersimpan; minta Owner meninjau catatan bila percobaan ulang tetap gagal.'
    case 'forbidden_entity':
      return 'Akun ini tidak berwenang mengirim perubahan tersebut. Pastikan masuk dengan akun kasir dan toko asal.'
    case 'forbidden':
      return 'Perubahan tidak cocok dengan akun, toko, atau sesi asal. Jangan pindahkan antrean ke toko lain.'
    case 'stale':
      return 'Perubahan lebih lama daripada data server. Data server tidak ditimpa; Owner perlu meninjau catatan ini.'
    default:
      return reason ?? 'Alasan kegagalan tidak tersedia.'
  }
}
</script>

<template>
  <section
    v-if="changes.length"
    class="space-y-3 rounded-xl border border-destructive/30 bg-destructive/5 p-3"
    role="status"
    aria-live="polite"
    aria-labelledby="failed-sync-heading"
  >
    <div class="flex items-start gap-2">
      <AlertCircle class="mt-0.5 size-4 shrink-0 text-destructive" aria-hidden="true" />
      <div>
        <p id="failed-sync-heading" class="text-sm font-semibold text-destructive">Perubahan gagal disinkronkan</p>
        <p class="text-xs text-muted-foreground">{{ failedCount }} perubahan perlu dicoba lagi.</p>
      <p v-if="hasInvalidCashflowPayload" class="text-xs text-muted-foreground">Jangan reset aplikasi atau jalankan impor ulang. Jika catatan tetap gagal setelah pemeriksaan, minta Owner meninjau antrean ini.</p>
      </div>
    </div>
    <ul class="space-y-2" aria-label="Daftar perubahan gagal">
      <li v-for="change in previewChanges" :key="change.id" class="rounded-lg bg-background/70 p-2 text-xs">
        <p class="break-words font-medium text-foreground">{{ readableEntity(change.entity) }} · {{ change.entityId }}</p>
        <p class="break-words text-muted-foreground">{{ readableError(change.lastError, change.entity) }}</p>
      </li>
    </ul>
    <Button
      variant="outline"
      class="min-h-12 w-full gap-2 border-destructive/40 text-destructive hover:bg-destructive/10 hover:text-destructive"
      :disabled="retrying"
      @click="emit('retry')"
    >
      <RotateCcw class="size-4" :class="retrying && 'animate-spin'" />
      {{ hasInvalidCashflowPayload ? 'Periksa & coba lagi' : 'Coba lagi' }}
    </Button>
  </section>
</template>
