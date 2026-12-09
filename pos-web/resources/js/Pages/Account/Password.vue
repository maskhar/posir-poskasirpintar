<script setup lang="ts">
import { computed, ref } from 'vue'
import { useForm, usePage } from '@inertiajs/vue3'
import { Eye, EyeOff, LockKeyhole } from '@lucide/vue'
import AppLayout from '@/Layouts/AppLayout.vue'
import AdminLayout from '@/Layouts/AdminLayout.vue'
import GuestLayout from '@/Layouts/GuestLayout.vue'
import Card from '@/Components/ui/Card.vue'
import Button from '@/Components/ui/Button.vue'
import type { SharedProps } from '@/types'

const page = usePage<SharedProps>()
const email = computed(() => page.props.auth.user?.email)
const passwordChangeRequired = computed(() => Boolean(page.props.auth.user?.must_change_password))
// Halaman akun tidak memakai middleware toko; Superadmin tetap harus melihat
// layout platform, meski akun itu juga punya membership toko.
const usePlatformLayout = computed(() => Boolean(page.props.auth.user?.is_superadmin))
const noActiveStore = computed(() => !usePlatformLayout.value && !page.props.auth.current_store)
const accountLayout = computed(() => usePlatformLayout.value ? AdminLayout : noActiveStore.value ? GuestLayout : AppLayout)
const layoutProps = computed(() => noActiveStore.value ? {} : {
  title: 'Ubah password',
  subtitle: 'Kelola keamanan akun pribadi',
})
const form = useForm({
  current_password: '',
  password: '',
  password_confirmation: '',
})
const visible = ref(false)
const succeeded = ref(false)

function submit() {
  succeeded.value = false
  form.put(route('account.password.update'), {
    preserveScroll: true,
    onSuccess: () => {
      form.reset()
      succeeded.value = true
    },
    onError: () => form.reset('password', 'password_confirmation'),
  })
}
</script>

<template>
  <component :is="accountLayout" v-bind="layoutProps">
    <div class="max-w-xl space-y-4">
      <Card title="Password akun" description="Perubahan berlaku untuk akun ini di seluruh toko.">
        <p v-if="passwordChangeRequired" role="status" class="mb-5 rounded-xl border border-warning bg-surface-sunken p-3 text-sm text-ink">Password sementara wajib diganti sebelum menggunakan toko atau POS. Masukkan password sementara sebagai password saat ini.</p>
        <p class="mb-5 text-sm text-ink-muted">Akun: <strong class="font-medium text-ink">{{ email }}</strong></p>
        <form class="space-y-4" @submit.prevent="submit">
          <div>
            <label for="current-password" class="mb-1.5 block text-sm font-medium text-ink">Password saat ini <span class="text-danger" aria-hidden="true">*</span></label>
            <input id="current-password" v-model="form.current_password" :type="visible ? 'text' : 'password'"
              autocomplete="current-password" required :aria-invalid="!!form.errors.current_password"
              :aria-describedby="form.errors.current_password ? 'current-password-error' : undefined"
              class="h-11 w-full rounded-xl border border-border-strong bg-surface-raised px-3 text-sm text-ink focus:border-brand focus:outline-2 focus:outline-brand" />
            <p v-if="form.errors.current_password" id="current-password-error" role="alert" class="mt-1 text-xs text-danger">{{ form.errors.current_password }}</p>
          </div>
          <div>
            <label for="new-password" class="mb-1.5 block text-sm font-medium text-ink">Password baru <span class="text-danger" aria-hidden="true">*</span></label>
            <input id="new-password" v-model="form.password" :type="visible ? 'text' : 'password'"
              autocomplete="new-password" minlength="12" required :aria-invalid="!!form.errors.password"
              :aria-describedby="form.errors.password ? 'new-password-error' : 'new-password-hint'"
              class="h-11 w-full rounded-xl border border-border-strong bg-surface-raised px-3 text-sm text-ink focus:border-brand focus:outline-2 focus:outline-brand" />
            <p id="new-password-hint" class="mt-1 text-xs text-ink-muted">Minimal 12 karakter. Gunakan password unik yang belum pernah dipakai.</p>
            <p v-if="form.errors.password" id="new-password-error" role="alert" class="mt-1 text-xs text-danger">{{ form.errors.password }}</p>
          </div>
          <div>
            <label for="confirm-password" class="mb-1.5 block text-sm font-medium text-ink">Ulangi password baru <span class="text-danger" aria-hidden="true">*</span></label>
            <input id="confirm-password" v-model="form.password_confirmation" :type="visible ? 'text' : 'password'"
              autocomplete="new-password" minlength="12" required :aria-invalid="!!form.errors.password_confirmation"
              :aria-describedby="form.errors.password_confirmation ? 'confirm-password-error' : undefined"
              class="h-11 w-full rounded-xl border border-border-strong bg-surface-raised px-3 text-sm text-ink focus:border-brand focus:outline-2 focus:outline-brand" />
            <p v-if="form.errors.password_confirmation" id="confirm-password-error" role="alert" class="mt-1 text-xs text-danger">{{ form.errors.password_confirmation }}</p>
          </div>
          <label class="inline-flex min-h-11 cursor-pointer items-center gap-2 text-sm text-ink-muted">
            <input v-model="visible" type="checkbox" class="size-4 accent-brand" />
            <component :is="visible ? EyeOff : Eye" class="size-4" aria-hidden="true" />
            {{ visible ? 'Sembunyikan password' : 'Tampilkan password' }}
          </label>
          <p v-if="succeeded" role="status" class="text-sm text-success">Password berhasil diubah.</p>
          <div class="flex justify-end">
            <Button type="submit" :disabled="form.processing"><LockKeyhole class="size-4" aria-hidden="true" />{{ form.processing ? 'Menyimpan…' : 'Simpan password baru' }}</Button>
          </div>
        </form>
      </Card>
    </div>
  </component>
</template>
