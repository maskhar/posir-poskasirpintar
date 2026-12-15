<?php

use App\Models\Product;
use App\Support\StoreContext;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;

beforeEach(function () {
    $this->store = makeStore('Toko Target Impor');
    $this->owner = makeMember($this->store, 'owner');
});

function adminCsvUpload(string $body): UploadedFile
{
    return UploadedFile::fake()->createWithContent('produk.csv', $body);
}

it('lets only superadmins preview an import for an active route-bound store', function () {
    Storage::fake('local');
    $superadmin = makeSuperadmin();

    $this->actingAs($this->owner)
        ->post(route('admin.stores.import.preview', $this->store), [
            'dataset' => 'produk',
            'berkas' => adminCsvUpload("sku,nama,harga\nTEH-01,Teh Tawar,8000\n"),
        ])
        ->assertForbidden();

    $this->actingAs($this->owner)
        ->get(route('admin.stores.import.template', [$this->store, 'produk']))
        ->assertForbidden();

    $response = $this->actingAs($superadmin)
        ->post(route('admin.stores.import.preview', $this->store), [
            'dataset' => 'produk',
            'berkas' => adminCsvUpload("sku,nama,harga\nTEH-01,Teh Tawar,8000\n"),
        ])
        ->assertRedirect()
        ->assertSessionHas('admin_import_preview');

    $preview = $response->getSession()->get('admin_import_preview');
    expect($preview['summary'])->toMatchArray(['new' => 1, 'error' => 0])
        ->and(Product::withoutGlobalScopes()->where('store_id', $this->store->id)->count())->toBe(0)
        ->and(StoreContext::has())->toBeFalse();
});

it('lets a superadmin download the matching import template for a store', function () {
    $superadmin = makeSuperadmin();

    $response = $this->actingAs($superadmin)
        ->get(route('admin.stores.import.template', [$this->store, 'produk']))
        ->assertOk()
        ->assertHeader('content-type', 'text/csv; charset=UTF-8');

    expect($response->streamedContent())->toContain('sku')->toContain('KOPI-01');
});

it('commits an admin preview only into its bound store and actor', function () {
    Storage::fake('local');
    $targetOwner = $this->owner;
    $otherStore = makeStore('Toko Lain');
    $otherOwner = makeMember($otherStore, 'owner');
    $existing = webProduct($this->store, $targetOwner, ['name' => 'Kopi Lama', 'sku' => 'KOPI-01']);
    $other = webProduct($otherStore, $otherOwner, ['name' => 'Produk Jangan Diubah', 'sku' => 'KOPI-01']);
    $superadmin = makeSuperadmin();

    $previewResponse = $this->actingAs($superadmin)
        ->post(route('admin.stores.import.preview', $this->store), [
            'dataset' => 'produk',
            'berkas' => adminCsvUpload("sku,nama,harga\nKOPI-01,Kopi Baru,21000\n"),
        ])
        ->assertRedirect();
    $preview = $previewResponse->getSession()->get('admin_import_preview');

    $this->actingAs($superadmin)
        ->post(route('admin.stores.import.commit', $this->store), [
            'dataset' => 'produk',
            'token' => $preview['token'],
        ])
        ->assertRedirect(route('admin.stores.show', $this->store))
        ->assertSessionHas('success');

    expect($existing->fresh()->name)->toBe('Kopi Baru')
        ->and($other->fresh()->name)->toBe('Produk Jangan Diubah')
        ->and(StoreContext::has())->toBeFalse();
});

it('rejects a preview reused by another superadmin or another store', function () {
    Storage::fake('local');
    $superadmin = makeSuperadmin();
    $otherSuperadmin = makeSuperadmin();
    $otherStore = makeStore('Toko Lain');

    $previewResponse = $this->actingAs($superadmin)
        ->post(route('admin.stores.import.preview', $this->store), [
            'dataset' => 'produk',
            'berkas' => adminCsvUpload("sku,nama,harga\nTEH-01,Teh Tawar,8000\n"),
        ])
        ->assertRedirect();
    $token = $previewResponse->getSession()->get('admin_import_preview')['token'];

    $this->actingAs($otherSuperadmin)
        ->post(route('admin.stores.import.commit', $this->store), ['dataset' => 'produk', 'token' => $token])
        ->assertSessionHasErrors('token');

    $this->actingAs($superadmin)
        ->post(route('admin.stores.import.commit', $otherStore), ['dataset' => 'produk', 'token' => $token])
        ->assertSessionHasErrors('token');

    expect(Product::withoutGlobalScopes()->where('store_id', $this->store->id)->count())->toBe(0);
});

it('rejects committing a preview after the target store was archived by reset', function () {
    Storage::fake('local');
    $superadmin = makeSuperadmin();
    $previewResponse = $this->actingAs($superadmin)
        ->post(route('admin.stores.import.preview', $this->store), [
            'dataset' => 'produk',
            'berkas' => adminCsvUpload("sku,nama,harga\nTEH-01,Teh Tawar,8000\n"),
        ])
        ->assertRedirect();
    $token = $previewResponse->getSession()->get('admin_import_preview')['token'];

    $this->store->forceFill(['archived_at' => now()])->save();

    $this->actingAs($superadmin)
        ->post(route('admin.stores.import.commit', $this->store), ['dataset' => 'produk', 'token' => $token])
        ->assertStatus(409);

    expect(Product::withoutGlobalScopes()->where('store_id', $this->store->id)->count())->toBe(0);
});
