# Owner, toko, dan pemulihan data perangkat — batas rilis

**Status (4 Desember 2026):** alur sudah diimplementasikan pada backend/web dan APK Capacitor. Suite backend Docker (280 tes/2.217 assertions), suite Android (48 tes), typecheck, dan build APK debug lulus. Ini belum membuktikan upgrade APK produksi 0.3.8/0.3.12 di perangkat nyata; signer produksi, migrasi dari fixture rilisan lama, serta deployment masih menjadi gerbang rilis. Rincian diagnosis Android ada di `../../pos-android/docs/upgrade-recovery-0.3.15.md`.

## Tiga alur yang wajib berbeda

1. **Akun baru, perangkat kosong:** daftar Google/email, lengkapi identitas Owner dan toko, buat membership atomik, konfirmasi toko bahkan jika hanya satu, lalu sinkronisasi normal. Jangan tampilkan hard sync tanpa data lokal.
2. **Akun baru, perangkat berisi data lama:** pertahankan SQLite, outbox, bukti pembayaran, dan metadata asal. Buat akun/toko dahulu; tampilkan ringkasan dan toko tujuan; minta autentikasi ulang Owner dan pernyataan eksplisit bahwa data lokal dimiliki/ditujukan ke toko tersebut. Data tidak boleh terkirim otomatis ketika sumber akun/toko lama belum cocok. Owner dapat mengotorisasi migrasi eksplisit sesudah melihat pratinjau; simpan aktor, toko tujuan, waktu, dan jumlah yang disetujui di audit log. Jangan mengubah ID lokal secara diam-diam.
3. **Akun dan toko sudah ada:** Owner memilih toko dan melihat ringkasan impor. Setelah autentikasi ulang, data dikirim bertahap dengan ID stabil dan hasil per item. Server yang sudah berisi data harus direkonsiliasi; hard sync tidak pernah berarti truncate, reset, atau overwrite seluruh toko.

Google-only Owner belum tentu mempunyai password. Autentikasi ulang dapat memakai ID token Google baru yang diverifikasi backend atau password yang telah disetel melalui alur email terverifikasi. Autentikasi ulang mengonfirmasi persetujuan Owner, bukan bukti otomatis tentang tenant asal; migrasi ke toko tujuan harus tetap dipilih dan disetujui secara eksplisit.

## Batas data dan otorisasi

- Setiap operasi bertipe toko harus memvalidasi `store_id`, membership, role, dan status aktif di server; tidak cukup mempercayai header atau pilihan dari perangkat.
- Antrean/outbox terikat identitas toko asal. Saat pindah toko, antrean lama tetap utuh dan tidak boleh didorong ke toko baru.
- APK membuat cadangan lokal privat sebelum mempratinjau snapshot dan menyimpan data asal sampai ACK server tervalidasi. Namun bukti belum menunjukkan bahwa arsip backup itu mencakup/mengekspor keseluruhan berkas SQLite, riwayat sync, dan seluruh metadata asal; jangan menyebutnya backup SQLite lengkap sebelum verifikasi implementasi dan uji pemulihan.
- ID perubahan dan ID transaksi stabil pada retry; dua pengiriman perubahan yang sama tidak boleh menghasilkan dua transaksi, dua potongan stok, atau dua arus kas.
- Foto QRIS/transfer merupakan bukti pencatatan, bukan konfirmasi settlement otomatis. Akses foto tetap privat dan terbatasi toko.
- Toko server yang sudah mempunyai produk, transaksi, atau stok tidak boleh ditimpa tanpa hasil pratinjau konflik serta keputusan yang tercatat.

## Gerbang uji sebelum APK dan web dirilis

| Skenario | Hasil wajib |
| --- | --- |
| Upgrade in-place APK 0.3.12 ke versi target, dengan transaksi dan outbox | Package, signer, dan `versionCode` cocok; jumlah dan UUID lokal tetap utuh sebelum ACK. |
| Owner baru + perangkat tanpa data | Toko berhasil dibuat; pemilih toko muncul; sinkronisasi normal tanpa impor kosong. |
| Owner baru + data lama berasal dari tenant lain/tidak diketahui | Normal sync tertahan. Hanya flow migrasi eksplisit setelah pratinjau, toko tujuan dipilih, reauth, dan persetujuan Owner yang boleh mengimpor; tanpa langkah tersebut data lokal tetap tertahan. |
| Owner dan toko cocok + antrean belum terkirim | Login tetap bisa; retry idempoten hanya ke toko asal. |
| Hard sync ke toko kosong, lalu retry karena koneksi putus | Produk/transaksi muncul sekali; outbox ditandai sukses hanya setelah ACK benar. |
| Hard sync ke toko server yang sudah berisi data | Tidak terjadi reset/overwrite diam-diam; konflik ditampilkan. |
| Owner satu toko atau banyak toko | Toko tetap wajib dipilih sebelum masuk dashboard pada sesi login baru. |
| Kasir undangan masuk dengan Google/email yang sama | Hanya toko yang ditetapkan terbuka; Kasir tidak dapat membuat/menjadi Owner toko itu sendiri. |
| Pergantian toko dengan outbox toko lama | Antrean toko lama tetap tersimpan dan tidak muncul pada toko baru. |
| Offline lebih dari 60 menit atau stok cache produk tinggal dua | Checkout baru diblokir sesuai aturan; draft/transaksi lama tetap ada. |
| Checkout tanpa sesi kasir terbuka | UI, service APK, dan backend menolak transaksi. |
| Refund, modifier produk, dan PDF tutup kasir | Transaksi asal tetap utuh; angka laporan cocok dengan rincian metode bayar dan refund. |

Untuk diagnostik upgrade per perangkat, gunakan `pos-android/docs/upgrade-recovery-0.3.15.md`. Jangan uji migrasi atau hard sync dengan menghapus toko maupun data produksi.
