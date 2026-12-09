<script setup lang="ts">
import { computed, nextTick, ref } from 'vue'
import { Head, useForm } from '@inertiajs/vue3'
import { Building2, MapPin, Store as StoreIcon } from '@lucide/vue'
import GuestLayout from '@/Layouts/GuestLayout.vue'
import Button from '@/Components/ui/Button.vue'
import Card from '@/Components/ui/Card.vue'
import FormField from '@/Components/ui/FormField.vue'
import Input from '@/Components/ui/Input.vue'

defineProps<{
  businessProfile: { name: string; type: string } | null
}>()

const BUSINESS_TYPES: Record<string, string> = {
  umkm: 'UMKM / usaha umum',
  cafe: 'Kafe / restoran',
  retail: 'Toko ritel',
  other: 'Lainnya',
}

const form = useForm({ name: '', address: '', phone: '' })
const formErrors = computed(() => form.errors as Record<string, string | undefined>)
const errorSummary = ref<HTMLElement | null>(null)
const errorItems = computed(() => Object.entries(formErrors.value)
  .filter((entry): entry is [string, string] => Boolean(entry[1]))
  .map(([field, message]) => ({ field, message })))

function submit() {
  form.post(route('stores.store'), {
    preserveScroll: true,
    onError: () => nextTick(() => errorSummary.value?.focus()),
  })
}
</script>

<template>
  <GuestLayout>
    <Head title="Tambah toko" />
    <div class="mx-auto w-full max-w-5xl flex-1 px-4 py-8 sm:px-6 sm:py-12">
      <div class="mb-6">
        <p class="text-xs font-semibold uppercase tracking-wider text-brand">Cabang baru</p>
        <h1 class="mt-1 text-2xl font-semibold tracking-tight text-ink">Tambah toko</h1>
        <p class="mt-2 text-sm text-ink-muted">Isi detail cabang baru sebelum memilih toko tempat kamu bekerja.</p>
      </div>
      <div class="grid gap-5 lg:grid-cols-[minmax(0,1fr)_20rem]">
      <Card title="Detail toko" description="Toko baru memiliki katalog dan transaksi sendiri.">
        <form class="space-y-5" @submit.prevent="submit">
          <div
            v-if="errorItems.length"
            ref="errorSummary"
            tabindex="-1"
            class="rounded-xl border border-danger/30 bg-danger/5 p-3 text-sm text-danger focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-danger"
            role="alert"
            aria-live="assertive"
          >
            <p class="font-semibold">Toko belum bisa dibuat. Periksa kembali:</p>
            <ul class="mt-1 list-inside list-disc">
              <li v-for="item in errorItems" :key="item.field">{{ item.message }}</li>
            </ul>
          </div>
          <FormField label="Nama toko" :error="form.errors.name" required>
            <Input
              id="new-store-name"
              v-model.trim="form.name"
              class="min-h-11"
              autocomplete="organization"
              placeholder="Contoh: Toko Anda — Cabang Kemang"
              :invalid="!!form.errors.name"
              :aria-describedby="form.errors.name ? 'new-store-name-error' : undefined"
              required
            />
            <span v-if="form.errors.name" id="new-store-name-error" class="sr-only">{{ form.errors.name }}</span>
          </FormField>

          <FormField label="Alamat toko" :error="form.errors.address" required>
            <textarea
              id="new-store-address"
              v-model.trim="form.address"
              rows="3"
              autocomplete="street-address"
              class="min-h-28 w-full resize-y rounded-xl border border-border-strong bg-surface-raised px-3 py-2.5 text-sm text-ink placeholder:text-ink-subtle focus:border-brand focus:outline-none focus-visible:ring-2 focus-visible:ring-brand"
              :aria-invalid="!!form.errors.address || undefined"
              :aria-describedby="form.errors.address ? 'new-store-address-error' : undefined"
              placeholder="Jalan, nomor, kelurahan/kecamatan, kota"
              required
            />
            <span v-if="form.errors.address" id="new-store-address-error" class="sr-only">
              {{ form.errors.address }}
            </span>
          </FormField>

          <FormField label="Nomor telepon toko" :error="form.errors.phone" hint="Opsional. Gunakan nomor yang dapat dihubungi pelanggan.">
            <Input
              id="new-store-phone"
              v-model.trim="form.phone"
              class="min-h-11"
              type="tel"
              autocomplete="tel"
              inputmode="tel"
              placeholder="08xxxxxxxxxx"
              :invalid="!!form.errors.phone"
              :aria-describedby="form.errors.phone ? 'new-store-phone-error' : undefined"
            />
            <span v-if="form.errors.phone" id="new-store-phone-error" class="sr-only">{{ form.errors.phone }}</span>
          </FormField>

          <div class="flex flex-col-reverse gap-3 border-t border-border pt-5 sm:flex-row sm:justify-end">
            <Button as="link" :href="route('stores.select')" variant="outline" class="min-h-11">Batal</Button>
            <Button type="submit" :disabled="form.processing || !form.name.trim() || !form.address.trim()" class="min-h-11">
              {{ form.processing ? 'Membuat toko…' : 'Buat toko' }}
            </Button>
          </div>
        </form>
      </Card>

      <aside class="space-y-4">
        <section class="rounded-2xl border border-brand/20 bg-brand-soft p-5">
          <div class="flex size-10 items-center justify-center rounded-xl bg-surface-raised text-brand">
            <StoreIcon class="size-5" aria-hidden="true" />
          </div>
          <h2 class="mt-4 text-sm font-semibold text-ink">Data usaha bersama</h2>
          <p class="mt-1 text-sm leading-6 text-ink-muted">
            Identitas usaha tetap milik akun Owner. Produk, stok, dan transaksi cabang ini terpisah.
          </p>
        </section>

        <section class="rounded-2xl border border-border bg-surface-raised p-5" aria-label="Identitas usaha">
          <div class="flex items-center gap-2 text-sm font-semibold text-ink">
            <Building2 class="size-4 text-ink-muted" aria-hidden="true" />
            Identitas usaha
          </div>
          <template v-if="businessProfile">
            <p class="mt-3 text-sm font-medium text-ink">{{ businessProfile.name }}</p>
            <p class="mt-1 text-xs text-ink-muted">{{ BUSINESS_TYPES[businessProfile.type] ?? businessProfile.type }}</p>
          </template>
          <p v-else class="mt-3 text-sm text-ink-muted">
            Identitas usaha belum diisi. Toko dapat dibuat sekarang; lengkapi profil usaha melalui onboarding Owner.
          </p>
        </section>

        <p class="flex items-start gap-2 px-1 text-xs leading-5 text-ink-subtle">
          <MapPin class="mt-0.5 size-4 shrink-0" aria-hidden="true" />
          Pilih toko yang baru dibuat sebelum mengelola katalog atau melakukan transaksi.
        </p>
      </aside>
      </div>
    </div>
  </GuestLayout>
</template>
