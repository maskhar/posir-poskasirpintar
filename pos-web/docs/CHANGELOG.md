# Changelog

Semua perubahan penting pada **POSIR - POS Kasir Pintar** dicatat di sini.
Format mengikuti [Keep a Changelog](https://keepachangelog.com/) & [SemVer](https://semver.org/).

## [0.7.1] - 2026-12-16

### Fixed
- Tombol simpan pengaturan POS dan simpan/tambah voucher kini mengirim form dengan benar.
- Tautan selfie masuk/pulang pada laporan absensi membuka pratinjau di popup, bukan tab baru.

## [0.7.0] - 2026-12-16

### Added — Absensi karyawan dan lokasi outlet
- Role Karyawan (`employee`) hanya dapat mengakses absensi; Kasir mendapat akses POS dan absensi.
- Owner dapat mengatur titik koordinat dan radius absensi tiap outlet.
- Dashboard Owner menampilkan riwayat absensi dengan waktu, lokasi, status verifikasi, dan bukti selfie privat.
- Versi POSIR Web dinaikkan ke 0.7.0; versi APK mengikuti rilis Android terpisah.

## [0.6.0] - 2026-12-16

### Added — Siklus outlet dan waktu tutup sesi
- Riwayat sesi kasir menampilkan waktu tutup di samping waktu buka.
- Owner dapat mereset laporan dengan ID outlet baru sambil mempertahankan katalog, stok, variasi, gambar, anggota, voucher, dan pengaturan.
- Pengaturan outlet menyediakan Hard Reset dan penghapusan permanen outlet; penghapusan outlet terakhir diblokir agar akun Owner tidak terkunci.
- Superadmin dapat mereset laporan dari detail toko dengan konfirmasi dan ringkasan dampak.
- Semua aksi destruktif memakai password ulang, konfirmasi nama/frasa, alasan, referensi backup, pemeriksaan dampak, dan flag deployment yang default nonaktif.
- Versi POSIR Web dinaikkan ke 0.6.0; versi APK Android tidak berubah.

## [0.5.0] - 2026-12-16

### Added — Kasir Web dan pengaturan checkout terpadu
- Halaman kasir Web terpisah tanpa sidebar, kartu produk dapat ditekan langsung, dan riwayat sesi tetap berada pada halaman sesi kasir.
- Pajak PPN/PB1 otomatis, diskon nominal/persentase, voucher per outlet, pembulatan puluhan/ratusan, serta pengaturan metode pembayaran tersedia bersama Android.
- Checkout menghitung dan memvalidasi nilai di backend; snapshot diskon, voucher, pajak, dan pembulatan disimpan untuk sinkronisasi.

## [0.4.0] - 2026-12-16

### Added — Kasir Web di app.carubra.com
- Kasir Web tersedia dari menu dashboard pada origin yang sama; akun, outlet aktif, katalog, stok, transaksi, dan sesi berbagi backend Laravel dengan Dashboard dan APK.
- Checkout web memakai sesi kasir, pembayaran campuran, variasi produk, item manual, validasi stok, idempotensi transaksi, dan struk yang dapat dicetak.
- Web tidak dapat menutup sesi yang dibuka dari Android; perangkat asal tetap mengelola sesi tersebut.
- Versi POSIR Web dinaikkan ke 0.4.0; versi APK Android tetap terpisah.

## [0.3.0] - 2026-12-16

### Added — Dashboard operasional Superadmin
- Dashboard menampilkan status respons backend, query database, dan konfigurasi/akses storage media. Storage remote ditandai belum terverifikasi tanpa uji tulis.
- Ringkasan outlet aktif/arsip, Owner, grant langganan aktif, slot outlet tambahan, grant kedaluwarsa, dan grant yang akan berakhir dalam 30 hari.
- Tindak lanjut untuk onboarding tertunda dan akun selesai onboarding tanpa outlet aktif.
- Pencarian global pengguna dan outlet dibatasi panjang query serta jumlah hasil; hasil tidak menyerialisasi model penuh.
- Audit aplikasi mencatat mutasi Superadmin berhasil dan ekspor data toko/donasi tanpa menyimpan body request atau kredensial; pencatatan bersifat best-effort, bukan log tahan manipulasi.
- Versi web dinaikkan ke 0.3.0; versi APK Android tetap terpisah.

## [0.2.0] - 2026-12-15

### Added — Impor, ekspor, dan laporan Superadmin
- Superadmin dapat mengimpor dataset yang memang didukung importer ke toko terpilih melalui pratinjau dan konfirmasi; pratinjau dikunci ke akun, dataset, toko, dan identitas tenant saat dibuat.
- Halaman detail toko Superadmin menampilkan rincian laporan, ringkasan harian, metode pembayaran, dan transaksi terbaru.
- Ekspor lengkap toko tersedia sebagai arsip ZIP berisi dataset bisnis dan ringkasan laporan; bukti pembayaran privat tidak disertakan.
- Versi produk POSIR Web ditampilkan terpisah dari versi APK Android.
- Detail scope dan keterbatasan impor/ekspor: `docs/features/superadmin-store-data.md`.

### Added — Langganan outlet tambahan (administrasi manual)
- Kuota awal Owner mencakup 1 outlet gratis; slot outlet tambahan memakai harga
  tahunan awal Rp99.000 per slot untuk 12 bulan.
- Superadmin dapat mengatur harga tahunan serta memberikan, mengubah, atau
  mencabut slot Owner secara manual. Setiap perubahan harga/grant tercatat pada
  audit trail append-only.
- Kedaluwarsa atau pencabutan grant hanya membatasi pembuatan outlet baru;
  outlet, transaksi, dan data yang sudah ada tetap dapat diakses.
- Pembayaran otomatis, payment gateway, dan paket non-tahunan belum termasuk.
- Rincian: `docs/features/subscriptions.md`.

### Fixed — Laporan sesi historis dan pergantian outlet
- Laporan sesi API memuat `actor_name_snapshot` pada Refund historis sehingga nama petugas tidak hilang dari hasil audit.
- Pergantian outlet di halaman web memuat ulang state halaman; form identitas, struk, dan QRIS outlet lama tidak tertinggal saat outlet aktif berubah.
- Perilaku endpoint Refund lama tetap HTTP 410. Sebelum deploy backend ini ke pengguna APK lama, wajib uji kompatibilitas/upgrade APK bertanda tangan produksi; perubahan ini belum mengaktifkan Refund baru.

### Added — PDF sesi kasir, Void, dan kontrol variasi
- Alokasi pembayaran campuran disimpan per tender, divalidasi saat sync, dan dirinci di laporan sesi/PDF; close cash dan batas uang kembali Void hanya memakai cash bersih. Transaksi lama tanpa rincian tetap terbaca sebagai satu metode.
- Riwayat sesi yang sudah tutup dapat mengunduh PDF A4 lengkap; struk kasir tetap terpisah. PDF memuat transaksi, input manual/katalog, metode bayar, audit Void, dan koreksi tunai setelah sesi tutup.
- Void menyimpan alasan, aktor, pemberi persetujuan, dan nominal uang tunai yang benar-benar kembali. Pengembalian setelah tutup tidak mengubah snapshot kas sesi.
- Form produk dapat menetapkan variasi wajib setelah `REQUIRED_MODIFIERS_ENABLED=true`; default tetap mati sampai APK/web/backend yang kompatibel diuji silang.
- Refund lama tetap baca-saja; endpoint Refund baru mengembalikan HTTP 410 dan mengarahkan ke Void.
- Halaman Daftar Outlet web dan APK mengedit nama, alamat, serta telepon outlet secara tersinkron. Klien APK lama yang hanya mengganti nama tetap mempertahankan detail kontak.
- Hard Reset membersihkan relasi variasi produk, opsi, refund historis, pratinjau impor database, dan data tenant lain dari ID outlet lama sebelum outlet pengganti dibuat.

### Added — Administrasi siklus akun dan toko
- Dua alur password: kirim tautan reset via SMTP atau tetapkan password sementara
  secara manual, cabut sesi/token lama, lalu wajibkan penggantian sebelum akses POS.
  Owner dapat mengedit identitas/foto privat Kasir eksklusif tokonya.
- Hard Reset toko membuat tenant pengganti ber-ID baru dan membersihkan data serta
  media bisnis toko lama; Hapus Permanen membersihkan tenant tertentu. Kedua aksi
  Superadmin memerlukan konfirmasi ketik, autentikasi ulang, alasan, referensi backup,
  dan flag deployment yang default nonaktif. Pembersihan file yang tertunda dapat diulang.
- Panel pengguna mengelompokkan Owner → toko/cabang → Kasir, dengan pencarian lintas hierarki,
  pagination akun platform, reset password sekali pakai melalui SMTP, ubah password sendiri,
  nonaktif/aktif akun, pencabutan Kasir hanya pada toko terpilih, serta hapus permanen akun
  dengan pratinjau berdampak, verifikasi email/frasa/password, referensi backup, dan retry
  pembersihan storage. Anggota bersama/toko lain dipertahankan; batas APK offline, cache/CDN,
  dan backup eksternal tetap dijelaskan pada dokumentasi siklus hidup.
- Detail Superadmin toko menampilkan katalog dan foto publik, kategori, transaksi terpaginasikan,
  anggota, KPI, alih Owner, dan arsip. “Mulai dari awal” membuat toko kosong dengan ID baru,
  mempertahankan toko lama untuk audit, dan tidak menyalin katalog/media/transaksi. Semua tulis
  dan sinkronisasi ke toko arsip ditolak; bukti pembayaran tetap privat.
- Dokumentasi operasional: `docs/features/admin-user-store-lifecycle.md`.

### Fixed — Pemulihan akun tanpa toko aktif
- Akun lama yang aktif dan sudah menyelesaikan onboarding dapat secara eksplisit membuat
  toko kosong baru dari `/toko/tidak-aktif` atau `POST /api/v1/stores` saat
  `PUBLIC_REGISTRATION_ENABLED=true`. Login tidak membuat toko otomatis; akses ke toko
  lama/arsip tidak dipulihkan. Kasir yang masih punya membership aktif tetap ditolak.

### Fixed — Registrasi email atomik
- Pembuatan akun dan token registrasi dibungkus dalam satu transaksi agar kegagalan tidak meninggalkan akun parsial; toko pertama dibuat setelah onboarding selesai.

### Added — Open Bill
- **Open Bill tersinkron dan hanya-baca di POSIR**: lifecycle `open → completed`,
  `open → tombstoned`, dan `completed → void`; `sold_at` nullable serta field
  `opened_at`, `open_bill_label`, dan `origin_device_id`. Keranjang open tidak
  mereservasi/mengubah stok, sesi kasir, akuntansi, laporan, atau arus kas sebelum
  completion dari perangkat asal dengan validasi stok terbaru. Lihat
  `docs/features/open-bill.md`.
- **Daftar dan detail transaksi** menampilkan Open Bill dengan badge warning, label,
  waktu tahan, dan prefix perangkat asal; pembayaran/kembalian serta semua aksi kasir
  disembunyikan. Kontrak push/pull tetap additive di API v1.

### Added — UI Web (Fase 7, branch `feat/web-ui`)
- **Stack web**: Inertia 2 + Vue 3 + Tailwind v4 + Vite + TypeScript, Ziggy untuk
  `route()` di sisi Vue, ECharts (`vue-echarts`) untuk chart. Route halaman ada di
  `routes/web/{guest,app,admin}.php` — **bukan** lewat route-attributes, yang memasang
  route di luar grup `web` (tanpa session/CSRF/Inertia).
- **`app/Actions/Sync/WriteEntity.php`** — satu-satunya pintu tulis server, membungkus
  `ApplyChange` yang sama dengan `POST /sync/push`. Semua CRUD web & hasil impor lewat
  sini, jadi `updated_at` epoch ms bergerak dan perubahannya **ikut ter-pull Android**;
  hapus menghasilkan **tombstone**, bukan hard delete. Uji regresinya
  `tests/Feature/Web/WebSyncTest.php`.
- **CRUD web area toko**: produk (termasuk unggah gambar lewat entity `media`),
  kategori, transaksi + void, arus kas + kategori kas, sesi kasir, pengaturan toko,
  ganti toko aktif.
- **Laporan & chart** (`app/Actions/Report/*`, `resources/js/Components/reports/*`):
  KPI + delta, tren penjualan 2 seri, heatmap jam ramai, produk terlaris, komposisi
  metode bayar, HPP vs margin, arus kas diverging, selisih laci, inventori. Satu filter
  periode men-scope seluruh halaman; setiap chart punya tampilan tabel; bucketing
  tanggal di PHP (Asia/Jakarta), bukan SQL khusus driver.
- **Cetak/PDF laporan** (`/laporan/cetak`): Blade print-friendly
  (`resources/views/reports/print.blade.php`), chart diganti tabel karena di kertas
  tidak ada tooltip, dan "simpan sebagai PDF" diserahkan ke dialog cetak browser —
  tanpa pustaka PDF baru beserta font & layout engine-nya. Rentang waktu dibawa lewat
  querystring supaya kertas dan layar menampilkan angka yang sama.
- **Impor/ekspor** (`/impor-ekspor`): ekspor streaming openspout CSV **dan** XLSX untuk
  7 dataset, template kosong, dan **impor dua langkah** (pratinjau menandai
  baru/diperbarui/error → terapkan). Baris error dilewati, bukan membatalkan berkas.
  Ekspor butuh `reports.view`; impor butuh izin tulis data aslinya.
  Lihat `docs/features/import-export.md`.
- **Login web**: email/password (rate limit 5×/menit per email+IP) + **OAuth redirect
  Google** lewat Socialite. `UpsertGoogleUser` dipakai bersama jalur ID-token Android,
  jadi satu email tetap satu user. Lihat `docs/features/authentication-google.md`.
- **Superadmin & panel platform `/admin`**: ringkasan lintas toko, daftar toko +
  drill-down, daftar pengguna + promosi/penurunan superadmin, daftar donasi, dan
  **log sync** (`/admin/sync`) — perangkat mana yang terakhir menulis, berapa row
  yang ia tulis, serta jumlah row & pergerakan terakhir per entity. Tidak ada tabel
  audit baru: `origin_device` + `updated_at` sudah menempel di tiap row entity, jadi
  `SyncActivity` membacanya langsung dan log tidak bisa bercerita beda dari datanya.
  Role `superadmin` disimpan dengan **sentinel `team_id = 0`** (`SetSuperadmin`) karena
  `model_has_roles.team_id` NOT NULL dan bagian dari PK komposit; `User::isSuperadmin()`
  membaca pivot langsung tanpa filter team. Command `php artisan pos:superadmin {email}`.
- **Policy kepemilikan data** (`app/Policies/*` + `ChecksStoreOwnership`): produk milik
  toko A tidak bisa diubah/dihapus anggota toko B → **403**; kasir tidak bisa menghapus
  produk; superadmin lolos lewat `Gate::before`. Catatan: pada route web,
  `SubstituteBindings` berjalan sebelum middleware `store`, jadi yang menghentikan akses
  lintas toko adalah **policy (403)**, bukan `StoreScope` (yang fail-open).
- **Donasi**: halaman publik `/dukung` satu kolom — cara berdonasi (**QRIS, transfer
  bank, Saweria**) lalu formulir singkat — plus dinding donatur, dan panel
  `/admin/donasi` (filter, total, chart bulanan, ekspor CSV).
  Setiap donasi **dimoderasi**: masuk sebagai `pending` dan nama/pesannya baru tampil
  di halaman publik setelah diterima superadmin (`approved`/`rejected`, lengkap dengan
  jejak `reviewed_at`/`reviewed_by`) — tanpa itu `/dukung` jadi papan tulis terbuka
  untuk spam. Antrean yang menunggu tampil sebagai lencana di navigasi `/admin`.
  Tujuan pembayarannya diatur di **`/admin/donasi/pengaturan`** (unggah QRIS, sampai 5
  rekening, tautan Saweria, catatan) dan disimpan di tabel `settings` key/value —
  bukan `.env`, karena nomor rekening berubah tanpa alasan teknis dan tidak layak
  menunggu deploy. Lihat `docs/features/donations.md`.
- **`SuperadminSeeder`** — akun platform pertama dari `SUPERADMIN_*` di `.env`
  (`config/platform.php`), idempoten, tidak menimpa password akun yang sudah ada, dan
  **dilewati kalau passwordnya kosong**. Untuk user yang sudah ada tetap pakai
  `php artisan pos:superadmin {email}`.
- **Mask ribuan untuk input uang** (`MoneyInput.vue`): harga jual,
  harga modal, entri kas, dan nominal donasi. `type="number"` ditinggalkan karena melarang
  pemisah ribuan; nilai yang dikirim tetap integer rupiah.
- **Pindai barcode di web**: tombol kamera di form produk (mengisi barcode sekaligus
  simbologinya) dan di kotak cari daftar produk. `BarcodeDetector` bawaan browser kalau
  ada, `@zxing/browser` sebagai cadangan lewat `import()` dinamis supaya dekodernya tidak
  ikut di bundle utama. Tombol disembunyikan di browser/konteks tanpa kamera.
- **Brand publik POSIR - POS Kasir Pintar** dipakai konsisten di dashboard, aplikasi Android,
  dan laporan. Landing tetap mempromosikan aplikasi POS; halaman `/tentang` yang terpisah
  dilebur ke landing agar konten tidak terduplikasi.
- **SEO dirender di server** (`app/Support/PageSeo.php` + `resources/views/app.blade.php`):
  panel ini Inertia **tanpa SSR**, jadi `<Head>` Vue baru mengisi judul & deskripsi
  setelah JS jalan — perayap dan scraper pratinjau tautan cuma melihat `<div id="app">`
  kosong. Judul, deskripsi, `canonical`, `robots`, dan tag Open Graph/Twitter sekarang
  ada di HTML pertama, dipetakan dari **nama route** (route tak terdaftar = `noindex`,
  jadi halaman di balik login tertutup by default). Teks yang sama dibagikan sebagai
  prop `seo` supaya sisi klien ikut berubah saat pindah halaman tanpa menggandakan tag
  (atribut `inertia` = `head-key`). Dikunci `tests/Feature/Web/PageSeoTest.php` yang
  memeriksa HTML mentah.
- **Tombol "Dukung" di hero landing** — sejajar tombol unduh (ikon hati), bukan cuma
  satu kalimat di penutup halaman.
- **Nomor versi & tombol unduh dari rilis GitHub sungguhan**
  (`app/Actions/Platform/FetchAndroidRelease.php`): tag, tautan APK, ukuran berkas, dan
  tanggal rilis dibaca dari repo di `PLATFORM_ANDROID_REPOSITORY`,
  di-cache 6 jam (gagal 5 menit). Versi yang diketik tangan di config **dihapus**
  (`APP_VERSION`) karena pasti ketinggalan rilis dan diam-diam membohongi pengunjung;
  URL repositori/unduhan harus dikonfigurasi; tanpa URL landing tak menampilkan tombol mati.
  Dikunci `tests/Feature/Web/LandingTest.php`.
- **Lambang & ikon** (`resources/js/Components/Logo.vue`): struk dengan sobekan bawah,
  satu path `fill-rule="evenodd"` sehingga barisnya lubang dan ikut warna induk. Sumber
  yang sama menurunkan `favicon.svg`, `favicon.ico`, `apple-touch-icon.png`, serta ikon
  peluncur & splash Android di repo POSIR.
- **Token warna POSIR** (`resources/css/app.css`): monokrom, aksen
  `#222933` di mode terang dan `#e2e5e8` di gelap — dulu web-nya biru sendirian padahal
  satu produk dengan Androidnya. Palet kategorikal chart tetap berwarna dan sudah
  divalidasi ulang terhadap dua surface baru (`node scripts/validate_palette.js`, light
  & dark PASS).
- **Docs**: `docs/features/{web-ui,donations,import-export}.md`;
  `authentication-google.md` & `rbac-stores.md` diperbarui; `api-contract.md` §7
  non-goal "UI web admin"/"impor massal" dicabut dari PRD.
- **Test**: `tests/Feature/Web/` — 61 kasus (kepemilikan, sync dari web, panel admin,
  auth web + Google, impor/ekspor, donasi + moderasi + pengaturannya, laporan cetak +
  gating `reports.view`, rilis Android di landing, smoke semua halaman).

### Fixed
- **Props Inertia dievaluasi sebelum konteks toko ada** — `Inertia\Middleware::handle()`
  memanggil `share()` **sebelum** `$next($request)`, jadi blok `auth` yang dihitung
  langsung berjalan sebelum middleware `store` menyetel `StoreContext`. Akibatnya
  `auth.current_store` null dan `auth.user.permissions` kosong: topbar menampilkan
  "Pilih toko" dan **seluruh tombol tulis hilang**, bahkan untuk pemilik toko. Blok
  `auth` sekarang berupa closure (baru diresolve saat halaman dirender). Bug ini lolos
  dari 79 test, pint, `vue-tsc`, dan build — yang menangkapnya cuma melihat halamannya
  di browser. Regresinya dikunci di `tests/Feature/Web/PageSmokeTest.php`.
- **`inertia.pages.ensure_pages_exist`** dinyalakan di luar produksi + `PageSmokeTest`
  yang menyusuri semua route GET web: halaman yang komponen Vue-nya belum dibuat
  (kasusnya `Pages/Dashboard.vue`, yang memang belum ada) dulu hanya ketahuan sebagai
  "Page not found" di browser; sekarang render-nya gagal keras di test.
- **`DisplayTime::label()` tidak pernah ada** — dipanggil dua kali di
  `DashboardController` (fatal begitu `/dashboard` dibuka); diganti
  `DisplayTime::toLocal()->format()`.
- **Label persentase pada segmen metode bayar tidak terbaca** di isian terang
  (`#eda100`). Tinta label kini dihitung dari luminansi isian lewat
  `charts/theme.ts` → `inkOn()`, bukan dipukul rata putih. Panel yang sama dapat
  rincian rupiah per metode di bawah batang — satu batang bertumpuk cuma menjawab
  proporsi, dan sisa tinggi kartu jadi terpakai.
- **Halaman laporan hanya butuh keanggotaan toko** — `/laporan` memakai
  `SalePolicy::viewAny()`, yang cuma memeriksa user anggota toko aktif. Akibatnya
  **kasir bisa membuka omzet, margin, dan selisih laci seluruh toko** hanya dengan
  mengetik URL-nya, padahal izin `reports.view` memang tidak diberikan kepadanya.
  Sekarang ada `SalePolicy::viewReports()` (keanggotaan **dan** `reports.view`) yang
  dipanggil di `ReportController::index()` maupun `print()`; item menu "Laporan" pun
  disaring dari sidebar untuk yang tidak berizin — penegakannya tetap di policy, jadi
  URL langsung ikut ditolak. Dijaga `tests/Feature/Web/ReportPrintTest.php`.
- **Kolom "Keluar" pada laporan cetak menampilkan negatif ganda** — server mengirim
  pengeluaran bertanda minus untuk chart diverging; di kolom yang judulnya sudah
  "Keluar", tandanya dicetak nilai mutlak.
- **`ExportRequest::format()` → `fileFormat()`** — menimpa
  `Illuminate\Http\Request::format($default = 'html')` dengan tanda tangan berbeda
  adalah fatal error PHP yang baru meledak saat kelasnya di-refleksi (Ziggy memindai
  route), sehingga **seluruh halaman Inertia** ikut mati, bukan cuma ekspor.
- **`config/inertia.php`** ditambahkan: `pages.paths` diarahkan ke `resources/js/Pages`
  (bawaan paket menunjuk `js/pages` huruf kecil → selalu gagal di Linux).

### Added
- **Kolom `products.barcode_type`** (`string(20)`, default **`EAN13`**) + index
  `(store_id, barcode)` — simbologi barcode yang dipakai klien buat merender &
  memvalidasi lewat JsBarcode. **Tidak ada perubahan kode sync**: `ApplyChange` dan
  `PullChanges` schema-driven, jadi kolomnya langsung ikut push & pull. Klien lama
  yang belum mengirim kolom ini jatuh ke default DB.
  Index sengaja **bukan unique** — `PushChanges` cuma menangkap `SyncRejection`,
  jadi pelanggaran unique bakal melempar `QueryException` mentah dan menggagalkan
  seluruh batch; keunikan barcode ditegakkan di klien.
  Catatan operasional: `ApplyChange::$columnCache` static per-proses → **restart
  worker/Octane setelah `migrate`**.
  Test: `SyncPushTest` (dengan & tanpa `barcode_type`), `SyncPullTest`.
- **`POST /auth/register`** — registrasi akun baru email/password: buat user +
  toko default (`owner`) via `EnsureUserHasStore`, terbitkan Sanctum token, balas
  `201 { token, user, stores }`. Validasi email unik & password min 6. Test:
  `tests/Feature/AuthRegisterTest.php`.
- **Manajemen outlet in-app**: `POST /stores` (buat outlet baru, pembuat jadi
  `owner`, balas `201 { store, stores }`) & `PATCH /stores/{id}` (ganti nama,
  khusus owner → `403` selain owner). Action `CreateStore`. Test:
  `tests/Feature/StoreManagementTest.php` (5 kasus).

## [0.1.0] — 2026-08-04 · Phase 6

Rilis pertama backend sinkronisasi. Menaikkan POSIR dari single-device jadi
multi-device + backup cloud + login online.

### Added
- **Scaffold Laravel 13** (PHP 8.4) + Sanctum 4, spatie/laravel-permission 8
  (teams=store), spatie/laravel-route-attributes, dedoc/scramble, google/apiclient.
- **API v1** (`api/v1`, routing via atribut) — 8 endpoint:
  `POST /auth/google`, `POST /auth/login`, `GET /auth/me`, `POST /auth/logout`,
  `GET /stores`, `POST /sync/push`, `GET /sync/pull`, `GET /health`.
- **Autentikasi**: Google ID-token (verifikasi via `Google\Client`, di-abstraksi
  `GoogleTokenVerifier` agar bisa di-mock) + email/password untuk dev/test. Token =
  Sanctum bearer.
- **Sinkronisasi 2 arah** untuk 8 entity (`categories, products, media,
  cashier_sessions, sales, sale_items, cashflow_categories, cashflow_entries`):
  push (upsert-by-id, LWW by `updated_at`, delete→tombstone) & pull (cursor
  berbasis `updated_at`, tombstone ikut). `settings` dikecualikan (device-local).
- **Multi-tenant**: `store_id` diisi server-side via `StoreContext` + `StoreScope`
  (global scope) + `SyncObserver`; middleware `SetCurrentStore` resolusi toko aktif
  dari `X-Store-Id`/`current_store_id`, `403` bila bukan anggota.
- **RBAC** (spatie teams): role `owner`/`cashier`; permission `sync.push`,
  `sync.pull`, `catalog.manage`, `reports.view`, `cashier.session`.
- **Media storage**: base64 push → disimpan ke disk (`config/sync.php`
  `media_disk`), `remote_url` diisi, `data` dikosongkan; pull balikin `remote_url`.
- **Pattern**: Action class (`app/Actions/{Auth,Sync}`) untuk orkestrasi; SEMUA
  validasi via FormRequest (tidak ada `$request->validate()` di controller);
  atribut PHP dimaksimalkan (`#[ScopedBy]`, `#[ObservedBy]`, `#[Prefix]`,
  `#[Get]/#[Post]`, `#[Middleware]`, `#[Fillable]/#[Hidden]`).
- **OpenAPI** via Scramble di `/docs/api` + `/docs/api.json`.
- **Test** (Pest 4): feature (auth, push, pull, RBAC, media, tenant isolation) +
  unit (`ApplyChange` LWW/allowlist). `composer test` hijau.
- **Docs**: PRD, architecture, api-contract, features/*.
