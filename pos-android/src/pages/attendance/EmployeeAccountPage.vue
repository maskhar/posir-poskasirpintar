<script setup lang="ts">
import { useRouter } from 'vue-router'
import { ArrowLeft, UserRound } from 'lucide-vue-next'
import AppHeader from '@/components/layout/AppHeader.vue'
import AccountLogoutAction from '@/components/settings/AccountLogoutAction.vue'
import { Card, CardContent } from '@/components/ui/card'
import { Button } from '@/components/ui/button'
import { useAccountStore } from '@/stores/account'

const router = useRouter()
const account = useAccountStore()
</script>

<template>
  <div class="min-h-full pb-4">
    <AppHeader title="Akun" subtitle="Identitas dan akses absensi" />
    <div class="mx-auto max-w-xl space-y-4 p-4 sm:p-6">
      <Card>
        <CardContent class="space-y-4 p-5">
          <div class="flex items-center gap-3">
            <div class="grid size-11 shrink-0 place-items-center rounded-2xl bg-primary/10 text-primary">
              <UserRound class="size-5" aria-hidden="true" />
            </div>
            <div class="min-w-0">
              <p class="truncate font-semibold">{{ account.user?.name ?? 'Karyawan' }}</p>
              <p class="truncate text-sm text-muted-foreground">{{ account.user?.email ?? '' }}</p>
            </div>
          </div>
          <div class="rounded-xl border border-border bg-muted/40 p-3">
            <p class="text-xs text-muted-foreground">Outlet penugasan</p>
            <p class="mt-1 font-medium">{{ account.currentStore?.name ?? 'Tidak tersedia' }}</p>
            <p class="mt-1 text-xs capitalize text-muted-foreground">Role {{ account.currentStore?.role ?? 'employee' }}</p>
          </div>
          <AccountLogoutAction />
          <Button class="w-full" variant="ghost" @click="router.replace('/attendance')">
            <ArrowLeft class="mr-2 size-4" aria-hidden="true" />Kembali ke absensi
          </Button>
        </CardContent>
      </Card>
    </div>
  </div>
</template>
