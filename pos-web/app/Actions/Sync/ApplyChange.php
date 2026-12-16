<?php

namespace App\Actions\Sync;

use App\Models\CashflowCategory;
use App\Models\CashflowEntry;
use App\Models\Product;
use App\Models\ModifierGroup;
use App\Models\ModifierOption;
use App\Models\ProductModifierGroup;
use App\Models\Sale;
use App\Models\SaleItem;
use App\Models\Scopes\StoreScope;
use App\Models\SyncModel;
use App\Support\DisplayTime;
use App\Support\SalePaymentAllocation;
use App\Support\StoreContext;
use App\Sync\RejectReason;
use App\Sync\SyncRejection;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

/**
 * Meng-apply SATU ChangeEnvelope ke DB (dalam scope toko aktif). Aturan:
 * upsert-by-id, Last-Write-Wins by updated_at, delete = tombstone, media base64
 * → storage. Melempar SyncRejection kalau tidak bisa di-apply.
 * Lihat kontrak: docs/api-contract.md §3.4.
 */
class ApplyChange
{
    /** @var array<string,list<string>> cache kolom per tabel */
    private static array $columnCache = [];

    public function __construct(private readonly StoreMediaPayload $media) {}

    /**
     * @param  array{id:string,entity:string,entityId?:string,op:string,payload:array,createdAt?:int}  $envelope
     *
     * @throws SyncRejection
     */
    public function handle(array $envelope, ?string $originDevice = null): void
    {
        // The request may have passed the store middleware just before a hard
        // reset. Serialize against the destructive transaction and reject any
        // in-flight write to the archived old store ID at write time.
        $storeId = StoreContext::id();
        if ($storeId !== null) {
            if (DB::connection()->getDriverName() === 'sqlite') {
                // SQLite ignores FOR UPDATE; a no-op write serializes with lifecycle operations.
                DB::table('stores')->where('id', $storeId)
                    ->update(['archived_at' => DB::raw('archived_at')]);
                $activeStore = DB::table('stores')->where('id', $storeId)->whereNull('archived_at')->exists();
            } else {
                $activeStore = DB::table('stores')->where('id', $storeId)->lockForUpdate()
                    ->whereNull('archived_at')->exists();
            }
            if (! $activeStore) {
                throw new SyncRejection(RejectReason::Forbidden);
            }
        }

        $entity = $envelope['entity'] ?? '';
        $op = $envelope['op'] ?? '';
        $payload = $envelope['payload'] ?? [];

        if (in_array($entity, (array) config('sync.device_local'), true)) {
            throw new SyncRejection(RejectReason::ForbiddenEntity);
        }

        /** @var class-string<SyncModel>|null $modelClass */
        $modelClass = config("sync.entities.$entity");
        if (! $modelClass) {
            throw new SyncRejection(RejectReason::UnknownEntity);
        }

        $id = $payload['id'] ?? null;
        if (! is_string($id) || $id === '') {
            throw new SyncRejection(RejectReason::InvalidPayload);
        }

        $existing = $modelClass::query()->find($id);

        if ($op === 'delete') {
            $this->assertOpenBillOrigin($entity, $existing, $originDevice);
            $this->applyDelete($modelClass, $existing, $id, $payload, $originDevice);

            return;
        }

        if ($op !== 'insert' && $op !== 'update') {
            throw new SyncRejection(RejectReason::InvalidPayload);
        }

        // Exact delivery retry is idempotent. Cashier sale-ledger rows trigger
        // stock movement once; repeated delivery must not deduct a second time.
        if ($entity === 'cashflow_entries'
            && $op === 'insert'
            && $existing instanceof CashflowEntry
            && ! (Auth::user()?->can('cashflow.manage') ?? false)
            && $this->isExactCashierSaleCashflowReplay($existing, $payload, $originDevice)) {
            return;
        }

        $this->assertOpenBillOrigin($entity, $existing, $originDevice);
        $this->applyUpsert($modelClass, $entity, $existing, $id, $payload, $originDevice);
    }

    private function applyDelete(string $modelClass, ?SyncModel $existing, string $id, array $payload, ?string $originDevice): void
    {
        $deletedAt = (int) ($payload['deleted_at'] ?? $payload['updated_at'] ?? 0);
        if ($deletedAt <= 0) {
            throw new SyncRejection(RejectReason::InvalidPayload);
        }

        if ($existing === null) {
            // Tombstone untuk row yang belum pernah kita lihat (urutan sync bebas).
            $model = new $modelClass;
            $model->id = $id;
            $model->origin_device = $originDevice;
            $model->created_at = $deletedAt;
            $model->updated_at = $deletedAt;
            $model->deleted_at = $deletedAt;
            $model->sync_version = 0;
            // Some synced entities have required domain columns even though a
            // delete may arrive before its insert. Keep the tombstone valid
            // without making it visible as an active category.
            if ($model instanceof CashflowCategory) {
                $model->name = '[deleted]';
                $model->type = 'expense';
            }
            $model->save();
            $this->tombstoneModifierChildren($modelClass, $id, $deletedAt);

            return;
        }

        if ($deletedAt <= (int) $existing->updated_at) {
            throw new SyncRejection(RejectReason::Stale);
        }

        $this->tombstoneModifierChildren($modelClass, $id, $deletedAt);
        $existing->deleted_at = $deletedAt;
        $existing->updated_at = $deletedAt;
        $existing->sync_version = (int) $existing->sync_version + 1;
        $existing->save();
    }

    /**
     * Modifier relations are sync entities too. A parent tombstone must make
     * its active children disappear on every device; SQL cascade alone would
     * hard-delete history without producing pullable tombstones.
     */
    private function tombstoneModifierChildren(string $modelClass, string $id, int $deletedAt): void
    {
        $children = match ($modelClass) {
            Product::class => ProductModifierGroup::query()->where('product_id', $id),
            ModifierGroup::class => ProductModifierGroup::query()->where('modifier_group_id', $id),
            default => null,
        };

        if ($children !== null) {
            $children->whereNull('deleted_at')->get()->each(
                fn (ProductModifierGroup $mapping) => $this->tombstoneModifierRow($mapping, $deletedAt),
            );
        }

        if ($modelClass === ModifierGroup::class) {
            ModifierOption::query()->where('group_id', $id)->whereNull('deleted_at')->get()->each(
                fn (ModifierOption $option) => $this->tombstoneModifierRow($option, $deletedAt),
            );
        }
    }

    private function tombstoneModifierRow(SyncModel $row, int $deletedAt): void
    {
        $timestamp = max($deletedAt, (int) $row->updated_at + 1);
        $row->deleted_at = $timestamp;
        $row->updated_at = $timestamp;
        $row->sync_version = (int) $row->sync_version + 1;
        $row->save();
    }

    private function applyUpsert(string $modelClass, string $entity, ?SyncModel $existing, string $id, array $payload, ?string $originDevice): void
    {
        if ($entity === 'sales') {
            SalePaymentAllocation::assertValid($payload);
        }

        $updatedAt = (int) ($payload['updated_at'] ?? 0);
        if ($updatedAt <= 0) {
            throw new SyncRejection(RejectReason::InvalidPayload);
        }

        if ($existing !== null && $updatedAt <= (int) $existing->updated_at) {
            throw new SyncRejection(RejectReason::Stale);
        }

        $attrs = $this->pickColumns($modelClass, $payload);

        // Never trust attribution supplied by a client. Existing historical
        // rows keep their null/known creator; new synced rows are stamped from
        // the authenticated request.
        if (in_array($entity, ['sales', 'sale_items', 'cashier_sessions', 'cashflow_entries'], true)) {
            unset($attrs['created_by_user_id']);
            if ($existing === null && Auth::id() !== null) {
                $attrs['created_by_user_id'] = Auth::id();
            }
        }

        // The default "Penjualan" category is device-local in APK builds and
        // its UUID is not guaranteed to exist on the server. Resolve the
        // canonical server category (or leave uncategorized) for cashier sales.
        $isCashierSaleCashflow = $entity === 'cashflow_entries'
            && ($payload['source'] ?? null) === 'sale'
            && ($payload['direction'] ?? null) === 'debit'
            && ! (Auth::user()?->can('cashflow.manage') ?? false);
        if ($isCashierSaleCashflow) {
            $attrs['category_id'] = CashflowCategory::query()
                ->where('type', 'income')
                ->where('is_system', 1)
                ->whereNull('deleted_at')
                ->orderBy('sort_order')
                ->value('id');
        }

        if ($entity === 'media') {
            $attrs = $this->handleMedia($id, $payload, $attrs);
        }
        if ($entity === 'sale_items') {
            if ($existing === null || array_key_exists('modifiers_snapshot', $payload)) {
                $attrs['modifiers_snapshot'] = $this->normalizeModifierSnapshot($payload['modifiers_snapshot'] ?? []);
            }
        }
        if ($entity === 'sale_items' && $existing === null) {
            $attrs['modifier_total_snapshot'] = $payload['modifier_total_snapshot'] ?? 0;
        }

        // store_id, sync_version, origin_device dikelola server — jangan dari payload.
        unset($attrs['store_id'], $attrs['sync_version']);
        if ($entity === 'sales' && $existing !== null) {
            unset($attrs['origin_device_id']);
        }

        $model = $existing ?? new $modelClass;
        $model->forceFill($attrs);
        $model->id = $id;
        $model->origin_device = $originDevice ?? $model->origin_device;
        $model->sync_version = $existing ? (int) $existing->sync_version + 1 : 0;
        $model->save();

        if ($isCashierSaleCashflow && $model instanceof CashflowEntry && $existing === null) {
            $this->applyCashierSaleStock($model, $originDevice);
        }
    }

    /**
     * A cashier's completed sale and its item snapshots are the source of
     * truth for stock. This server-side ledger is applied only when the
     * matching automatic cashflow row arrives, after the sale's final items.
     * The surrounding PushChanges transaction keeps entry + stock + ledger
     * atomic; unique(store,sale,product) rows make retry exactly-once.
     */
    private function applyCashierSaleStock(CashflowEntry $entry, ?string $originDevice): void
    {
        $actorId = Auth::id();
        if ($actorId === null || ! is_string($originDevice) || $originDevice === '') {
            throw new SyncRejection(RejectReason::Forbidden);
        }

        $sale = Sale::query()->lockForUpdate()->find($entry->source_ref);
        if (! $sale
            || (int) $sale->created_by_user_id !== (int) $actorId
            || $sale->origin_device !== $originDevice
            || $sale->status !== 'completed'
            || $sale->deleted_at !== null
            || $entry->direction !== 'debit'
            || (int) $entry->amount !== (int) $sale->total
            || (int) $entry->occurred_at !== (int) $sale->sold_at
            || $entry->session_id !== $sale->session_id
            || $entry->note !== "Penjualan {$sale->number}") {
            throw new SyncRejection(RejectReason::Forbidden);
        }

        $items = SaleItem::query()
            ->where('sale_id', $sale->id)
            ->whereNull('deleted_at')
            ->lockForUpdate()
            ->get();

        if ($items->isEmpty()
            || $items->contains(fn (SaleItem $item) => (int) $item->created_by_user_id !== (int) $actorId
                || ! in_array($item->origin, ['catalog', 'manual'], true)
                || (int) $item->qty < 1
                || (int) $item->price_snapshot < 0
                || (int) $item->discount < 0
                || (int) $item->modifier_total_snapshot < 0
                || (int) $item->price_snapshot > PHP_INT_MAX - (int) $item->modifier_total_snapshot
                || ((int) $item->price_snapshot + (int) $item->modifier_total_snapshot) > intdiv(PHP_INT_MAX, max(1, (int) $item->qty))
                || (int) $item->line_total !== (((int) $item->price_snapshot + (int) $item->modifier_total_snapshot) * (int) $item->qty - (int) $item->discount)
                || (int) $item->line_total < 0)
            || (int) $items->sum('line_total') !== (int) $sale->subtotal
            || (int) $sale->subtotal - (int) $sale->discount + (int) $sale->tax + (int) ($sale->rounding_amount ?? 0) !== (int) $sale->total) {
            throw new SyncRejection(RejectReason::InvalidPayload);
        }

        // Manual cart lines do not become catalog products while they are an
        // Open Bill. Promote them only here, after the completed sale and its
        // exact payment ledger have passed validation inside this transaction.
        $this->promotePaidManualItems($sale, $items, $originDevice);

        /** @var array<string,array{qty:int,items:list<SaleItem>}> $quantities */
        $quantities = [];
        foreach ($items as $item) {
            $this->assertCashierModifierSnapshot($item);
            if (! is_string($item->product_id) || $item->product_id === '') {
                $this->recordCashierStockConflict($sale, $item, 'product_id_missing');

                continue;
            }

            $quantities[$item->product_id] ??= ['qty' => 0, 'items' => []];
            $quantities[$item->product_id]['qty'] += (int) $item->qty;
            $quantities[$item->product_id]['items'][] = $item;
        }

        foreach ($quantities as $productId => $group) {
            $qty = $group['qty'];
            if ($qty < 1) {
                throw new SyncRejection(RejectReason::InvalidPayload);
            }

            $product = Product::query()
                ->whereNull('deleted_at')
                ->lockForUpdate()
                ->find($productId);
            if (! $product || (int) $product->store_id !== (int) StoreContext::id()) {
                $outsideScope = Product::withoutGlobalScope(StoreScope::class)->whereKey($productId)->first();
                $reason = $outsideScope && (int) $outsideScope->store_id !== (int) StoreContext::id()
                    ? 'product_other_store'
                    : ($outsideScope?->deleted_at !== null ? 'product_deleted' : 'product_missing');
                foreach ($group['items'] as $item) {
                    $this->recordCashierStockConflict($sale, $item, $reason);
                }

                continue;
            }

            // Non-stock items stay out of inventory. Existing ledger row must
            // match exactly; never recalculate an already applied sale.
            if (! $product->track_stock) {
                continue;
            }

            $movement = DB::table('cashier_sale_stock_movements')
                ->where('store_id', StoreContext::id())
                ->where('sale_id', $sale->id)
                ->where('product_id', $product->id)
                ->lockForUpdate()
                ->first();

            if ($movement) {
                if ((int) $movement->qty !== $qty) {
                    throw new SyncRejection(RejectReason::Forbidden);
                }

                continue;
            }

            $appliedAt = max(DisplayTime::nowMs(), (int) $product->updated_at + 1);
            $product->stock = (int) $product->stock - $qty;
            // Keep server cursor strictly newer so a cashier pulls its
            // authoritative stock after the local, non-outboxed decrement.
            $product->updated_at = $appliedAt;
            $product->sync_version = (int) $product->sync_version + 1;
            $product->save();

            DB::table('cashier_sale_stock_movements')->insert([
                'store_id' => StoreContext::id(),
                'sale_id' => $sale->id,
                'product_id' => $product->id,
                'qty' => $qty,
                'applied_at' => $appliedAt,
            ]);
        }
    }

    /** @param \Illuminate\Support\Collection<int,SaleItem> $items */
    private function promotePaidManualItems(Sale $sale, $items, string $originDevice): void
    {
        foreach ($items->where('origin', 'manual') as $item) {
            if (! is_string($item->product_id) || ! Str::isUuid($item->product_id)
                || trim((string) $item->name_snapshot) === ''
                || (int) $item->price_snapshot < 0
                || ($item->modifiers_snapshot ?? []) !== []
                || (int) $item->modifier_total_snapshot !== 0) {
                throw new SyncRejection(RejectReason::InvalidPayload);
            }

            $existing = Product::withoutGlobalScope(StoreScope::class)->whereKey($item->product_id)->first();
            if ($existing !== null) {
                if ((int) $existing->store_id !== (int) $sale->store_id
                    || $existing->deleted_at !== null
                    || mb_strtolower(trim($existing->name)) !== mb_strtolower(trim($item->name_snapshot))
                    || (int) $existing->price !== (int) $item->price_snapshot) {
                    throw new SyncRejection(RejectReason::ForbiddenEntity);
                }

                continue;
            }

            $timestamp = DisplayTime::nowMs();
            $product = new Product;
            $product->forceFill([
                'name' => trim($item->name_snapshot),
                'sku' => null,
                'barcode' => null,
                'price' => (int) $item->price_snapshot,
                'cost' => 0,
                'track_stock' => 0,
                'stock' => 0,
                'image_path' => null,
                'active' => 1,
                'created_at' => $timestamp,
                'updated_at' => $timestamp,
                'deleted_at' => null,
                'sync_version' => 0,
            ]);
            $product->id = $item->product_id;
            $product->origin_device = $originDevice;
            $product->save();
        }
    }

    /** Validate selected UUIDs and prices against tenant-scoped catalog, never cashier-supplied names/prices. */
    private function assertCashierModifierSnapshot(SaleItem $item): void
    {
        $rawSnapshot = $item->getRawOriginal('modifiers_snapshot');
        $selections = $this->normalizeModifierSnapshot($rawSnapshot ?? [], allowLegacyDoubleEncoding: true);
        if (count($selections) > 100) {
            throw new SyncRejection(RejectReason::InvalidPayload);
        }

        // Older APKs could send a JSON string into this array-cast column,
        // leaving a double-encoded JSON string behind. Canonicalize only this
        // representation; saveQuietly preserves all financial and sync fields.
        if (! $this->isCanonicalModifierSnapshot($rawSnapshot, $selections)) {
            $item->modifiers_snapshot = $selections;
            $item->saveQuietly();
        }

        $product = Product::query()->whereNull('deleted_at')->find($item->product_id);
        // Historical sales may reference deleted products; no modifiers or surcharge allowed then.
        if (! $product) {
            if ($selections !== [] || (int) $item->modifier_total_snapshot !== 0) {
                throw new SyncRejection(RejectReason::InvalidPayload);
            }

            return;
        }
        // Base price is an immutable cashier-side sale snapshot, not current
        // catalog state. A cashier can be offline for an hour while Owner
        // changes price; rejecting the old snapshot here would orphan a paid
        // sale before its cashflow/stock ledger is applied. Keep current-price
        // verification for modifier-priced lines until the server has a
        // trusted catalog-version history for offline modifier selections.
        // Legacy and unmodified lines retain their original snapshot price.
        if (($selections !== [] || (int) $item->modifier_total_snapshot !== 0)
            && (int) $item->price_snapshot !== (int) $product->price) {
            throw new SyncRejection(RejectReason::InvalidPayload);
        }
        $usages = ProductModifierGroup::query()->where('product_id', $product->id)
            ->whereNull('deleted_at')->get()->keyBy('modifier_group_id');
        $counts = [];
        $total = 0;
        $seen = [];
        foreach ($selections as $choice) {
            if (! is_array($choice) || ! is_string($choice['group_id'] ?? null)
                || ! is_string($choice['option_id'] ?? null)
                || ! is_string($choice['group_name'] ?? null)
                || ! is_string($choice['option_name'] ?? null)
                || ! is_int($choice['price_delta'] ?? null)
                || isset($seen[$choice['option_id']])) {
                throw new SyncRejection(RejectReason::InvalidPayload);
            }
            $seen[$choice['option_id']] = true;
            $usage = $usages->get($choice['group_id']);
            $group = ModifierGroup::query()->whereNull('deleted_at')->where('active', true)
                ->find($choice['group_id']);
            $option = ModifierOption::query()->whereNull('deleted_at')->where('active', true)
                ->find($choice['option_id']);
            if (! $usage || ! $group || ! $option || $option->group_id !== $group->id
                || $choice['price_delta'] !== (int) $option->price_delta
                || $choice['group_name'] !== $group->name
                || $choice['option_name'] !== $option->name
                || (int) $option->price_delta > PHP_INT_MAX - $total) {
                throw new SyncRejection(RejectReason::InvalidPayload);
            }
            $total += (int) $option->price_delta;
            $counts[$group->id] = ($counts[$group->id] ?? 0) + 1;
        }
        foreach ($usages as $groupId => $usage) {
            $count = $counts[$groupId] ?? 0;
            if ($count < (int) $usage->min_select || $count > (int) $usage->max_select
                || ($usage->required && $count === 0)) {
                throw new SyncRejection(RejectReason::InvalidPayload);
            }
        }
        if ($total !== (int) $item->modifier_total_snapshot) {
            throw new SyncRejection(RejectReason::InvalidPayload);
        }
    }

    /**
     * Decode only JSON list snapshots. Associative objects, malformed JSON,
     * and scalar values remain invalid; no modifier or price data is inferred.
     *
     * @return list<mixed>
     */
    private function normalizeModifierSnapshot(mixed $value, bool $allowLegacyDoubleEncoding = false): array
    {
        if ($value === null) {
            return [];
        }

        if (is_array($value)) {
            if (! array_is_list($value)) {
                throw new SyncRejection(RejectReason::InvalidPayload);
            }

            return $value;
        }

        if (! is_string($value)) {
            throw new SyncRejection(RejectReason::InvalidPayload);
        }

        try {
            $decoded = json_decode($value, false, 512, JSON_THROW_ON_ERROR);
        } catch (\JsonException) {
            throw new SyncRejection(RejectReason::InvalidPayload);
        }

        if ($allowLegacyDoubleEncoding && is_string($decoded)) {
            try {
                $decoded = json_decode($decoded, false, 512, JSON_THROW_ON_ERROR);
            } catch (\JsonException) {
                throw new SyncRejection(RejectReason::InvalidPayload);
            }
        }

        if (! is_array($decoded) || ! array_is_list($decoded)) {
            throw new SyncRejection(RejectReason::InvalidPayload);
        }

        try {
            $snapshot = json_decode($value, true, 512, JSON_THROW_ON_ERROR);
            if ($allowLegacyDoubleEncoding && is_string($snapshot)) {
                $snapshot = json_decode($snapshot, true, 512, JSON_THROW_ON_ERROR);
            }
        } catch (\JsonException) {
            throw new SyncRejection(RejectReason::InvalidPayload);
        }

        if (! is_array($snapshot) || ! array_is_list($snapshot)) {
            throw new SyncRejection(RejectReason::InvalidPayload);
        }

        return $snapshot;
    }

    /** @param list<mixed> $snapshot */
    private function isCanonicalModifierSnapshot(mixed $rawSnapshot, array $snapshot): bool
    {
        if (! is_string($rawSnapshot)) {
            return false;
        }

        try {
            $decoded = json_decode($rawSnapshot, true, 512, JSON_THROW_ON_ERROR);
        } catch (\JsonException) {
            return false;
        }

        return is_array($decoded) && array_is_list($decoded) && $decoded === $snapshot;
    }

    private function recordCashierStockConflict(Sale $sale, SaleItem $item, string $reason): void
    {
        DB::table('cashier_stock_conflicts')->insertOrIgnore([
            'store_id' => StoreContext::id(),
            'sale_id' => $sale->id,
            'sale_item_id' => $item->id,
            'product_id' => $item->product_id,
            'product_name' => $item->name_snapshot,
            'reason' => $reason,
            'qty' => (int) $item->qty,
            'sale_number' => $sale->number,
            'recorded_at' => DisplayTime::nowMs(),
        ]);
    }

    /** Verify exact retry after normalization of device-local category id. */
    private function isExactCashierSaleCashflowReplay(CashflowEntry $existing, array $payload, ?string $originDevice): bool
    {
        if ($existing->deleted_at !== null
            || $existing->source !== 'sale'
            || $existing->direction !== 'debit'
            || $existing->origin_device !== $originDevice
            || (int) $existing->created_by_user_id !== (int) Auth::id()) {
            return false;
        }

        foreach ([
            'session_id', 'direction', 'amount', 'source', 'source_ref',
            'note', 'occurred_at', 'created_at', 'updated_at',
        ] as $field) {
            if (! array_key_exists($field, $payload)
                || (string) $existing->{$field} !== (string) $payload[$field]) {
                return false;
            }
        }

        return true;
    }

    private function assertOpenBillOrigin(string $entity, ?SyncModel $existing, ?string $originDevice): void
    {
        if ($entity !== 'sales' || $existing === null || $existing->status !== 'open') {
            return;
        }

        if (! is_string($originDevice) || $existing->origin_device_id !== $originDevice) {
            throw new SyncRejection(RejectReason::Forbidden);
        }
    }

    /** Ambil hanya key payload yang benar-benar kolom tabel (buang dirty/remote_id/dll). */
    private function pickColumns(string $modelClass, array $payload): array
    {
        $table = (new $modelClass)->getTable();
        $columns = self::$columnCache[$table] ??= Schema::getColumnListing($table);

        return array_intersect_key($payload, array_flip($columns));
    }

    private function handleMedia(string $id, array $payload, array $attrs): array
    {
        $data = $payload['data'] ?? null;
        if (is_string($data) && $data !== '') {
            if (strlen($data) > (int) config('sync.media_max_bytes') || base64_decode($data, true) === false) {
                throw new SyncRejection(RejectReason::InvalidPayload);
            }
            $attrs['remote_url'] = $this->media->handle($id, $data, (string) ($payload['mime'] ?? 'image/jpeg'));
            $attrs['data'] = null; // byte pindah ke storage; DB tak menyimpan base64
        } elseif ($data !== null && $data !== '') {
            throw new SyncRejection(RejectReason::InvalidPayload);
        }

        return $attrs;
    }
}
