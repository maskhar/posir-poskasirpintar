# Kontrak POSIR — sesi kasir, item manual, variasi, Void, laporan

**Status (5 Desember 2026):** implementasi tersedia di source backend/web dan APK Capacitor; belum diuji sebagai upgrade APK bertanda tangan produksi pada HP/tablet yang menyimpan SQLite lama. Pembatalan baru memakai Void online dengan persetujuan Owner; Refund baru dinonaktifkan (HTTP 410), sementara catatan Refund lama tetap baca-saja. Backend dan APK baru belum dideploy sebagai pasangan produksi. Alokasi pembayaran campuran kini opsional untuk transaksi baru; transaksi lama tanpa alokasi tidak boleh dipecah dengan tebakan. Migrasi perangkat tidak boleh menghapus transaksi atau antrean sinkronisasi lama.

## Sesi kasir wajib sebelum checkout

- Kasir membuka sesi toko tertentu dengan nominal kas awal. Satu transaksi hanya dapat ditautkan ke sesi aktif yang sesuai toko/kasir; status sesi tidak boleh `null` pada checkout baru.
- Tolak checkout tanpa sesi di UI, service lokal, dan backend. Draft keranjang tetap disimpan bila sesi belum dibuka.
- Sebelum tutup, kasir melihat pratinjau pemasukan per metode, kas awal, kas diharapkan, kas dihitung, dan selisih. Sesi terbuka boleh menampilkan pratinjau server `is_final=false`; sesi tertutup memerlukan laporan final.
- Kas diharapkan menghitung uang tunai masuk, dikurangi hanya pengembalian tunai Void/Refund lama yang benar-benar terjadi sebelum tutup, lalu penyesuaian kas terdokumentasi. Pengembalian setelah tutup muncul sebagai koreksi terpisah tanpa menulis ulang snapshot sesi.
- Pergantian toko tidak mengaitkan sesi atau transaksi tertunda dari toko sebelumnya dengan toko tujuan.

## Input harga manual

- Kasir memasukkan harga, kemudian keterangan item, lalu menambahkan item ke keranjang sebagai draft asal `manual`. Draft yang dibuang sebelum checkout tidak membuat produk katalog.
- Produk katalog dibuat hanya sesudah pembayaran berhasil, termasuk saat menyelesaikan Open Bill berbayar. Item transaksi menyimpan snapshot nama, harga, dan asal `Input manual`; struk dan laporan tetap menampilkan asal itu meskipun produk katalog diedit setelahnya.

## Kelompok opsi produk

- Owner membuat kelompok opsi yang dapat digunakan ulang, misalnya `Level`, dengan lima nilai. Hubungkan kelompok ke produk dan tentukan wajib/opsional, batas minimum/maksimum pilihan, urutan, serta tambahan harga per nilai.
- Pembeli wajib memilih nilai untuk kelompok wajib sebelum checkout. Kelompok opsional dapat dibiarkan kosong. Hitung harga dan pajak dari snapshot harga yang berlaku saat transaksi.
- Setiap sale item menyimpan salinan nama kelompok, nama opsi, dan harga saat transaksi. Mengubah katalog kemudian tidak boleh mengubah struk atau laporan lama.
- Kelompok opsi seperti tingkat pedas tidak otomatis menjadi SKU dengan stok tersendiri; SKU bervariasi stok perlu model terpisah dan keputusan produk lanjutan.
- Tambahkan entitas dan versi sync backend/SQLite secara kompatibel; produk lama tanpa kelompok opsi tetap dapat dibeli.
- Backend feature flag `REQUIRED_MODIFIERS_ENABLED` tetap default `false`. Saat `false`, dashboard menyembunyikan kontrol wajib dan backend tetap menolak request wajib yang dimanipulasi. Owner platform boleh mengaktifkan flag hanya setelah APK kompatibel dirilis serta uji silang APK/web/backend memastikan opsi wajib tersimpan, tersinkron, diminta kasir, dan divalidasi sebelum checkout. Jangan ubah nilai flag default atau menyalakannya global melalui perubahan kode.

## Void transaksi berbayar dan riwayat Refund

- Transaksi asal tetap tercatat. Kasir dapat mengajukan Void setelah transaksi tersinkron, dengan dua cara persetujuan: permintaan yang dikonfirmasi Owner online atau password Owner. Simpan alasan, aktor, pemberi persetujuan, metode, dan waktu; request ulang identik tidak boleh membuat Void ganda.
- Nilai transaksi yang di-Void berbeda dari uang tunai yang benar-benar dikembalikan. Pengembalian tunai boleh dicatat sebesar tunai bersih yang diterima pada pembayaran tunai murni atau campuran yang memiliki alokasi terverifikasi. Pengembalian QRIS, transfer, dan EDC belum otomatis melalui penyedia pembayaran; pemilik wajib merekonsiliasi di luar alur Void. Campuran historis tanpa alokasi tidak boleh mengklaim ada bagian tunai.
- Implementasi saat ini memulihkan stok seluruh produk dengan `track_stock=true` pada Void. Untuk makanan/perishable yang tidak layak dijual ulang, aturan pemulihan stok selektif masih TODO dan harus dievaluasi sebelum penggunaan produksi.
- Refund lama tetap tersedia sebagai jejak audit, namun `POST /api/v1/sales/{saleId}/refunds` mengembalikan HTTP 410. Transaksi yang sudah mempunyai riwayat Refund tidak dapat di-Void tanpa desain rekonsiliasi lanjutan; jangan mengarahkan kasir ke endpoint Refund yang sudah dinonaktifkan.

## PDF transaksi dan tutup kasir

- APK dapat mengekspor transaksi toko/periode terpilih; masing-masing baris memuat nomor, waktu, status sync/Void, sumber item (input manual/katalog), total, dan metode bayar. Riwayat Refund lama ditampilkan terpisah.
- Metode QRIS statis, tunai, transfer, dan EDC dicatat. Pembayaran campuran baru mempunyai alokasi tender bruto, kembalian hanya berasal dari tunai, dan pendapatan dihitung bersih per metode. Campuran historis tanpa alokasi tetap menampilkan total sebagai `Campuran`, bukan dipecah secara perkiraan. QRIS statis tercatat manual, bukan konfirmasi settlement otomatis. QRIS dinamis Xendit masih TODO.
- Struk tutup kasir ringkas dan laporan PDF lengkap menggunakan tata letak berbeda. Ringkasan memisahkan kas awal, penerimaan tunai, uang tunai yang benar-benar kembali, kas seharusnya/terhitung, selisih, serta koreksi Void pasca-tutup. Total PDF harus cocok dengan data sumber untuk filter sama.
- Jika data offline belum terkirim, beri tanda jelas `Belum tersinkron` pada ekspor lokal; jangan mencampurnya diam-diam dengan laporan server final.
- Laporan dan foto bukti pembayaran hanya tersedia bagi role yang berhak pada toko aktif; unduhan tidak boleh membuka data tenant lain.

## Gerbang uji silang

1. Produk lama tanpa opsi tetap valid; kelompok wajib/opsional dan tambahan harga menghasilkan total sama di APK, backend, dan struk.
2. Kasir tanpa sesi gagal checkout secara lokal dan di API; sesi toko A tidak dapat dipakai pada toko B.
3. Item manual yang dihapus sebelum checkout tidak menciptakan produk; setelah pembayaran, katalog baru dan laporan `Input manual` tetap konsisten. Uji retry checkout tidak membuat produk ganda.
4. Kasir mengajukan Void lewat konfirmasi Owner dan password Owner; request ulang, transaksi historis dengan Refund, pembayaran campuran, dan Void sesudah tutup tidak membuat uang tunai/stok berubah dua kali.
5. Cocokkan PDF, struk, riwayat sesi, ledger backend, transaksi campuran, dan Refund lama; laporan offline harus ditandai belum final.
6. Upgrade bertanda tangan produksi dari 0.3.12 dan 0.3.16 harus mempertahankan produk, sale item, UUID, serta outbox. Uji sinkronisasi lintas outlet pada HP dan tablet nyata sebelum backend baru dideploy.
