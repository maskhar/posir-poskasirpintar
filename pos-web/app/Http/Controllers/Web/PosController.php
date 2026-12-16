<?php

namespace App\Http\Controllers\Web;

use App\Actions\Sync\WriteEntity;
use App\Http\Controllers\Controller;
use App\Models\CashflowCategory;
use App\Models\CashflowEntry;
use App\Models\CashierSession;
use App\Models\DiscountVoucher;
use App\Models\ModifierGroup;
use App\Models\ModifierOption;
use App\Models\Product;
use App\Models\ProductModifierGroup;
use App\Models\Sale;
use App\Models\SaleItem;
use App\Models\SaleRefund;
use App\Models\SaleVoid;
use App\Models\Store;
use App\Models\User;
use App\Models\Scopes\StoreScope;
use App\Support\DisplayTime;
use App\Support\MediaRef;
use App\Support\PosCheckoutCalculator;
use App\Support\StorePosSettingsData;
use App\Support\SalePaymentAllocation;
use App\Support\StoreContext;
use App\Sync\SyncRejection;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use App\Models\StorePosSettings;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;

class PosController extends Controller
{
    public function index(Request $request): Response
    {
        $this->authorize('usePos', Sale::class);
        $store = StoreContext::get() ?? abort(403);
        $membershipRole = $this->membershipRole($request->user(), $store->id);
        $products = Product::query()->whereNull('deleted_at')->where('active', 1)->orderBy('name')->get();
        $images = MediaRef::urls($products->pluck('image_path'));
        $usages = ProductModifierGroup::query()->whereNull('deleted_at')->whereIn('product_id', $products->pluck('id'))
            ->orderBy('sort_order')->get()->groupBy('product_id');
        $groupIds = $usages->flatten(1)->pluck('modifier_group_id')->unique()->values();
        $groups = ModifierGroup::query()->whereIn('id', $groupIds)->where('active', true)->whereNull('deleted_at')
            ->with(['options' => fn ($query) => $query->where('active', true)->whereNull('deleted_at')->orderBy('sort_order')->orderBy('name')])
            ->get()->keyBy('id');
        $productRows = $products->map(fn (Product $product) => [
            'id' => $product->id,
            'name' => $product->name,
            'sku' => $product->sku,
            'price' => (int) $product->price,
            'stock' => (int) $product->stock,
            'track_stock' => (bool) $product->track_stock,
            'image_url' => $images[$product->image_path] ?? null,
            'modifier_groups' => ($usages->get($product->id) ?? collect())->map(function (ProductModifierGroup $usage) use ($groups): ?array {
                $group = $groups->get($usage->modifier_group_id);
                if (! $group) return null;
                return [
                    'id' => $group->id,
                    'name' => $group->name,
                    'required' => (bool) $usage->required,
                    'min_select' => (int) $usage->min_select,
                    'max_select' => (int) $usage->max_select,
                    'options' => $group->options->map(fn (ModifierOption $option) => [
                        'id' => $option->id, 'name' => $option->name, 'price_delta' => (int) $option->price_delta,
                    ])->values(),
                ];
            })->filter()->values(),
        ])->values();

        $openSession = CashierSession::query()->whereNull('deleted_at')->where('status', 'open')
            ->where('created_by_user_id', $request->user()->id)->orderByDesc('opened_at')->first();
        $activeSession = $openSession && $openSession->origin_device === 'web:'.$request->user()->id
            ? $openSession : null;
        if ($activeSession) {
            $activeSession->setAttribute('expected_cash', $this->expectedCash($activeSession));
        }
        $recentSessions = CashierSession::query()->whereNull('deleted_at')
            ->when($membershipRole === 'cashier', fn ($query) => $query->where('created_by_user_id', $request->user()->id))
            ->orderByDesc('opened_at')->limit(8)->get(['id', 'opened_by', 'opening_cash', 'expected_cash', 'opened_at', 'closed_at', 'status'])
            ->map(fn (CashierSession $session) => [
                'id' => $session->id, 'cashier_name' => $session->opened_by,
                'opening_cash' => (int) $session->opening_cash,
                'expected_cash' => $session->status === 'open' ? $this->expectedCash($session) : (int) $session->expected_cash,
                'opened_at' => (int) $session->opened_at, 'closed_at' => $session->closed_at,
                'status' => $session->status,
            ])->values();

        return Inertia::render('Pos/Index', [
            'fullscreen' => true,
            'store' => ['id' => (string) $store->id, 'name' => $store->name, 'role' => $membershipRole],
            'products' => $productRows,
            'modifier_groups' => [], // Product-specific groups are attached to each product.
            'active_session' => $activeSession ? [
                'id' => $activeSession->id, 'cashier_name' => $activeSession->opened_by,
                'opening_cash' => (int) $activeSession->opening_cash, 'expected_cash' => (int) $activeSession->expected_cash,
                'opened_at' => (int) $activeSession->opened_at,
            ] : null,
            'device_session_active' => $openSession !== null && $activeSession === null,
            'recent_sessions' => $recentSessions,
            'checkout_settings' => app(StorePosSettingsData::class)->normalizeCheckoutSettings(
                StorePosSettings::query()->where('store_id', $store->id)->value('checkout_settings')
            ),
            'active_vouchers' => DiscountVoucher::query()->where('store_id', $store->id)->where('active', true)->whereNull('deleted_at')
                ->where(fn ($q) => $q->whereNull('starts_at')->orWhere('starts_at', '<=', DisplayTime::nowMs()))
                ->where(fn ($q) => $q->whereNull('ends_at')->orWhere('ends_at', '>=', DisplayTime::nowMs()))
                ->get(['code', 'name', 'discount_type', 'discount_value', 'min_subtotal', 'max_discount']),
        ]);
    }

    public function openSession(Request $request, WriteEntity $writer): RedirectResponse
    {
        $this->authorize('create', CashierSession::class);
        $data = $request->validate([
            'opening_cash' => ['required', 'integer', 'min:0', 'max:'.PHP_INT_MAX],
            'cashier_name' => ['nullable', 'string', 'max:160'],
            'confirm_zero_opening' => ['sometimes', 'boolean'],
        ]);
        if ((int) $data['opening_cash'] === 0 && ! ($data['confirm_zero_opening'] ?? false)) {
            throw ValidationException::withMessages(['opening_cash' => 'Konfirmasi modal awal Rp0 terlebih dahulu.']);
        }
        $store = StoreContext::get() ?? abort(403);
        $role = $this->membershipRole($request->user(), $store->id);
        $cashierName = $role === 'owner' ? trim((string) ($data['cashier_name'] ?? '')) : trim($request->user()->name);
        if ($cashierName === '') throw ValidationException::withMessages(['cashier_name' => 'Nama kasir bertugas wajib diisi.']);

        DB::transaction(function () use ($store, $request, $writer, $cashierName, $data): void {
            Store::query()->whereKey($store->id)->lockForUpdate()->firstOrFail();
            if (CashierSession::query()->whereNull('deleted_at')->where('status', 'open')
                ->where('created_by_user_id', $request->user()->id)->exists()) {
                throw ValidationException::withMessages(['opening_cash' => 'Sesi kasir Anda masih terbuka. Tutup sesi sebelumnya terlebih dahulu.']);
            }
            $openedAt = DisplayTime::nowMs();
            $writer->upsert('cashier_sessions', [
                'opened_at' => $openedAt, 'closed_at' => null,
                'opening_cash' => (int) $data['opening_cash'], 'expected_cash' => (int) $data['opening_cash'],
                'counted_cash' => null, 'difference' => null, 'status' => 'open',
                'opened_by' => $cashierName, 'note' => null,
            ]);
        });

        return back()->with('success', 'Sesi kasir dibuka. Transaksi POS siap dicatat.');
    }

    public function checkout(Request $request, WriteEntity $writer): RedirectResponse
    {
        $this->authorize('create', Sale::class);
        $data = $request->validate([
            'cashier_session_id' => ['required', 'uuid'],
            'customer_name' => ['nullable', 'string', 'max:120'],
            'items' => ['required', 'array', 'min:1', 'max:100'],
            'items.*.qty' => ['required', 'integer', 'min:1', 'max:10000'],
            'items.*.product_id' => ['nullable', 'uuid'],
            'items.*.manual_item' => ['nullable', 'array'],
            'items.*.manual_item.name' => ['required_with:items.*.manual_item', 'string', 'min:1', 'max:160'],
            'items.*.manual_item.price' => ['required_with:items.*.manual_item', 'integer', 'min:1'],
            'items.*.modifier_option_ids' => ['sometimes', 'array', 'max:100'],
            'items.*.modifier_option_ids.*' => ['uuid'],
            'payment_allocations' => ['required', 'array', 'min:1', 'max:4'],
            'payment_allocations.*.method' => ['required', 'in:cash,qris,transfer,edc', 'distinct'],
            'payment_allocations.*.amount' => ['required', 'integer', 'min:1'],
            'discount' => ['sometimes', 'integer', 'min:0'],
            'discount_mode' => ['sometimes', 'in:amount,percentage'],
            'discount_value' => ['sometimes', 'integer', 'min:0'],
            'voucher_code' => ['nullable', 'string', 'max:64'],
            'tax' => ['sometimes', 'integer', 'min:0', 'max:'.PHP_INT_MAX],
            'idempotency_key' => ['required', 'uuid'],
        ]);
        foreach ($data['items'] as $index => $line) {
            if (isset($line['product_id']) === isset($line['manual_item'])) {
                throw ValidationException::withMessages(["items.$index" => 'Pilih satu produk katalog atau input manual.']);
            }
        }

        $store = StoreContext::get() ?? abort(403);
        $user = $request->user();
        $idempotencyKey = $data['idempotency_key'];
        $hashPayload = $data;
        unset($hashPayload['idempotency_key']);
        $requestHash = hash('sha256', json_encode($hashPayload, JSON_THROW_ON_ERROR));
        $existingKey = DB::table('web_pos_idempotency')->where('store_id', $store->id)
            ->where('user_id', $user->id)->where('idempotency_key', $idempotencyKey)->first();
        if ($existingKey) {
            abort_unless(hash_equals($existingKey->request_hash, $requestHash), 409, 'Kunci idempotensi pernah dipakai untuk isi transaksi berbeda.');
            $existing = Sale::query()->whereKey($existingKey->sale_id)->firstOrFail();
            return back()->with('success', "Transaksi {$existing->number} sudah tercatat.")
                ->with('pos_receipt', $this->receiptSnapshot($existingKey));
        }

        DB::transaction(function () use ($store, $user, $data, $writer, $idempotencyKey, $requestHash): void {
            Store::query()->whereKey($store->id)->lockForUpdate()->firstOrFail();
            $existingKey = DB::table('web_pos_idempotency')->where('store_id', $store->id)
                ->where('user_id', $user->id)->where('idempotency_key', $idempotencyKey)->lockForUpdate()->first();
            if ($existingKey) {
                if (! hash_equals($existingKey->request_hash, $requestHash)) {
                    throw ValidationException::withMessages(['idempotency_key' => 'Kunci idempotensi pernah dipakai untuk isi transaksi berbeda.']);
                }
                return;
            }
            $session = CashierSession::query()->whereNull('deleted_at')->whereKey($data['cashier_session_id'])
                ->where('status', 'open')->lockForUpdate()->first();
            if (! $session || (int) $session->created_by_user_id !== (int) $user->id
                || $session->origin_device !== 'web:'.$user->id) {
                throw ValidationException::withMessages(['cashier_session_id' => 'Sesi kasir aktif tidak ditemukan untuk akun ini.']);
            }
            $prepared = $this->prepareItems($data['items']);
            $this->assertStockAvailable($prepared);
            $subtotal = 0;
            foreach ($prepared as $line) {
                if ($subtotal > PHP_INT_MAX - $line['line_total']) {
                    throw ValidationException::withMessages(['items' => 'Subtotal melebihi batas nominal yang didukung.']);
                }
                $subtotal += $line['line_total'];
            }
            $posSettings = StorePosSettings::query()->firstOrCreate(['store_id' => $store->id]);
            $checkoutSettings = app(StorePosSettingsData::class)->normalizeCheckoutSettings($posSettings->checkout_settings);
            $methods = $checkoutSettings['payment_methods'];
            foreach ($data['payment_allocations'] as $allocation) {
                if (! ($methods[$allocation['method']] ?? false)) {
                    throw ValidationException::withMessages(['payment_allocations' => 'Metode pembayaran ini dinonaktifkan oleh Owner.']);
                }
            }
            $mode = $data['discount_mode'] ?? 'amount';
            $value = (int) ($data['discount_value'] ?? $data['discount']);
            if (! isset($data['discount_mode']) && $value > $subtotal) {
                throw ValidationException::withMessages(['discount' => 'Diskon nominal tidak boleh melebihi subtotal.']);
            }
            $voucher = null;
            if (filled($data['voucher_code'] ?? null)) {
                $now = DisplayTime::nowMs();
                $normalizedVoucherCode = mb_strtoupper(trim($data['voucher_code']));
                $voucher = DiscountVoucher::query()->where('store_id', $store->id)->whereNull('deleted_at')
                    ->where('active', true)->whereRaw('upper(code) = ?', [$normalizedVoucherCode])
                    ->where(fn ($q) => $q->whereNull('starts_at')->orWhere('starts_at', '<=', $now))
                    ->where(fn ($q) => $q->whereNull('ends_at')->orWhere('ends_at', '>=', $now))->first();
                if (! $voucher) throw ValidationException::withMessages(['voucher_code' => 'Voucher tidak ditemukan atau sudah tidak berlaku.']);
            }
            $calculated = app(PosCheckoutCalculator::class)->calculate($subtotal, $mode, $value, $checkoutSettings, $voucher?->toArray());
            $discount = $calculated['discount']; $tax = $calculated['tax']; $total = $calculated['total'];
            $allocations = collect($data['payment_allocations'])->map(fn (array $allocation) => [
                'method' => $allocation['method'], 'amount' => (int) $allocation['amount'],
            ])->values()->all();
            $paid = 0;
            foreach ($allocations as $allocation) {
                if ($paid > PHP_INT_MAX - $allocation['amount']) {
                    throw ValidationException::withMessages(['payment_allocations' => 'Total pembayaran terlalu besar.']);
                }
                $paid += $allocation['amount'];
            }
            $changeDue = $paid - $total;
            $cashAmount = collect($allocations)->where('method', 'cash')->sum('amount');
            $nonCashAmount = $paid - $cashAmount;
            if ($paid < $total || $changeDue > $cashAmount || $nonCashAmount > $total) {
                throw ValidationException::withMessages(['payment_allocations' => 'Nominal pembayaran belum menutup total, atau kembalian melebihi pembayaran tunai.']);
            }
            $paymentMethod = count($allocations) > 1 ? 'mixed' : $allocations[0]['method'];
            try {
                SalePaymentAllocation::assertValid([
                    'payment_allocations' => $allocations, 'total' => $total, 'paid' => $paid,
                    'change_due' => $changeDue, 'payment_method' => $paymentMethod, 'status' => 'completed',
                ]);
            } catch (SyncRejection) {
                throw ValidationException::withMessages(['payment_allocations' => 'Rincian pembayaran tidak valid.']);
            }
            $soldAt = DisplayTime::nowMs();
            $number = $this->saleNumber($store->id, $soldAt);
            $saleAttributes = [
                'session_id' => $session->id, 'number' => $number,
                'subtotal' => $subtotal, 'discount' => $discount, 'tax' => $tax, 'total' => $total,
                'discount_mode' => $calculated['discount_mode'], 'discount_value' => $calculated['discount_value'],
                'voucher_code' => $calculated['voucher_code'], 'voucher_discount' => $calculated['voucher_discount'],
                'tax_type' => $calculated['tax_type'], 'tax_rate_bps' => $calculated['tax_rate_bps'],
                'rounding_amount' => $calculated['rounding_amount'],
                'paid' => $paid, 'change_due' => $changeDue, 'payment_method' => $paymentMethod,
                'payment_allocations' => $allocations, 'status' => 'completed', 'open_bill_label' => null,
                'opened_at' => null, 'origin_device_id' => null, 'sold_at' => $soldAt,
                'customer_name' => filled($data['customer_name'] ?? null) ? trim($data['customer_name']) : null,
            ];
            $saleId = (string) Str::uuid();
            $writer->upsert('sales', $saleAttributes, $saleId);
            foreach ($prepared as $line) {
                $writer->upsert('sale_items', [
                    'sale_id' => $saleId, 'product_id' => $line['product_id'],
                    'name_snapshot' => $line['name'], 'price_snapshot' => $line['price'],
                    'qty' => $line['qty'], 'discount' => 0, 'line_total' => $line['line_total'],
                    'origin' => $line['origin'], 'modifiers_snapshot' => $line['modifiers_snapshot'],
                    'modifier_total_snapshot' => $line['modifier_total'],
                ]);
            }
            $categoryId = CashflowCategory::query()->where('type', 'income')->where('is_system', 1)
                ->whereNull('deleted_at')->orderBy('sort_order')->value('id');
            $writer->upsert('cashflow_entries', [
                'category_id' => $categoryId, 'session_id' => $session->id,
                'direction' => 'debit', 'amount' => $total, 'source' => 'sale',
                'source_ref' => $saleId, 'note' => "Penjualan {$number}", 'occurred_at' => $soldAt,
            ]);
            $receiptSnapshot = [
                'id' => $saleId, 'number' => $number, 'sold_at' => $soldAt,
                'customer_name' => $saleAttributes['customer_name'], 'cashier_name' => $session->opened_by,
                'subtotal' => $subtotal, 'discount' => $discount, 'tax' => $tax, 'total' => $total,
                'discount_mode' => $calculated['discount_mode'], 'discount_value' => $calculated['discount_value'],
                'voucher_code' => $calculated['voucher_code'], 'voucher_discount' => $calculated['voucher_discount'],
                'tax_type' => $calculated['tax_type'], 'tax_rate_bps' => $calculated['tax_rate_bps'],
                'rounding_amount' => $calculated['rounding_amount'],
                'paid' => $paid, 'change_due' => $changeDue, 'payment_method' => $paymentMethod,
                'payment_allocations' => $allocations,
                'items' => array_map(fn (array $line) => [
                    'name_snapshot' => $line['name'], 'qty' => $line['qty'],
                    'price_snapshot' => $line['price'], 'modifier_total_snapshot' => $line['modifier_total'],
                    'line_total' => $line['line_total'], 'origin' => $line['origin'],
                    'modifiers_snapshot' => $line['modifiers_snapshot'],
                ], $prepared),
            ];
            DB::table('web_pos_idempotency')->insert([
                'store_id' => $store->id, 'user_id' => $user->id, 'idempotency_key' => $idempotencyKey,
                'request_hash' => $requestHash, 'sale_id' => $saleId,
                'receipt_snapshot' => json_encode($receiptSnapshot, JSON_THROW_ON_ERROR),
                'created_at' => now(), 'updated_at' => now(),
            ]);

            // ApplyChange owns this ledger for cashier roles. Owner/admin can manage cashflow,
            // so their sale cashflow intentionally skips that hook; apply same stock ledger here.
            if ($user->can('cashflow.manage')) {
                $this->applyStockForPrivilegedActor($prepared, $saleId, $writer, $store->id);
                foreach ($prepared as $line) {
                    if ($line['origin'] !== 'manual') continue;
                    $writer->upsert('products', [
                        'category_id' => null, 'name' => $line['name'], 'sku' => null, 'barcode' => null,
                        'barcode_type' => 'EAN13', 'price' => $line['price'], 'cost' => 0,
                        'track_stock' => 0, 'stock' => 0, 'image_path' => null, 'active' => 1,
                    ], $line['product_id']);
                }
            }
        });

        $savedKey = DB::table('web_pos_idempotency')->where('store_id', $store->id)
            ->where('user_id', $user->id)->where('idempotency_key', $idempotencyKey)->first();
        abort_unless($savedKey, 500, 'Snapshot struk tidak ditemukan setelah transaksi tersimpan.');
        $receipt = $this->receiptSnapshot($savedKey);
        return back()->with('success', 'Transaksi berhasil disimpan dan stok outlet diperbarui.')
            ->with('pos_receipt', $receipt);
    }

    /** @return array<string,mixed> */
    private function receiptSnapshot(object $idempotencyRow): array
    {
        // Verify tenant ownership before exposing receipt data through shared Inertia flash.
        Sale::query()->whereKey($idempotencyRow->sale_id)->firstOrFail();
        $snapshot = json_decode((string) ($idempotencyRow->receipt_snapshot ?? ''), true);
        abort_unless(is_array($snapshot) && isset($snapshot['id'], $snapshot['number'], $snapshot['items']), 409,
            'Snapshot struk tidak tersedia untuk transaksi ini.');
        return $snapshot;
    }

    public function closeSession(Request $request, WriteEntity $writer): RedirectResponse
    {
        $data = $request->validate([
            'cashier_session_id' => ['required', 'uuid'],
            'counted_cash' => ['required', 'integer', 'min:0', 'max:'.PHP_INT_MAX],
            'confirm_close' => ['required', 'accepted'],
        ]);
        $session = CashierSession::query()->whereKey($data['cashier_session_id'])->firstOrFail();
        $this->authorize('close', $session);
        $store = StoreContext::get() ?? abort(403);
        $request->user()->cannot('pos.use') && abort(403);

        DB::transaction(function () use ($store, $request, $writer, $data): void {
            Store::query()->whereKey($store->id)->lockForUpdate()->firstOrFail();
            $session = CashierSession::query()->whereNull('deleted_at')->whereKey($data['cashier_session_id'])->lockForUpdate()->firstOrFail();
            $this->authorize('close', $session);
            if ($session->status !== 'open') throw ValidationException::withMessages(['cashier_session_id' => 'Sesi kasir sudah ditutup.']);
            $expected = $this->expectedCash($session);
            $counted = (int) $data['counted_cash'];
            $closedAt = max(DisplayTime::nowMs(), (int) $session->updated_at + 1);
            $writer->upsert('cashier_sessions', [
                'opened_at' => (int) $session->opened_at, 'closed_at' => $closedAt,
                'opening_cash' => (int) $session->opening_cash, 'expected_cash' => $expected,
                'counted_cash' => $counted, 'difference' => $counted - $expected,
                'status' => 'closed', 'opened_by' => $session->opened_by, 'note' => $session->note,
            ], $session->id);
        });

        return back()->with('success', 'Sesi kasir ditutup. Rangkuman kas tersimpan.');
    }

    /** @param list<array<string,mixed>> $items @return list<array<string,mixed>> */
    private function prepareItems(array $items): array
    {
        $prepared = [];
        foreach ($items as $index => $line) {
            $qty = (int) $line['qty'];
            if (isset($line['manual_item'])) {
                if (! empty($line['modifier_option_ids'])) throw ValidationException::withMessages(["items.$index" => 'Input manual belum mendukung variasi.']);
                $productId = (string) Str::uuid();
                $name = trim($line['manual_item']['name']);
                $price = (int) $line['manual_item']['price'];
                if ($name === '' || $price > intdiv(PHP_INT_MAX, $qty)) {
                    throw ValidationException::withMessages(["items.$index.manual_item" => 'Nama atau nominal input manual tidak valid.']);
                }
                $prepared[] = [
                    'product_id' => $productId, 'name' => $name, 'price' => $price, 'qty' => $qty,
                    'line_total' => $price * $qty, 'origin' => 'manual',
                    'modifiers_snapshot' => [], 'modifier_total' => 0, 'track_stock' => false,
                ];
                continue;
            }
            $product = Product::query()->whereNull('deleted_at')->where('active', 1)
                ->whereKey($line['product_id'])->lockForUpdate()->first();
            if (! $product) throw ValidationException::withMessages(["items.$index.product_id" => 'Produk tidak aktif atau bukan milik outlet ini.']);
            $selectedIds = array_values(array_unique($line['modifier_option_ids'] ?? []));
            $usages = ProductModifierGroup::query()->where('product_id', $product->id)->whereNull('deleted_at')->get()->keyBy('modifier_group_id');
            $groups = ModifierGroup::query()->whereIn('id', $usages->keys())->where('active', true)->whereNull('deleted_at')->get()->keyBy('id');
            $options = ModifierOption::query()->whereIn('id', $selectedIds)->where('active', true)->whereNull('deleted_at')->get()->keyBy('id');
            if ($options->count() !== count($selectedIds)) throw ValidationException::withMessages(["items.$index.modifier_option_ids" => 'Pilihan variasi tidak valid.']);
            $snapshot = []; $counts = []; $modifierTotal = 0;
            foreach ($options as $option) {
                $group = $groups->get($option->group_id); $usage = $usages->get($option->group_id);
                if (! $group || ! $usage) throw ValidationException::withMessages(["items.$index.modifier_option_ids" => 'Variasi tidak tersedia untuk produk ini.']);
                $counts[$group->id] = ($counts[$group->id] ?? 0) + 1;
                if ($modifierTotal > PHP_INT_MAX - (int) $option->price_delta) {
                    throw ValidationException::withMessages(["items.$index.modifier_option_ids" => 'Total variasi terlalu besar.']);
                }
                $modifierTotal += (int) $option->price_delta;
                $snapshot[] = ['group_id' => $group->id, 'option_id' => $option->id, 'group_name' => $group->name,
                    'option_name' => $option->name, 'price_delta' => (int) $option->price_delta];
            }
            foreach ($usages as $groupId => $usage) {
                $group = $groups->get($groupId);
                if (! $group) continue;
                $count = $counts[$groupId] ?? 0;
                if ($count < (int) $usage->min_select || $count > (int) $usage->max_select || ($usage->required && $count === 0)) {
                    throw ValidationException::withMessages(["items.$index.modifier_option_ids" => "Pilihan variasi {$group->name} belum memenuhi ketentuan."]);
                }
            }
            if ((int) $product->price > PHP_INT_MAX - $modifierTotal
                || ((int) $product->price + $modifierTotal) > intdiv(PHP_INT_MAX, $qty)) {
                throw ValidationException::withMessages(["items.$index" => 'Nilai item terlalu besar.']);
            }
            $priceWithModifiers = (int) $product->price + $modifierTotal;
            $prepared[] = [
                'product_id' => $product->id, 'name' => $product->name, 'price' => (int) $product->price,
                'qty' => $qty, 'line_total' => $priceWithModifiers * $qty, 'origin' => 'catalog',
                'modifiers_snapshot' => $snapshot, 'modifier_total' => $modifierTotal,
                'track_stock' => (bool) $product->track_stock, 'stock' => (int) $product->stock,
            ];
        }
        return $prepared;
    }

    /** @param list<array<string,mixed>> $prepared */
    private function assertStockAvailable(array $prepared): void
    {
        $requested = [];
        foreach ($prepared as $line) {
            if (! $line['track_stock']) continue;
            $requested[$line['product_id']] = ($requested[$line['product_id']] ?? 0) + $line['qty'];
        }
        foreach ($requested as $productId => $qty) {
            $product = Product::query()->whereNull('deleted_at')->lockForUpdate()->find($productId);
            if (! $product || (int) $product->stock < $qty) {
                throw ValidationException::withMessages(['items' => 'Stok produk berubah atau tidak mencukupi. Muat ulang katalog sebelum checkout.']);
            }
        }
    }

    /** @param list<array<string,mixed>> $prepared */
    private function applyStockForPrivilegedActor(array $prepared, string $saleId, WriteEntity $writer, int $storeId): void
    {
        $requested = [];
        foreach ($prepared as $line) {
            if (! $line['track_stock']) continue;
            $requested[$line['product_id']] = ($requested[$line['product_id']] ?? 0) + $line['qty'];
        }
        foreach ($requested as $productId => $qty) {
            $product = Product::query()->whereNull('deleted_at')->lockForUpdate()->find($productId);
            if (! $product || (int) $product->stock < $qty) throw ValidationException::withMessages(['items' => 'Stok produk tidak mencukupi.']);
            $writer->upsert('products', ['stock' => (int) $product->stock - $qty], $productId);
            DB::table('cashier_sale_stock_movements')->insert([
                'store_id' => $storeId, 'sale_id' => $saleId, 'product_id' => $productId,
                'qty' => $qty, 'applied_at' => DisplayTime::nowMs(),
            ]);
        }
    }

    private function expectedCash(CashierSession $session): int
    {
        $cashSales = (int) Sale::query()->where('session_id', $session->id)->whereIn('status', ['completed', 'void'])
            ->whereNull('deleted_at')->get()->sum(fn (Sale $sale) => $sale->netCashTender());
        $voidCashReturned = (int) SaleVoid::query()->where('store_id', StoreContext::id())
            ->whereHas('sale', fn ($query) => $query->where('session_id', $session->id))
            ->where('voided_at', '<=', DisplayTime::nowMs())->sum('cash_returned_amount');
        $manualIn = (int) CashflowEntry::query()->where('session_id', $session->id)->where('source', 'manual')
            ->where('direction', 'debit')->whereNull('deleted_at')->sum('amount');
        $manualOut = (int) CashflowEntry::query()->where('session_id', $session->id)->where('source', 'manual')
            ->where('direction', 'credit')->whereNull('deleted_at')->sum('amount');
        $cashRefunds = (int) SaleRefund::query()->join('cashflow_entries', 'cashflow_entries.id', '=', 'sale_refunds.cashflow_entry_id')
            ->where('sale_refunds.store_id', StoreContext::id())->where('sale_refunds.method', 'cash')
            ->where('cashflow_entries.session_id', $session->id)->where('cashflow_entries.direction', 'credit')
            ->whereNull('cashflow_entries.deleted_at')->sum('sale_refunds.amount');
        return (int) $session->opening_cash + $cashSales + $manualIn - $manualOut - $cashRefunds - $voidCashReturned;
    }

    private function saleNumber(int $storeId, int $timestamp): string
    {
        do {
            $number = 'POS-WEB-'.gmdate('Ymd-His', (int) floor($timestamp / 1000)).'-'.strtoupper(Str::random(4));
        } while (Sale::withoutGlobalScope(StoreScope::class)->where('store_id', $storeId)->where('number', $number)->exists());
        return $number;
    }

    private function membershipRole(User $user, int $storeId): string
    {
        return (string) $user->stores()->whereKey($storeId)->value('store_user.role');
    }
}
