# Fitur: Sinkronisasi ke POSIR Cloud

**Status:** Implementasi tersedia di APK dan backend; perlu uji kompatibilitas rilis end-to-end · **Backend:** POSIR Cloud (Laravel, Sanctum bearer)

> 📄 **Kontrak API:** [`docs/api/carubra-pos-api-v1.md`](../api/carubra-pos-api-v1.md) —
> sumber kebenaran endpoint, payload per entity, aturan LWW/tombstone, RBAC, media.
> Backend pasangan tersedia di clone lokal `pos-web` (asal: [karuhun-developer/pos-web](https://github.com/karuhun-developer/pos-web)). URL Carubra wajib menunjuk backend Laravel tersebut sebelum sync dipakai.

## Tujuan
POSIR menyimpan transaksi di SQLite dan menyinkronkan data ke Cloud setelah
pengguna login, menyelesaikan onboarding bila diwajibkan, dan memilih outlet.
Registrasi akun baru memerlukan internet. Penggunaan offline setelahnya mengikuti
kebijakan perangkat dan sesi akses offline.

## Komponen
- `account` menyimpan token, identitas pengguna dan outlet aktif.
- `SyncEngine` mengirim perubahan dari `outbox` dan menarik data per entity lewat API.
- Sinkronisasi tertunda saat offline; perubahan lokal tetap dicatat untuk dicoba lagi.

## Flow (saat POSIR Cloud aktif)
1. **Recovery sebelum push:** scan setiap entity syncable untuk row `dirty=1`
   yang tidak memiliki envelope `outbox` dengan `entity` dan `entity_id` yang sama.
   Recovery membangun ulang envelope `pending` (`update` untuk row aktif, `delete`
   untuk tombstone), sehingga perubahan lokal lama tidak hilang hanya karena
   envelope-nya gagal tersimpan.
2. **Push:** baca `outbox` pending → kirim `ChangeEnvelope[]` dengan token Sanctum
   → server balas `acked`/`rejected` → tandai outbox `sent`; bila payload masih
   cocok dengan row lokal, set row `dirty=0`. Acknowledgement push tidak mengubah
   `sync_version`.
   Penolakan tetap berstatus `failed` beserta alasannya, sehingga UI sync dapat
   menampilkannya dan pengguna dapat menjalankan retry manual; retry
   mengembalikannya ke `pending` lalu menjalankan sync lagi.
3. **Pull:** per entity `pull(entity, sync_state.last_pulled_at)` → upsert
   last-write-wins by `updated_at`/`sync_version`, lewati row lokal `dirty` (defer konflik),
   majukan cursor.
4. **Trigger:** online kembali (`@capacitor/network`) + timer periodik.

Kategori cashflow bawaan adalah baseline **device-local**, bukan data bisnis yang
harus dibagikan: seed baru dibuat `dirty=0` tanpa envelope outbox. Migrasi v6
membersihkan hanya cohort legacy lengkap: tepat sembilan row total pada satu
`created_at`, seluruhnya eligible dan masing-masing cocok tepat sekali dengan
satu default. Satu row ekstra, diubah, remote, terhapus, versioned, atau outboxed
memblokir seluruh cohort; cohort parsial atau campuran tetap dirty dan tetap ikut
sync. Tidak ada provenance historis, jadi clone yang sepenuhnya tidak dapat
dibedakan dalam cohort sembilan-row yang sama juga tidak dapat dibedakan secara
data.

## Phase 6 — kontrak + backend
- **Dokumen kontrak API v1** difinalisasi (`docs/api/carubra-pos-api-v1.md`).
- **Backend POSIR** (Laravel) menyediakan auth Google/Sanctum, sync
  push/pull entity bisnis, tenancy multi-toko, RBAC, media storage, OpenAPI Scramble.

## Phase 6C (selesai) — adapter FE
- **HTTP client** `src/services/api/client.ts` (map ke `/sync/push` & `/sync/pull`
  kontrak v1) + `config.ts` (baca `VITE_API_BASE_URL`, `VITE_GOOGLE_CLIENT_ID`).
- **Store `account`** (token Sanctum, login email/password + register + **Google
  native** Android, toko aktif, ganti/tambah outlet) + **store `sync`** + `SyncEngine`.
  Token Android disimpan melalui Android Keystore-backed encryption; token SQLite
  lama dimigrasikan sekali lalu dihapus. Browser tetap memakai persistence yang ada.
  (push outbox → pull per-entity LWW/tombstone, auto saat online).
- **UI Sambungkan** (`/connect`, `ConnectPage.vue`): Masuk/Daftar, status sinkronisasi,
  pengelolaan koneksi. Onboarding dan pemilihan outlet punya halaman tersendiri.
- Mapping: `acked`/`rejected` di-key **outbox id**; `pull.cursor` →
  `sync_state.last_pulled_at`; header `Authorization: Bearer`, `X-Store-Id`,
  `X-Device-Id`. Ganti outlet harus memeriksa data lokal/outbox lama agar tidak
  terunggah ke outlet salah; data yang belum aman wajib melalui alur pemulihan.

## Kode
- `src/services/api/client.ts`, `config.ts`
- `src/services/sync/SyncEngine.ts`, `applyPull.ts`, `types.ts`
- `src/services/auth/google.ts`, `src/services/auth/types.ts`
- `src/stores/account.ts`, `src/stores/sync.ts`, `src/db/reset.ts`
- `src/pages/settings/ConnectPage.vue`
- `src/repositories/outbox.repo.ts`, `syncState.repo.ts`
