<script setup lang="ts">
import { computed, ref } from 'vue'
import { Head, Link, router, useForm } from '@inertiajs/vue3'
import { ArrowLeft, ArrowRight, Check, Store } from '@lucide/vue'
import GuestLayout from '@/Layouts/GuestLayout.vue'
import Button from '@/Components/ui/Button.vue'
import Input from '@/Components/ui/Input.vue'
import FormField from '@/Components/ui/FormField.vue'

type Draft = {
  owner_name?: string | null
  owner_phone?: string | null
  business_name?: string | null
  business_type?: string | null
  store_name?: string | null
  store_address?: string | null
  store_phone?: string | null
}

const props = defineProps<{
  onboarding: { status: 'pending' | 'completed'; draft: Draft }
  owner: { name: string; email: string }
}>()

const steps = [
  { title: 'Pemilik', description: 'Data kontak penanggung jawab' },
  { title: 'Usaha', description: 'Kenali jenis usahamu' },
  { title: 'Toko pertama', description: 'Lokasi operasional awal' },
]
const step = ref(
  !props.onboarding.draft.owner_name ? 0
    : !props.onboarding.draft.business_name || !props.onboarding.draft.business_type ? 1 : 2,
)
const finishing = ref(false)
const form = useForm({
  owner_name: props.onboarding.draft.owner_name || props.owner.name || '',
  owner_phone: props.onboarding.draft.owner_phone || '',
  business_name: props.onboarding.draft.business_name || '',
  business_type: props.onboarding.draft.business_type || '',
  store_name: props.onboarding.draft.store_name || '',
  store_address: props.onboarding.draft.store_address || '',
  store_phone: props.onboarding.draft.store_phone || '',
})

const progress = computed(() => `${Math.round(((step.value + 1) / steps.length) * 100)}%`)
const setupError = computed(() => (form.errors as Record<string, string | undefined>).onboarding)

function saveCurrentStep(onSuccess: () => void) {
  const fields = step.value === 0 ? ['owner_name', 'owner_phone']
    : step.value === 1 ? ['business_name', 'business_type']
      : ['store_name', 'store_address', 'store_phone']

  form.transform((data) => Object.fromEntries(fields.map((key) => [key, data[key as keyof typeof data]])))
  form.put(route('onboarding.save'), { preserveScroll: true, onSuccess })
}

function saveAndContinue() {
  saveCurrentStep(() => { step.value = Math.min(step.value + 1, steps.length - 1) })
}

function finishSetup() {
  saveCurrentStep(() => {
    finishing.value = true
    router.post(route('onboarding.complete'), {}, {
      onError: (errors) => {
        form.setError(errors)
        if (errors.owner_name || errors.owner_phone) step.value = 0
        else if (errors.business_name || errors.business_type) step.value = 1
      },
      onFinish: () => { finishing.value = false },
    })
  })
}
</script>

<template>
  <GuestLayout>
    <Head title="Siapkan usaha" />
    <div class="flex flex-1 items-start justify-center px-4 py-8 sm:items-center sm:py-12">
      <section class="w-full max-w-2xl rounded-3xl border border-border bg-surface-raised p-5 shadow-sm sm:p-8">
        <div class="flex items-start gap-4">
          <div class="flex size-12 shrink-0 items-center justify-center rounded-2xl bg-brand-soft text-brand">
            <Store class="size-6" aria-hidden="true" />
          </div>
          <div class="min-w-0 flex-1">
            <p class="text-xs font-semibold uppercase tracking-wider text-brand">Persiapan akun</p>
            <h1 class="mt-1 text-2xl font-semibold tracking-tight text-ink">Siapkan usaha untuk mulai</h1>
            <p class="mt-2 text-sm leading-6 text-ink-muted">
              Hai {{ owner.name }}. Lengkapi profil dan toko pertama. Progres tersimpan di akun ini dan bisa dilanjutkan nanti.
            </p>
          </div>
        </div>

        <div class="mt-7" aria-label="Progres setup">
          <div class="flex items-center justify-between text-xs text-ink-muted">
            <span>Langkah {{ step + 1 }} dari {{ steps.length }} · {{ steps[step].title }}</span>
            <span>{{ progress }}</span>
          </div>
          <div class="mt-2 h-2 overflow-hidden rounded-full bg-surface-sunken">
            <div class="h-full rounded-full bg-brand transition-[width] duration-300" :style="{ width: progress }" />
          </div>
          <ol class="mt-4 grid grid-cols-3 gap-2">
            <li v-for="(item, index) in steps" :key="item.title" class="flex items-center gap-2 text-xs sm:text-sm">
              <span
                class="flex size-7 shrink-0 items-center justify-center rounded-full border text-xs font-semibold"
                :class="index < step ? 'border-brand bg-brand text-brand-ink' : index === step ? 'border-brand text-brand' : 'border-border text-ink-subtle'"
                :aria-current="index === step ? 'step' : undefined"
              >
                <Check v-if="index < step" class="size-4" aria-hidden="true" />
                <span v-else>{{ index + 1 }}</span>
              </span>
              <span :class="index === step ? 'font-medium text-ink' : 'text-ink-muted'">{{ item.title }}</span>
            </li>
          </ol>
        </div>

        <form class="mt-7 space-y-5" @submit.prevent="step < steps.length - 1 ? saveAndContinue() : finishSetup()">
          <p v-if="setupError" role="alert" class="rounded-xl border border-danger/30 bg-danger/5 p-3 text-sm text-danger">{{ setupError }}</p>
          <div v-if="step === 0" class="space-y-4">
            <div>
              <h2 class="text-lg font-semibold text-ink">Informasi pemilik</h2>
              <p class="mt-1 text-sm text-ink-muted">Kontak ini membantu tim tokomu mengelola akun dengan aman.</p>
            </div>
            <FormField label="Nama pemilik" :error="form.errors.owner_name" required>
              <Input v-model="form.owner_name" autocomplete="name" placeholder="Nama lengkap" :invalid="!!form.errors.owner_name" />
            </FormField>
            <FormField label="Nomor telepon pemilik" :error="form.errors.owner_phone" hint="Opsional; gunakan nomor yang aktif, misalnya 08 atau +62.">
              <Input v-model="form.owner_phone" type="tel" autocomplete="tel" inputmode="tel" placeholder="08xxxxxxxxxx" :invalid="!!form.errors.owner_phone" />
            </FormField>
          </div>

          <div v-else-if="step === 1" class="space-y-4">
            <div>
              <h2 class="text-lg font-semibold text-ink">Tentang usaha</h2>
              <p class="mt-1 text-sm text-ink-muted">Data ini dipakai untuk menyiapkan ruang kerja POSIR.</p>
            </div>
            <FormField label="Nama usaha" :error="form.errors.business_name" required>
              <Input v-model="form.business_name" placeholder="Contoh: Kopi Pagi" :invalid="!!form.errors.business_name" />
            </FormField>
            <FormField label="Jenis usaha" :error="form.errors.business_type" required>
              <select
                v-model="form.business_type"
                class="h-11 w-full rounded-xl border border-border-strong bg-surface-raised px-3 text-sm text-ink focus:border-brand focus:outline-none focus-visible:ring-2 focus-visible:ring-brand"
                :aria-invalid="!!form.errors.business_type || undefined"
              >
                <option value="" disabled>Pilih jenis usaha</option>
                <option value="umkm">UMKM / usaha umum</option>
                <option value="cafe">Kafe / restoran</option>
                <option value="retail">Toko ritel</option>
                <option value="other">Lainnya</option>
              </select>
            </FormField>
          </div>

          <div v-else class="space-y-4">
            <div>
              <h2 class="text-lg font-semibold text-ink">Toko pertama</h2>
              <p class="mt-1 text-sm text-ink-muted">Toko ini menjadi lokasi awal. Cabang lain bisa ditambahkan kemudian.</p>
            </div>
            <FormField label="Nama toko" :error="form.errors.store_name" required>
              <Input v-model="form.store_name" placeholder="Contoh: Kopi Pagi — Kemang" :invalid="!!form.errors.store_name" />
            </FormField>
            <FormField label="Alamat toko" :error="form.errors.store_address" required>
              <textarea
                v-model="form.store_address"
                rows="3"
                autocomplete="street-address"
                class="w-full resize-y rounded-xl border border-border-strong bg-surface-raised px-3 py-2.5 text-sm text-ink placeholder:text-ink-subtle focus:border-brand focus:outline-none focus-visible:ring-2 focus-visible:ring-brand"
                :aria-invalid="!!form.errors.store_address || undefined"
                placeholder="Jalan, nomor, kelurahan/kecamatan, kota"
              />
            </FormField>
            <FormField label="Nomor telepon toko" :error="form.errors.store_phone" hint="Boleh sama dengan nomor pemilik.">
              <Input v-model="form.store_phone" type="tel" autocomplete="tel" inputmode="tel" placeholder="08xxxxxxxxxx" :invalid="!!form.errors.store_phone" />
            </FormField>
          </div>

          <p class="text-xs text-ink-subtle">Akun: {{ owner.email }}</p>

          <div class="flex flex-col-reverse gap-3 border-t border-border pt-5 sm:flex-row sm:items-center sm:justify-between">
            <Button v-if="step > 0" type="button" variant="outline" @click="step--">
              <ArrowLeft class="size-4" aria-hidden="true" /> Kembali
            </Button>
            <span v-else class="text-xs text-ink-subtle">Kamu bisa keluar dan melanjutkan setup nanti.</span>
            <Button type="submit" :disabled="form.processing || finishing" class="min-h-11 w-full sm:w-auto">
              <template v-if="form.processing || finishing">Menyimpan…</template>
              <template v-else-if="step < steps.length - 1">Simpan & lanjut <ArrowRight class="size-4" aria-hidden="true" /></template>
              <template v-else>Siapkan toko & mulai <Check class="size-4" aria-hidden="true" /></template>
            </Button>
          </div>
        </form>

        <div class="mt-4 flex justify-end">
          <Link :href="route('logout')" method="post" as="button" class="min-h-11 px-3 text-sm text-ink-muted underline decoration-border-strong underline-offset-4 hover:text-ink">
            Keluar dari akun
          </Link>
        </div>
      </section>
    </div>
  </GuestLayout>
</template>
