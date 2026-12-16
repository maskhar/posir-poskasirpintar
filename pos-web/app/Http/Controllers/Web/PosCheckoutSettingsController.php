<?php

namespace App\Http\Controllers\Web;

use App\Http\Controllers\Controller;
use App\Models\DiscountVoucher;
use App\Models\StorePosSettings;
use App\Support\StoreContext;
use App\Support\StorePosSettingsData;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response;

class PosCheckoutSettingsController extends Controller
{
    public function edit(StorePosSettingsData $data): Response
    {
        $store = StoreContext::get() ?? abort(403);
        $this->authorize('update', $store);
        $settings = StorePosSettings::query()->firstOrCreate(['store_id' => $store->id]);
        return Inertia::render('Store/CheckoutSettings', [
            'store' => ['id' => $store->id, 'name' => $store->name],
            ...$data->payload($settings),
            'vouchers' => DiscountVoucher::query()->where('store_id', $store->id)->whereNull('deleted_at')->orderByDesc('created_at')->get(),
        ]);
    }

    public function update(Request $request, StorePosSettingsData $data): RedirectResponse
    {
        $store = StoreContext::get() ?? abort(403);
        $this->authorize('update', $store);
        $validated = $request->validate([
            'checkout_settings' => ['required', 'array'],
            'checkout_settings.tax_enabled' => ['required', 'boolean'],
            'checkout_settings.tax_type' => ['required', Rule::in(['ppn', 'pb1'])],
            'checkout_settings.tax_rate_bps' => ['required', 'integer', 'between:0,10000'],
            'checkout_settings.rounding_enabled' => ['required', 'boolean'],
            'checkout_settings.rounding_unit' => ['required', 'integer', Rule::in([10, 100])],
            'checkout_settings.rounding_mode' => ['required', Rule::in(['up', 'down'])],
            'checkout_settings.payment_methods' => ['required', 'array'],
            'checkout_settings.payment_methods.cash' => ['required', 'boolean'],
            'checkout_settings.payment_methods.qris' => ['required', 'boolean'],
            'checkout_settings.payment_methods.transfer' => ['required', 'boolean'],
            'checkout_settings.payment_methods.edc' => ['required', 'boolean'],
        ]);
        abort_if(! collect($validated['checkout_settings']['payment_methods'])->contains(true), 422, 'Aktifkan minimal satu metode pembayaran.');
        $settings = StorePosSettings::query()->firstOrNew(['store_id' => $store->id]);
        $settings->store_id = $store->id;
        $data->save($settings, $validated);
        return back()->with('success', 'Pengaturan pajak, pembulatan, dan pembayaran tersimpan.');
    }

    public function storeVoucher(Request $request)
    {
        $store = StoreContext::get() ?? abort(403);
        $this->authorize('update', $store);
        $validated = $request->validate([
            'code' => ['required', 'string', 'max:64', 'regex:/^[A-Za-z0-9_-]+$/'],
            'name' => ['required', 'string', 'max:120'],
            'discount_type' => ['required', Rule::in(['amount', 'percentage'])],
            'discount_value' => ['required', 'integer', 'min:1'],
            'min_subtotal' => ['required', 'integer', 'min:0'],
            'max_discount' => ['nullable', 'integer', 'min:1'],
            'starts_at' => ['nullable', 'integer', 'min:0'],
            'ends_at' => ['nullable', 'integer', 'min:0'],
            'active' => ['required', 'boolean'],
        ]);
        $validated['code'] = Str::upper(trim($validated['code']));
        $exists = DiscountVoucher::query()->where('store_id', $store->id)->whereRaw('upper(code) = ?', [$validated['code']])->exists();
        if ($exists) throw \Illuminate\Validation\ValidationException::withMessages(['code' => 'Kode voucher sudah digunakan di outlet ini.']);
        if ($validated['discount_type'] === 'percentage' && $validated['discount_value'] > 100) {
            throw \Illuminate\Validation\ValidationException::withMessages(['discount_value' => 'Persentase voucher maksimal 100%.']);
        }
        if (($validated['starts_at'] ?? null) && ($validated['ends_at'] ?? null) && $validated['ends_at'] < $validated['starts_at']) {
            throw \Illuminate\Validation\ValidationException::withMessages(['ends_at' => 'Waktu berakhir harus setelah waktu mulai.']);
        }
        $validated['id'] = (string) Str::uuid();
        $validated['store_id'] = $store->id;
        $validated['created_by_user_id'] = $request->user()->id;
        DiscountVoucher::query()->create($validated);
        return back()->with('success', 'Voucher berhasil ditambahkan.');
    }

    public function updateVoucher(Request $request, string $voucher)
    {
        $store = StoreContext::get() ?? abort(403);
        $this->authorize('update', $store);
        $model = DiscountVoucher::query()->where('store_id', $store->id)->whereKey($voucher)->whereNull('deleted_at')->firstOrFail();
        $validated = $request->validate([
            'code' => ['required', 'string', 'max:64', 'regex:/^[A-Za-z0-9_-]+$/'],
            'name' => ['required', 'string', 'max:120'],
            'discount_type' => ['required', Rule::in(['amount', 'percentage'])],
            'discount_value' => ['required', 'integer', 'min:1'],
            'min_subtotal' => ['required', 'integer', 'min:0'],
            'max_discount' => ['nullable', 'integer', 'min:1'],
            'starts_at' => ['nullable', 'integer', 'min:0'],
            'ends_at' => ['nullable', 'integer', 'min:0'],
            'active' => ['required', 'boolean'],
        ]);
        $validated['code'] = Str::upper(trim($validated['code']));
        $duplicate = DiscountVoucher::query()->where('store_id', $store->id)->whereRaw('upper(code) = ?', [$validated['code']])->whereKeyNot($model->id)->exists();
        if ($duplicate) throw \Illuminate\Validation\ValidationException::withMessages(['code' => 'Kode voucher sudah digunakan di outlet ini.']);
        if ($validated['discount_type'] === 'percentage' && $validated['discount_value'] > 100) {
            throw \Illuminate\Validation\ValidationException::withMessages(['discount_value' => 'Persentase voucher maksimal 100%.']);
        }
        if (($validated['starts_at'] ?? null) && ($validated['ends_at'] ?? null) && $validated['ends_at'] < $validated['starts_at']) {
            throw \Illuminate\Validation\ValidationException::withMessages(['ends_at' => 'Waktu berakhir harus setelah waktu mulai.']);
        }
        $model->update($validated);
        return back()->with('success', 'Voucher berhasil diperbarui.');
    }

    public function deleteVoucher(string $voucher): RedirectResponse
    {
        $store = StoreContext::get() ?? abort(403);
        $this->authorize('update', $store);
        $model = DiscountVoucher::query()->where('store_id', $store->id)->whereKey($voucher)->whereNull('deleted_at')->firstOrFail();
        $model->active = false;
        $model->deleted_at = now();
        $model->save();
        return back()->with('success', 'Voucher dinonaktifkan dan diarsipkan.');
    }
}
