<?php

namespace App\Http\Controllers\Web\Admin;

use App\Http\Controllers\Controller;
use App\Models\OwnerSubscriptionAudit;
use App\Models\OwnerSubscriptionGrant;
use App\Models\PlatformSubscriptionSetting;
use App\Models\Store;
use App\Models\User;
use App\Support\OwnerOutletEntitlements;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;

class AdminSubscriptionController extends Controller
{
    public function index(Request $request): Response
    {
        $search = trim((string) $request->query('q', ''));
        $owners = User::query()
            ->whereNull('deactivated_at')
            ->whereIn('id', Store::query()->whereNull('archived_at')->select('owner_id'))
            ->when($search !== '', fn ($query) => $query->where(fn ($matching) => $matching
                ->where('name', 'like', "%{$search}%")
                ->orWhere('email', 'like', "%{$search}%")
                ->orWhereIn('id', Store::query()->select('owner_id')->where('name', 'like', "%{$search}%"))))
            ->orderBy('name')->paginate(20)->withQueryString();

        $ownerIds = $owners->getCollection()->pluck('id');
        $asOf = now();
        $activeOutletsByOwner = $ownerIds->isEmpty() ? collect() : DB::table('store_user')
            ->join('stores', 'stores.id', '=', 'store_user.store_id')
            ->whereIn('store_user.user_id', $ownerIds)->where('store_user.role', 'owner')
            ->whereNull('stores.archived_at')
            ->groupBy('store_user.user_id')->selectRaw('store_user.user_id, count(*) as outlet_count')
            ->pluck('outlet_count', 'store_user.user_id');
        $grantsByOwner = $ownerIds->isEmpty() ? collect() : OwnerSubscriptionGrant::query()
            ->whereIn('owner_user_id', $ownerIds)->orderByDesc('created_at')->get()->groupBy('owner_user_id');
        $activeSlotsByOwner = $grantsByOwner->map(fn ($grants) => (int) $grants
            ->filter(fn (OwnerSubscriptionGrant $grant) => $grant->status === 'active'
                && $grant->starts_at->lte($asOf) && $grant->ends_at->gte($asOf))
            ->sum('slots'));

        $owners->getCollection()->transform(function (User $owner) use ($asOf, $activeOutletsByOwner, $activeSlotsByOwner, $grantsByOwner): array {
            $grants = $grantsByOwner->get($owner->id, collect());
            $activeSlots = (int) $activeSlotsByOwner->get($owner->id, 0);
            $activeOutlets = (int) $activeOutletsByOwner->get($owner->id, 0);

            return [
                'id' => $owner->id,
                'name' => $owner->name,
                'email' => $owner->email,
                'active_outlets_count' => $activeOutlets,
                'free_outlet_limit' => OwnerOutletEntitlements::FREE_OUTLETS,
                'paid_slots_active' => $activeSlots,
                'allowed_outlets' => OwnerOutletEntitlements::FREE_OUTLETS + $activeSlots,
                'can_create_outlet' => $activeOutlets < OwnerOutletEntitlements::FREE_OUTLETS + $activeSlots,
                'grants' => $grants->map(fn (OwnerSubscriptionGrant $grant) => [
                    'id' => $grant->id,
                    'slots' => $grant->slots,
                    'starts_at' => $grant->starts_at->toIso8601String(),
                    'ends_at' => $grant->ends_at->toIso8601String(),
                    'status' => $this->grantStatus($grant, $asOf),
                    'reason' => $grant->reason,
                    'active_slots' => $grant->status === 'active'
                        && $grant->starts_at->lte($asOf) && $grant->ends_at->gte($asOf) ? $grant->slots : 0,
                    'created_at' => $grant->created_at?->toIso8601String(),
                ])->all(),
            ];
        });

        $auditLogs = OwnerSubscriptionAudit::query()->orderByDesc('occurred_at')->paginate(30, ['*'], 'audit_page');
        $auditUserIds = $auditLogs->getCollection()->pluck('actor_user_id')
            ->merge($auditLogs->getCollection()->pluck('owner_user_id'))->filter()->unique()->values();
        $auditUsers = $auditUserIds->isEmpty() ? collect() : User::query()
            ->whereIn('id', $auditUserIds)->get(['id', 'name', 'email'])->keyBy('id');
        $auditLogs->getCollection()->transform(function (OwnerSubscriptionAudit $audit) use ($auditUsers): array {
            $actor = $auditUsers->get($audit->actor_user_id);
            $owner = $auditUsers->get($audit->owner_user_id);

            return [
                'id' => $audit->id,
                'actor' => $actor?->only(['id', 'name', 'email']),
                'owner' => $owner?->only(['id', 'name', 'email']),
                'grant_id' => $audit->grant_id,
                'action' => $audit->action,
                'before_state' => $audit->before_state,
                'after_state' => $audit->after_state,
                'reason' => $audit->reason,
                'occurred_at' => $audit->occurred_at?->toIso8601String(),
            ];
        });

        return Inertia::render('Admin/Subscriptions/Index', [
            'annual_price' => (int) PlatformSubscriptionSetting::current()->annual_price,
            'annual_term_months' => OwnerOutletEntitlements::ANNUAL_TERM_MONTHS,
            'owners' => $owners,
            'filters' => ['q' => $search],
            'audit_logs' => $auditLogs,
        ]);
    }

    public function updatePrice(Request $request): RedirectResponse
    {
        $data = $request->validate([
            'annual_price' => ['required', 'integer', 'min:1000', 'max:100000000'],
            'reason' => ['required', 'string', 'min:10', 'max:1000'],
        ]);

        DB::transaction(function () use ($request, $data): void {
            $setting = PlatformSubscriptionSetting::query()->whereKey(1)->lockForUpdate()->firstOrFail();
            $before = ['annual_price' => (int) $setting->annual_price, 'currency' => 'IDR', 'term_months' => 12];
            $after = ['annual_price' => (int) $data['annual_price'], 'currency' => 'IDR', 'term_months' => 12];
            if ($before['annual_price'] === $after['annual_price']) {
                return;
            }
            $setting->update(['annual_price' => $after['annual_price']]);
            $this->audit($request->user(), null, null, 'price_updated', $before, $after, $data['reason']);
        });

        return back()->with('success', 'Harga langganan tahunan diperbarui.');
    }

    public function storeGrant(Request $request, User $user): RedirectResponse
    {
        $data = $this->validateGrant($request);
        abort_unless($user->isActive() && Store::query()->where('owner_id', $user->id)->whereNull('archived_at')->exists(), 422,
            'Akun target harus aktif dan memiliki setidaknya satu outlet aktif.');

        DB::transaction(function () use ($request, $user, $data): void {
            $lockedOwner = User::query()->lockForUpdate()->findOrFail($user->id);
            abort_unless($lockedOwner->isActive() && Store::query()->where('owner_id', $lockedOwner->id)->whereNull('archived_at')->exists(), 422,
                'Akun target harus aktif dan memiliki setidaknya satu outlet aktif.');
            $grant = OwnerSubscriptionGrant::query()->create([
                'owner_user_id' => $user->id,
                'slots' => $data['slots'],
                'starts_at' => $this->parseStart($data['starts_at']),
                'ends_at' => $this->parseEnd($data['ends_at']),
                'status' => 'active',
                'reason' => $data['reason'],
                'created_by_user_id' => $request->user()->id,
            ]);
            $this->audit($request->user(), $user->id, $grant->id, 'grant_created', null, $this->grantSnapshot($grant), $data['reason']);
        });

        return back()->with('success', 'Kuota outlet langganan berhasil diberikan.');
    }

    public function updateGrant(Request $request, OwnerSubscriptionGrant $grant): RedirectResponse
    {
        $data = $this->validateGrant($request, true);
        DB::transaction(function () use ($request, $grant, $data): void {
            User::query()->lockForUpdate()->findOrFail($grant->owner_user_id);
            $locked = OwnerSubscriptionGrant::query()->whereKey($grant->id)->lockForUpdate()->firstOrFail();
            abort_if($locked->status !== 'active', 422, 'Grant yang sudah dicabut tidak dapat diubah.');
            $before = $this->grantSnapshot($locked);
            $locked->fill(array_filter([
                'slots' => $data['slots'] ?? null,
                'starts_at' => isset($data['starts_at']) ? $this->parseStart($data['starts_at']) : null,
                'ends_at' => isset($data['ends_at']) ? $this->parseEnd($data['ends_at']) : null,
                'reason' => $data['reason'] ?? null,
                'updated_by_user_id' => $request->user()->id,
            ], fn ($value) => $value !== null));
            if ($locked->ends_at->lte($locked->starts_at)) {
                throw ValidationException::withMessages(['ends_at' => 'Tanggal akhir harus setelah tanggal mulai.']);
            }
            $locked->save();
            $after = $this->grantSnapshot($locked->fresh());
            $this->audit($request->user(), $locked->owner_user_id, $locked->id, 'grant_updated', $before, $after,
                $data['reason'] ?? 'Perubahan grant langganan oleh Superadmin.');
        });

        return back()->with('success', 'Kuota langganan berhasil diperbarui.');
    }

    public function revokeGrant(Request $request, OwnerSubscriptionGrant $grant): RedirectResponse
    {
        $data = $request->validate(['reason' => ['required', 'string', 'min:10', 'max:1000']]);
        DB::transaction(function () use ($request, $grant, $data): void {
            User::query()->lockForUpdate()->findOrFail($grant->owner_user_id);
            $locked = OwnerSubscriptionGrant::query()->whereKey($grant->id)->lockForUpdate()->firstOrFail();
            abort_if($locked->status !== 'active', 422, 'Grant ini sudah dicabut.');
            $before = $this->grantSnapshot($locked);
            $locked->forceFill([
                'status' => 'revoked',
                'revoked_at' => now(),
                'updated_by_user_id' => $request->user()->id,
                'reason' => $data['reason'],
            ])->save();
            $after = $this->grantSnapshot($locked->fresh());
            $this->audit($request->user(), $locked->owner_user_id, $locked->id, 'grant_revoked', $before, $after, $data['reason']);
        });

        return back()->with('success', 'Grant dicabut. Outlet dan data yang sudah ada tetap dapat digunakan.');
    }

    private function validateGrant(Request $request, bool $partial = false): array
    {
        $required = $partial ? 'sometimes' : 'required';
        $data = $request->validate([
            'slots' => [$required, 'integer', 'min:1', 'max:100'],
            'starts_at' => [$required, 'date'],
            'ends_at' => [$required, 'date'],
            'reason' => ['required', 'string', 'min:10', 'max:1000'],
        ]);
        if (isset($data['starts_at'], $data['ends_at'])
            && Carbon::parse($data['ends_at'])->lte(Carbon::parse($data['starts_at']))) {
            throw ValidationException::withMessages(['ends_at' => 'Tanggal akhir harus setelah tanggal mulai.']);
        }
        if ($partial && $data === []) {
            throw ValidationException::withMessages(['grant' => 'Minimal satu informasi grant harus diubah.']);
        }

        return $data;
    }

    private function grantStatus(OwnerSubscriptionGrant $grant, Carbon $asOf): string
    {
        if ($grant->status === 'revoked') {
            return 'revoked';
        }
        if ($grant->starts_at->gt($asOf)) {
            return 'scheduled';
        }

        return $grant->ends_at->lt($asOf) ? 'expired' : 'active';
    }

    private function parseStart(string $date): Carbon
    {
        return Carbon::parse($date)->startOfDay();
    }

    private function parseEnd(string $date): Carbon
    {
        // Admin forms accept calendar dates; keep entitlement valid through
        // the selected end date instead of expiring at its midnight boundary.
        return Carbon::parse($date)->endOfDay();
    }

    private function grantSnapshot(OwnerSubscriptionGrant $grant): array
    {
        return [
            'slots' => (int) $grant->slots,
            'starts_at' => $grant->starts_at?->toIso8601String(),
            'ends_at' => $grant->ends_at?->toIso8601String(),
            'status' => $grant->status,
            'reason' => $grant->reason,
            'revoked_at' => $grant->revoked_at?->toIso8601String(),
        ];
    }

    private function audit(User $actor, ?int $ownerId, ?int $grantId, string $action, ?array $before, ?array $after, string $reason): void
    {
        OwnerSubscriptionAudit::query()->create([
            'actor_user_id' => $actor->id,
            'owner_user_id' => $ownerId,
            'grant_id' => $grantId,
            'action' => $action,
            'before_state' => $before,
            'after_state' => $after,
            'reason' => $reason,
            'occurred_at' => now(),
        ]);
    }
}
