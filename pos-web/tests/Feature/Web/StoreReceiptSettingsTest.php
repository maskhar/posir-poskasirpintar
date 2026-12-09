<?php

use App\Models\StorePosSettings;
use App\Models\Store;
use App\Models\User;
use App\Support\StorePosSettingsData;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;

beforeEach(function (): void {
    $this->store = makeStore('Outlet Struk');
    $this->owner = makeMember($this->store, 'owner');
    $this->store->forceFill(['owner_id' => $this->owner->id])->save();
    $this->cashier = makeMember($this->store, 'cashier');
});

it('persists receipt and QRIS settings through the web form for the selected outlet', function (): void {
    Storage::fake('public');

    $this->actingAs($this->owner)
        ->post(route('store.receipt-settings.update'), [
            'receipt_settings' => array_replace(StorePosSettings::defaultReceiptSettings(), [
                // Inertia's multipart form serializes checkbox booleans as "0"/"1".
                'show_customer_name' => '0',
                'header_text' => 'Terima kasih',
                'footer_text' => 'Sampai jumpa',
            ]),
            'qris_payload' => '000201010212',
            'qris_image' => UploadedFile::fake()->image('qris.png', 320, 320),
            'receipt_logo' => UploadedFile::fake()->image('logo.png', 320, 160),
        ])
        ->assertRedirect()
        ->assertSessionHas('success', 'Setelan struk dan QRIS outlet tersimpan.');

    $settings = StorePosSettings::query()->findOrFail($this->store->id);
    expect($settings->qris_payload)->toBe('000201010212')
        ->and($settings->receipt_settings['show_customer_name'])->toBeFalse()
        ->and($settings->receipt_settings['header_text'])->toBe('Terima kasih')
        ->and($settings->receipt_settings['footer_text'])->toBe('Sampai jumpa');
    Storage::disk('public')->assertExists($settings->qris_image_path);
    Storage::disk('public')->assertExists($settings->receipt_logo_path);

    $this->actingAs($this->owner)
        ->get(route('store.receipt-settings.edit'))
        ->assertOk()
        ->assertInertia(fn ($page) => $page
            ->component('Store/ReceiptSettings')
            ->where('store.id', $this->store->id)
            ->where('qris_payload', '000201010212')
            ->where('receipt_settings.show_customer_name', false)
            ->where('receipt_settings.header_text', 'Terima kasih')
            ->where('receipt_settings.footer_text', 'Sampai jumpa'));
});

it('does not lose existing web receipt settings when an update fails validation', function (): void {
    StorePosSettings::query()->create([
        'store_id' => $this->store->id,
        'receipt_settings' => array_replace(StorePosSettings::defaultReceiptSettings(), [
            'header_text' => 'Header yang sudah tersimpan',
        ]),
        'qris_payload' => 'payload-lama',
    ]);

    $this->actingAs($this->owner)
        ->from(route('store.receipt-settings.edit'))
        ->post(route('store.receipt-settings.update'), [
            'receipt_settings' => ['header_text' => str_repeat('x', 501)],
            'qris_payload' => str_repeat('x', 4097),
        ])
        ->assertRedirect(route('store.receipt-settings.edit'))
        ->assertSessionHasErrors(['receipt_settings.header_text', 'qris_payload']);

    $this->assertDatabaseHas('store_pos_settings', [
        'store_id' => $this->store->id,
        'qris_payload' => 'payload-lama',
    ]);
    expect(StorePosSettings::query()->findOrFail($this->store->id)->receipt_settings['header_text'])
        ->toBe('Header yang sudah tersimpan');
});

it('normalizes legacy multipart checkbox strings when loading existing outlet settings', function (): void {
    StorePosSettings::query()->create([
        'store_id' => $this->store->id,
        'receipt_settings' => array_replace(StorePosSettings::defaultReceiptSettings(), [
            'show_customer_name' => '0',
            'compact' => '1',
        ]),
    ]);

    $this->actingAs($this->owner)
        ->get(route('store.receipt-settings.edit'))
        ->assertOk()
        ->assertInertia(fn ($page) => $page
            ->where('receipt_settings.show_customer_name', false)
            ->where('receipt_settings.compact', true));
});

it('does not permit a cashier to change web receipt settings', function (): void {
    $this->actingAs($this->cashier)
        ->post(route('store.receipt-settings.update'), [
            'qris_payload' => 'tamper',
        ])
        ->assertForbidden();

    expect(StorePosSettings::query()->where('store_id', $this->store->id)->exists())->toBeFalse();
});

it('keeps old image files and settings when database save fails during replacement', function (): void {
    Storage::fake('public');
    $oldQrisPath = "media/stores/{$this->store->id}/qris/old.png";
    $oldLogoPath = "media/stores/{$this->store->id}/receipt-logo/old.png";
    Storage::disk('public')->put($oldQrisPath, 'old qris');
    Storage::disk('public')->put($oldLogoPath, 'old logo');

    StorePosSettings::query()->create([
        'store_id' => $this->store->id,
        'receipt_settings' => StorePosSettings::defaultReceiptSettings(),
        'qris_payload' => 'old-payload',
        'qris_image_path' => $oldQrisPath,
        'receipt_logo_path' => $oldLogoPath,
    ]);

    DB::unprepared("CREATE TRIGGER fail_store_pos_settings_update BEFORE UPDATE ON store_pos_settings BEGIN SELECT RAISE(ABORT, 'forced test failure'); END");

    expect(fn () => app(StorePosSettingsData::class)->save(
        StorePosSettings::query()->findOrFail($this->store->id),
        ['qris_payload' => 'new-payload'],
        UploadedFile::fake()->image('new-qris.png', 320, 320),
        UploadedFile::fake()->image('new-logo.png', 320, 160),
    ))->toThrow(\Illuminate\Database\QueryException::class);

    $settings = StorePosSettings::query()->findOrFail($this->store->id);
    expect($settings->qris_payload)->toBe('old-payload')
        ->and($settings->qris_image_path)->toBe($oldQrisPath)
        ->and($settings->receipt_logo_path)->toBe($oldLogoPath);
    Storage::disk('public')->assertExists($oldQrisPath);
    Storage::disk('public')->assertExists($oldLogoPath);
    expect(Storage::disk('public')->allFiles("media/stores/{$this->store->id}"))
        ->toBe([$oldQrisPath, $oldLogoPath]);
});

it('deletes superseded images only after replacement settings are saved', function (): void {
    Storage::fake('public');
    $oldQrisPath = "media/stores/{$this->store->id}/qris/old.png";
    Storage::disk('public')->put($oldQrisPath, 'old qris');
    StorePosSettings::query()->create([
        'store_id' => $this->store->id,
        'receipt_settings' => StorePosSettings::defaultReceiptSettings(),
        'qris_image_path' => $oldQrisPath,
    ]);

    $settings = app(StorePosSettingsData::class)->save(
        StorePosSettings::query()->findOrFail($this->store->id),
        ['qris_payload' => 'new-payload'],
        UploadedFile::fake()->image('new-qris.png', 320, 320),
    );

    expect($settings->qris_image_path)->not->toBe($oldQrisPath)
        ->and($settings->qris_payload)->toBe('new-payload');
    Storage::disk('public')->assertMissing($oldQrisPath);
    Storage::disk('public')->assertExists($settings->qris_image_path);
});
