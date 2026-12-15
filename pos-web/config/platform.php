<?php

return [
    'public_registration' => env('PUBLIC_REGISTRATION_ENABLED', false),
    'owner_seed' => [
        'name' => env('OWNER_SEED_NAME', 'Pemilik Toko'),
        'email' => env('OWNER_SEED_EMAIL'),
        'password' => env('OWNER_SEED_PASSWORD'),
    ],

    /*
    |--------------------------------------------------------------------------
    | Identitas rilis
    |--------------------------------------------------------------------------
    |
    | Tautan repo sengaja konstan: mengubahnya memang perubahan kode, bukan
    | konfigurasi server. Nomor versi aplikasi Android TIDAK ditulis di sini —
    | App\Actions\Platform\FetchAndroidRelease membacanya langsung dari rilis
    | GitHub, supaya angka yang dipajang tidak pernah ketinggalan dari rilis
    | sebenarnya.
    |
    */

    'repository' => env('PLATFORM_WEB_REPOSITORY'),

    // POSIR Web release version; independent of Android APK versionCode/versionName.
    'web_version' => '0.2.0',

    'android_repository' => env('PLATFORM_ANDROID_REPOSITORY'),

    /*
     * Cadangan kalau GitHub tidak bisa dihubungi: halaman "latest release",
     * bukan berkas APK versi tertentu — tautan ke satu berkas jadi basi tiap
     * rilis dan diam-diam membagikan versi lama.
     */
    'android_download' => env('PLATFORM_ANDROID_DOWNLOAD'),

    /*
    |--------------------------------------------------------------------------
    | Akun superadmin awal
    |--------------------------------------------------------------------------
    |
    | Dipakai SuperadminSeeder. Dibaca lewat config (bukan env() langsung di
    | seeder) supaya tetap jalan di server yang config-nya di-cache — di sana
    | .env memang tidak ikut dimuat.
    |
    | Tanpa SUPERADMIN_PASSWORD, seeder-nya melewati diri sendiri: akun dengan
    | password tebakan jauh lebih berbahaya daripada tidak ada akun sama sekali.
    |
    */

    'superadmin' => [
        'name' => env('SUPERADMIN_NAME', 'Superadmin'),
        'email' => env('SUPERADMIN_EMAIL', 'superadmin@carubra-pos.test'),
        'password' => env('SUPERADMIN_PASSWORD'),
    ],

];
