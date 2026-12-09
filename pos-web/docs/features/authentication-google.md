# Fitur — Autentikasi (Google ID token + OAuth redirect + Password)

**Status:** ✅ Tersedia untuk API Android dan web; provisioning Owner/Kasir dijelaskan di bawah.

## Tujuan
Login online POSIR lewat email/password atau Google. APK mendapatkan **Google
ID token** dari Google Sign-In lalu mengirimkannya ke server untuk diverifikasi; server
menerbitkan **Sanctum bearer token**. Di web, Google memakai OAuth redirect (Socialite)
dan sesi cookie. Pendaftaran publik email/Google hanya aktif bila
`PUBLIC_REGISTRATION_ENABLED=true` (default `false`); jalur email/password API memiliki
aturan konfigurasi yang sama. Akun Owner juga dapat diprovisioning oleh Superadmin.

Sejak ada UI web, **browser memakai OAuth redirect** (Socialite) dan sesi cookie —
lihat bagian "Jalur web" di bawah. Dua jalur ini berbeda hanya pada cara mendapat klaim
dan cara menerbitkan sesi; pembuatan user & toko dibagi lewat Action yang sama
(`UpsertGoogleUser` + `EnsureUserHasStore`), jadi satu email selalu menghasilkan satu
user — login Google di web tidak pernah membuat akun kedua yang terpisah dari toko yang
sudah ada di Android.

## Data & Aturan
- Endpoint: `POST /auth/google {id_token}`, `POST /auth/login {email,password}`,
  `GET /auth/me`, `POST /auth/logout`.
- Verifikasi `id_token` via `Google\Client::verifyIdToken()` (client id dari
  `config/services.php` → `GOOGLE_CLIENT_ID`). Token/identitas yang tidak valid
  ditolak dengan respons validasi (`422`). Email Google wajib terverifikasi.
- User dicocokkan by `google_id`, fallback email **yang telah diverifikasi Google**;
  akun baru ditolak saat pendaftaran publik dimatikan. Jika email sudah tertaut pada
  `google_id` berbeda, login/penautan ditolak, bukan mengambil alih akun tersebut. Kolom user
  tambahan: `google_id` (unik), `avatar_url`, `current_store_id`. `password`
  nullable (user Google tak punya password).
- User tanpa toko → dibuatkan store default, di-attach ke pivot `store_user` dengan
  `role='owner'`, di-`assignRole('owner')` (team = store), `current_store_id` diset.
- Response seragam: `{ token, user, stores[] }` (`stores[].role` dari pivot).
- `logout` mencabut personal access token yang dipakai request (→ `204`).
- Validasi 100% di FormRequest: `GoogleAuthRequest` (`id_token` required string),
  `LoginRequest` (`email`, `password` required). Tidak ada `validate()` di controller.

## Jalur web (session, bukan token)

| Route | Isi |
|---|---|
| `GET/POST masuk` (`login`) | form login email/password |
| `GET/POST daftar` (`register`) | registrasi + langsung login; route memberi 404 kecuali `PUBLIC_REGISTRATION_ENABLED=true` |
| `POST keluar` (`logout`) | logout + invalidate session + regenerate CSRF token |
| `GET auth/google/redirect` | `Socialite::driver('google')->redirect()` |
| `GET auth/google/callback` | tukar code → user → login session |

- Butuh **`GOOGLE_CLIENT_ID`**, **`GOOGLE_CLIENT_SECRET`**, dan `GOOGLE_REDIRECT_URI`
  (`config/services.php` dan environment Compose);
  tanpa client secret kedua route Google membalas **`404`** dan tombolnya tidak muncul
  di halaman Masuk maupun Daftar. Untuk domain web `https://app.carubra.com`, callback
  yang didaftarkan di Google Cloud Console harus persis
  `https://app.carubra.com/auth/google/callback`.
- `LoginWebSession` memberi **rate limit 5 percobaan per email+IP per 60 detik** supaya
  form login tidak jadi oracle password; percobaan ke-6 ditolak sebelum password-nya
  sempat dicek. Pesan gagalnya seragam ("Email atau password salah"), tidak
  membocorkan email mana yang terdaftar.
- Callback yang gagal/dibatalkan tidak menampilkan pesan asli Socialite (bocor detail
  konfigurasi) — dicatat di log, user diarahkan balik ke `login` dengan flash `error`.
  Akun Google tanpa email atau dengan email yang belum terverifikasi ditolak di sini;
  akun yang sudah tertaut pada Google subject lain juga tidak dapat ditautkan ulang.
- Session di-`regenerate()` setelah login (fixation) di ketiga Action web.

### Provisioning akun dan akses

- **Superadmin → Owner:** halaman `/admin/pengguna` menyediakan **Buat Owner**. Form
  membuat akun baru, toko pertama, role `owner`, dan toko aktif. Email harus unik;
  password awal minimal 12 karakter. Password hanya ditampilkan ketika dibuat dan
  harus disampaikan melalui saluran privat.
- **Superadmin → pengguna:** dua opsi pemulihan: kirim tautan reset sekali pakai
  lewat SMTP (pengguna memilih password sendiri), atau tetapkan password
  sementara. Opsi kedua meminta password Superadmin, membatasi 5 permintaan per
  menit, mencabut sesi/token pengguna, dan mewajibkan pengguna mengganti password
  sebelum membuka dashboard maupun memakai API POS. Aplikasi tidak mengirim
  plaintext password lewat email; Superadmin menyampaikannya melalui saluran
  privat. APK menerima `user.must_change_password=true` pada login, memakai
  token hanya untuk `POST /auth/password`, lalu mengganti token lama dengan token
  baru dari respons. Semua endpoint API lain menolak dengan kode
  `password_change_required` sampai penggantian selesai.
- **Owner → Kasir:** halaman **Pengaturan toko → Kelola anggota** (`/toko/anggota`)
  membuat akun Kasir baru untuk toko aktif. Hanya Owner toko yang boleh mengaksesnya.
  Email harus belum terdaftar dan password awal minimal 12 karakter. Kasir masuk di APK
  melalui sambungan akun cloud menggunakan email/password tersebut.
- Akun yang sudah ada tidak otomatis ditautkan ke toko berdasar email. Dukungan undangan
  dan persetujuan eksplisit pemilik akun belum tersedia.
- Role toko yang tersedia: `owner` dan `cashier`. Role `admin`, `employee`/`pegawai`,
  serta absensi belum diimplementasikan.

## Kode
- `app/Actions/Auth/UpsertGoogleUser.php` — upsert user dari klaim Google, dipakai
  **kedua** jalur (ID token Android & OAuth web).
- `app/Actions/Auth/Web/{LoginWebSession,RegisterWebUser,LoginWithGoogleOauth}.php`.
- `app/Http/Controllers/Web/Auth/{LoginController,RegisterController,GoogleController}.php`,
  `app/Http/Requests/Web/{LoginWebRequest,RegisterWebRequest}.php`.
- Test web: `tests/Feature/Web/WebAuthTest.php` (9 kasus; Socialite di-mock karena
  paketnya tidak punya `::fake()`).
- `app/Http/Controllers/Api/V1/GoogleAuthController.php`, `LoginController.php`,
  `AuthController.php` (me/logout) — semua route via atribut.
- `app/Actions/Auth/AuthenticateWithGoogle.php`, `LoginWithPassword.php`,
  `EnsureUserHasStore.php`.
- `app/Contracts/GoogleTokenVerifier.php` (interface) +
  `app/Services/Google/GoogleClientVerifier.php` (impl) — di-bind di
  `AppServiceProvider`; di test diganti `tests/Support/FakeGoogleVerifier` (token
  `"valid:<sub>:<email>"`).
- `app/Support/AuthResponse.php` — pembentuk payload `{token,user,stores}`.
- `app/Http/Requests/GoogleAuthRequest.php`, `LoginRequest.php`.
- Test: `tests/Feature/AuthGoogleTest.php`, `AuthLoginTest.php`.
