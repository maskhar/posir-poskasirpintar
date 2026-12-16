<?php

namespace App\Actions\Sync;

use App\Models\CashflowEntry;
use App\Models\CashierSession;
use App\Models\Product;
use App\Models\Sale;
use App\Models\SaleItem;
use App\Models\SaleRefund;
use App\Models\SaleVoid;
use App\Models\SyncModel;
use App\Support\DisplayTime;
use App\Support\SalePaymentAllocation;
use App\Support\StoreContext;
use App\Sync\RejectReason;
use App\Sync\SyncRejection;
use Carbon\Carbon;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Meng-apply batch ChangeEnvelope → PushResult. Tiap envelope diproses dalam
 * transaksi terpisah: satu gagal tidak membatalkan yang lain. Key acked/rejected
 * = envelope.id (outbox row id). Lihat kontrak: docs/api-contract.md §3.
 */
class PushChanges
{
    public function __construct(private readonly ApplyChange $apply) {}

    /**
     * @param  array<int,array>  $changes
     * @return array{acked:list<string>,rejected:list<array{id:string,reason:string}>}
     */
    public function handle(array $changes, ?string $originDevice = null, bool $snapshotOnlyNew = false): array
    {
        $acked = [];
        $rejected = [];
        $cashier = ! (Auth::user()?->can('catalog.manage') ?? false);
        $openSalesAtStart = $cashier ? $this->openSaleIdsAtStart($changes) : [];
        $batchSaleStates = $cashier ? $this->saleBatchStates($changes, $openSalesAtStart) : ['completing' => [], 'discarding' => []];

        // Browser/Android outbox timestamps can tie within one millisecond.
        // Apply sale and item snapshots before calculating cashier sale ledger.
        if ($cashier) {
            $indexed = [];
            foreach ($changes as $index => $change) {
                $indexed[] = ['index' => $index, 'change' => $change];
            }
            usort($indexed, fn ($a, $b) => ($this->cashierChangePriority($a['change']) <=> $this->cashierChangePriority($b['change']))
                ?: ($a['index'] <=> $b['index']));
            $changes = array_column($indexed, 'change');
        }

        foreach ($changes as $envelope) {
            $id = $envelope['id'] ?? null;
            try {
                if (! is_string($id) || $id === '' || strlen($id) > 191) {
                    throw new SyncRejection(RejectReason::InvalidPayload);
                }

                DB::transaction(function () use ($envelope, $id, $originDevice, $cashier, $openSalesAtStart, $batchSaleStates, $snapshotOnlyNew): void {
                    // Serialize every push envelope with outlet reset/archive.
                    // Middleware only checks the outlet at request entry; a reset
                    // can archive it before this transaction starts.
                    $storeId = $this->lockActiveStoreForPush();
                    $hash = $this->envelopeHash($envelope);
                    $accepted = DB::table('sync_accepted_envelopes')
                        ->where('store_id', $storeId)
                        ->where('actor_user_id', Auth::id())
                        ->where('envelope_id', $id)
                        ->lockForUpdate()
                        ->first();
                    if ($accepted) {
                        if (! hash_equals($accepted->payload_hash, $hash)) {
                            throw new SyncRejection(RejectReason::ForbiddenEntity);
                        }

                        return; // Owner/Kasir retries both acknowledge exact accepted envelopes.
                    }

                    if ($snapshotOnlyNew) {
                        // ApplyChange normally permits LWW update. Recovery may
                        // ONLY add absent rows; the outlet is already locked
                        // and checked inside this envelope transaction.
                        $class = config('sync.entities.'.($envelope['entity'] ?? ''));
                        $entityId = $envelope['payload']['id'] ?? null;
                        if (! $class || ! is_string($entityId)
                            || ($envelope['op'] ?? null) !== 'insert'
                            || $class::withoutGlobalScopes()->whereKey($entityId)->exists()) {
                            throw new SyncRejection(RejectReason::ForbiddenEntity);
                        }
                    }

                    if ($cashier) {
                        if ($this->isExactExistingCashierInsert($envelope, $originDevice)) {
                            $this->recordAcceptedEnvelope($id, $hash);

                            return;
                        }

                        if (($envelope['entity'] ?? null) === 'products') {
                            if (! $this->isLegacyCashierStockHint($envelope, $originDevice)) {
                                throw new SyncRejection(RejectReason::ForbiddenEntity);
                            }

                            // Old APKs include a local stock snapshot after checkout.
                            // Server already deducted from sale items; never overwrite it.
                            $this->recordAcceptedEnvelope($id, $hash);

                            return;
                        }

                        $this->authorizeCashierMutation($envelope, $originDevice, $openSalesAtStart, $batchSaleStates);
                    }
                    if (($envelope['entity'] ?? '') === 'cashier_sessions'
                        && ($envelope['op'] ?? '') === 'insert'
                        && ! $this->cashierSessionOpeningValid($envelope['payload'] ?? [])) {
                        throw new SyncRejection(RejectReason::InvalidPayload);
                    }
                    if (($envelope['entity'] ?? '') === 'cashflow_entries'
                        && ! (Auth::user()?->can('cashflow.manage') ?? false)) {
                        if (! $this->isSaleCashflowEnvelope($envelope, $originDevice)) {
                            throw new SyncRejection(RejectReason::ForbiddenEntity);
                        }
                    }

                    if (in_array($envelope['entity'] ?? '', ['categories', 'products', 'modifier_groups', 'modifier_options', 'product_modifier_groups', 'media', 'cashflow_categories'], true)
                        && ! (Auth::user()?->can('catalog.manage') ?? false)) {
                        throw new SyncRejection(RejectReason::ForbiddenEntity);
                    }
                    $this->apply->handle($this->sessionAttributionEnvelope($envelope), $originDevice);
                    $this->recordAcceptedEnvelope($id, $hash);
                });
                $acked[] = $id;
            } catch (SyncRejection $e) {
                $rejected[] = ['id' => $id, 'reason' => $e->reason->value];
            }
        }

        return ['acked' => $acked, 'rejected' => $rejected];
    }

    /**
     * Lock active outlet before inspecting acknowledgements or mutating data.
     * SQLite ignores FOR UPDATE, so a no-op write acquires its writer lock.
     */
    private function lockActiveStoreForPush(): int
    {
        $storeId = StoreContext::id();
        if ($storeId === null) {
            throw new SyncRejection(RejectReason::ForbiddenEntity);
        }

        $query = DB::table('stores')->where('id', $storeId);
        if (DB::connection()->getDriverName() === 'sqlite') {
            $query->update(['archived_at' => DB::raw('archived_at')]);
            $store = DB::table('stores')->where('id', $storeId)->first(['id', 'archived_at']);
        } else {
            $store = $query->lockForUpdate()->first(['id', 'archived_at']);
        }

        if ($store === null || $store->archived_at !== null) {
            throw new SyncRejection(RejectReason::ForbiddenEntity);
        }

        return (int) $store->id;
    }

    private function cashierChangePriority(array $change): int
    {
        return match ($change['entity'] ?? null) {
            'cashier_sessions' => ($change['op'] ?? null) === 'insert' ? 0 : 4,
            'sales' => 1,
            'sale_items' => 2,
            'cashflow_entries' => 3,
            'products' => 5,
            default => 6,
        };
    }

    /** @return array{completing:array<string,true>,discarding:array<string,true>} */
    private function saleBatchStates(array $changes, array $openSalesAtStart): array
    {
        $inserts = [];
        $completing = [];
        $deleting = [];
        foreach ($changes as $change) {
            if (($change['entity'] ?? null) !== 'sales') {
                continue;
            }
            $id = $change['payload']['id'] ?? null;
            if (! is_string($id)) {
                continue;
            }
            if (($change['op'] ?? null) === 'insert' && ($change['payload']['status'] ?? null) === 'open'
                && ! Sale::withoutGlobalScopes()->whereKey($id)->exists()) {
                $inserts[$id] = true;
            }
            if (($change['op'] ?? null) === 'update' && ($change['payload']['status'] ?? null) === 'completed') {
                $completing[$id] = true;
            }
            if (($change['op'] ?? null) === 'delete') {
                $deleting[$id] = true;
            }
        }

        $discarding = [];
        foreach ($deleting as $id => $_) {
            if (isset($inserts[$id]) || isset($openSalesAtStart[$id])) {
                $discarding[$id] = true;
            }
        }
        foreach ($completing as $id => $_) {
            if (! isset($inserts[$id]) && ! isset($openSalesAtStart[$id])) {
                unset($completing[$id]);
            }
        }

        return ['completing' => $completing, 'discarding' => $discarding];
    }

    private function recordAcceptedEnvelope(string $id, string $hash): void
    {
        DB::table('sync_accepted_envelopes')->insert([
            'store_id' => StoreContext::id(),
            'actor_user_id' => Auth::id(),
            'envelope_id' => $id,
            'payload_hash' => $hash,
            'accepted_at' => DisplayTime::nowMs(),
        ]);
    }

    /** Exact row replay supports legacy sync rows predating the envelope ledger. */
    private function isExactExistingCashierInsert(array $envelope, ?string $device): bool
    {
        if (($envelope['op'] ?? null) !== 'insert' || ! is_array($envelope['payload'] ?? null)
            || ! is_string($device) || $device === '') {
            return false;
        }

        $payload = $envelope['payload'];
        $id = $payload['id'] ?? null;
        if (! is_string($id) || $id === '') {
            return false;
        }

        return match ($envelope['entity'] ?? null) {
            'sales' => ($row = Sale::query()->find($id)) !== null
                && $this->isExactCashierSaleReplay($row, $payload, $device),
            'sale_items' => ($row = SaleItem::query()->find($id)) !== null
                && $this->isExactSaleItemReplay($row, $payload, $device),
            'cashier_sessions' => ($row = CashierSession::query()->find($id)) !== null
                && $this->isExactActorReplay($row, $payload, $device, [
                    'opened_at', 'closed_at', 'opening_cash', 'expected_cash',
                    'counted_cash', 'difference', 'status', 'opened_by', 'note',
                    'created_at', 'updated_at', 'deleted_at',
                ]),
            'cashflow_entries' => CashflowEntry::query()->find($id) !== null
                && $this->isSaleCashflowEnvelope($envelope, $device),
            default => false,
        };
    }

    private function envelopeHash(array $envelope): string
    {
        return hash('sha256', json_encode([
            'entity' => $envelope['entity'] ?? null,
            'op' => $envelope['op'] ?? null,
            'payload' => $envelope['payload'] ?? null,
        ], JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE));
    }

    /** @return array<string,true> */
    private function openSaleIdsAtStart(array $changes): array
    {
        $ids = [];
        foreach ($changes as $envelope) {
            if (($envelope['entity'] ?? null) === 'sales' && in_array($envelope['op'] ?? null, ['update', 'delete'], true)) {
                $id = $envelope['payload']['id'] ?? null;
                if (is_string($id)) {
                    $ids[] = $id;
                }
            }
        }

        return Sale::query()
            ->whereIn('id', $ids)
            ->where('status', 'open')
            ->where('created_by_user_id', Auth::id())
            ->pluck('id')
            ->mapWithKeys(fn ($id) => [$id => true])
            ->all();
    }

    /** Only the authenticated cashier may mutate their own unfinished POS flow. */
    private function authorizeCashierMutation(array $envelope, ?string $originDevice, array $openSalesAtStart, array $batchSaleStates): void
    {
        $entity = $envelope['entity'] ?? null;
        if (! in_array($entity, ['sales', 'sale_items', 'cashier_sessions'], true)) {
            return;
        }

        $op = $envelope['op'] ?? null;
        $payload = $envelope['payload'] ?? null;
        $id = is_array($payload) ? ($payload['id'] ?? null) : null;
        if (! is_string($originDevice) || $originDevice === '' || ! is_string($id) || $id === '') {
            throw new SyncRejection(RejectReason::ForbiddenEntity);
        }

        $allowed = match ($entity) {
            'sales' => $this->cashierSaleAllowed($op, $payload, $originDevice),
            'sale_items' => $this->cashierSaleItemAllowed($op, $payload, $originDevice, $openSalesAtStart, $batchSaleStates),
            'cashier_sessions' => $this->cashierSessionAllowed($op, $payload, $originDevice),
        };
        if (! $allowed) {
            throw new SyncRejection(RejectReason::ForbiddenEntity);
        }
    }

    private function cashierSaleAllowed(?string $op, array $payload, string $device): bool
    {
        $customer = $payload['customer_name'] ?? null;
        if ($customer !== null && (! is_string($customer) || mb_strlen(trim($customer)) > 160)) {
            return false;
        }
        $sale = Sale::query()->find($payload['id']);
        if ($op === 'insert') {
            if ($sale) {
                return $this->isExactCashierSaleReplay($sale, $payload, $device);
            }

            return in_array($payload['status'] ?? null, ['open', 'completed'], true)
                && (($payload['status'] ?? null) !== 'open' || ($payload['origin_device_id'] ?? null) === $device)
                && (($payload['origin_device_id'] ?? null) === null || $payload['origin_device_id'] === $device)
                && $this->cashierSessionReferenceAllowed($payload['session_id'] ?? null, $device);
        }

        if (! $sale || (int) $sale->created_by_user_id !== (int) Auth::id()
            || $sale->origin_device !== $device || $sale->status !== 'open'
            || $sale->origin_device_id !== $device) {
            return false;
        }

        return match ($op) {
            'update' => in_array($payload['status'] ?? null, ['open', 'completed'], true)
                && ($payload['origin_device_id'] ?? null) === $device
                && ($customer === null || is_string($customer))
                && $this->cashierSessionReferenceAllowed($payload['session_id'] ?? null, $device),
            'delete' => true, // Only a still-open bill may be discarded.
            default => false,
        };
    }

    private function cashierSaleItemAllowed(?string $op, array $payload, string $device, array $openSalesAtStart, array $batchSaleStates): bool
    {
        $origin = $payload['origin'] ?? 'catalog';
        if (! in_array($origin, ['catalog', 'manual'], true)) {
            return false;
        }
        $item = SaleItem::query()->find($payload['id']);
        $saleId = $op === 'insert' ? ($payload['sale_id'] ?? null) : $item?->sale_id;
        if (! is_string($saleId) || ! ($sale = Sale::query()->find($saleId))
            || (int) $sale->created_by_user_id !== (int) Auth::id()
            || $sale->origin_device !== $device
            || ($sale->origin_device_id !== null && $sale->origin_device_id !== $device)) {
            return false;
        }

        if ($op === 'insert' && $item) {
            return $this->isExactSaleItemReplay($item, $payload, $device);
        }
        if ($op !== 'insert' && (! $item || (int) $item->created_by_user_id !== (int) Auth::id()
            || ($op === 'update' && ($payload['sale_id'] ?? null) !== $saleId))) {
            return false;
        }

        // Sale completion and its item tombstones/new snapshots may share a
        // batch. After its sale ledger lands, snapshots become immutable.
        $ledgerExists = CashflowEntry::query()
            ->where('source', 'sale')->where('source_ref', $saleId)
            ->where('direction', 'debit')->whereNull('deleted_at')->exists();
        if ($ledgerExists) {
            return false;
        }

        if ($sale->status === 'open' && $sale->deleted_at === null) {
            if ($origin === 'manual' && ($payload['product_id'] ?? null) !== null
                && (! is_string($payload['product_id']) || ! Str::isUuid($payload['product_id']))) {
                return false;
            }

            return in_array($op, ['insert', 'update', 'delete'], true);
        }
        if ($sale->status === 'completed' && $sale->deleted_at === null) {
            if ($origin === 'manual' && (! is_string($payload['product_id'] ?? null)
                || ! Str::isUuid($payload['product_id']))) {
                return false;
            }
            if ($origin === 'manual' && (! is_string($payload['name_snapshot'] ?? null)
                || trim($payload['name_snapshot']) === '' || mb_strlen($payload['name_snapshot']) > 255
                || ! is_int($payload['price_snapshot'] ?? null) || $payload['price_snapshot'] < 0)) {
                return false;
            }

            return $op === 'insert' || isset($batchSaleStates['completing'][$saleId]);
        }

        // The same batch may discard an open bill before tombstoning its items.
        return $op === 'delete' && $sale->status === 'open'
            && (isset($openSalesAtStart[$saleId]) || isset($batchSaleStates['discarding'][$saleId]));
    }

    private function cashierSessionAllowed(?string $op, array $payload, string $device): bool
    {
        $session = CashierSession::query()->find($payload['id']);
        if ($op === 'insert') {
            if ($session) {
                return $this->isExactActorReplay($session, $payload, $device, [
                    'opened_at', 'closed_at', 'opening_cash', 'expected_cash',
                    'counted_cash', 'difference', 'status', 'opened_by', 'note',
                    'created_at', 'updated_at', 'deleted_at',
                ]);
            }

            return ($payload['status'] ?? null) === 'open'
                && ($payload['closed_at'] ?? null) === null;
        }

        if ($op !== 'update' || ! $session
            || ! is_int($payload['expected_cash'] ?? null)
            || ! is_int($payload['counted_cash'] ?? null)
            || $payload['counted_cash'] < 0
            || ! is_int($payload['difference'] ?? null)
            || ! is_int($payload['closed_at'] ?? null)
            || $payload['closed_at'] < (int) $session->opened_at) {
            return false;
        }

        // Derive expected cash from server-accepted rows, never client totals.
        // A cash Void cancels revenue, not the fact that cash entered drawer;
        // only the explicitly confirmed physical return leaves drawer.
        $cashSales = (int) Sale::query()
            ->where('session_id', $session->id)
            ->whereIn('status', ['completed', 'void'])
            ->whereNull('deleted_at')
            ->get()->sum(fn (Sale $sale) => $sale->netCashTender());
        $voidCashReturned = (int) SaleVoid::query()
            ->where('store_id', StoreContext::id())
            ->whereHas('sale', fn ($query) => $query->where('session_id', $session->id))
            ->where('voided_at', '<=', Carbon::createFromTimestampMs((int) $payload['closed_at']))
            ->sum('cash_returned_amount');
        $manualIn = (int) CashflowEntry::query()
            ->where('session_id', $session->id)
            ->where('source', 'manual')
            ->where('direction', 'debit')
            ->whereNull('deleted_at')
            ->sum('amount');
        $manualOut = (int) CashflowEntry::query()
            ->where('session_id', $session->id)
            ->where('source', 'manual')
            ->where('direction', 'credit')
            ->whereNull('deleted_at')
            ->sum('amount');
        $cashRefunds = (int) SaleRefund::query()
            ->join('cashflow_entries', 'cashflow_entries.id', '=', 'sale_refunds.cashflow_entry_id')
            ->where('sale_refunds.store_id', StoreContext::id())
            ->where('sale_refunds.method', 'cash')
            ->where('cashflow_entries.session_id', $session->id)
            ->where('cashflow_entries.direction', 'credit')
            ->whereNull('cashflow_entries.deleted_at')
            ->sum('sale_refunds.amount');
        $expected = (int) $session->opening_cash + $cashSales + $manualIn - $manualOut - $cashRefunds - $voidCashReturned;

        return $payload['expected_cash'] === $expected
            && $payload['difference'] === $payload['counted_cash'] - $expected
            && (int) $session->created_by_user_id === (int) Auth::id()
            && $session->origin_device === $device
            && $session->status === 'open'
            && ($payload['status'] ?? null) === 'closed'
            && ($payload['opened_at'] ?? null) === (int) $session->opened_at
            && ($payload['opening_cash'] ?? null) === (int) $session->opening_cash;
    }

    /**
     * Opening policy is validated at the server boundary for both Owner and
     * Kasir. UI confirms zero locally before creating the session. Kasir
     * identity is derived server-side; Owner must assign a named cashier.
     */
    private function cashierSessionOpeningValid(array $payload): bool
    {
        $openingCash = $payload['opening_cash'] ?? null;
        if (! is_int($openingCash) || $openingCash < 0) {
            return false;
        }

        $storeId = StoreContext::id() ?? Auth::user()?->current_store_id;
        $membershipRole = $storeId === null ? null : DB::table('store_user')
            ->where('store_id', $storeId)
            ->where('user_id', Auth::id())
            ->value('role');
        $isOwner = $membershipRole === 'owner';

        if (! $isOwner) {
            return true;
        }

        $cashierName = $payload['opened_by'] ?? null;
        if ($cashierName === null) {
            // APK 0.3.38 and older may already have Owner session rows queued
            // with a null attribution. Preserve those outbox entries; new UI
            // requires an explicit cashier name before local session creation.
            return true;
        }

        return is_string($cashierName)
            && trim($cashierName) !== ''
            && mb_strlen(trim($cashierName)) <= 160;
    }

    /** Prevent client-supplied attribution from changing cashier identity. */
    private function sessionAttributionEnvelope(array $envelope): array
    {
        if (($envelope['entity'] ?? null) !== 'cashier_sessions'
            || ! is_array($envelope['payload'] ?? null)) {
            return $envelope;
        }

        $payload = $envelope['payload'];
        $existing = is_string($payload['id'] ?? null)
            ? CashierSession::query()->find($payload['id'])
            : null;

        if ($existing !== null) {
            $payload['opened_by'] = $existing->opened_by;
        } else {
            $storeId = StoreContext::id() ?? Auth::user()?->current_store_id;
            $membershipRole = $storeId === null ? null : DB::table('store_user')
                ->where('store_id', $storeId)
                ->where('user_id', Auth::id())
                ->value('role');
            if ($membershipRole !== 'owner') {
                $payload['opened_by'] = Auth::user()?->name;
            }
        }

        $envelope['payload'] = $payload;

        return $envelope;
    }

    private function cashierSessionReferenceAllowed(mixed $sessionId, string $device): bool
    {
        if ($sessionId === null) {
            return true;
        }
        if (! is_string($sessionId)) {
            return false;
        }

        $session = CashierSession::query()->find($sessionId);

        return $session !== null
            && (int) $session->created_by_user_id === (int) Auth::id()
            && $session->origin_device === $device
            && $session->status === 'open'
            && $session->deleted_at === null;
    }

    /** No-op retries must match all business fields, not just an attacker-supplied row id. */
    private function isExactActorReplay(SyncModel $existing, array $payload, string $device, array $fields): bool
    {
        if ($existing->deleted_at !== null
            || (int) $existing->created_by_user_id !== (int) Auth::id()
            || $existing->origin_device !== $device) {
            return false;
        }

        foreach ($fields as $field) {
            $incoming = $payload[$field] ?? null;
            if ((string) $existing->{$field} !== (string) $incoming) {
                return false;
            }
        }

        return true;
    }

    private function isExactCashierSaleReplay(Sale $sale, array $payload, string $device): bool
    {
        $payload['customer_name'] ??= null;
        foreach (['discount_mode' => 'amount', 'discount_value' => (int) ($payload['discount'] ?? 0), 'voucher_code' => null,
            'voucher_discount' => 0, 'tax_type' => null, 'tax_rate_bps' => 0, 'rounding_amount' => 0] as $key => $default) {
            $payload[$key] ??= $default;
        }

        if (SalePaymentAllocation::normalize($sale->payment_allocations)
            !== SalePaymentAllocation::normalize($payload['payment_allocations'] ?? null)) {
            return false;
        }

        return $this->isExactActorReplay($sale, $payload, $device, [
            'session_id', 'number', 'subtotal', 'discount', 'tax', 'total',
            'discount_mode', 'discount_value', 'voucher_code', 'voucher_discount', 'tax_type', 'tax_rate_bps', 'rounding_amount',
            'paid', 'change_due', 'payment_method', 'status', 'open_bill_label',
            'opened_at', 'origin_device_id', 'sold_at', 'customer_name',
            'created_at', 'updated_at', 'deleted_at',
        ]);
    }

    private function isExactSaleItemReplay(SaleItem $item, array $payload, string $device): bool
    {
        $payload['origin'] ??= 'catalog';

        return $this->isExactActorReplay($item, $payload, $device, [
            'sale_id', 'product_id', 'name_snapshot', 'price_snapshot', 'qty',
            'discount', 'line_total', 'origin', 'created_at', 'updated_at', 'deleted_at',
        ]) && $this->isExactModifierReplay($item, $payload);
    }

    private function isExactModifierReplay(SaleItem $item, array $payload): bool
    {
        return ($item->modifiers_snapshot ?? []) === ($payload['modifiers_snapshot'] ?? [])
            && (int) $item->modifier_total_snapshot === ($payload['modifier_total_snapshot'] ?? 0);
    }

    /** Kasir hanya boleh mengirim ledger otomatis dari penjualannya sendiri. */
    private function isSaleCashflowEnvelope(array $envelope, ?string $originDevice): bool
    {
        $payload = $envelope['payload'] ?? [];
        if (($envelope['op'] ?? '') !== 'insert'
            || ! is_array($payload)
            || ($payload['source'] ?? null) !== 'sale'
            || ! is_string($payload['source_ref'] ?? null)
            || $payload['source_ref'] === ''
            || ! is_string($originDevice)
            || $originDevice === '') {
            return false;
        }

        // Serialize two inserts referencing the same sale on databases with
        // row locks; the duplicate check below then sees the first entry.
        $sale = Sale::query()->lockForUpdate()->find($payload['source_ref']);
        if (! $sale || (int) $sale->created_by_user_id !== (int) Auth::id()
            || $sale->origin_device !== $originDevice) {
            return false;
        }

        if ($sale->status !== 'completed'
            || $sale->deleted_at !== null
            || ($payload['direction'] ?? null) !== 'debit'
            || ! is_int($payload['amount'] ?? null)
            || $payload['amount'] !== (int) $sale->total
            || ($payload['session_id'] ?? null) !== $sale->session_id
            || ($payload['occurred_at'] ?? null) !== (int) $sale->sold_at
            || ($payload['note'] ?? null) !== "Penjualan {$sale->number}") {
            return false;
        }

        // A cashier cannot append a second revenue row for the same sale or
        // overwrite an accepted row by resubmitting its id with newer fields.
        $existing = CashflowEntry::query()->find($payload['id'] ?? null);
        if ($existing) {
            return $this->isExactSaleCashflowReplay($envelope, $originDevice);
        }

        return ! CashflowEntry::query()
            ->where('source', 'sale')
            ->where('source_ref', $sale->id)
            ->where('direction', 'debit')
            ->whereNull('deleted_at')
            ->exists();
    }

    /** Repeated delivery may be acked only when it exactly matches stored row. */
    private function isExactSaleCashflowReplay(array $envelope, ?string $originDevice): bool
    {
        $payload = $envelope['payload'];
        $entry = CashflowEntry::query()->find($payload['id'] ?? null);
        if (! $entry || $entry->deleted_at !== null
            || (int) $entry->created_by_user_id !== (int) Auth::id()
            || $entry->origin_device !== $originDevice) {
            return false;
        }

        foreach ([
            'session_id', 'direction', 'amount', 'source',
            'source_ref', 'note', 'occurred_at', 'created_at', 'updated_at',
        ] as $field) {
            if (! array_key_exists($field, $payload)
                || (string) $entry->{$field} !== (string) $payload[$field]) {
                return false;
            }
        }

        return true;
    }

    /** Safely clear a legacy APK stock hint only when server already has exact stock. */
    private function isLegacyCashierStockHint(array $envelope, ?string $device): bool
    {
        $payload = $envelope['payload'] ?? null;
        if (($envelope['op'] ?? null) !== 'update'
            || ! is_array($payload)
            || ! is_string($payload['id'] ?? null)
            || ! is_int($payload['stock'] ?? null)
            || ! is_string($device)
            || $device === '') {
            return false;
        }

        $product = Product::query()->find($payload['id']);
        if (! $product || ! $product->track_stock || $product->deleted_at !== null) {
            return false;
        }

        foreach ([
            'category_id', 'name', 'sku', 'barcode', 'price', 'cost',
            'track_stock', 'image_path', 'active', 'created_at',
        ] as $field) {
            if (! array_key_exists($field, $payload)
                || (string) $product->{$field} !== (string) $payload[$field]) {
                return false;
            }
        }
        if (($payload['barcode_type'] ?? 'EAN13') !== $product->barcode_type
            || ($payload['deleted_at'] ?? null) !== null) {
            return false;
        }

        return DB::table('cashier_sale_stock_movements as movement')
            ->join('sales', 'sales.id', '=', 'movement.sale_id')
            ->where('movement.store_id', StoreContext::id())
            ->where('movement.product_id', $product->id)
            ->where('sales.created_by_user_id', Auth::id())
            ->where('sales.origin_device', $device)
            ->where('sales.status', 'completed')
            ->whereNull('sales.deleted_at')
            ->whereExists(function ($query) {
                $query->selectRaw('1')->from('cashflow_entries')
                    ->whereColumn('cashflow_entries.source_ref', 'sales.id')
                    ->whereColumn('cashflow_entries.store_id', 'movement.store_id')
                    ->where('cashflow_entries.source', 'sale')
                    ->where('cashflow_entries.direction', 'debit')
                    ->where('cashflow_entries.created_by_user_id', Auth::id())
                    ->whereNull('cashflow_entries.deleted_at');
            })
            ->exists();
    }
}
