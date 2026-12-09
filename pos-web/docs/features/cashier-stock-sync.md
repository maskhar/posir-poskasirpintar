# Sinkronisasi penjualan dan stok Kasir

Dokumen ini kontrak backend ↔ APK untuk role `cashier`. Akun Owner tetap dapat
menyinkronkan perubahan katalog; Kasir tidak mendapat `catalog.manage` maupun
`cashflow.manage`.

## Urutan perubahan dari APK

Kirim `POST /api/v1/sync/push` dengan bearer token Kasir, `X-Store-Id` toko
aktif, dan `X-Device-Id` perangkat yang tetap sama selama transaksi:

1. `cashier_sessions` bila sesi baru dibuka, lalu `sales` (`open` atau
   `completed`).
2. `sale_items` dengan `product_id` katalog yang valid, `qty > 0`, dan
   `line_total = price_snapshot × qty - discount`. Untuk Open Bill, kirim
   tombstone item lama dan snapshot item final sebelum buku kas penjualan.
3. Saat checkout selesai, `cashflow_entries` otomatis dengan `op=insert`,
   `source=sale`, `source_ref=sales.id`, `direction=debit`, `amount=sales.total`,
   `occurred_at=sales.sold_at`, `session_id=sales.session_id`, dan
   `note="Penjualan {sales.number}"`.

Kasir **tidak** mengirim `products` sebagai perubahan stok dari checkout.
Perangkat tetap mengurangi stok SQLite lokal untuk bisa transaksi offline,
tanpa menandai produk `dirty` atau membuat outbox produk. Setelah buku kas
penjualan diterima, server menghitung pengurangan stok dari item penjualan
yang sudah diterima, lalu APK menarik versi stok otoritatif via `sync/pull`.
Mutasi produk/kategori/media lain dari Kasir tetap ditolak.

## Gerbang checkout offline (kebutuhan APK, belum diterapkan)

- Gunakan stok lokal dari sinkronisasi terakhir. Saat offline dan stok yang
  tersedia untuk produk tinggal **dua atau kurang**, tampilkan "Stok habis
  untuk transaksi offline" serta cegah checkout produk tersebut. Jangan
  mengurangi atau mereservasi sisa dua unit hanya karena perangkat offline.
- Setelah koneksi pulih, lakukan pull stok otoritatif dan validasi transaksi
  dengan angka terbaru. Jika server masih mencatat dua unit, keduanya dapat
  dijual online; jika berubah, gunakan angka terbaru. Jangan mengasumsikan
  kembalinya jaringan saja membuat stok lama valid.
- Batas offline maksimum **60 menit sejak sinkronisasi online berhasil
  terakhir**: setelah batas tercapai, checkout baru diblokir hingga sinkronisasi
  kembali berhasil. Pertahankan transaksi/outbox yang sudah tersimpan, jangan
  buang maupun ubah statusnya. Perilaku **blokir** (bukan peringatan saja)
  sudah disetujui pemilik produk. Gunakan penanda waktu tahan manipulasi/rollback
  jam perangkat dan uji ulang saat aplikasi atau perangkat dimulai ulang.

Backend tidak dapat menerapkan batas ini ketika perangkat terputus. Ledger
dan konflik stok tetap diperlukan bila dua perangkat menjual stok pada saat
bersamaan atau pull tertunda.

## Validasi server dan pemulihan

- `created_by_user_id` pada transaksi, item, sesi, dan buku kas ditetapkan
  server dari akun terautentikasi; nilai kiriman klien diabaikan. Mutasi
  berikutnya harus cocok akun dan perangkat asal. Baris lama tanpa atribusi
  tidak otomatis dianggap milik Kasir baru.
- Buku kas otomatis diterima hanya bila transaksi `completed`, item aktif
  lengkap (`SUM(line_total) = sales.subtotal`), dan nominal serta referensinya
  cocok. Kategori sistem Penjualan dari APK bersifat lokal; backend memakai
  kategori sistem server bila ada, atau `null`.
- Buku kas, pengurangan stok, dan ledger
  `cashier_sale_stock_movements` ditulis dalam satu transaksi. Constraint unik
  per toko + transaksi + produk mencegah pengurangan ganda. Envelope Kasir
  yang sudah diterima dicatat dengan hash di `sync_accepted_envelopes`, jadi
  pengiriman ulang setelah respons HTTP hilang dapat di-ACK tanpa perubahan
  ganda. ID envelope sama dengan isi berbeda ditolak.
- Penjualan offline tetap dicatat meski beberapa perangkat menghabiskan stok
  bersamaan. Stok server boleh menjadi negatif untuk menunjukkan selisih;
  Owner melihat jumlah produk bermasalah pada dashboard dan daftar stok.
  Koreksi stok fisik dilakukan Owner, bukan Kasir.
- Bila item belum lengkap, envelope buku kas ditolak tanpa perubahan stok;
  transaksi/item yang sudah diterima tetap tersimpan. APK perlu memulihkan
  outbox gagal setelah item tersinkron. Jangan menghapus transaksi lokal.
- Produk yang terhapus, hilang, atau ternyata milik toko lain tidak dipotong
  stoknya. Transaksi tetap tersimpan; selisih tercatat dalam
  `cashier_stock_conflicts`. Dashboard Owner menampilkan jumlah item konflik
  yang belum ditangani hanya untuk toko aktif, terpisah dari peringatan stok
  negatif. Klik **Tinjau konflik** untuk membuka daftar per toko, nomor/ID
  transaksi, ID item, nama/ID produk, jumlah, alasan, dan waktu.
- Owner dapat menandai item sebagai ditangani setelah memberi catatan wajib
  (minimal lima karakter) dan mencentang konfirmasi eksplisit. Server mencatat
  waktu, ID Owner, dan catatan; Kasir serta toko lain ditolak. Penyelesaian
  tidak mengubah stok otomatis. Owner harus meninjau stok fisik dan, bila
  perlu, mengoreksinya secara terpisah lewat halaman Produk.

APK lama yang masih mengantre `products` dari checkout Kasir dapat menerima
`forbidden_entity` untuk envelope produk. Sebelum rollout perangkat, pastikan
APK memakai alur stok lokal tanpa outbox produk di atas; uji jaringan putus,
respons hilang, Open Bill, dan dua kasir bersamaan pada toko uji.
