<script setup lang="ts">
import { computed, nextTick, onMounted, onUnmounted, ref } from 'vue'
import { Capacitor } from '@capacitor/core'
import { Geolocation } from '@capacitor/geolocation'
import { Network } from '@capacitor/network'
import { v4 as uuidv4 } from 'uuid'
import { AlertCircle, Camera as CameraIcon, CheckCircle2, Clock3, LocateFixed, RefreshCw, X } from 'lucide-vue-next'
import AppHeader from '@/components/layout/AppHeader.vue'
import { Card, CardContent } from '@/components/ui/card'
import { Button } from '@/components/ui/button'
import { Badge } from '@/components/ui/badge'
import { formatSafeDateTime } from '@/lib/datetime'
import { ApiError, type AttendanceActionInput, type AttendanceRecord, type AttendanceVerificationStatus } from '@/services/api/client'
import { useAccountStore } from '@/stores/account'

const account = useAccountStore()
const attendance = ref<AttendanceRecord | null>(null)
const loading = ref(true)
const busy = ref(false)
const connected = ref(false)
const loadError = ref('')
const actionError = ref('')
const message = ref('')
const selfieOpen = ref(false)
const selfieProcessing = ref(false)
const videoElement = ref<HTMLVideoElement | null>(null)
const selfieError = ref('')
let networkListener: { remove: () => Promise<void> } | null = null
let cameraStream: MediaStream | null = null
let resolveSelfie: ((blob: Blob) => void) | null = null
let rejectSelfie: ((error: Error) => void) | null = null
const pendingRequest = ref<{ action: 'check-in' | 'check-out'; input: AttendanceActionInput } | null>(null)

const isEmployee = computed(() => account.currentStore?.role === 'employee')
const canCheckIn = computed(() => !loading.value && !busy.value && connected.value && attendance.value === null)
const canCheckOut = computed(() => !loading.value && !busy.value && connected.value
  && !!attendance.value && attendance.value.check_out_at === null)
const storeName = computed(() => account.currentStore?.name ?? 'Outlet aktif')
const doneToday = computed(() => !!attendance.value?.check_out_at)

const statusLabels: Record<AttendanceVerificationStatus, string> = {
  verified: 'Lokasi terverifikasi',
  outside_geofence: 'Di luar radius outlet',
  low_accuracy: 'Akurasi lokasi rendah',
  location_unverified: 'Lokasi belum terverifikasi',
}
const statusVariants: Record<AttendanceVerificationStatus, 'success' | 'warning' | 'destructive'> = {
  verified: 'success',
  outside_geofence: 'destructive',
  low_accuracy: 'warning',
  location_unverified: 'warning',
}

function statusLabel(value: AttendanceVerificationStatus | null | undefined): string {
  return value ? statusLabels[value] : 'Belum ada data lokasi'
}

function statusVariant(value: AttendanceVerificationStatus | null | undefined): 'success' | 'warning' | 'destructive' | 'outline' {
  return value ? statusVariants[value] : 'outline'
}

function distanceLabel(value: number | null): string {
  if (value === null || !Number.isFinite(value)) return 'Belum tersedia'
  return value < 1000 ? `${Math.round(value)} m dari outlet` : `${(value / 1000).toFixed(2)} km dari outlet`
}

async function loadCurrent(): Promise<void> {
  loadError.value = ''
  loading.value = true
  try {
    const network = await Network.getStatus()
    connected.value = network.connected
    if (!network.connected) {
      loadError.value = 'Hubungkan perangkat ke internet untuk memuat status absensi.'
      return
    }
    const response = await account.api.attendanceCurrent()
    attendance.value = response.attendance
  } catch (error) {
    loadError.value = error instanceof Error ? error.message : 'Status absensi gagal dimuat.'
  } finally {
    loading.value = false
  }
}

async function captureFrontSelfie(): Promise<Blob> {
  if (!Capacitor.isNativePlatform()) {
    throw new Error('Selfie absensi hanya tersedia dari aplikasi Android.')
  }
  if (!navigator.mediaDevices?.getUserMedia) throw new Error('Kamera depan tidak tersedia pada perangkat ini.')

  try {
    cameraStream = await navigator.mediaDevices.getUserMedia({
      video: { facingMode: { exact: 'user' }, width: { ideal: 1280 }, height: { ideal: 960 } },
      audio: false,
    })
  } catch (error) {
    const name = error instanceof DOMException ? error.name : ''
    if (name === 'NotAllowedError' || name === 'PermissionDeniedError') {
      throw new Error('Izin kamera ditolak. Aktifkan izin kamera untuk mengambil selfie absensi.')
    }
    if (name === 'OverconstrainedError' || name === 'NotFoundError') {
      throw new Error('Kamera depan tidak tersedia pada perangkat ini. Kamera belakang tidak digunakan untuk absensi.')
    }
    throw new Error('Kamera gagal dibuka. Periksa izin dan coba lagi.')
  }
  const track = cameraStream.getVideoTracks()[0]
  const direction = track?.getSettings().facingMode
  if (!track || direction !== 'user') {
    stopSelfieCamera()
    throw new Error('Kamera depan tidak terdeteksi. Kamera belakang tidak digunakan untuk absensi.')
  }

  selfieError.value = ''
  selfieOpen.value = true
  await nextTick()
  const video = videoElement.value
  if (!video) {
    stopSelfieCamera()
    throw new Error('Pratinjau kamera tidak tersedia. Coba lagi.')
  }
  video.srcObject = cameraStream
  try {
    await video.play()
  } catch {
    stopSelfieCamera()
    throw new Error('Kamera tidak dapat dibuka. Pastikan izin kamera aktif lalu coba lagi.')
  }

  return new Promise<Blob>((resolve, reject) => {
    resolveSelfie = resolve
    rejectSelfie = reject
  })
}

function stopSelfieCamera(): void {
  for (const track of cameraStream?.getTracks() ?? []) track.stop()
  cameraStream = null
  if (videoElement.value) videoElement.value.srcObject = null
  selfieOpen.value = false
}

function cancelSelfie(): void {
  stopSelfieCamera()
  const reject = rejectSelfie
  resolveSelfie = null
  rejectSelfie = null
  reject?.(new Error('Pengambilan selfie dibatalkan.'))
}

function takeSelfie(): void {
  if (selfieProcessing.value) return
  const video = videoElement.value
  if (!video || video.readyState < 2 || !video.videoWidth || !video.videoHeight) {
    selfieError.value = 'Kamera belum siap. Tunggu pratinjau lalu coba lagi.'
    return
  }

  selfieProcessing.value = true
  const scale = Math.min(1, 1280 / Math.max(video.videoWidth, video.videoHeight))
  const canvas = document.createElement('canvas')
  canvas.width = Math.max(1, Math.round(video.videoWidth * scale))
  canvas.height = Math.max(1, Math.round(video.videoHeight * scale))
  const context = canvas.getContext('2d')
  if (!context) {
    selfieProcessing.value = false
    selfieError.value = 'Foto tidak dapat diproses. Coba lagi.'
    return
  }
  context.drawImage(video, 0, 0, canvas.width, canvas.height)
  canvas.toBlob((blob) => {
    selfieProcessing.value = false
    if (!blob || blob.size === 0 || blob.size > 5 * 1024 * 1024) {
      selfieError.value = 'Ukuran selfie tidak valid. Coba ulang dengan pencahayaan cukup.'
      return
    }
    const resolve = resolveSelfie
    resolveSelfie = null
    rejectSelfie = null
    stopSelfieCamera()
    resolve?.(blob)
  }, 'image/jpeg', 0.78)
}

async function captureLocation(): Promise<{ latitude: number; longitude: number; accuracy_m: number }> {
  let permission = await Geolocation.checkPermissions()
  if (permission.location !== 'granted' && permission.coarseLocation !== 'granted') {
    await Geolocation.requestPermissions()
    permission = await Geolocation.checkPermissions()
  }
  if (permission.location !== 'granted' && permission.coarseLocation !== 'granted') {
    throw new Error('Izin lokasi ditolak. Aktifkan izin lokasi untuk mencatat absensi.')
  }

  const position = await Geolocation.getCurrentPosition({
    enableHighAccuracy: true,
    timeout: 20_000,
    maximumAge: 0,
  })
  const { latitude, longitude, accuracy } = position.coords
  if (!Number.isFinite(latitude) || !Number.isFinite(longitude) || !Number.isFinite(accuracy) || accuracy < 0) {
    throw new Error('Lokasi perangkat belum valid. Coba lagi di area terbuka.')
  }
  return { latitude, longitude, accuracy_m: accuracy }
}

async function prepareRequest(action: 'check-in' | 'check-out'): Promise<AttendanceActionInput> {
  if (pendingRequest.value?.action === action) return pendingRequest.value.input

  message.value = ''
  actionError.value = ''
  const selfie = await captureFrontSelfie()
  const location = await captureLocation()
  const input: AttendanceActionInput = {
    idempotency_key: uuidv4(),
    ...location,
    device_recorded_at: Date.now(),
    selfie,
  }
  pendingRequest.value = { action, input }
  return input
}

async function record(action: 'check-in' | 'check-out'): Promise<void> {
  if (busy.value) return
  actionError.value = ''
  message.value = ''
  try {
    const network = await Network.getStatus()
    connected.value = network.connected
    if (!network.connected) throw new Error('Absensi hanya dapat dicatat saat perangkat terhubung ke internet.')

    busy.value = true
    const input = await prepareRequest(action)
    const response = action === 'check-in'
      ? await account.api.attendanceCheckIn(input)
      : await account.api.attendanceCheckOut(input)
    attendance.value = response.attendance
    pendingRequest.value = null
    message.value = action === 'check-in' ? 'Absen masuk tercatat di server.' : 'Absen pulang tercatat di server.'
  } catch (error) {
    actionError.value = error instanceof ApiError && error.status === 409
      ? 'Status absensi berubah. Muat ulang untuk memastikan data terbaru.'
      : error instanceof Error ? error.message : 'Absensi gagal dicatat.'
    if (error instanceof ApiError && error.status === 409) {
      pendingRequest.value = null
      await loadCurrent()
    }
  } finally {
    busy.value = false
  }
}

onMounted(async () => {
  networkListener = await Network.addListener('networkStatusChange', (status) => {
    connected.value = status.connected
    if (status.connected) void loadCurrent()
  })
  await loadCurrent()
})

onUnmounted(() => {
  if (selfieOpen.value) cancelSelfie()
  void networkListener?.remove()
})
</script>

<template>
  <div class="min-h-full pb-4">
    <AppHeader title="Absensi" subtitle="Check-in dan check-out dengan selfie serta lokasi perangkat" />

    <div class="mx-auto max-w-2xl space-y-4 p-4 sm:p-6">
      <Card>
        <CardContent class="space-y-5 p-5">
          <div class="flex items-start gap-3">
            <div class="grid size-11 shrink-0 place-items-center rounded-2xl bg-primary/10 text-primary">
              <Clock3 class="size-5" aria-hidden="true" />
            </div>
            <div class="min-w-0 flex-1">
              <h2 class="font-semibold">Absensi {{ isEmployee ? 'karyawan' : 'kasir' }}</h2>
              <p class="mt-1 truncate text-sm text-muted-foreground">{{ storeName }}</p>
            </div>
            <Badge :variant="connected ? 'success' : 'warning'">{{ connected ? 'Online' : 'Offline' }}</Badge>
          </div>

          <div class="rounded-xl border border-border bg-muted/40 p-4 text-sm">
            <p class="font-medium">Satu absensi per hari</p>
            <p class="mt-1 text-muted-foreground">Waktu diterima server. Lokasi dan selfie dikirim saat tindakan; galeri tidak digunakan.</p>
          </div>

          <p v-if="loadError" class="flex items-start gap-2 rounded-xl border border-destructive/30 bg-destructive/5 p-3 text-sm text-destructive" role="alert">
            <AlertCircle class="mt-0.5 size-4 shrink-0" aria-hidden="true" />{{ loadError }}
          </p>
          <p v-if="actionError" class="flex items-start gap-2 rounded-xl border border-destructive/30 bg-destructive/5 p-3 text-sm text-destructive" role="alert">
            <AlertCircle class="mt-0.5 size-4 shrink-0" aria-hidden="true" />{{ actionError }}
          </p>
          <p v-if="message" class="flex items-start gap-2 rounded-xl border border-success/30 bg-success/5 p-3 text-sm text-success" role="status">
            <CheckCircle2 class="mt-0.5 size-4 shrink-0" aria-hidden="true" />{{ message }}
          </p>

          <div v-if="attendance" class="space-y-3 rounded-2xl border border-border p-4">
            <div class="flex flex-wrap items-center justify-between gap-2">
              <h3 class="font-semibold">Catatan hari ini</h3>
              <Badge :variant="doneToday ? 'success' : 'secondary'">{{ doneToday ? 'Selesai' : 'Sedang bertugas' }}</Badge>
            </div>
            <dl class="grid gap-3 text-sm sm:grid-cols-2">
              <div>
                <dt class="text-muted-foreground">Masuk</dt>
                <dd class="mt-1 font-medium">{{ formatSafeDateTime(attendance.check_in_at) }}</dd>
              </div>
              <div>
                <dt class="text-muted-foreground">Pulang</dt>
                <dd class="mt-1 font-medium">{{ attendance.check_out_at ? formatSafeDateTime(attendance.check_out_at) : 'Belum absen pulang' }}</dd>
              </div>
              <div>
                <dt class="text-muted-foreground">Lokasi masuk</dt>
                <dd class="mt-1 flex flex-wrap items-center gap-2">
                  <Badge :variant="statusVariant(attendance.check_in_verification_status)">{{ statusLabel(attendance.check_in_verification_status) }}</Badge>
                  <span class="text-xs text-muted-foreground">{{ distanceLabel(attendance.check_in_distance_m) }}</span>
                </dd>
              </div>
              <div v-if="attendance.check_out_at">
                <dt class="text-muted-foreground">Lokasi pulang</dt>
                <dd class="mt-1 flex flex-wrap items-center gap-2">
                  <Badge :variant="statusVariant(attendance.check_out_verification_status)">{{ statusLabel(attendance.check_out_verification_status) }}</Badge>
                  <span class="text-xs text-muted-foreground">{{ distanceLabel(attendance.check_out_distance_m) }}</span>
                </dd>
              </div>
            </dl>
          </div>

          <div class="grid gap-3 sm:grid-cols-2">
            <Button class="min-h-12" :disabled="!canCheckIn" @click="record('check-in')">
              <CameraIcon v-if="!busy" class="mr-2 size-4" aria-hidden="true" />
              {{ busy ? 'Memproses…' : 'Absen masuk' }}
            </Button>
            <Button class="min-h-12" variant="secondary" :disabled="!canCheckOut" @click="record('check-out')">
              <LocateFixed v-if="!busy" class="mr-2 size-4" aria-hidden="true" />
              {{ busy ? 'Memproses…' : 'Absen pulang' }}
            </Button>
          </div>
          <Button variant="ghost" class="w-full" :disabled="loading || busy" @click="loadCurrent">
            <RefreshCw class="mr-2 size-4" :class="loading ? 'animate-spin' : ''" aria-hidden="true" />Muat ulang status
          </Button>
        </CardContent>
      </Card>

      <div class="flex items-start gap-3 rounded-xl border border-warning/30 bg-warning/5 p-4 text-xs text-muted-foreground">
        <LocateFixed class="mt-0.5 size-4 shrink-0" aria-hidden="true" />
        <p>Lokasi tidak akurat atau di luar radius outlet tetap dikirim sebagai bukti, tetapi status verifikasi ditentukan server dan dapat ditandai untuk ditinjau Owner.</p>
      </div>
    </div>

    <div v-if="selfieOpen" class="fixed inset-0 z-50 grid place-items-center bg-black/80 p-4" role="dialog" aria-modal="true" aria-label="Ambil selfie absensi">
      <section class="w-full max-w-md overflow-hidden rounded-2xl border border-border bg-card shadow-2xl">
        <header class="flex items-center gap-3 border-b border-border p-4">
          <div class="min-w-0 flex-1"><h2 class="font-semibold">Selfie absensi</h2><p class="text-xs text-muted-foreground">Kamera depan · Foto tidak diambil dari galeri</p></div>
          <Button variant="ghost" size="icon" aria-label="Batal" @click="cancelSelfie"><X class="size-4" aria-hidden="true" /></Button>
        </header>
        <div class="relative aspect-[3/4] bg-black">
          <video ref="videoElement" autoplay muted playsinline class="size-full object-cover" aria-label="Pratinjau kamera depan" />
          <p v-if="selfieError" class="absolute inset-x-3 bottom-3 rounded-xl bg-black/75 p-3 text-center text-sm text-white" role="alert">{{ selfieError }}</p>
        </div>
        <div class="grid grid-cols-2 gap-2 p-4">
          <Button variant="outline" :disabled="selfieProcessing" @click="cancelSelfie">Batal</Button>
          <Button :disabled="selfieProcessing" @click="takeSelfie">
            <CameraIcon class="mr-2 size-4" aria-hidden="true" />{{ selfieProcessing ? 'Memproses…' : 'Ambil foto' }}
          </Button>
        </div>
      </section>
    </div>
  </div>
</template>
