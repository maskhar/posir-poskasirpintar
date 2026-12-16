<?php

namespace App\Actions\Admin;

use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * Read-only operational checks used on the platform dashboard.
 *
 * Storage checks deliberately avoid creating probe files. For remote disks,
 * configuration can be confirmed here, but connectivity is left unverified.
 */
class PlatformHealth
{
    /** @return array{checked_at:string,status:string,components:list<array{key:string,label:string,status:string,detail:string}>} */
    public function handle(): array
    {
        $components = [
            [
                'key' => 'application',
                'label' => 'Backend / API',
                'status' => 'healthy',
                'detail' => 'Aplikasi Laravel merespons dashboard ini; endpoint API tidak diuji dengan request terpisah.',
            ],
            $this->database(),
            $this->storage(),
        ];

        return [
            'checked_at' => now()->toIso8601String(),
            'status' => collect($components)->contains(fn (array $component) => in_array($component['status'], ['unavailable', 'warning'], true))
                ? 'degraded'
                : (collect($components)->contains(fn (array $component) => $component['status'] === 'unknown') ? 'partial' : 'healthy'),
            'components' => $components,
        ];
    }

    /** @return array{key:string,label:string,status:string,detail:string} */
    private function database(): array
    {
        try {
            DB::connection()->select('select 1');

            return [
                'key' => 'database',
                'label' => 'Database',
                'status' => 'healthy',
                'detail' => 'Koneksi dan query pemeriksaan berhasil.',
            ];
        } catch (Throwable) {
            // Do not expose driver errors, hostnames, or connection details in UI.
            return [
                'key' => 'database',
                'label' => 'Database',
                'status' => 'unavailable',
                'detail' => 'Koneksi database gagal.',
            ];
        }
    }

    /** @return array{key:string,label:string,status:string,detail:string} */
    private function storage(): array
    {
        // Use the configured disk for product images and other synchronized
        // media, which can intentionally differ from Laravel's default disk.
        $diskName = (string) config('sync.media_disk', config('filesystems.default'));
        $disk = config("filesystems.disks.{$diskName}");

        if (! is_array($disk) || ! isset($disk['driver'])) {
            return [
                'key' => 'storage',
                'label' => 'Storage',
                'status' => 'unavailable',
                'detail' => 'Disk penyimpanan default tidak terkonfigurasi.',
            ];
        }

        if ($disk['driver'] === 'local') {
            $root = $disk['root'] ?? null;

            if (! is_string($root) || ! is_dir($root) || ! is_readable($root) || ! is_writable($root)) {
                return [
                    'key' => 'storage',
                    'label' => 'Storage',
                    'status' => 'unavailable',
                    'detail' => 'Direktori storage lokal tidak tersedia atau tidak memiliki akses baca/tulis.',
                ];
            }

            return [
                'key' => 'storage',
                'label' => 'Storage',
                'status' => 'healthy',
                'detail' => 'Direktori storage lokal tersedia dan memiliki akses baca/tulis.',
            ];
        }

        $isConfigured = match ($disk['driver']) {
            's3' => filled($disk['bucket'] ?? null) && filled($disk['region'] ?? null),
            'ftp', 'sftp' => filled($disk['host'] ?? null),
            default => false,
        };

        return [
            'key' => 'storage',
            'label' => 'Storage',
            'status' => $isConfigured ? 'unknown' : 'unavailable',
            'detail' => $isConfigured
                ? 'Konfigurasi disk tersedia; konektivitas belum diuji tanpa operasi file.'
                : 'Konfigurasi disk penyimpanan belum lengkap.',
        ];
    }
}
