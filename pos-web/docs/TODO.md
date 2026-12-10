# TODO — Langganan outlet

## Sebelum rilis

- Jalankan migration dan seluruh tes di lingkungan development/staging terlebih
  dahulu; jangan menerapkan migration produksi tanpa backup terverifikasi.
- Uji grant, edit, pencabutan, batas tanggal mulai/kedaluwarsa, dan audit trail
  dengan akun Superadmin serta Owner berbeda.
- Uji pembuatan outlet dari jalur web dan API: satu outlet pertama gratis,
  outlet tambahan ditolak tanpa slot aktif, lalu diizinkan sesuai jumlah slot.
- Uji bahwa kedaluwarsa/pencabutan tidak mengunci outlet yang sudah ada atau
  menghapus transaksi/data.
- Verifikasi role/middleware, CSRF, validasi jumlah slot dan tanggal, alasan wajib,
  serta tampilan riwayat audit di UI Superadmin.

## Tahap lanjutan — belum tersedia

- Tetapkan harga untuk paket bulanan, 3 bulan, dan 6 bulan sebelum menampilkannya
  sebagai pilihan langganan.
- Rancang checkout, bukti pembayaran, invoice, pengingat jatuh tempo, rekonsiliasi,
  dan pembaruan otomatis.
- Integrasikan payment gateway (rencana awal: Xendit untuk QRIS dinamis) setelah
  credential, callback/webhook, idempotensi, rekonsiliasi, dan prosedur refund
  disepakati.
- Tentukan kebijakan grace period atau notifikasi sebelum slot kedaluwarsa. Aturan
  sekarang tidak menonaktifkan outlet yang sudah dibuat.
- Tambahkan laporan subscription: grant aktif/kedaluwarsa/dicabut, pendapatan
  tercatat manual, serta ekspor audit untuk rekonsiliasi.
