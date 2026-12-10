# Langganan Outlet Tambahan

**Status:** aturan dan implementasi backend/dashboard tersedia di source;
migrasi dan deployment ke environment belum dilakukan. Belum ada pembayaran
otomatis atau integrasi payment gateway.

## Aturan produk

1. Satu akun Owner memiliki kuota **1 outlet aktif gratis**.
2. Outlet tambahan memakai slot langganan. Harga yang berlaku saat ini adalah
   **Rp99.000 per slot untuk 12 bulan**. Harga tahunan disimpan dalam konfigurasi
   platform dan dapat diubah oleh Superadmin.
3. Paket bulanan, 3 bulan, dan 6 bulan belum dapat dijual atau diberikan sebagai
   paket berbayar sampai harga dan masa aktifnya disetujui.
4. Pembelian/checkout tidak tersedia. Superadmin memberikan slot secara manual
   berdasarkan keputusan platform; pembayaran, bila ada, diverifikasi di luar
   sistem.
5. Superadmin dapat memberi, mengubah masa/kuota, atau mencabut grant Owner.
   Setiap tindakan harus menyertakan alasan dan menulis audit yang tidak dapat
   diedit melalui aplikasi. Hapus permanen Owner merupakan pengecualian: grant
   dan audit yang terhubung ke Owner tersebut ikut dibersihkan sesuai kebijakan
   hapus permanen; referensi aktor yang dihapus dianonimkan pada audit lain.
6. Tanggal mulai dan tanggal akhir yang dipilih Superadmin berlaku inklusif.
   Grant masih aktif sampai akhir tanggal akhir; grant terjadwal, kedaluwarsa,
   atau dicabut tidak menambah kuota.
7. Ketika langganan habis/dicabut, sistem menolak **pembuatan outlet baru** jika
   jumlah outlet Owner sudah mencapai kuota. Outlet yang sudah ada tetap bisa
   digunakan; data, transaksi, dan aksesnya tidak dihapus atau dikunci.
8. Kuota diperiksa backend pada jalur web dan API. Pemeriksaan harus atomik
   terhadap permintaan outlet bersamaan. UI tidak boleh menjadi satu-satunya
   kontrol akses.

## Arti slot

Slot adalah kapasitas outlet tambahan milik Owner, bukan hak untuk satu device.
Contoh: Owner punya 1 outlet gratis dan grant 2 slot aktif. Owner dapat memiliki
hingga 3 outlet aktif. Jika grant kedaluwarsa saat 3 outlet sudah ada, ketiganya
tetap aktif dan dapat digunakan; Owner tidak bisa membuat outlet ke-4 sampai
memperoleh slot aktif lagi. Mengarsipkan outlet tidak menghapus riwayat outlet.

## Kendali Superadmin

Halaman administrasi perlu menyediakan:

- pencarian Owner dan ringkasan outlet aktif, kuota gratis, slot aktif, dan sisa
  kapasitas;
- konfigurasi harga tahunan;
- grant manual sejumlah slot, masa berlaku mulai/akhir, dan alasan;
- perubahan atau pencabutan grant dengan konfirmasi dan alasan;
- audit riwayat yang menampilkan pelaku, Owner, aksi, keadaan sebelum/sesudah,
  alasan, dan waktu.

Pencabutan grant mengubah kelayakan pembuatan outlet baru saja. Jangan menghapus
grant/audit karena pencabutan biasa dan jangan melakukan destructive action
terhadap outlet. Kebijakan hapus permanen Owner tetap membersihkan data grant/audit
yang terkait dengan akun tersebut.

## Endpoint web admin

Semua endpoint berikut berada dalam grup `auth` + `superadmin` dan menggunakan
session/CSRF web:

| Method | Path | Fungsi |
|---|---|---|
| `GET` | `/admin/langganan` | Halaman Owner, kuota, grant, konfigurasi harga tahunan, dan audit. |
| `PUT` | `/admin/langganan/harga` | Ubah `annual_price`; alasan wajib masuk audit. |
| `POST` | `/admin/pengguna/{user}/langganan` | Berikan grant manual (`slots`, `starts_at`, `ends_at`, `reason`). |
| `PATCH` | `/admin/langganan/{grant}` | Ubah jumlah slot/periode grant aktif dan alasan. |
| `POST` | `/admin/langganan/{grant}/cabut` | Cabut grant aktif dengan alasan. |

Harga yang diubah berlaku sebagai harga platform untuk paket baru/penawaran
berikutnya; sistem belum memproses penagihan dan tidak mengubah grant historis.

## Belum termasuk

- checkout dan payment gateway (Xendit atau provider lain);
- bukti pembayaran atau rekonsiliasi otomatis;
- invoice, pajak, pengingat jatuh tempo, grace period, dan pembaruan otomatis;
- paket bulanan, 3 bulan, dan 6 bulan;
- penguncian fitur/operasi outlet yang sudah dibuat setelah masa berakhir.

Daftar pekerjaan lanjutan: [`../TODO.md`](../TODO.md).
