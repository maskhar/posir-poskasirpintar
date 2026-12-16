<script setup lang="ts">
import { computed, ref, watch } from 'vue'
import { useForm } from '@inertiajs/vue3'
import { ArrowLeft, Crown, Pencil, Users } from '@lucide/vue'
import AppLayout from '@/Layouts/AppLayout.vue'
import Button from '@/Components/ui/Button.vue'
import Card from '@/Components/ui/Card.vue'
import Badge from '@/Components/ui/Badge.vue'
import FormField from '@/Components/ui/FormField.vue'
import Input from '@/Components/ui/Input.vue'

interface Member {
  id: number
  name: string
  email: string
  phone: string | null
  avatar_url: string | null
  role: string
  is_owner: boolean
  can_edit: boolean
}

const props = defineProps<{
  store: { id: number; name: string }
  members: Member[]
  edit_member_id?: number | null
}>()

const form = useForm({ name: '', email: '', role: 'cashier' as 'cashier' | 'employee', password: '', password_confirmation: '' })
const editingMemberId = ref<number | null>(null)
const editForm = useForm({ name: '', phone: '', avatar: null as File | null, password: '', password_confirmation: '', current_password: '' })
const editingMember = computed(() => props.members.find(member => member.id === editingMemberId.value) ?? null)
const oneTimePassword = ref<{ name: string; email: string; password: string } | null>(null)
const passwordCopied = ref(false)

function submit() {
  const newCredentials = { name: form.name, email: form.email, role: form.role, password: form.password }
  form.post(route('store.members.store'), {
    preserveScroll: true,
    onSuccess: () => {
      if (newCredentials.password) {
        oneTimePassword.value = newCredentials
        passwordCopied.value = false
      }
      form.reset()
    },
  })
}

function editMember(member: Member) {
  editingMemberId.value = member.id
  editForm.clearErrors()
  editForm.name = member.name
  editForm.phone = member.phone ?? ''
  editForm.avatar = null
  editForm.password = ''
  editForm.password_confirmation = ''
  editForm.current_password = ''
}

function closeEdit() {
  editingMemberId.value = null
  editForm.reset()
  editForm.clearErrors()
}

function submitEdit() {
  if (!editingMember.value) return
  if (editForm.password && !window.confirm('Simpan profil dan password sementara untuk ' + editingMember.value.name + '? Sesi lama akan dicabut dan kasir wajib mengganti password saat login berikutnya.')) return

  const passwordToShare = editForm.password
  const memberToShare = editingMember.value
  editForm.post(route('store.members.update', editingMember.value.id), {
    forceFormData: true,
    preserveScroll: true,
    onSuccess: () => {
      if (passwordToShare) {
        oneTimePassword.value = {
          name: editForm.name,
          email: memberToShare.email,
          password: passwordToShare,
        }
        passwordCopied.value = false
      }
      closeEdit()
    },
  })
}

function setAvatar(event: Event) {
  const target = event.target as HTMLInputElement
  editForm.avatar = target.files?.[0] ?? null
}

async function copyTemporaryPassword() {
  if (!oneTimePassword.value) return
  try {
    await navigator.clipboard.writeText(oneTimePassword.value.password)
    passwordCopied.value = true
  } catch {
    passwordCopied.value = false
  }
}

watch(() => props.edit_member_id, id => {
  const member = props.members.find(item => item.id === id && item.can_edit)
  if (member) editMember(member)
}, { immediate: true })
</script>

<template>
  <AppLayout title="Anggota Toko">
    <div class="mb-4">
      <Button as="link" :href="route('store.edit')" variant="ghost" size="sm">
        <ArrowLeft class="size-4" aria-hidden="true" />
        Kembali ke pengaturan toko
      </Button>
    </div>

    <div class="grid gap-4 lg:grid-cols-2">
      <Card v-if="oneTimePassword" class="border-warning lg:col-span-2">
        <div class="flex flex-wrap items-start justify-between gap-4">
          <div>
            <p class="font-semibold text-ink">Password sementara berhasil diatur</p>
            <p class="mt-1 text-sm text-ink-muted">Sampaikan ke {{ oneTimePassword.name }} melalui jalur privat. Ini hanya tampil selama halaman ini terbuka. Kasir wajib mengganti password saat login.</p>
            <p class="mt-2 text-sm text-ink"><span class="font-medium">Email:</span> {{ oneTimePassword.email }}</p>
            <p class="mt-1 font-mono text-sm text-ink"><span class="font-sans font-medium">Password:</span> {{ oneTimePassword.password }}</p>
          </div>
          <div class="flex flex-wrap gap-2">
            <Button type="button" variant="outline" @click="copyTemporaryPassword">
              {{ passwordCopied ? 'Tersalin' : 'Salin password' }}
            </Button>
            <Button type="button" variant="ghost" @click="oneTimePassword = null; passwordCopied = false">Tutup</Button>
          </div>
        </div>
        <p v-if="!passwordCopied" class="mt-2 text-xs text-ink-subtle">Password tidak dikirim otomatis dan tidak dapat dilihat lagi setelah pesan ini ditutup.</p>
      </Card>
      <Card title="Tambah anggota toko" :description="`${form.role === 'employee' ? 'Karyawan hanya mendapat akses absensi' : 'Kasir mendapat akses POS dan absensi'} di ${store.name}.`">
        <form class="space-y-4" @submit.prevent="submit">
          <FormField label="Nama karyawan" :error="form.errors.name" required>
            <Input id="cashier-name" v-model="form.name" autocomplete="name" :invalid="!!form.errors.name" />
          </FormField>

          <FormField label="Role anggota" :error="form.errors.role" required>
            <select id="member-role" v-model="form.role" class="h-11 w-full rounded-xl border border-border-strong bg-surface-raised px-3 text-sm text-ink focus:border-brand focus:outline-none">
              <option value="cashier">Kasir · POS dan absensi</option>
              <option value="employee">Karyawan · absensi saja</option>
            </select>
            <p v-if="form.errors.role" class="mt-1 text-xs text-danger" role="alert">{{ form.errors.role }}</p>
          </FormField>

          <FormField label="Email untuk login" :error="form.errors.email" required>
            <Input
              id="cashier-email"
              v-model="form.email"
              type="email"
              autocomplete="email"
              inputmode="email"
              :invalid="!!form.errors.email"
            />
          </FormField>

          <p class="rounded-xl border border-border bg-surface-sunken p-3 text-xs leading-5 text-ink-muted">
            Jika email sudah terdaftar dan terverifikasi, Kasir memakai password atau Google Login miliknya sendiri. Untuk akun baru, buat password awal di bawah ini.
          </p>

          <FormField label="Password awal" :error="form.errors.password" hint="Opsional untuk akun yang sudah ada. Akun baru memerlukan password minimal 12 karakter.">
            <Input
              id="cashier-password"
              v-model="form.password"
              type="password"
              autocomplete="new-password"
              :invalid="!!form.errors.password"
            />
          </FormField>

          <FormField label="Ulangi password awal">
            <Input
              id="cashier-password-confirmation"
              v-model="form.password_confirmation"
              type="password"
              autocomplete="new-password"
            />
          </FormField>

          <div class="flex flex-wrap items-center justify-between gap-3 border-t border-border pt-4">
            <div class="min-w-0">
            <Badge tone="neutral">Role: {{ form.role === 'employee' ? 'Karyawan · absensi' : 'Kasir · POS + absensi' }} · 1 toko</Badge>
            <p class="mt-1 text-[11px] text-ink-subtle">Akses hanya untuk outlet ini.</p>
            </div>
            <Button type="submit" :disabled="form.processing || !form.name.trim() || !form.email.trim()">
              {{ form.processing ? 'Membuat akun…' : (form.role === 'employee' ? 'Buat akun karyawan' : 'Buat akun Kasir') }}
            </Button>
          </div>
        </form>
      </Card>

      <Card title="Anggota toko" :description="`${members.length} akun terhubung ke toko`">
        <div v-if="!members.length" class="flex flex-col items-center py-8 text-center">
          <Users class="size-8 text-ink-subtle" aria-hidden="true" />
          <p class="mt-3 text-sm font-medium text-ink">Belum ada anggota</p>
          <p class="mt-1 text-xs text-ink-muted">Akun kasir yang dibuat akan muncul di sini.</p>
        </div>

        <ul v-else class="divide-y divide-border">
          <li v-for="member in members" :key="member.id" class="flex flex-wrap items-center gap-3 py-3 first:pt-0 last:pb-0">
            <img
              v-if="member.avatar_url"
              :src="member.avatar_url"
              :alt="member.name"
              class="size-10 shrink-0 rounded-full object-cover"
            />
            <span
              v-else
              class="flex size-10 shrink-0 items-center justify-center rounded-full bg-surface-sunken text-sm font-semibold text-ink-muted"
              aria-hidden="true"
            >
              {{ member.name.charAt(0).toUpperCase() }}
            </span>
            <div class="min-w-0 flex-1">
              <p class="truncate text-sm font-medium text-ink">{{ member.name }}</p>
              <p class="truncate text-xs text-ink-subtle">{{ member.email }}</p>
            </div>
            <Badge :tone="member.is_owner ? 'brand' : 'neutral'">
              <Crown v-if="member.is_owner" class="size-3" aria-hidden="true" />
              {{ member.is_owner ? 'Pemilik' : (member.role === 'employee' ? 'Karyawan · Absensi' : 'Kasir · POS + Absensi') }}
            </Badge>
            <Button
              v-if="member.can_edit"
              variant="outline"
              size="sm"
              :aria-expanded="editingMemberId === member.id"
              :aria-label="'Edit profil ' + member.name"
              @click="editingMemberId === member.id ? closeEdit() : editMember(member)"
            >
              <Pencil class="size-3.5" aria-hidden="true" />
              {{ editingMemberId === member.id ? 'Tutup' : 'Edit' }}
            </Button>
            <div v-if="editingMemberId === member.id" class="basis-full rounded-xl border border-border bg-surface-sunken p-4">
              <form class="grid gap-4 sm:grid-cols-2" @submit.prevent="submitEdit">
                <FormField label="Nama pegawai" :error="editForm.errors.name" required>
                  <Input v-model="editForm.name" autocomplete="name" :invalid="!!editForm.errors.name" />
                </FormField>
                <FormField label="Nomor telepon" :error="editForm.errors.phone" hint="Opsional. Contoh: +62 812-3456-7890">
                  <Input v-model="editForm.phone" type="tel" autocomplete="tel" :invalid="!!editForm.errors.phone" />
                </FormField>
                <FormField label="Foto profil" :error="editForm.errors.avatar" hint="JPG, PNG, atau WebP. Maksimal 2 MB.">
                  <input
                    type="file"
                    accept="image/jpeg,image/png,image/webp"
                    class="min-h-11 w-full rounded-xl border border-border-strong bg-surface-raised px-3 py-2 text-sm text-ink file:mr-3 file:rounded-lg file:border-0 file:bg-brand-soft file:px-3 file:py-1 file:text-brand"
                    :aria-invalid="!!editForm.errors.avatar || undefined"
                    @change="setAvatar"
                  />
                </FormField>
                <div class="sm:col-span-2 rounded-xl border border-border bg-surface-raised p-3">
                  <p class="text-sm font-medium text-ink">Password manual (opsional)</p>
                  <p class="mt-1 text-xs text-ink-muted">Masukkan password sementara, lalu sampaikan lewat jalur privat. Password lama tidak dapat dilihat. Kasir wajib menggantinya saat login berikutnya.</p>
                  <div class="mt-3 grid gap-4 sm:grid-cols-2">
                    <FormField label="Password sementara" :error="editForm.errors.password" hint="Minimal 12 karakter.">
                      <Input v-model="editForm.password" type="password" autocomplete="new-password" :invalid="!!editForm.errors.password" />
                    </FormField>
                    <FormField label="Ulangi password sementara" :error="editForm.errors.password_confirmation">
                      <Input v-model="editForm.password_confirmation" type="password" autocomplete="new-password" :invalid="!!editForm.errors.password_confirmation" />
                    </FormField>
                    <FormField label="Password Owner saat ini" :error="editForm.errors.current_password" hint="Wajib hanya jika mengganti password kasir.">
                      <Input v-model="editForm.current_password" type="password" autocomplete="current-password" :invalid="!!editForm.errors.current_password" />
                    </FormField>
                  </div>
                </div>
                <p v-if="editForm.hasErrors" role="alert" class="text-sm text-danger sm:col-span-2">Periksa kembali data yang ditandai.</p>
                <div class="flex flex-wrap justify-end gap-2 sm:col-span-2">
                  <Button type="button" variant="ghost" :disabled="editForm.processing" @click="closeEdit">Batal</Button>
                  <Button type="submit" :disabled="editForm.processing">
                    {{ editForm.processing ? 'Menyimpan…' : 'Simpan perubahan' }}
                  </Button>
                </div>
              </form>
            </div>
          </li>
        </ul>

        <p class="mt-4 rounded-xl bg-surface-sunken px-3 py-3 text-xs text-ink-muted">
          Undangan menghubungkan email terverifikasi ke toko ini saja. Jangan membuat email kedua untuk orang yang sudah punya akun POSIR. Password baru hanya ditampilkan sekali setelah dibuat; sampaikan melalui saluran privat. Foto profil disimpan privat dan hanya dapat dilihat pengguna yang berwenang.
        </p>
      </Card>
    </div>
  </AppLayout>
</template>
