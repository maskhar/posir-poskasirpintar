# POSIR - POS Kasir Pintar — Kontrak API v1

**Status:** Kontrak API v1 aktif; aturan Kasir disempurnakan di
[cashier-stock-sync.md](features/cashier-stock-sync.md). **Base URL:**
`https://app.carubra.com/api/v1` pada deployment saat ini. **Format:** JSON.

Dokumen ini menjelaskan kontrak yang dijalankan backend Laravel. Salinan di Android
dan `src/services/sync/types.ts`/`src/db/types.ts` perlu diselaraskan sebelum rilis APK.
Penambahan aturan akses/stok Kasir tidak mengubah bentuk envelope v1. Perubahan
breaking pada bentuk transport membutuhkan versi API baru.

> Referensi hidup (di-generate dari kode BE) tersedia di `GET /docs/api` (Scramble UI)
> dan `GET /docs/api.json` (OpenAPI 3). Dokumen ini = kontrak naratif + aturan bisnis;
> Scramble = schema dari implementasi. Keduanya harus konsisten.

---

## 1. Konvensi umum

| Aturan | Nilai |
|---|---|
| Uang | **INTEGER minor units** (rupiah bulat, tanpa desimal). Tidak pernah float. |
| Timestamp | **epoch milliseconds** (`number`, mis. `1722762000000`). Bukan ISO string. |
| ID entity sync | **UUID v4** string, **di-generate client**. PK server = UUID yang sama. ID toko (`stores.id`) dan pengguna (`users.id`) adalah integer server-side. |
| Soft delete biasa | `deleted_at` = epoch ms saat dihapus, `null` kalau hidup; sync biasa memakai tombstone. Hard Reset/Hapus Permanen administratif adalah pengecualian dan menolak sync dari ID toko lama. |
| Boolean | dikirim sebagai **0/1 integer** (mirror SQLite FE), bukan `true/false`. |
| Charset | UTF-8. |

### Header wajib

```
Authorization: Bearer <token>       # kecuali /auth/google, /auth/login, /auth/register, /health
Accept: application/json
Content-Type: application/json       # untuk request ber-body
X-Device-Id: <settings.device_id>   # wajib untuk push Kasir; pertahankan ID per perangkat
X-Store-Id: <stores.id>             # opsional; default user.current_store_id; integer
```

### Model error

Semua error pakai bentuk standar Laravel:

```json
{ "message": "Pesan ringkas", "errors": { "field": ["detail validasi"] } }
```

| HTTP | Makna | Aksi FE |
|---|---|---|
| `401` | Token invalid/kadaluarsa | `AuthProvider.onUnauthorized()` → hapus token, minta login ulang |
| `403` | Terautentikasi tapi tak punya permission (RBAC) | Tampilkan pesan, jangan retry |
| `404` | Resource/route tak ada | — |
| `413` | Payload melebihi limit (mis. media > batas) | Turunkan ukuran / skip |
| `422` | Validasi gagal | Perbaiki payload |
| `429` | Rate limit | Backoff |
| `5xx` | Error server | Retry dengan backoff |

---

## 2. Autentikasi

Token = **Laravel Sanctum personal access token** (bearer, opaque string). FE simpan
via `AuthProvider`; dikirim di header `Authorization: Bearer`.

### `POST /auth/google` — Login via Google ID token

APK mendapat **ID token** dari Google Sign-In lalu mengirimnya ke API; server
**memverifikasi** token dan status verifikasi email Google. Browser memakai OAuth
redirect + sesi cookie pada `/auth/google/redirect`, bukan bearer API ini.

**Request**
```json
{ "id_token": "<google_id_token_jwt>" }
```

**200 OK**
```json
{
  "token": "1|abcdef...",
  "user": {
    "id": 12,
    "name": "Budi Kasir",
    "email": "budi@toko.com",
    "avatar_url": "https://lh3.googleusercontent.com/...",
    "current_store_id": 7
  },
  "stores": [
    { "id": 7, "name": "Toko Carubra", "role": "owner" }
  ],
  "onboarding": { "status": "completed", "draft": {} }
}
```

**422** — `id_token` kosong/invalid, email Google belum terverifikasi, atau email
sudah tertaut dengan Google subject lain.

Perilaku server: verifikasi `id_token` → cari user by `google_id` (fallback email
terverifikasi). Jika tidak ada user dan `PUBLIC_REGISTRATION_ENABLED=false`, balas 404
tanpa membuat akun. Jika pendaftaran publik aktif, user baru berstatus `pending`
tanpa toko, lalu Sanctum token diterbitkan. User lama tetap berstatus `completed`.

### `POST /auth/login` — Email/password

Dipakai Owner dan Kasir yang dibuat melalui dashboard, termasuk di APK Android.

**Request** `{ "email": "budi@toko.com", "password": "secret" }`
**200 OK** — bentuk sama dengan `/auth/google`. **422** — kredensial salah.
Jika Superadmin menetapkan password sementara, respons menandai
`user.must_change_password=true`. Token tersebut tidak dapat mengakses endpoint
lain sampai pemilik menggantinya. Kirim `POST /auth/password` dengan
`current_password`, `password`, dan `password_confirmation`; respons `200`
mengembalikan token baru dan `must_change_password=false`. Token sementara
dicabut saat penggantian berhasil. Password sementara harus disampaikan di luar
aplikasi melalui saluran privat.

### `POST /auth/password` — Ganti password sementara (token diperlukan)

**Request** `{ "current_password": "password-sementara", "password": "password-baru-aman", "password_confirmation": "password-baru-aman" }`
**200 OK** `{ token, user, stores }` dengan token baru. Password minimal 12
karakter dan konfirmasi harus cocok. **403** dengan `code=password_change_required`
berlaku untuk semua endpoint lain saat penggantian wajib. **422** bila password
sementara tidak cocok atau validasi gagal. Endpoint ini mengembalikan token baru;
klien wajib mengganti token tersimpan dan membuang token sementara.

### `POST /auth/register` — Daftar akun (email/password; `PUBLIC_REGISTRATION_ENABLED=true`)

Buat user baru berstatus onboarding `pending` dan terbitkan token. Toko pertama
dan role `owner` baru dibuat saat onboarding selesai. Akun staf/Owner lama tidak
perlu onboarding ulang.

**Request** `{ "name": "Sari Warung", "email": "sari@warung.com", "password": "rahasia123" }`
**201 Created** — `{ token, user: { ..., onboarding_status: "pending" }, stores: [], onboarding: { status: "pending", draft: {} } }`.
**422** — email sudah dipakai / field wajib kosong / password < 6 karakter. **404** bila `PUBLIC_REGISTRATION_ENABLED=false`.

### `GET /auth/me` — Profil + daftar toko

**200 OK** `{ "user": { ..., "onboarding_status": "pending" | "completed" }, "stores": [ ... ], "onboarding": { "status", "draft" } }`.

### Onboarding Owner pertama

Endpoint berikut memerlukan Bearer token. Draft disimpan di backend supaya
login ulang di APK atau web bisa melanjutkan. Akun `pending` hanya boleh
memakai endpoint auth dan onboarding; endpoint bisnis/sync mengembalikan
`403 { "code": "onboarding_required", "message": "..." }`.

- `GET /onboarding`: `200 { "status": "pending" | "completed", "draft": { ... } }`.
- `PUT /onboarding`: kirim sebagian field berikut; respons `200` mengembalikan
  `{ "status": "pending", "draft": { ... } }` termasuk data sebelumnya.
- `POST /onboarding/complete`: tanpa body. Validasi field wajib; buat profil usaha,
  toko pertama, membership/role Owner dalam satu transaksi. `200` mengembalikan
  `{ "user", "stores", "onboarding" }` tanpa token baru. Boleh diulang tanpa
  menggandakan toko. Bila data wajib belum lengkap, `422` dengan errors per field.

| Field draft | Wajib saat complete | Batas |
|---|---|---|
| `owner_name` | Ya | 255 karakter |
| `owner_phone` | Tidak | 24 karakter |
| `business_name` | Ya | 255 karakter |
| `business_type` | Ya | 80 karakter, contoh `cafe`, `retail`, `umkm`, `other` |
| `store_name` | Ya | 255 karakter |
| `store_address` | Ya | 500 karakter |
| `store_phone` | Tidak | 24 karakter |

`business_name` dan `business_type` disimpan terpisah dalam profil usaha Owner;
`store_address` dan `store_phone` melekat ke toko pertama. Klien harus menunggu
respons `completed` beserta ID toko sebelum mengaktifkan POS dan sync.

### `POST /auth/logout` — Cabut token aktif

**204 No Content**. Menghapus personal access token yang dipakai request ini.

### `GET /stores` — Daftar toko user

**200 OK** `{ "stores": [ { "id", "name", "role" } ] }`

Toko aktif ditentukan oleh header `X-Store-Id: <store-id-integer>` (opsional; default =
`user.current_store_id`). Semua endpoint sync ter-scope ke toko aktif ini.

### `POST /stores` — Buat outlet baru

Memerlukan Bearer token akun aktif dengan onboarding `completed`. Owner toko
aktif dapat membuat outlet baru; ia menjadi `owner` outlet baru tetapi toko
aktifnya tidak berubah (klien yang memutuskan berpindah).

Akun lama **tanpa keanggotaan toko aktif** dapat memakai endpoint yang sama
untuk membuat toko kosong baru **secara eksplisit**, hanya jika
`PUBLIC_REGISTRATION_ENABLED=true`, akun tidak wajib mengganti password, dan
bukan Superadmin. Ini termasuk bekas Kasir tanpa akses toko aktif; tidak
memulihkan hak di toko lama/arsip. Pada alur pemulihan ini server mengatur
`user.current_store_id` ke ID toko baru. `GET /auth/me` setelah respons `201`
memperbarui konteks di APK. Login sendiri tidak membuat toko. Jika pendaftaran
publik ditutup atau akun masih menjadi Kasir pada toko aktif, respons `403`.

**Request** `{ "name": "Cabang Bandung", "address": "Alamat opsional", "phone": "08123456789" }`
**201 Created** `{ "store": { "id", "name", "address", "phone", "role": "owner" }, "stores": [ ... ] }`
(`stores` = daftar terbaru). Alamat dan telepon tersimpan pada outlet baru,
termasuk outlet Owner aktif; toko aktif sebelumnya tidak berubah. **422** —
nama kosong, alamat melebihi 500 karakter, atau telepon melebihi 24 karakter.
**403** — akun tidak memenuhi syarat.

Web: akun tanpa toko aktif membuka `/toko/tidak-aktif`. Saat memenuhi syarat,
form mengirim `POST /toko/tidak-aktif/buat` dengan `name` wajib dan `address`
opsional; setelah sukses masuk dashboard toko baru. Bila pendaftaran publik
dimatikan, form pembuatan toko mandiri tidak tersedia.

### `PATCH /stores/{id}` — Ubah informasi outlet

Hanya **owner** outlet tersebut yang boleh.

**Request** `{ "name": "Cabang Bandung Kota", "address": "Jalan Mawar 10", "phone": "08123456789" }`
**200 OK** `{ "store": { "id", "name", "address", "phone", "role" } }`
Hanya `name` wajib. Bila `address` atau `phone` tidak dikirim (klien lama),
nilai lama tetap; kirim `null` untuk menghapus. **403** — bukan anggota / bukan
owner outlet. **422** — nama kosong, alamat melebihi 500 karakter, atau telepon
melebihi 24 karakter.

---

## 3. Sinkronisasi

### Model data transport

**ChangeEnvelope** (satu baris outbox FE):
```ts
{ id, entity, entityId, sourceStoreId, op, payload, createdAt }
```
- `id` — **UUID baris outbox** (BUKAN id entity). Dipakai server buat ack/reject.
- `entity` — nama tabel (lihat allowlist §3.3).
- `entityId` — id entity (UUID).
- `op` — `"insert" | "update" | "delete"`.
- `payload` — **objek JSON** (bukan string):
  - `insert`/`update` → **full row** (semua kolom entity + kolom sync).
  - `delete` → `{ "id": "<uuid>", "deleted_at": <epoch ms> }` saja.
- `createdAt` — epoch ms saat outbox ditulis.
- `sourceStoreId` — outlet integer tempat outbox dibuat. Wajib di setiap envelope.
  Server menolak batch dengan HTTP 409 jika ada nilai yang tidak sama dengan
  outlet aktif (`X-Store-Id`), dan menolak envelope tanpa field sebelum perubahan
  diterapkan. APK lama harus diperbarui sebelum dapat mengirim antrean. Jangan isi
  dari outlet aktif saat push: gunakan provenance yang disimpan sejak transaksi
  dibuat.
- `sourceStoreId` adalah metadata konsistensi dari client, bukan bukti autentikasi
  atau otorisasi. Akses tetap ditentukan token, keanggotaan outlet, permission,
  dan `X-Store-Id` server.

Antrean tanpa `sourceStoreId` mendapat HTTP 426 dengan
`code: sync_client_upgrade_required`; server tidak menerima maupun meng-ack baris
tersebut. APK **0.3.38+** wajib sebelum endpoint diberlakukan. Rollout: rilis dan
sebarkan APK 0.3.38+ terlebih dahulu, lalu deploy backend yang mewajibkan field.
Jika APK lama tetap digunakan setelah backend deploy, ia menerima instruksi update;
antrean lokal tidak dihapus dan dapat dikirim setelah upgrade.

### `POST /sync/push` — Kirim perubahan lokal ke server

Envelope Kasir yang sudah diterima idempoten: kirim ulang ID dengan payload sama
aman; ID sama dengan isi berbeda ditolak. Backend mengurutkan perubahan Kasir untuk
memproses sesi, penjualan, item final, dan buku kas sebelum petunjuk stok lama.

**Request**
```json
{
  "changes": [
    {
      "id": "outbox-uuid-1",
      "entity": "products",
      "entityId": "prod-uuid",
      "op": "insert",
      "payload": {
        "id": "prod-uuid", "category_id": null, "name": "Kopi Susu",
        "sku": null, "barcode": null, "barcode_type": "EAN13", "price": 18000, "cost": 9000,
        "track_stock": 0, "stock": 0, "image_path": "media://m-uuid",
        "active": 1, "created_at": 1722762000000, "updated_at": 1722762000000,
        "deleted_at": null, "dirty": 1, "sync_version": 0, "remote_id": null
      },
      "createdAt": 1722762000000,
      "sourceStoreId": 14
    }
  ]
}
```

**200 OK** — `PushResult`, key = **outbox id** (`envelope.id`):
```json
{
  "acked": ["outbox-uuid-1"],
  "rejected": [{ "id": "outbox-uuid-9", "reason": "stale" }]
}
```

FE menandai baris `acked` → `status='sent'`. `rejected` perlu dicatat untuk pemulihan
sesuai penyebabnya; **jangan hapus penjualan lokal** jika item/buku kas belum diterima.

**Reason enum (`rejected[].reason`)**

| reason | Arti |
|---|---|
| `unknown_entity` | `entity` di luar allowlist §3.3 |
| `forbidden_entity` | entity dikenal tapi tak boleh disync (mis. `settings`) |
| `invalid_payload` | payload tak lengkap / tipe salah / `id` hilang |
| `stale` | `payload.updated_at` ≤ versi tersimpan (LWW kalah) — **bukan error**, sekadar dilewati |
| `forbidden` | user tak punya permission `sync.push` untuk toko ini |

Per-envelope diproses dalam transaksi terpisah — satu envelope gagal tidak
membatalkan yang lain. Untuk Kasir, penerimaan buku kas dan pengurangan stok
berlangsung dalam transaksi yang sama; lihat [alur dan kasus gagal](features/cashier-stock-sync.md).

### `GET /sync/pull?entity=<name>&since=<epoch ms>` — Tarik perubahan server

**Query**: `entity` (wajib, allowlist), `since` (epoch ms, default `0`).

**200 OK** — `PullResult`:
```json
{
  "entity": "products",
  "changes": [ { "id": "prod-uuid", "name": "Kopi Susu", "price": 18000, "updated_at": 1722770000000, "deleted_at": null, "...": "..." } ],
  "cursor": 1722770000000
}
```

Aturan:
- Kembalikan semua row toko aktif dengan `updated_at > since`, **termasuk tombstone**
  (`deleted_at` terisi), diurutkan `updated_at ASC`.
- `cursor` = `updated_at` terbesar di batch (dipakai FE jadi `since` berikutnya).
  Kalau `changes` kosong, `cursor` = `since`.
- Row `media` di pull mengembalikan `remote_url` (bukan `data` base64) — lihat §4.
- Untuk Kasir, pull `cashflow_entries` hanya berisi entri `source=sale` dan
  `cashflow_categories` hanya kategori sistem; entri kas manual tidak diberikan.

### 3.3 Allowlist entity (8, ter-scope toko)

`categories`, `products`, `media`, `cashier_sessions`, `sales`, `sale_items`,
`cashflow_categories`, `cashflow_entries`.

Kasir boleh push transaksi, item, sesi, serta **entri buku kas penjualan otomatis**
yang cocok dengan penjualan selesai milik akun/perangkatnya. Kasir tidak boleh
menulis katalog, media, kategori, atau arus kas manual. Stok lokal dikurangi di
SQLite APK tanpa outbox `products`; server menghitung stok dari item penjualan yang
diterima. `created_by_user_id` diisi backend berdasarkan token, bukan payload.

Aturan tambahan perangkat yang **belum diterapkan APK/backend saat offline**:
blokir checkout offline bila stok lokal produk `<= 2`, tanpa menghabiskan dua
unit itu; bila telah online, tarik stok server lalu validasi ulang agar sisa
dua unit dapat terjual jika masih tersedia. Blokir checkout setelah 60 menit
tanpa sinkronisasi online berhasil, tanpa menghapus outbox yang sudah ada.
Backend tidak dapat mengendalikan checkout perangkat yang sedang terputus;
lihat [aturan stok Kasir](features/cashier-stock-sync.md).

**`settings` TIDAK disync** — device-local (pin_hash, theme, qris_payload,
qris_dynamic, device_id, splash_*, store_logo). Push `entity="settings"` → `rejected:
forbidden_entity`.

### 3.3a Unggah bukti pembayaran (multipart; setelah transaksi tersinkron)

`POST /api/v1/sales/{saleId}/payment-evidence` menerima foto untuk penjualan
selesai milik Kasir/perangkat dan toko aktif. Wajib `Authorization: Bearer <token>`,
`X-Device-Id`, dan `Content-Type: multipart/form-data`. Sertakan `X-Store-Id`
untuk memilih toko; bila tidak dikirim, server memakai `current_store_id` akun.

| Field | Ketentuan |
|---|---|
| `photo` | wajib; JPEG, PNG, atau WebP; maksimal 4 MiB |
| `payment_method` | wajib; `qris`, `transfer`, atau `edc`; harus menjadi bagian tender transaksi |
| `amount` | wajib integer > 0; sama dengan nominal bruto alokasi metode (atau `sales.total` untuk transaksi lama satu metode) |
| `merchant_reference` | opsional; maksimal 191 karakter |
| `idempotency_key` | wajib UUID; satu per bukti, dipakai ulang saat retry identik |

Server menerima foto hanya jika penjualan `completed`, belum dihapus, dibuat
oleh Kasir terautentikasi dari perangkat yang sama, dan entri buku kas penjualan
dengan nominal tersebut telah diterima. Upload pertama: HTTP `201` dengan
`{ id, sale_id, status, payment_method, amount, merchant_reference, created_at }`
dan status awal `pending`. Pengulangan kunci dengan gambar (hash), metadata,
penjualan, dan perangkat **identik**: HTTP `200` dengan bukti sama. Kunci sama
untuk isi berbeda: HTTP `409`. File disimpan pada disk lokal privat, bukan
sebagai URL publik yang dapat dibaca APK.

Untuk transaksi campuran, unggah satu foto per tender non-tunai yang diverifikasi;
`payment_method=mixed` tidak diterima. Foto bukan bukti settlement maupun konfirmasi otomatis dari bank.
Penolakan unggah tidak menghapus foto lokal; APK menyimpannya sampai berhasil
diunggah setelah sale dan buku kas di-ACK.

Owner toko aktif dapat melihat bukti melalui halaman sesi web
`GET /bukti-pembayaran` (filter `pending`, `verified`, `rejected`, atau `all`). Foto
privat di `GET /bukti-pembayaran/{evidenceId}/foto` hanya tersedia bagi Owner.
`POST /bukti-pembayaran/{evidenceId}/periksa` menerima `decision=verified|rejected`,
`verification_note` (5–2000 karakter), dan `confirm` yang disetujui. Peralihan
`pending` ke status final hanya sekali; backend menyimpan ID pemeriksa, waktu,
dan catatan. `verified` berarti Owner sudah memeriksa aplikasi merchant;
penyelesaian dana dari bank tetap di luar verifikasi otomatis sistem.

### 3.4 Aturan sinkronisasi (server)

1. **Tenancy**: `store_id` diisi **server-side** dari toko aktif (dari token/header),
   **tidak pernah dari payload client**. Semua query di-scope global oleh `store_id`.
2. **Upsert by `id`** (UUID client) dalam scope toko.
3. **Last-Write-Wins by `payload.updated_at`**: apply hanya jika `payload.updated_at >
   stored.updated_at`; kalau ≤ → `rejected: stale` (row server dibiarkan).
4. **Delete** = set `deleted_at` (+ bump `updated_at`), row tetap ada (tombstone) →
   ikut terkirim di pull agar device lain ikut menghapus.
5. `sync_version` di-*increment* server tiap apply (audit/observability, **bukan**
   gerbang konflik — konflik diputus LWW `updated_at`).
6. **FK longgar**: server tidak menolak insert karena parent belum ada (urutan sync
   antar-entity tak dijamin). Relasi disimpan by-id; integritas ditegakkan FE.

### 3.5 Open Bill: lifecycle & kompatibilitas

`sales.status` kini juga menerima `open`. Open Bill dipertukarkan melalui envelope
`sales` dan `sale_items` yang sama: tidak ada endpoint, versi API, atau bentuk
`ChangeEnvelope` baru. Penambahan field bersifat **additive**; transaksi lama
`completed`/`void` tetap valid.

- `open → completed`: hanya perangkat dengan `origin_device_id` yang boleh
  menyelesaikan transaksi. Saat itu klien memvalidasi ulang stok terbaru dan baru boleh
  membuat dampak penjualan.
- `open → tombstone`: perangkat asal membuang Open Bill dengan operasi `delete`;
  `deleted_at` dipull agar perangkat lain membuang salinannya.
- `completed → void`: tetap memakai alur void yang ada.

Selama `open`, tidak ada reservasi atau perubahan stok, sesi kasir, akuntansi, laporan,
atau arus kas. `sale_items` tetap membawa snapshot nama/harga untuk riwayat, tetapi
snapshot tidak menggantikan validasi segar saat completion.

---

### Absensi — `GET /attendance/current`, `POST /attendance/check-in`, `POST /attendance/check-out`

Endpoint memakai Bearer token, user aktif, onboarding selesai, outlet aktif, dan
permission `attendance.self`. Role yang boleh memakai endpoint: **Kasir** dan
**Karyawan**. Owner hanya mengelola lokasi dan membaca laporan di web; Owner tidak
melakukan absensi lewat endpoint ini. Endpoint ini online-only: server wajib
menerima permintaan dan menyimpan selfie sebelum aplikasi menandai absensi selesai.
Jika offline/gagal, klien boleh menyimpan antrean lokal dan retry idempoten; jangan
menampilkan status absensi tersimpan di server sebelum respons sukses.

`GET /attendance/current` mengembalikan sesi terbuka, atau absensi terakhir hari ini
bila sudah check-out:

```json
{ "attendance": null }
```

Check-in dan check-out menerima `multipart/form-data`:

| Field | Tipe | Aturan |
|---|---|---|
| `idempotency_key` | UUID | Kunci unik per event; retry payload persis aman. Kunci sama dengan payload berbeda mendapat `409`. |
| `latitude` / `longitude` | number | Koordinat WGS84, rentang -90..90 / -180..180. |
| `accuracy_m` | number | Akurasi perangkat; di atas 50 m diberi status `low_accuracy`. |
| `device_recorded_at` | integer|null | Epoch ms lokal opsional untuk diagnostik; bukan waktu resmi. |
| `selfie` | image | JPG/PNG/WebP, wajib, maksimal 5 MB. Kamera depan diminta oleh aplikasi; server memvalidasi file gambar, bukan arah kamera. |

Server menetapkan waktu check-in/check-out dalam epoch milliseconds; jam perangkat
tidak menentukan waktu resmi. Satu shift per user/outlet/hari. Sesi terbuka yang
belum check-out dan check-in kedua di hari yang sama ditolak dengan `409`. Check-in
sukses memberi `201`; retry persis mengembalikan `200`; check-out memberi `200`.

Status geofence per event: `verified` berarti akurasi ≤50 m dan jarak ≤ radius
outlet; `outside_geofence` berarti di luar radius; `low_accuracy` berarti akurasi
lebih buruk dari 50 m; `location_unverified` berarti Owner belum mengatur koordinat
outlet. Status selain `verified` tetap dicatat sebagai bukti, tetapi tidak boleh
ditampilkan sebagai absensi terverifikasi. GPS bukan perlindungan anti-spoof.

Selfie disimpan privat di storage backend dengan scope outlet dan ID absensi. API
tidak mengembalikan path ataupun hash selfie. Owner melihat foto melalui laporan web
yang memeriksa keanggotaan outlet dan `attendance.manage`; file dikirim privat,
`no-store`, tanpa URL publik. Hard reset, reset laporan, hapus outlet, dan hapus user
permanen harus membersihkan record/foto yang berada dalam scope tindakan.

### Profil outlet — koordinat absensi

`GET /stores/{store}/profile` mengembalikan tambahan field berikut agar klien dapat
menjelaskan status verifikasi lokasi:

```json
{
  "attendance_latitude": -6.2,
  "attendance_longitude": 106.8,
  "attendance_radius_m": 100
}
```

Koordinat dan radius dikelola Owner melalui pengaturan outlet web. Nilai koordinat
`null` berarti lokasi absensi belum diatur dan absensi tidak dapat dianggap
terverifikasi. Radius bawaan 100 meter.

---

## 4. Media

`media` disync seperti entity lain tapi byte gambar diperlakukan khusus:

- **Push** (`insert`/`update`): payload boleh menyertakan `data` (base64 tanpa prefix
  `data:`). Server menyimpan byte ke storage (disk/objek), mengisi `remote_url`, dan
  **boleh mengosongkan `data`** di DB. `hash` dipakai dedup.
- **Pull**: kembalikan row `media` dengan `remote_url` terisi dan `data` = `null`.
  FE memuat gambar dari `remote_url` bila ada, jika tidak dari `data`.
- **Limit**: payload media melebihi batas server → `413` (push) atau `rejected:
  invalid_payload`.

---

## 5. Skema payload per entity

Semua entity punya **kolom sync** (dari `SyncEntity`): `id`, `created_at`,
`updated_at`, `deleted_at`, `dirty`, `sync_version`, `remote_id`. `dirty`/`remote_id`
bersifat lokal-FE; server menerimanya tapi mengabaikan untuk logika (kecuali echo).

### categories
| field | tipe | ket |
|---|---|---|
| name | string | |
| sort_order | int | |
| color | string\|null | hex opsional |

### products
| field | tipe | ket |
|---|---|---|
| category_id | uuid\|null | |
| name | string | |
| sku | string\|null | |
| barcode | string\|null | |
| barcode_type | string | simbologi JsBarcode (`EAN13`, `CODE128`, …). Default DB `EAN13` bila klien lama tak mengirimnya |
| price | int | minor units |
| cost | int | minor units |
| track_stock | 0\|1 | |
| stock | int | |
| image_path | string\|null | ref `media://<id>` |
| active | 0\|1 | |

### media
| field | tipe | ket |
|---|---|---|
| mime | string | mis. `image/jpeg` |
| width / height | int\|null | |
| bytes | int\|null | ukuran biner perkiraan |
| hash | string\|null | SHA-256 hex base64 (dedup) |
| data | string\|null | base64 (push in; null saat remote_url terisi) |
| remote_url | string\|null | URL objek (diisi server) |

### cashier_sessions
| field | tipe | ket |
|---|---|---|
| opened_at | epoch ms | |
| closed_at | epoch ms\|null | |
| opening_cash / expected_cash | int | |
| counted_cash / difference | int\|null | |
| status | `open`\|`closed` | |
| opened_by | string\|null | New clients require Owner to provide the cashier on duty before creating a local session. Server accepts null for legacy queued sessions; any provided value must be non-empty and at most 160 chars. For non-Owner roles, server overwrites client value with authenticated account name. This is an immutable session snapshot. |
| note | string\|null | |

At `cashier_sessions` insert, `opening_cash` is required and must be a non-negative integer. The client confirms `0` in the UI before creating the local session; no extra sync field is required. New clients require Owner to send a non-empty `opened_by` (cashier name), but server accepts null for legacy queued sessions to avoid stranding old outboxes; any supplied Owner value must be non-empty. Non-Owner roles cannot set attribution because server sets it from authenticated account name. Existing APK clients remain compatible with zero opening amounts and queued Owner sessions with null names.

### sales
| field | tipe | ket |
|---|---|---|
| session_id | uuid\|null | |
| number | string | nomor struk device-prefixed; unik per toko |
| subtotal / discount / tax / total / paid / change_due | int | minor units |
| payment_method | string | `cash`\|`qris`\|`transfer`\|… |
| payment_allocations | list\|null | tender bruto `{method, amount}`; wajib cocok dengan `paid` bila dikirim; `null` untuk data legacy |
| status | `open`\|`completed`\|`void` | lihat §3.5 |
| open_bill_label | string\|null | label kasir Open Bill |
| opened_at | epoch ms\|null | wajib untuk Open Bill; waktu keranjang ditahan |
| origin_device_id | uuid\|null | perangkat asal yang boleh menyelesaikan/membuang Open Bill |
| sold_at | epoch ms\|null | `null` selama Open Bill; waktu selesai untuk transaksi completed/void |

`payment_method=qris` untuk QRIS statis hanya mencatat metode pembayaran,
**bukan** bukti dana sudah diterima. Foto/rujukan merchant diunggah terpisah
lewat §3.3a; jangan taruh foto/base64 atau informasi sensitif grup dalam
payload `sales`. Catatan pemeriksaan Owner tidak mengubah nilai transaksi.

### sale_items
| field | tipe | ket |
|---|---|---|
| sale_id | uuid | |
| product_id | uuid\|null | null bila produk sudah dihapus |
| name_snapshot | string | nama saat transaksi (histori aman) |
| price_snapshot | int | harga saat transaksi |
| qty | int | |
| discount / line_total | int | |

### cashflow_categories
| field | tipe | ket |
|---|---|---|
| name | string | |
| type | `income`\|`expense` | |
| is_system | 0\|1 | kategori sistem (Penjualan) tak bisa dihapus |
| sort_order | int | |

### cashflow_entries
| field | tipe | ket |
|---|---|---|
| category_id | uuid\|null | |
| session_id | uuid\|null | link sesi kasir aktif |
| direction | `debit`\|`credit` | debit=masuk, credit=keluar |
| amount | int | minor units |
| source | `manual`\|`sale` | |
| source_ref | string\|null | `sales.id` bila dari checkout |
| note | string\|null | |
| occurred_at | epoch ms | |

---

### Riwayat Refund lama — read-only

Baris `sale_refunds` yang sudah ada tetap tersedia di laporan dan halaman detail
transaksi sebagai riwayat. Pembuatan Refund baru sudah dinonaktifkan:
`POST /api/v1/sales/{saleId}/refunds` dan POST web lama mengembalikan HTTP 410
dengan arahan memakai Void yang memiliki audit persetujuan. Data historis tidak
dihapus atau dimigrasikan.

### Laporan refund per sesi — GET /api/v1/cashier-sessions/{sessionId}/refunds

Endpoint membutuhkan Bearer token, toko aktif, dan `cashier.session`. Owner
dapat membaca semua sesi toko aktif; Kasir hanya sesi yang dibuat oleh akun
sendiri. Sesi tenant lain menghasilkan 404. Data refund difilter melalui
`cashflow_entries.session_id`, yaitu sesi saat refund dicatat—bukan sesi asal
penjualan. Refund dengan `session_id=null` tidak dapat secara jujur dialokasikan
ke slip tutup shift dan tidak disertakan.

Respons 200:

    {
      "session_id": "<uuid>",
      "refunds": [{
        "id": "<uuid>", "sale_id": "<uuid>", "amount": 5000,
        "method": "cash", "refunded_at": "2026-12-05T10:00:00+07:00"
      }],
      "total_amount": 5000,
      "cash_amount": 5000
    }

Daftar kosong dan total nol berarti belum ada refund yang tercatat untuk sesi
tersebut. Refund non-tunai tetap bisa dicatat pada sesi yang sama, tetapi hanya
refund tunai yang mengurangi kas diharapkan.

### Void transaksi — POST /api/v1/sales/{saleId}/voids

Void membatalkan pendapatan dan menyimpan audit; Void sendiri bukan bukti bahwa
dana telah dikembalikan. `cash_returned_amount` opsional, default `0`, hanya
menerima pengembalian tunai yang benar-benar sudah diserahkan dan dibatasi oleh
nominal tunai bersih yang dibayar (tender tunai bruto dikurangi kembalian). Nilai
nonzero ditolak bila transaksi tidak memiliki tender tunai. Pengembalian non-tunai harus
dicatat terpisah pada metode pembayaran asal.

    {
      "reason": "Pesanan salah dibuat",
      "approval_method": "owner_password",
      "owner_password": "••••••••",
      "cash_returned_amount": 5000
    }

Cashflow `credit` hanya dibuat sejumlah `cash_returned_amount`; nilai nol tidak
membuat payout ledger. Close-session menghitung transaksi cash yang sudah
di-Void sebagai penerimaan drawer, lalu mengurangi hanya nominal yang benar-benar
dikembalikan sebelum `closed_at`. Pengembalian tunai setelah sesi ditutup muncul
sebagai koreksi pasca-tutup dan tidak mengubah snapshot sesi.

Kasir meminta persetujuan melalui `POST /api/v1/sales/{saleId}/void-approval-requests`
dengan `reason`, `idempotency_key`, dan opsional `cash_returned_amount`. Owner
dapat mengubah nominal saat memanggil `POST /api/v1/sales/void-approval-requests/{requestId}/approve`;
tanpa override, nominal permintaan dipakai. Audit `sale_voids` menyimpan nominal
final pada `cash_returned_amount`.

### Pembayaran campuran — `sales.payment_allocations`

Field opsional nullable menyimpan alokasi tender bruto, misalnya:

    "payment_method": "mixed",
    "paid": 20000,
    "change_due": 2000,
    "payment_allocations": [
      {"method": "cash", "amount": 7000},
      {"method": "qris", "amount": 13000}
    ]

`amount` adalah uang yang diserahkan sebelum kembalian. Jumlah alokasi harus
sama dengan `paid`; `change_due = paid - total`; alokasi cash harus cukup
membayar kembalian dan total non-tunai tidak boleh melampaui `total`. Backend
menolak metode duplikat atau alokasi yang tidak cocok. Pendapatan per tender
adalah nilai bersih: cash dikurangi kembalian, metode non-tunai tetap bruto.
Transaksi lama tanpa field ini tetap diperlakukan sebagai satu metode menurut
`payment_method`.

### Setelan struk dan QRIS outlet — GET|POST /api/v1/pos/settings

Semua payload discope pada outlet aktif. Hanya Owner boleh menulis. `GET`
mengembalikan `receipt_settings`, `qris_payload`, `qris_image_url`, dan
`receipt_logo_url`. `POST` menerima JSON atau multipart; gambar QRIS maksimal
5 MB dan logo struk maksimal 1 MB (PNG/JPG/WebP). `receipt_settings` mendukung
`show_store_name`, `show_store_address`, `show_store_phone`, identitas kasir/
pelanggan/metode bayar, `show_discount`, `show_tax`, `compact`, `one_line`,
`header_text`, dan `footer_text`. Pairing printer, lebar kertas, dan koneksi
Bluetooth/USB tetap khusus perangkat.

### Laporan sesi kasir — GET /api/v1/cashier-sessions/{sessionId}/report

`summary.orders_count`, `summary.revenue`, dan `summary.payment_methods` hanya
menghitung transaksi `completed`; Void disajikan terpisah pada `voids[]`,
`void_count`, dan `void_total` (nilai penjualan yang dibatalkan). `voids[]` juga
memuat `cash_returned_amount`, nominal tunai yang benar-benar dikembalikan.
`cash_returned_total` menjumlah seluruh pengembalian tunai Void pada sesi,
sedangkan `post_close_void_corrections[]` hanya menampilkan pengembalian yang
terjadi setelah `closed_at`. `session.expected_cash` adalah snapshot immutable
saat tutup dan tidak ditulis ulang oleh koreksi pasca-tutup. `refunds[]` tetap
tersedia untuk riwayat Refund lama (read-only).

---

## 6. Health

### `GET /health`
**200 OK** `{ "status": "ok", "time": 1722762000000, "version": "v1" }` — tanpa auth.

---

## 7. RBAC (ringkas)

Role per-toko (spatie teams=store): `owner`, `cashier`, `employee`. Permission:
`sync.push`, `sync.pull`, `catalog.manage`, `reports.view`, `cashier.session`,
`cashflow.manage`, `sale.void`.
`cashier` boleh `sync.*` + `cashier.session` + `cashflow.manage`, tapi tidak
`catalog.manage`. Route sync butuh `sync.push`/`sync.pull`; kurang izin → `403`.
`employee` hanya mendapat `attendance.self`; middleware toko menolak seluruh route
bisnis/API lain untuk role ini. Owner mendapat `attendance.manage` untuk pengaturan
absensi dan laporan web.

Di luar toko ada role platform **`superadmin`** (permission `platform.manage`,
`donation.manage`) yang hanya dipakai UI web `/admin` — tidak ada endpoint API v1 yang
memeriksanya. Lihat [`features/rbac-stores.md`](features/rbac-stores.md).

---

## 8. Versioning

- Prefix `api/v1`. Perubahan **non-breaking** (tambah field opsional/endpoint) tetap di
  v1. Perubahan **breaking** → `api/v2`, v1 didukung sampai window deprecation diumumkan.
- FE mengirim `Accept: application/json`; server bebas menambah header `Deprecation`.
