<?php

use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Inertia\Testing\AssertableInertia;

beforeEach(function () {
    Cache::forget('platform.android_release');
});

/**
 * Nomor versi di landing datang dari rilis GitHub, bukan dari konstanta di kode
 * — angka yang ditulis tangan pasti ketinggalan sekali dua kali rilis.
 */
it('shows the latest android release from github', function () {
    config(['platform.android_repository' => 'https://github.com/carubra/example', 'platform.repository' => null]);
    $apk = 'https://github.com/carubra/example/releases/download/v0.3.1/carubra-pos-0.3.1.apk';
    Http::fake([
        'api.github.com/*' => Http::response([
            'tag_name' => 'v0.3.1',
            'html_url' => 'https://github.com/carubra/example/releases/tag/v0.3.1',
            'published_at' => '2026-08-13T16:21:04Z',
            'assets' => [[
                'name' => 'carubra-pos-0.3.1.apk',
                'size' => 33487211,
                'browser_download_url' => $apk,
            ]],
        ]),
    ]);

    $this->get(route('home'))
        ->assertOk()
        ->assertInertia(fn (AssertableInertia $page) => $page
            ->component('Landing')
            ->where('release.version', 'v0.3.1')
            ->where('release.apk', $apk)
            ->where('release.size', 33487211)
            ->where('repos.android', 'https://github.com/carubra/example')
            ->where('repos.web', null));
});

/** GitHub mati atau URL belum disetel: landing hidup tanpa URL unduhan palsu. */
it('hides download URLs when github is unreachable and no fork is configured', function () {
    Http::fake(['api.github.com/*' => Http::response(status: 503)]);

    $this->get(route('home'))
        ->assertOk()
        ->assertInertia(fn (AssertableInertia $page) => $page
            ->where('release.version', null)
            ->where('release.apk', null)
            ->where('release.url', ''));
});

it('does not request a guessed repository when fork URL is not configured', function () {
    Http::fake();
    config(['platform.android_repository' => null]);
    $this->get(route('home'))->assertOk();
    Http::assertNothingSent();
});

/** Sekali tanya, sisanya dari cache — landing tidak boleh menembak GitHub tiap dibuka. */
it('caches the release lookup', function () {
    config(['platform.android_repository' => 'https://github.com/carubra/example']);
    Http::fake([
        'api.github.com/*' => Http::response(['tag_name' => 'v0.3.1', 'assets' => []]),
    ]);

    $this->get(route('home'))->assertOk();
    $this->get(route('home'))->assertOk();

    // Dihitung yang ke GitHub saja — Inertia juga menembak SSR-nya sendiri.
    $toGithub = collect(Http::recorded())
        ->filter(fn (array $pair) => str_contains($pair[0]->url(), 'api.github.com'));

    expect($toGithub)->toHaveCount(1);
});
