<?php

use App\Actions\Admin\PlatformHealth;
use Illuminate\Support\Str;

it('reports application and database status without writing storage probes', function () {
    $root = storage_path('framework/testing/platform-health-read-only-'.Str::uuid());
    config()->set('sync.media_disk', 'local');
    config()->set('filesystems.disks.local', ['driver' => 'local', 'root' => $root]);

    $result = app(PlatformHealth::class)->handle();

    expect($result['status'])->toBe('degraded')
        ->and($result['components'])->toHaveCount(3)
        ->and($result['components'][0]['status'])->toBe('healthy')
        ->and($result['components'][1]['status'])->toBe('healthy')
        ->and($result['components'][2]['status'])->toBe('unavailable')
        ->and(is_dir($root))->toBeFalse();
});

it('marks remote storage connectivity as unverified when configuration exists', function () {
    config()->set('filesystems.default', 's3');
    config()->set('sync.media_disk', 's3');
    config()->set('filesystems.disks.s3', [
        'driver' => 's3',
        'bucket' => 'test-bucket',
        'region' => 'ap-southeast-1',
    ]);

    $result = app(PlatformHealth::class)->handle();
    $storage = collect($result['components'])->firstWhere('key', 'storage');

    expect($storage['status'])->toBe('unknown')
        ->and($storage['detail'])->toContain('belum diuji');
});
