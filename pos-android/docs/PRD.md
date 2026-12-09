# PRD — POSIR - POS Kasir Pintar

**Versi dokumen:** 0.2 · **Status:** implementasi berjalan · **App id:** `com.carubra.pos`

## 1. Ringkasan

POSIR adalah aplikasi **Point of Sale offline-first** untuk warung/UMKM. Data
operasional disimpan di SQLite lokal; perangkat yang telah terhubung dapat
menyinkronkan data dengan POSIR Cloud. Akun baru harus mendaftar/login, Owner
menyelesaikan profil usaha dan outlet, lalu memilih outlet sebelum memakai POS.
Mode offline melayani perangkat yang sudah terdaftar sesuai kebijakan sesi/akses
offline; registrasi dan sinkronisasi membutuhkan koneksi.

## 2. Masalah & Tujuan

| Masalah | Tujuan |
| --- | --- |
| Aplikasi kasir sering butuh koneksi & mahal | Gratis dipakai, jalan penuh offline |
| Pemilik UMKM tidak paham pembukuan | Cashflow sederhana debit/kredit per kategori |
| Data kasir terkunci di 1 device | Sinkronisasi POSIR Cloud memungkinkan pengelolaan multi-outlet dan perangkat |
| Hardware bervariasi (printer dll) | Sistem plugin/capability yang bisa dipasang belakangan |

**Success criteria (v1):** pemilik bisa buat produk, jual, lihat pemasukan &
pengeluaran, tutup kasir harian — semuanya offline, data tidak hilang saat app ditutup.

## 3. Persona

- **Owner UMKM** — menyiapkan usaha/outlet, produk, staf, laporan dan pengaturan usaha.
- **Kasir** — membuka sesi, memproses transaksi dan menutup sesi pada outlet yang diizinkan.
- **Pemilik multi-outlet** — memilih outlet aktif dan mengelola data setiap outlet melalui POSIR Cloud.

## 4. Scope Fitur

| Fitur | Deskripsi | Phase |
| --- | --- | --- |
| Home launcher | Grid menu + profil toko + status akun POSIR | 0 |
| Registrasi & onboarding | Login email/Google, profil Owner/usaha, pembuatan outlet dan pemilihan outlet | Aktif |
| Manajemen outlet & staf | Kelola outlet, anggota, izin Owner/Kasir | Aktif |
| Manajemen produk | Produk, kategori, gambar, harga, stok, variasi/modifier | Aktif |
| Point of Sale | Keranjang, pelanggan opsional, item manual, checkout, pembayaran dan Void tercatat | Aktif |
| Sesi kasir | Buka/tutup sesi, ringkasan penerimaan, cetak slip dan ekspor laporan PDF | Aktif |
| Cashflow & laporan | Ledger, transaksi, metode pembayaran, item manual, Void dan laporan | Aktif |
| Sinkronisasi | Push/pull data, retry outbox, recovery data lama dan pengelolaan outlet | Aktif; perlu uji rilis lintas versi |
| Pengaturan outlet | Setelan struk dan QRIS statis tersinkron; pairing printer tetap per perangkat | Aktif |
| Printer thermal | Printer Bluetooth/USB melalui capability printer | Aktif; uji perangkat tetap diperlukan |

## 5. Batasan & release gate

- QRIS statis dan QRIS dinamis hasil pembentukan payload lokal bukan konfirmasi
  settlement gateway. Kasir tetap memeriksa aplikasi merchant.
- Pembayaran campuran masih dalam pengerjaan lintas APK/backend. Jangan dianggap
  siap rilis sampai alokasi per metode tervalidasi end-to-end di sinkronisasi,
  laporan sesi, Void, dan uji upgrade APK tanpa uninstall.
- Xendit/QRIS dinamis berbasis payment gateway belum terintegrasi.
- Database SQLite lokal belum dienkripsi at-rest; PIN lokal bukan pengganti
  enkripsi database atau autentikasi akun POSIR Cloud.

## 6. Prinsip Teknis (ringkas)

1. **Offline-first** — DB lokal SQLite adalah sumber kebenaran.
2. **Sync-ready sejak hari 1** — tiap tabel punya `id (uuid)`, `updated_at`,
   `deleted_at`, `dirty`; tiap perubahan tercatat di `outbox` pada transaksi yang sama.
3. **Uang = INTEGER** (rupiah bulat), tanpa float.
4. **Core tidak tergantung hardware** — kemampuan opsional lewat capability registry.

Lihat `architecture.md` untuk detail teknis.
