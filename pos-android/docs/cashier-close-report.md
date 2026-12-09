# Laporan tutup sesi kasir

APK menampilkan pratinjau laporan sebelum sesi kasir ditutup. Setelah penutupan tersimpan, kasir dapat mencetak salinan laporan lewat printer yang dipilih di Setelan → Printer.

## Cakupan laporan

- Satu sesi, dari `opened_at` sampai penutupan. Bukan agregat satu hari kalender.
- Nama kasir pada struk diambil dari akun yang membuka sesi; sesi lama tanpa nama memakai akun aktif sebagai fallback.
- Omzet dan produk terjual hanya menghitung transaksi `completed`; Void ditampilkan terpisah sebagai catatan audit. Open Bill yang belum dibayar tidak masuk hitungan.
- Ringkasan pemasukan memuat transaksi selesai dan jumlahnya per metode pembayaran.
- Rincian produk memuat kuantitas, nilai penjualan, dan variasi yang tersimpan pada snapshot transaksi.
- Rekonsiliasi laci: modal awal + penerimaan tunai transaksi `completed` dan Void − uang tunai yang benar-benar dikembalikan untuk Void sebelum sesi ditutup + kas masuk manual − kas keluar manual − refund tunai historis.
- Audit Void dan refund historis dibaca dari `GET /api/v1/cashier-sessions/{sessionId}/report`. Void non-tunai/campuran tidak mengurangi uang laci; pengembalian melalui kanal asal dicatat terpisah.
- Sesi selesai bisa dicetak sebagai struk tutup kasir atau diekspor menjadi PDF laporan lengkap.

## Status sementara dan sinkronisasi

Audit server dianggap cocok jika ID sesi, transaksi lokal tersinkron, status Void, jumlah, dan rincian pengembalian sesuai. Saat offline, ada antrean sinkronisasi, atau API gagal, pratinjau lokal tetap tersedia dengan status sementara; data lokal tidak dihapus. Refund baru dinonaktifkan; riwayat refund lama tetap baca-saja.

Void setelah sesi ditutup tampil sebagai koreksi pascatutup dan tidak mengubah snapshot kas saat penutupan.

Pembayaran campuran belum memiliki alokasi nominal per metode. Jika data lama/masa depan memuat metode `mixed` atau `split`, APK meminta konfirmasi penutupan dan menandai rekonsiliasi kas sebagai sementara; total transaksi tetap tercantum.

Sesi ditutup sebelum proses cetak. Printer tidak tersedia atau gagal mencetak tidak membuka kembali sesi dan tidak membatalkan transaksi penutupan.
