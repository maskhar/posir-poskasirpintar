# POSIR - POS Kasir Pintar — Product Requirements

**Status:** Backend cloud + dashboard web tersedia; sinkronisasi stok Kasir dan
penyelesaian konflik masih perlu pengujian perangkat nyata sebelum rilis produksi.

## Masalah
POSIR jalan 100% offline di satu device. Pedagang butuh: **backup cloud**,
**multi-device** (kasir + pemilik lihat data yang sama), dan **login online**.
Semua data bisnis sudah tersimpan sync-ready di device (pola outbox) — yang kurang
hanya server yang menerima & menyebarkannya.

## Tujuan
- Terima perubahan dari device (**push**) dan sebarkan ke device lain (**pull**),
  aman terhadap konflik & tanpa kehilangan data.
- **Multi-toko**: satu akun bisa punya banyak toko; data terisolasi per toko.
- **Login**: Google (ID token di APK, OAuth redirect di web) serta email/password
  untuk Owner dan Kasir. Registrasi publik bergantung konfigurasi deployment.
- **RBAC**: pemilik vs kasir, izin berbeda, ber-scope per toko.
- **Registrasi Owner baru**: email/password atau Google membuat akun pending; Owner
  melengkapi profil, jenis usaha, serta nama/alamat/telepon toko pertama melalui
  wizard Android atau web. Backend menyimpan draft agar dapat dilanjutkan setelah
  login ulang. Toko dan role Owner dibuat atomik saat langkah terakhir selesai.
  Setup awal memerlukan koneksi internet; akun pending tidak dapat mengakses POS,
  API bisnis, atau sync. Akun Owner/Kasir yang sudah ada dan akun staf undangan
  tetap memakai alur login lama dan tidak dipaksa onboarding lagi. Lihat
  [`api-contract.md`](api-contract.md#onboarding-owner-pertama).
- **Dokumentasi API** yang jadi kontrak tunggal FE↔BE (+ referensi OpenAPI hidup).

## Persona
- **Pemilik (owner)** — punya toko, kelola katalog, lihat laporan, semua akses.
- **Kasir (cashier)** — transaksi + sync + buka/tutup kasir; tidak kelola katalog.

## Scope Phase 6
- Auth: `POST /auth/google`, `POST /auth/login`, `GET /auth/me`, `POST /auth/logout`.
- Toko: `GET /stores`; multi-toko dengan role per toko.
- Sync: `POST /sync/push`, `GET /sync/pull` untuk 8 entity (lihat api-contract.md).
- Media: byte gambar disimpan ke storage, dilayani via `remote_url`.
- RBAC: spatie/laravel-permission (teams = toko).
- OpenAPI via Scramble (`/docs/api`).

## Dashboard web dan provisioning akun

Keputusan Phase 6 dibalik: POSIR sekarang punya UI web di samping API-nya.

- **Area toko** — Owner mengelola katalog, transaksi, kas, laporan, dan akun Kasir
  lewat browser. Kasir bertransaksi lewat APK; dashboard web Kasir tidak memuat
  keuangan toko. Tulisan katalog web memakai `WriteEntity` sehingga **ikut ter-pull Android**.
- **Area platform `/admin`** — Superadmin melihat toko, produk/foto katalog publik,
  transaksi, kategori, anggota, pengguna, donasi, dan log sync lintas tenant. Daftar
  pengguna membentuk hierarki Owner → toko/cabang → Kasir; akun yang perlu dicabut
  dinonaktifkan agar jejak transaksi tetap utuh. Reset password memakai tautan sekali
  pakai melalui SMTP, bukan menampilkan atau mengganti password lama secara diam-diam.
  Toko dapat dialihkan Owner-nya atau diarsipkan. “Mulai dari awal” membuat toko kosong
  dengan ID baru; data toko lama dipertahankan untuk audit dan APK lama tidak boleh
  menyinkronkan outbox ke toko arsip. Opsi Hard Reset membuat ID baru sambil membersihkan
  data bisnis dan media tenant lama; opsi Hapus Permanen menghapus tenant terpilih tanpa
  menghapus akun pengguna bersama maupun data toko lain. Keduanya berisiko, hanya untuk
  Superadmin dan terkunci default sampai backup eksternal diverifikasi. Bukti pembayaran
  tetap privat untuk Owner.
- **Stok offline** — aplikasi mencatat transaksi saat offline; backend menghitung
  pengurangan stok dari penjualan yang diterima, mencegah replay ganda, dan
  memperingatkan Owner bila stok negatif atau produk penjualan hilang.
- **Batas stok offline (kebutuhan, belum diterapkan APK)** — jika stok lokal
  hasil sinkronisasi terakhir tinggal dua atau kurang, tampilkan "Stok habis
  untuk transaksi offline" dan blokir penjualan offline produk itu. Dua unit
  tersebut tidak dihapus atau direservasi. Setelah online, tarik stok terbaru
  dari server; jika masih dua, penjualan online dapat memakai maksimal dua
  unit dengan validasi stok segar. Bila stok telah berubah, ikuti nilai baru.
- **Batas waktu offline (kebutuhan, belum diterapkan APK)** — setelah 60 menit
  sejak sinkronisasi online berhasil terakhir, blokir checkout baru sampai
  koneksi dan sinkronisasi pulih. Transaksi/outbox yang sudah tersimpan tetap
  ada dan harus terkirim saat tersambung. Pengguna menyetujui perilaku blokir,
  bukan peringatan saja. Mitigasi perubahan jam perangkat wajib diuji sebelum
  rilis APK.
- **Bukti pembayaran** — backend menyediakan unggah foto bukti untuk transaksi
  QRIS, transfer, atau EDC yang telah tersinkron; Owner dapat meninjaunya pada dashboard.
  Integrasi APK harus mempertahankan foto lokal yang tertaut ke UUID penjualan
  sampai unggahan berhasil. Status `verified` berarti Owner mencatat dana terlihat
  di aplikasi merchant; bukan verifikasi settlement otomatis. Pembayaran campuran
  belum didukung pada endpoint bukti.
- **Login web**: email/password + **OAuth redirect Google** (Socialite), berbasis
  session.
- **Impor/ekspor lebih lengkap dari Android**: CSV/XLSX streaming + impor dengan
  pratinjau dua langkah.
- **Donasi** (QRIS, transfer bank, Saweria — dicatat, lalu dimoderasi superadmin).

Detail: [`features/web-ui.md`](features/web-ui.md),
[`features/donations.md`](features/donations.md),
[`features/import-export.md`](features/import-export.md).

## Langganan outlet tambahan

- Setiap Owner mendapat **1 outlet aktif gratis**.
- Setiap slot outlet tambahan memakai paket tahunan **Rp99.000 per slot untuk 12
  bulan**. Harga tahunan dapat diatur Superadmin; pemberian slot untuk saat ini
  dilakukan manual, bukan melalui checkout atau pembayaran otomatis.
- Superadmin dapat memberi, mengubah, dan mencabut akses slot tambahan untuk
  Owner tertentu. Perubahan konfigurasi dan grant dicatat pada audit trail yang
  memuat pelaku, Owner, perubahan sebelum/sesudah, alasan, dan waktu.
- Langganan kedaluwarsa atau dicabut hanya memblokir pembuatan outlet baru ketika
  kuota tidak mencukupi. Outlet yang sudah ada, transaksi, dan datanya tetap dapat
  diakses; sistem tidak menghapus outlet atau mengunci operasionalnya.
- Paket bulanan, 3 bulan, dan 6 bulan belum tersedia karena harganya belum
  ditetapkan. Integrasi payment gateway dan perpanjangan otomatis tetap TODO.

Rincian aturan operasional: [`features/subscriptions.md`](features/subscriptions.md).

## Non-goals
- Realtime/websocket (sync = pull berbasis cursor + interval FE).
- Checkout, payment gateway, dan billing SaaS otomatis (donasi ≠ langganan;
  donasi tidak membuka fitur apa pun). Langganan outlet saat ini hanya entitlement
  tahunan yang dikelola manual Superadmin.
- UI web untuk **kasir bertransaksi** — checkout tetap milik aplikasi Android
  offline-first; web untuk mengelola & melihat, bukan menjual.
- Role `admin` toko dan `pegawai`, absensi, serta payment gateway dinamis belum
  diimplementasikan. Integrasi APK terbaru dengan aturan sync wajib diuji.

## Kriteria sukses
- `composer test` hijau (feature + unit), termasuk isolasi tenant & LWW.
- Bentuk JSON push/pull **byte-compatible** dengan tipe FE
  (`PushResult`/`PullResult` di `carubra-pos/src/services/sync/types.ts`).
- Scramble menampilkan seluruh endpoint `api/v1`.
