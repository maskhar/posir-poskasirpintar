<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Models\StorePosSettings;
use App\Support\StoreContext;
use App\Support\StorePosSettingsData;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Spatie\RouteAttributes\Attributes\Get;
use Spatie\RouteAttributes\Attributes\Middleware;
use Spatie\RouteAttributes\Attributes\Post;
use Spatie\RouteAttributes\Attributes\Prefix;

#[Prefix('api/v1')]
#[Middleware(['auth:sanctum', 'active_user', 'onboarding_complete', 'store'])]
class StorePosSettingsController extends Controller
{
    #[Get('pos/settings')]
    public function show(StorePosSettingsData $data): JsonResponse
    {
        $settings = StorePosSettings::query()->firstOrCreate(
            ['store_id' => StoreContext::id()],
            ['receipt_settings' => StorePosSettings::defaultReceiptSettings()],
        );

        return response()->json(['store_id' => StoreContext::id(), ...$data->payload($settings)]);
    }

    #[Post('pos/settings')]
    public function update(Request $request, StorePosSettingsData $data): JsonResponse
    {
        $membership = $request->user()->stores()->whereKey(StoreContext::id())->first();
        abort_unless($membership && $membership->pivot->role === 'owner', 403,
            'Hanya Owner outlet yang dapat mengubah QRIS dan setelan struk bersama.');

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
            'checkout_settings' => ['sometimes', 'array'],
            'checkout_settings.tax_enabled' => ['sometimes', 'boolean'],
            'checkout_settings.tax_type' => ['sometimes', 'in:ppn,pb1'],
            'checkout_settings.tax_rate_bps' => ['sometimes', 'integer', 'min:0', 'max:10000'],
            'checkout_settings.rounding_enabled' => ['sometimes', 'boolean'],
            'checkout_settings.rounding_unit' => ['sometimes', 'integer', 'in:10,100'],
            'checkout_settings.rounding_mode' => ['sometimes', 'in:up,down'],
            'checkout_settings.payment_methods' => ['sometimes', 'array'],
            'checkout_settings.payment_methods.cash' => ['sometimes', 'boolean'],
            'checkout_settings.payment_methods.qris' => ['sometimes', 'boolean'],
            'checkout_settings.payment_methods.transfer' => ['sometimes', 'boolean'],
            'checkout_settings.payment_methods.edc' => ['sometimes', 'boolean'],
            'qris_payload' => ['sometimes', 'nullable', 'string', 'max:4096'],
            'qris_image' => ['sometimes', 'nullable', 'image', 'mimes:png,jpg,jpeg,webp', 'max:5120'],
            'remove_qris_image' => ['sometimes', 'boolean'],
            'receipt_logo' => ['sometimes', 'nullable', 'image', 'mimes:png,jpg,jpeg,webp', 'max:1024'],
            'remove_receipt_logo' => ['sometimes', 'boolean'],
        ]);
        if (isset($validated['checkout_settings'])) {
            $current = StorePosSettings::query()->where('store_id', StoreContext::id())->first();
            $merged = array_replace(StorePosSettings::defaultCheckoutSettings(), $current?->checkout_settings ?? [], $validated['checkout_settings']);
            $merged['payment_methods'] = array_replace(StorePosSettings::defaultCheckoutSettings()['payment_methods'], $current?->checkout_settings['payment_methods'] ?? [], $validated['checkout_settings']['payment_methods'] ?? []);
            if (! array_filter($merged['payment_methods'])) {
                throw \Illuminate\Validation\ValidationException::withMessages(['checkout_settings.payment_methods' => 'Aktifkan minimal satu metode pembayaran.']);
            }
            $validated['checkout_settings'] = $merged;
        }
        abort_if(($validated['remove_qris_image'] ?? false) && $request->hasFile('qris_image'), 422,
            'Hapus gambar lama atau unggah gambar baru dalam permintaan terpisah.');
        abort_if(($validated['remove_receipt_logo'] ?? false) && $request->hasFile('receipt_logo'), 422,
            'Hapus logo lama atau unggah logo baru dalam permintaan terpisah.');

        $settings = StorePosSettings::query()->firstOrNew(['store_id' => StoreContext::id()]);
        $settings->store_id = StoreContext::id();
        $settings = $data->save($settings, $validated, $request->file('qris_image'), $request->file('receipt_logo'));

        return response()->json(['store_id' => StoreContext::id(), ...$data->payload($settings)]);
    }
}
