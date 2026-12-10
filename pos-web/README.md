# POSIR - POS Kasir Pintar — backend dan dashboard web (Laravel)

Project POSIR dikelola oleh Mas Kharisman dan Carubra Studio, serta berlisensi [MIT](LICENSE). Dependency pihak ketiga tetap tunduk pada lisensinya masing-masing.

**Aplikasi kasir (POS / point of sale) gratis dan open source untuk warung &
UMKM.** POSIR adalah backend cloud sekaligus **panel web** untuk
aplikasi kasir Android POSIR yang tetap jalan **tanpa internet**. Ia menaikkan app dari single-device
jadi **multi-device + backup cloud + login online** lewat sinkronisasi dua arah
berbasis outbox — lalu menambah yang butuh layar besar: kelola produk, laporan
penjualan, impor/ekspor massal, hak akses kasir, dan panel superadmin.

- **Stack:** Laravel 13 · PHP 8.4 · SQLite (MySQL opsional) · Inertia 2 + Vue 3 + Tailwind v4 ·
  Sanctum 4 (bearer token) · spatie/laravel-permission 8 (RBAC per-toko/team) ·
  spatie/laravel-route-attributes · Scramble (OpenAPI) · Pest 4 · Pint.
- **Klien:** POSIR Android (Vue 3 +
  Capacitor + SQLite). Kontrak sinkronisasi = sumber kebenaran ada di FE
  (`src/services/sync/types.ts`), di-mirror ke `docs/api-contract.md`.

## Konsep inti

- **Sinkronisasi outbox → LWW.** Tiap perubahan di device ditulis ke outbox lalu
  dikirim sebagai `ChangeEnvelope`. Server upsert-by-`id` di-scope `store_id`
  (server-side), konflik diselesaikan **last-write-wins by `updated_at`** (epoch ms).
  `delete` = tombstone (`deleted_at` diisi, tetap dikembalikan saat pull).
- **Uang = INTEGER minor units** (rupiah bulat), **timestamp = epoch ms**,
  **PK = UUID dari client**. Tidak ada float di mana pun.
- **Tenancy multi-toko.** Satu user bisa punya banyak `store`; role per-store
  (owner/cashier) via spatie teams. Semua data ter-scope toko aktif
  (header `X-Store-Id`), isolasi antar-tenant dijaga di server.
- **`settings` TIDAK disync** (device-local: pin, tema, qris, device_id).

## Endpoint (`/api/v1`)

| Method | Path | Auth | Keterangan |
|---|---|---|---|
| `GET`  | `/health` | — | Cek server hidup. |
| `POST` | `/auth/register` | — | Nonaktif secara default. Jika `PUBLIC_REGISTRATION_ENABLED=true`, buat akun baru berstatus onboarding `pending`; toko pertama dibuat setelah onboarding selesai. |
| `POST` | `/auth/login` | — | Login email/password Owner/Kasir, termasuk dari APK. |
| `POST` | `/auth/google` | — | Login via **Google ID token** (client kirim `id_token`, server verifikasi). |
| `GET`  | `/auth/me` | Bearer | Profil user + daftar toko. |
| `POST` | `/auth/logout` | Bearer | Cabut token aktif. |
| `GET`  | `/stores` | Bearer | Daftar toko milik user. |
| `POST` | `/stores` | Bearer | Owner dapat menambah outlet; akun lama tanpa toko aktif dapat membuat toko kosong baru secara eksplisit jika registrasi publik aktif. Login tidak membuat toko otomatis. |
| `POST` | `/sync/push` | Bearer + `permission:sync.push` | Kirim batch `ChangeEnvelope[]` → `{acked[], rejected[]}` (di-key outbox id). |
| `GET`  | `/sync/pull?entity=&since=` | Bearer + `permission:sync.pull` | Tarik perubahan per-entity `updated_at > since` (incl. tombstone) → `{entity, changes[], cursor}`. |
| `POST` | `/sales/{saleId}/payment-evidence` | Bearer Kasir + `X-Device-Id`; `X-Store-Id` memilih toko | Unggah foto privat setelah transaksi diterima; Owner periksa dana melalui aplikasi merchant. |

Header autentikasi API: `Authorization: Bearer <token>`, `Accept: application/json`.
Saat push Kasir sertakan `X-Device-Id: <device_id>` tetap; `X-Store-Id: <store_id>`
(integer) memilih toko, atau gunakan toko aktif user. Seluruh endpoint ada di origin
`https://app.carubra.com/api/v1`; backend PHP-FPM tidak perlu port publik sendiri.

Entity yang disync (8): `categories, products, media, cashier_sessions, sales,
sale_items, cashflow_categories, cashflow_entries`.

Kontrak lengkap + skema payload per-entity: **[`docs/api-contract.md`](docs/api-contract.md)**.
Serahkan [`docs/android-studio-handoff.md`](docs/android-studio-handoff.md) kepada
agent Android Studio untuk integrasi APK, tanpa menimpa kerja lokal perangkat.
OpenAPI hidup (Scramble): `/docs/api` (UI) & `/docs/api.json`.

## Panel web

| Area | Route | Isi |
|---|---|---|
| Publik | `/` , `/dukung` | landing POSIR (unduh APK) & halaman donasi |
| Toko | `/dashboard` … `/pengaturan-toko` | produk, kategori, transaksi, **bukti pembayaran privat + pemeriksaan Owner**, arus kas, sesi kasir, **laporan + chart**, impor/ekspor CSV/XLSX, anggota toko, rekonsiliasi stok Owner |
| Platform | `/admin` | Superadmin: semua toko, detail katalog/foto/transaksi/anggota, log sync, Owner → cabang → Kasir; provision Owner + toko pertama; siklus akun; grant manual slot langganan outlet dan audit; reset password, serta hapus permanen akun/toko dengan pratinjau, konfirmasi, backup, dan pembersihan yang dapat diulang |

CRUD bisnis normal dari web lewat `WriteEntity` (pembungkus jalur sync yang sama
dengan `POST /sync/push`), jadi perubahan dari browser **ikut ter-pull perangkat
Android** dan penghapusan biasa menjadi tombstone. Aksi administrasi berbahaya
**Hard Reset/Hapus Permanen** merupakan pengecualian: data tenant/akun yang
ditentukan benar-benar dihapus dari server, tetapi data APK offline/backup eksternal
tidak otomatis terhapus.
Detailnya: [`docs/features/web-ui.md`](docs/features/web-ui.md).
Mekanisme arsip toko, alih kepemilikan, akun nonaktif, dua alur reset password,
edit Kasir, Hard Reset/Hapus Permanen, dan toko kosong ber-ID baru:
[`docs/features/admin-user-store-lifecycle.md`](docs/features/admin-user-store-lifecycle.md).
Pengguna akun lama tanpa toko aktif dapat membuka `/toko/tidak-aktif` dan membuat
toko kosong baru secara sadar bila `PUBLIC_REGISTRATION_ENABLED=true`; toko lama
tidak dipulihkan. Lihat juga [handoff Android](docs/android-studio-handoff.md).

Ketentuan langganan saat ini: **1 outlet pertama gratis**; setiap outlet tambahan
memerlukan slot tahunan **Rp99.000 / 12 bulan**. Grant dan pengaturan harga dikelola
manual oleh Superadmin dan masuk audit trail. Kedaluwarsa/pencabutan hanya menolak
pembuatan outlet baru, bukan mengunci outlet atau data yang sudah ada. Checkout,
payment gateway, dan paket selain tahunan belum tersedia. Baca
[`docs/features/subscriptions.md`](docs/features/subscriptions.md).

## Setup

```bash
cd pos-web
composer install
cp .env.example .env
php artisan key:generate
# SQLite dipakai secara default; konfigurasi MySQL opsional.
php artisan migrate --seed        # skema dan role; akun demo tidak dibuat
npm install && npm run build      # aset UI web (Inertia + Vue)
php artisan serve                 # http://localhost:8000
```

Akun superadmin: isi `SUPERADMIN_EMAIL`/`SUPERADMIN_PASSWORD` di `.env` sebelum
`--seed` (tanpa password, seeder-nya sengaja dilewati), atau naikkan user yang sudah ada
dengan `php artisan pos:superadmin kamu@email.com`. Di dashboard, Superadmin dapat
membuka **`/admin/pengguna` → Buat Owner** untuk membuat akun Owner baru beserta toko
pertamanya. Bagikan password awal kepada Owner lewat saluran privat.

Owner dapat membuka **Pengaturan toko → Kelola anggota** untuk membuat akun Kasir baru
khusus toko aktif. Kasir masuk ke APK melalui sambungan akun cloud dengan email dan
password yang dibuat Owner. Untuk keamanan, email yang sudah terdaftar tidak dapat
langsung ditautkan ke toko; alur undangan dengan persetujuan pemilik akun belum tersedia.
Role **Admin**, **Pegawai**, dan fitur **absensi** belum tersedia.

### Konfigurasi `.env` penting

| Var | Fungsi |
|---|---|
| `GOOGLE_CLIENT_ID` | Client ID Google (tipe **Web application**), dipakai verifikasi ID token Android dan OAuth web. |
| `GOOGLE_CLIENT_SECRET` | Rahasia OAuth web via Socialite. Wajib untuk menampilkan tombol Google pada halaman Masuk/Daftar web; simpan hanya di environment server, jangan di frontend atau repo. |
| `GOOGLE_REDIRECT_URI` | Callback OAuth yang harus sama persis dengan *Authorized redirect URI* di Google Cloud Console. Untuk deployment `app.carubra.com`: `https://app.carubra.com/auth/google/callback`. Compose menyediakan default ini. |
| `PUBLIC_REGISTRATION_ENABLED` | Default aplikasi `false`; `true` mengaktifkan pendaftaran email/Google (akun baru menyelesaikan onboarding sebelum toko pertama dibuat) dan pemulihan mandiri akun aktif/lama tanpa toko aktif untuk membuat tenant kosong baru. Login tidak membuat toko. Deployment dapat memilih nilainya melalui environment Compose. |
| `STORE_DESTRUCTIVE_ACTIONS_ENABLED` | Default `false`; `true` mengaktifkan Hard Reset/Hapus Permanen toko dan penghapusan akun Superadmin. Sebelum mengaktifkan, buat serta verifikasi backup database, storage, dan app key; jangan coba pada data nyata. |
| `OWNER_SEED_EMAIL` / `OWNER_SEED_PASSWORD` | Opsional; membuat owner lokal saat `DatabaseSeeder` dijalankan. Password akun yang sudah ada tidak ditimpa. Jangan commit secret. |
| `PLATFORM_ANDROID_REPOSITORY`, `PLATFORM_WEB_REPOSITORY`, `PLATFORM_ANDROID_DOWNLOAD` | Opsional URL repo dan unduhan platform. Tombol tautan disembunyikan sampai URL disetel. |

Tidak ada akun demo atau password bawaan. Seeder owner hanya berjalan jika kedua variabel `OWNER_SEED_EMAIL` dan `OWNER_SEED_PASSWORD` disetel. Peran toko yang tersedia saat ini `owner` dan `cashier`; peran `admin`/`pegawai` dan absensi belum tersedia. Lihat [`docs/features/authentication-google.md`](docs/features/authentication-google.md) untuk alur autentikasi dan [`docs/features/rbac-stores.md`](docs/features/rbac-stores.md) untuk batas role.

## Testing

```bash
php artisan test        # Pest: feature + unit
vendor/bin/pint --dirty # code style
```

Cakupan: auth (register, login, Google mock), unggah bukti pembayaran privat,
idempotensi, review Owner, isolasi toko dan otorisasi foto; sync push (upsert, LWW menang/kalah,
delete→tombstone, unknown_entity, isolasi tenant), sync pull (cursor, tombstone,
scope store), RBAC (kasir ditolak `catalog.manage`).

## Dokumentasi

`docs/` — `PRD.md`, `architecture.md`, `api-contract.md`,
`android-studio-handoff.md`, `CHANGELOG.md`, dan
`features/` (web-ui, donations, import-export, authentication-google, rbac-stores,
sync-endpoints, cashier-stock-sync, tenancy-multistore, media-storage).
