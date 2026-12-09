# Fitur: Buka/Tutup Kasir

**Status:** ✅ Selesai (Phase 3) · **Route:** `/cashier`

## Tujuan
Kelola sesi kasir harian untuk rekonsiliasi uang tunai (modal awal vs isi laci
saat tutup).

## User Flow
1. **Buka Kasir** → input modal awal (`opening_cash`) + catatan opsional → sesi
   `status='open'`. Tolak bila masih ada sesi terbuka.
2. Selama sesi: transaksi POS yang selesai ter-link ke `session_id` aktif.
   Checkout mensyaratkan sesi aktif. POS menampilkan banner status sesi dan
   perkiraan laci.
3. **Tutup Kasir** → pratinjau menampilkan pemasukan per metode, transaksi,
   produk/variasi terjual, Void, refund historis, dan rekonsiliasi kas. Kasir input
   `counted_cash` (uang tunai fisik) → selisih tampil live.
4. Sesi disimpan `status='closed'` dengan `expected_cash`, `counted_cash`,
   `difference` (lebih/kurang/pas). Riwayat sesi tampil di halaman kasir.
5. Sesudah sesi tersimpan sebagai tertutup, kasir dapat mencetak struk laporan
   menggunakan printer thermal yang dipilih. Gagal cetak tidak membuka sesi lagi.

## Data & Aturan
- Tabel `cashier_sessions`: `opened_at`, `closed_at`, `opening_cash`,
  `expected_cash`, `counted_cash`, `difference`, `status`, `opened_by`, `note`.
- Hanya boleh **satu sesi open** dalam satu waktu (`CashierService.open` menolak
  bila `current()` masih ada).
- **Perhitungan expected cash** (`CashierSessionRepository.summary`):
  ```
  expected_cash = opening_cash
                + Σ(penerimaan tunai sale completed + Void)       -- kas masuk awal
                − Σ(tunai benar-benar kembali dari Void pra-tutup) -- kas keluar Void
                + Σ(cashflow debit source='manual')               -- kas masuk manual
                − Σ(cashflow credit source='manual')              -- kas keluar manual
                − Σ(refund historis WHERE method='cash')           -- data lama
  ```
  Cash sales diambil langsung dari `sales` (bukan cashflow) supaya QRIS/transfer
  tidak ikut, dan cashflow otomatis `source='sale'` tidak dobel-dihitung. Entri
  cashflow manual (Phase 4) diperlakukan sebagai pergerakan kas laci.
- `difference = counted_cash − expected_cash` (positif = lebih, negatif = kurang).
- Omzet dan produk terjual hanya menghitung transaksi `completed`; Void tampil
  terpisah sebagai audit dan tidak dihitung sebagai omzet.
- Audit sesi memakai `GET /api/v1/cashier-sessions/{sessionId}/report`. Jika API
  tidak tersedia atau ada antrean sync, APK menampilkan pratinjau sementara.
  Refund baru dinonaktifkan; riwayat lama tetap baca-saja.
- Void setelah sesi ditutup dicatat sebagai koreksi dan tidak mengubah snapshot
  `expected_cash` yang sudah tersimpan.
- Rekap mengikuti waktu sesi, bukan batas kalender. Open Bill yang belum dibayar
  tidak masuk hitungan. Pembayaran campuran belum dialokasikan per tender; nilai
  itu ditandai sementara untuk rekonsiliasi laci.
- Detail alur dan isi struk: [`cashier-close-report.md`](../cashier-close-report.md).

## Kode
- `src/repositories/cashierSession.repo.ts` (`current`, `listRecent`, `summary`)
- `src/services/cashier.service.ts` (`open`, `close`, `summary`)
- `src/stores/cashier.ts`, `src/pages/cashier/CashierPage.vue`
- Integrasi: `src/pages/pos/PosPage.vue` (link `session_id` + banner status)

## Verifikasi
Smoke test: buka kasir (modal 100000) → jual tunai 27000 → sale ter-link ke
`session_id` → tutup dengan hitung 130000 → `expected_cash=127000`,
`difference=+3000` (lebih). **Lulus.**
