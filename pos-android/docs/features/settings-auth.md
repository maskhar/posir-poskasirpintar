# Fitur: Akun POSIR Cloud & Setelan Perangkat

**Status:** Autentikasi cloud dan onboarding wajib untuk akun baru · **Route:** `/connect`, `/onboarding`, `/stores/select`, `/settings`, `/lock`

## Sudah ada (Phase 0)
- Profil toko (nama, pemilik) — tampil di header & struk.
- **Logo toko** — upload lewat tabel `media` (PNG ≤256px), disimpan sebagai ref
  `media://<id>` di `settings.store_logo`. Tampil **live** di header Home & splash
  begitu diganti (berbagi cache `mediaStore` singleton).
- **Splash screen** — toggle **default OFF** (`settings.splash_enabled`) + pilih
  latar `brand`/`light`/`dark` (`settings.splash_bg`, default `brand`).
- Login akun POSIR Cloud melalui email/password atau Google. Akun baru Owner
  mengisi profil dan data outlet; setelah onboarding, pengguna memilih outlet
  sebelum masuk POS. Pengguna Kasir masuk ke outlet yang telah diizinkan Owner.
- PIN 6 digit bersifat **kunci lokal opsional pada perangkat**, bukan metode
  registrasi/login cloud dan bukan pengganti autentikasi akun.
- Toggle mode gelap. Info device ID + versi.
- **Pembayaran QRIS** — upload gambar QRIS statis toko (decode via `jsqr`,
  disimpan sebagai payload EMV di `settings.qris_payload`) + toggle **QRIS Dinamis**
  (`settings.qris_dynamic`, default OFF, disabled sampai QRIS di-upload).
- **POSIR Cloud** menyediakan autentikasi, sinkronisasi dan pengelolaan outlet.
  Pengaturan struk serta QRIS statis mengikuti outlet aktif; pasangan printer
  Bluetooth/USB tetap disimpan per perangkat.

## QRIS Dinamis
Merchant upload QRIS statis sekali. Saat pembayaran metode QRIS dengan mode
dinamis aktif, nominal tagihan disuntik ke payload lalu QR baru dirender di
PaymentDialog — pembeli scan dgn jumlah pas tanpa ketik manual.

Algoritma (`src/lib/qris.ts`, adaptasi verssache/qris-dinamis):
1. buang 4 char CRC lama (setelah tag `6304`),
2. ubah `010211` (statis) → `010212` (dinamis),
3. sisipkan tag `54<len><nominal>` sebelum tag negara `5802ID`,
4. hitung ulang CRC16-CCITT (init `0xFFFF`, poly `0x1021`) → 4 hex uppercase.

Menghapus QRIS statis otomatis mematikan mode dinamis. Nominal = INTEGER
rupiah bulat (tanpa desimal, konsisten dgn `sale.total`).

## Kunci PIN lokal (opsional)
- PIN 6 digit hanya mengunci UI lokal jika diaktifkan. Status akun Cloud tetap
  dikelola oleh login/logout dan token autentikasi.
- **PIN** disimpan sebagai hash bergaram `"<saltHex>:<hashHex>"` (SHA-256 via
  Web Crypto) di `settings.pin_hash` — **tak pernah plaintext**. Salt 16 byte
  acak per-PIN (`crypto.getRandomValues`). Lihat `src/lib/crypto.ts`.
- **LockPage** (`/lock`) + router guard (`router.beforeEach`): jika PIN lokal
  aktif dan sesi terkunci, akses dialihkan ke `/lock` dan tujuan asli disimpan.
  PIN benar → buka kunci & kembali ke tujuan; PIN salah → shake + reset.
- **Ubah PIN** & **Kunci Sekarang** tersedia di bagian Keamanan saat login aktif.
- Status terbuka hidup di memori (`authStore.unlocked`); muat ulang mengunci
  kembali sesuai pengaturan lokal. Ini tidak menggantikan sesi Cloud.

## Data & Aturan
- Tabel `settings` (key-value): `login_enabled`, `pin_hash`, `store_name`,
  `store_owner`, `store_logo`, `splash_enabled`, `splash_bg`, `qris_payload`,
  `qris_dynamic`, `device_id`, `theme`.
- `device_id` dibuat sekali (prefix nomor struk).
- Registrasi/login baru dan pemilihan outlet adalah prasyarat bagi akun baru.
  Perangkat yang pernah terautentikasi dapat menggunakan akses offline terbatas
  sesuai lease/policy aplikasi.

## Kode
- `src/stores/account.ts`, `src/stores/settings.ts`, `src/stores/auth.ts`
- `src/lib/crypto.ts` — `makePinHash`/`verifyPin` (SHA-256 bergaram).
- `src/pages/settings/ConnectPage.vue`, `src/pages/onboarding/OnboardingPage.vue`, `src/pages/stores/StoreSelectPage.vue`, `src/pages/settings/SettingsPage.vue`, `src/pages/settings/LockPage.vue`
- `src/components/common/PinPad.vue` — dots + keypad numerik (dipakai LockPage & sheet PIN).
- `src/router/index.ts` — route `/lock` + guard `beforeEach`.
