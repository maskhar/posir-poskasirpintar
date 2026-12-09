<script setup lang="ts">
import { Link, useForm, usePage } from '@inertiajs/vue3'
import { ref } from 'vue'
import GuestLayout from '@/Layouts/GuestLayout.vue'
import Button from '@/Components/ui/Button.vue'
import Input from '@/Components/ui/Input.vue'
import FormField from '@/Components/ui/FormField.vue'

defineProps<{ googleEnabled: boolean }>()
const page = usePage()

const form = useForm({ email: '', password: '', remember: false })
const showPassword = ref(false)

function submit() {
  form.post(route('login'), { onFinish: () => form.reset('password') })
}
</script>

<template>
  <GuestLayout>
    <div class="flex flex-1 items-center justify-center px-4 py-10">
      <div class="w-full max-w-sm">
        <h1 class="text-xl font-semibold text-ink">Masuk ke panel web</h1>
        <p class="mt-1 text-sm text-ink-muted">Kelola produk, transaksi, dan laporan tokomu.</p>

        <a
          v-if="googleEnabled"
          :href="route('google.redirect')"
          class="mt-6 flex h-10 w-full items-center justify-center gap-2 rounded-xl border
                 border-border-strong bg-surface-raised text-sm font-medium text-ink transition
                 hover:bg-surface-sunken"
        >
          <svg class="size-4" viewBox="0 0 24 24" aria-hidden="true">
            <path fill="#4285F4" d="M22.56 12.25c0-.78-.07-1.53-.2-2.25H12v4.26h5.92a5.06 5.06 0 0 1-2.2 3.32v2.76h3.57c2.08-1.92 3.27-4.74 3.27-8.09Z" />
            <path fill="#34A853" d="M12 23c2.97 0 5.46-.98 7.28-2.66l-3.57-2.76c-.98.66-2.23 1.06-3.71 1.06-2.86 0-5.29-1.93-6.16-4.53H2.18v2.84A11 11 0 0 0 12 23Z" />
            <path fill="#FBBC05" d="M5.84 14.11a6.6 6.6 0 0 1 0-4.22V7.05H2.18a11 11 0 0 0 0 9.9l3.66-2.84Z" />
            <path fill="#EA4335" d="M12 5.38c1.62 0 3.06.56 4.21 1.64l3.15-3.15C17.45 2.09 14.97 1 12 1 7.7 1 3.99 3.47 2.18 7.05l3.66 2.84C6.71 7.3 9.14 5.38 12 5.38Z" />
          </svg>
          Masuk dengan Google
        </a>

        <div v-if="googleEnabled" class="my-6 flex items-center gap-3">
          <span class="h-px flex-1 bg-border" />
          <span class="text-xs text-ink-subtle">atau pakai email</span>
          <span class="h-px flex-1 bg-border" />
        </div>

        <form class="space-y-4" :class="googleEnabled ? '' : 'mt-6'" @submit.prevent="submit">
          <FormField label="Email" :error="form.errors.email" required>
            <Input v-model="form.email" type="email" placeholder="kamu@contoh.com" :invalid="!!form.errors.email" />
          </FormField>

          <div class="block space-y-1.5">
            <label for="login-password" class="block text-sm font-medium text-ink">
              Password <span class="text-danger" aria-hidden="true">*</span>
            </label>
            <div class="relative">
              <Input
                id="login-password"
                v-model="form.password"
                :type="showPassword ? 'text' : 'password'"
                autocomplete="current-password"
                placeholder="••••••••"
                :invalid="!!form.errors.password"
                :aria-describedby="form.errors.password ? 'login-password-error' : undefined"
                class="pr-11"
              />
              <button
                type="button"
                :aria-label="showPassword ? 'Sembunyikan password' : 'Tampilkan password'"
                :aria-pressed="showPassword"
                class="absolute inset-y-0 right-0 inline-flex w-11 items-center justify-center rounded-r-xl
                       text-ink-muted transition hover:text-ink focus-visible:z-10
                       focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-inset focus-visible:ring-brand"
                @click="showPassword = !showPassword"
              >
                <svg v-if="showPassword" class="size-5" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.75" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
                  <path d="m3 3 18 18" />
                  <path d="M10.58 10.58a2 2 0 0 0 2.83 2.83" />
                  <path d="M9.88 5.09A10.9 10.9 0 0 1 12 4.9c5.5 0 9.5 7.1 9.5 7.1a17.2 17.2 0 0 1-3.1 3.93" />
                  <path d="M6.61 6.61A18.2 18.2 0 0 0 2.5 12s4 7.1 9.5 7.1a10.8 10.8 0 0 0 4.08-.8" />
                </svg>
                <svg v-else class="size-5" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.75" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
                  <path d="M2.5 12s3.5-7.1 9.5-7.1 9.5 7.1 9.5 7.1-3.5 7.1-9.5 7.1-9.5-7.1-9.5-7.1Z" />
                  <circle cx="12" cy="12" r="3" />
                </svg>
              </button>
            </div>
            <p v-if="form.errors.password" id="login-password-error" class="block text-xs text-danger">
              {{ form.errors.password }}
            </p>
          </div>

          <label class="flex items-center gap-2 text-sm text-ink-muted">
            <input v-model="form.remember" type="checkbox" class="size-4 rounded border-border-strong accent-brand" />
            Ingat saya
          </label>

          <Button type="submit" :disabled="form.processing" class="w-full">
            {{ form.processing ? 'Memproses…' : 'Masuk' }}
          </Button>
        </form>

        <p v-if="page.props.publicRegistration" class="mt-6 text-center text-sm text-ink-muted">
          Belum punya akun?
          <Link v-if="page.props.publicRegistration" :href="route('register')" class="font-medium text-brand underline">Daftar</Link>
        </p>
      </div>
    </div>
  </GuestLayout>
</template>
