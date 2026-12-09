<script setup lang="ts">
import { ref } from 'vue'
import { Link, useForm } from '@inertiajs/vue3'
import { TriangleAlert } from '@lucide/vue'
import AppLayout from '@/Layouts/AppLayout.vue'
import Card from '@/Components/ui/Card.vue'
import Button from '@/Components/ui/Button.vue'

interface Conflict {
  id: number
  sale_id: string
  sale_item_id: string
  sale_number: string
  product_id: string | null
  product_name: string
  qty: number
  reason: string
  recorded_at: string
  resolved_at: string | null
  resolved_by_user_id: number | null
  resolution_note: string | null
}

defineProps<{ conflicts: { data: Conflict[]; prev_page_url: string | null; next_page_url: string | null } }>()

const selected = ref<number | null>(null)
const form = useForm({ resolution_note: '', confirm: false })
const REASON_LABELS: Record<string, string> = {
  product_missing: 'Produk tidak ditemukan',
  product_deleted: 'Produk sudah dihapus',
  product_other_store: 'Produk milik toko lain',
  product_id_missing: 'ID produk tidak tersedia',
}

function reasonLabel(reason: string): string {
  return REASON_LABELS[reason] ?? reason
}

function submit(id: number) {
  form.post(route('stock-conflicts.resolve', id), {
    preserveScroll: true,
    onSuccess: () => {
      selected.value = null
      form.reset()
    },
  })
}
</script>

<template>
  <AppLayout title="Rekonsiliasi stok" subtitle="Penjualan tetap tercatat ketika produk tidak dapat dipotong dari stok">
    <Card>
      <div class="mb-5 flex items-start gap-3 rounded-xl border border-warning/40 bg-warning/10 p-4 text-sm text-ink">
        <TriangleAlert class="size-5 shrink-0 text-warning" aria-hidden="true" />
        <p>Periksa penjualan dan stok fisik sebelum menandai selesai. Tindakan ini tidak mengubah stok produk. Koreksi stok dilakukan lewat halaman Produk.</p>
      </div>

      <p v-if="!conflicts.data.length" class="py-8 text-center text-sm text-ink-muted">Belum ada konflik stok untuk toko ini.</p>
      <div v-for="conflict in conflicts.data" :key="conflict.id" class="border-t border-border py-5 first:border-t-0">
        <div class="flex flex-wrap items-start justify-between gap-3">
          <div>
            <p class="font-semibold text-ink">{{ conflict.product_name }} · {{ conflict.qty }} unit</p>
            <p class="mt-1 text-sm text-ink-muted">
              Penjualan {{ conflict.sale_number }} · {{ conflict.recorded_at }} · alasan: {{ reasonLabel(conflict.reason) }}
            </p>
            <p class="mt-1 break-all text-xs text-ink-subtle">ID penjualan: {{ conflict.sale_id }} · ID item: {{ conflict.sale_item_id }} · ID produk: {{ conflict.product_id ?? 'tidak ada' }}</p>
          </div>
          <span v-if="conflict.resolved_at" class="rounded-lg bg-surface-sunken px-3 py-1 text-xs text-ink-muted">Ditangani {{ conflict.resolved_at }}</span>
          <Button v-else type="button" variant="outline" size="sm" @click="selected = selected === conflict.id ? null : conflict.id; form.reset()">
            {{ selected === conflict.id ? 'Batal' : 'Tandai ditangani' }}
          </Button>
        </div>

        <div v-if="conflict.resolved_at" class="mt-3 rounded-xl bg-surface-sunken p-3 text-sm text-ink-muted">
          Catatan: {{ conflict.resolution_note }} · ID penanggung jawab: {{ conflict.resolved_by_user_id }}
        </div>

        <form v-if="selected === conflict.id && !conflict.resolved_at" class="mt-4 max-w-2xl space-y-3 rounded-xl border border-border p-4" @submit.prevent="submit(conflict.id)">
          <label :for="`resolution-note-${conflict.id}`" class="block text-sm font-medium text-ink">Catatan penyelesaian (wajib)</label>
          <textarea
            :id="`resolution-note-${conflict.id}`"
            v-model="form.resolution_note"
            required
            minlength="5"
            maxlength="2000"
            rows="3"
            class="w-full rounded-xl border border-border bg-surface px-3 py-2 text-sm text-ink"
            placeholder="Contoh: stok fisik dihitung ulang dan dikoreksi lewat Produk"
          />
          <p v-if="form.errors.resolution_note" class="text-sm text-danger">{{ form.errors.resolution_note }}</p>
          <label class="flex items-start gap-2 text-sm text-ink">
            <input v-model="form.confirm" type="checkbox" required class="mt-1" />
            Saya sudah memeriksa transaksi ini dan paham stok tidak berubah otomatis.
          </label>
          <p v-if="form.errors.confirm" class="text-sm text-danger">{{ form.errors.confirm }}</p>
          <Button type="submit" :disabled="form.processing || !form.confirm || form.resolution_note.trim().length < 5">Simpan penyelesaian</Button>
        </form>
      </div>
      <div v-if="conflicts.prev_page_url || conflicts.next_page_url" class="mt-4 flex gap-3 border-t border-border pt-4">
        <Link v-if="conflicts.prev_page_url" :href="conflicts.prev_page_url" class="text-sm text-brand hover:underline">Sebelumnya</Link>
        <Link v-if="conflicts.next_page_url" :href="conflicts.next_page_url" class="text-sm text-brand hover:underline">Berikutnya</Link>
      </div>
    </Card>
  </AppLayout>
</template>
