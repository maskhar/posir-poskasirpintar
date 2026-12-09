<?php

namespace App\Http\Controllers\Web;

use App\Http\Controllers\Controller;
use App\Models\Store;
use App\Models\StorePosSettings;
use App\Support\StoreContext;
use App\Support\StorePosSettingsData;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

class StoreReceiptSettingsController extends Controller
{
    public function edit(StorePosSettingsData $data): Response
    {
        $store = StoreContext::get() ?? abort(403, 'Tidak ada outlet aktif.');
        $this->authorize('update', $store);
        $settings = StorePosSettings::query()->firstOrCreate(
            ['store_id' => $store->id],
            ['receipt_settings' => StorePosSettings::defaultReceiptSettings()],
        );

        return Inertia::render('Store/ReceiptSettings', [
            'store' => ['id' => $store->id, 'name' => $store->name],
            ...$data->payload($settings),
        ]);
    }

    public function update(Request $request, StorePosSettingsData $data): RedirectResponse
    {
        $store = StoreContext::get() ?? abort(403, 'Tidak ada outlet aktif.');
        $this->authorize('update', $store);
        $validated = $request->validate([
            'receipt_settings' => ['sometimes', 'array'],
            'receipt_settings.show_store_address' => ['sometimes', 'boolean'],
            'receipt_settings.show_store_name' => ['sometimes', 'boolean'],
            'receipt_settings.show_store_phone' => ['sometimes', 'boolean'],
            'receipt_settings.show_cashier_name' => ['sometimes', 'boolean'],
            'receipt_settings.show_customer_name' => ['sometimes', 'boolean'],
            'receipt_settings.show_payment_method' => ['sometimes', 'boolean'],
            'receipt_settings.show_discount' => ['sometimes', 'boolean'],
            'receipt_settings.show_tax' => ['sometimes', 'boolean'],
            'receipt_settings.compact' => ['sometimes', 'boolean'],
            'receipt_settings.one_line' => ['sometimes', 'boolean'],
            'receipt_settings.header_text' => ['sometimes', 'string', 'max:500'],
            'receipt_settings.footer_text' => ['sometimes', 'string', 'max:1000'],
            'qris_payload' => ['sometimes', 'nullable', 'string', 'max:4096'],
            'qris_image' => ['sometimes', 'nullable', 'image', 'mimes:png,jpg,jpeg,webp', 'max:5120'],
            'remove_qris_image' => ['sometimes', 'boolean'],
            'receipt_logo' => ['sometimes', 'nullable', 'image', 'mimes:png,jpg,jpeg,webp', 'max:1024'],
            'remove_receipt_logo' => ['sometimes', 'boolean'],
        ]);
        abort_if(($validated['remove_qris_image'] ?? false) && $request->hasFile('qris_image'), 422,
            'Hapus gambar lama atau unggah gambar baru dalam permintaan terpisah.');
        abort_if(($validated['remove_receipt_logo'] ?? false) && $request->hasFile('receipt_logo'), 422,
            'Hapus logo lama atau unggah logo baru dalam permintaan terpisah.');

        $settings = StorePosSettings::query()->firstOrNew(['store_id' => $store->id]);
        $settings->store_id = $store->id;
        $data->save($settings, $validated, $request->file('qris_image'), $request->file('receipt_logo'));

        return back()->with('success', 'Setelan struk dan QRIS outlet tersimpan.');
    }
}
