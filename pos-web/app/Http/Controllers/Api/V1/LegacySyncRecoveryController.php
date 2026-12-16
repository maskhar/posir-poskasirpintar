<?php

namespace App\Http\Controllers\Api\V1;

use App\Actions\Sync\PushChanges;
use App\Contracts\GoogleTokenVerifier;
use App\Http\Controllers\Controller;
use App\Models\Store;
use App\Models\User;
use App\Support\StoreContext;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Spatie\Permission\PermissionRegistrar;
use Spatie\RouteAttributes\Attributes\Middleware;
use Spatie\RouteAttributes\Attributes\Post;
use Spatie\RouteAttributes\Attributes\Prefix;

/**
 * Explicit Owner-authorized transfer of a device snapshot. Normal sync/push
 * deliberately never attaches an outbox with unknown account/store origin.
 * Each batch is previewed and reauthenticated before its write; the manifest
 * proves that every live row in the declared snapshot was ACKed before the
 * client can mark the entire local database as synced.
 */
#[Prefix('api/v1')]
#[Middleware(['auth:sanctum', 'active_user', 'onboarding_complete', 'throttle:10,1'])]
class LegacySyncRecoveryController extends Controller
{
    private const MAX_BATCH = 200;

    private const TOKEN_MINUTES = 5;

    // Existing APK snapshots declare these eight entities. Future sync
    // entities (for example product modifiers) must not retroactively change
    // the recovery manifest required from older installed APKs.
    private const LEGACY_ENTITIES = [
        'categories', 'products', 'media', 'cashier_sessions', 'sales',
        'sale_items', 'cashflow_categories', 'cashflow_entries',
    ];

    private const CURRENT_ENTITIES = [
        'categories', 'products', 'modifier_groups', 'modifier_options',
        'product_modifier_groups', 'media', 'cashier_sessions', 'sales',
        'sale_items', 'cashflow_categories', 'cashflow_entries',
    ];

    public function __construct(private readonly GoogleTokenVerifier $google) {}

    #[Post('sync/legacy/preview')]
    public function preview(Request $request): JsonResponse
    {
        $data = $this->validatePreview($request);
        $data['manifest'] = $this->normalizeManifest($data['manifest']);
        /** @var User $user */
        $user = $request->user();
        $store = $this->ownerStore($user, (int) $data['store_id']);
        $this->reauthenticate($user, $data);
        $this->assertDeviceHeader($request, $data['device_id']);

        $source = $data['source'];
        $verifiedLocal = (int) ($source['user_id'] ?? 0) === (int) $user->id
            && ($source['store_id'] ?? null) === null
            && ! $source['had_previous_sync'];
        if (! $verifiedLocal && ! $data['attest_target']) {
            throw ValidationException::withMessages([
                'attest_target' => 'Konfirmasi bahwa seluruh data perangkat ini milik toko tujuan.',
            ]);
        }

        $manifest = $data['manifest'];
        $this->assertManifest($manifest);
        $previousContext = StoreContext::get();
        $registrar = app(PermissionRegistrar::class);
        $previousTeam = $registrar->getPermissionsTeamId();
        try {
            StoreContext::set($store);
            $registrar->setPermissionsTeamId($store->id);
            [$counts, $already, $blocked, $conflicts, $identical] = $this->inspect($user, $store, $data['changes']);
            if ($counts != $manifest['batch_entities']) {
                throw ValidationException::withMessages([
                    'manifest.batch_entities' => 'Jumlah tiap jenis data tidak cocok dengan salinan perangkat.',
                ]);
            }
        } finally {
            StoreContext::set($previousContext);
            $registrar->setPermissionsTeamId($previousTeam);
        }

        if ($manifest['payment_evidence_count'] > 0) {
            $blocked[] = ['id' => null, 'reason' => 'payment_evidence_requires_separate_recovery'];
        }
        if ($manifest['unsupported_count'] > 0) {
            $blocked[] = ['id' => null, 'reason' => 'unsupported_local_rows'];
        }

        $canCommit = $blocked === [] && $conflicts === [];
        $token = null;
        $expires = null;
        $provenance = $verifiedLocal ? 'verified_local_owner' : 'owner_attested';
        if ($canCommit) {
            [$token, $expires] = $this->rememberPreview($user, $store, $data, $provenance);
        }

        return response()->json([
            'preview_token' => $token,
            'expires_at' => $expires,
            'store' => ['id' => $store->id, 'name' => $store->name],
            'provenance' => $provenance,
            'counts' => ['total' => count($data['changes']), 'by_entity' => $counts,
                'already_imported' => $already],
            'identical' => array_map(fn (array $row): array => [
                'entity' => $row['entity'], 'id' => $row['id'],
            ], $identical),
            'conflicts' => $conflicts,
            'blocked' => $blocked,
            'warnings' => $verifiedLocal ? [] : ['Asal lama tidak terverifikasi; Owner menyetujui pemindahan eksplisit.'],
            'can_commit' => $canCommit,
        ]);
    }

    #[Post('sync/legacy/commit')]
    public function commit(Request $request, PushChanges $push): JsonResponse
    {
        $data = $request->validate([
            'preview_token' => ['required', 'uuid'],
            'confirmation_store_id' => ['required', 'integer', 'min:1'],
            'device_id' => ['required', 'string', 'max:191'],
            'password' => ['nullable', 'string'],
            'id_token' => ['nullable', 'string'],
            'changes' => ['required', 'array', 'min:1', 'max:'.self::MAX_BATCH],
            'changes.*.id' => ['required', 'string', 'max:191'],
            'changes.*.entity' => ['required', 'string'],
            'changes.*.entityId' => ['required', 'string'],
            'changes.*.op' => ['required', 'string', 'in:insert'],
            'changes.*.payload' => ['required', 'array'],
        ]);
        /** @var User $user */
        $user = $request->user();
        $this->reauthenticate($user, $data);
        $this->assertDeviceHeader($request, $data['device_id']);

        $previousContext = StoreContext::get();
        $registrar = app(PermissionRegistrar::class);
        $previousTeam = $registrar->getPermissionsTeamId();
        try {
            return DB::transaction(function () use ($data, $user, $push, $registrar): JsonResponse {
                $preview = DB::table('legacy_sync_previews')
                    ->where('id', $data['preview_token'])
                    ->where('user_id', $user->id)
                    ->lockForUpdate()->first();
                abort_unless($preview !== null && now()->lessThan($preview->expires_at), 409,
                    'Pratinjau sudah kedaluwarsa. Periksa ulang data perangkat.');
                abort_unless((int) $preview->store_id === (int) $data['confirmation_store_id']
                    && hash_equals($preview->device_id, $data['device_id'])
                    && hash_equals($preview->payload_hash, $this->changesHash($data['changes'])),
                    409, 'Toko, perangkat, atau data berubah. Ulangi pratinjau.');

                $store = $this->ownerStore($user, (int) $preview->store_id);
                // Serialize with admin store reset and ordinary sync writes.
                Store::query()->whereKey($store->id)->lockForUpdate()->firstOrFail();
                StoreContext::set($store);
                $registrar->setPermissionsTeamId($store->id);
                [$counts, $already, $blocked, $conflicts, $identical] = $this->inspect($user, $store, $data['changes']);
                abort_unless($blocked === [] && $conflicts === []
                    && $counts == json_decode($preview->batch_entities, true, 512, JSON_THROW_ON_ERROR),
                    409, 'Data tidak aman untuk diimpor. Ulangi pratinjau.');

                $skipEnvelopeIds = array_fill_keys(array_column($identical, 'envelope_id'), true);
                $newChanges = array_values(array_filter(
                    $data['changes'],
                    fn (array $change): bool => ! isset($skipEnvelopeIds[$change['id']]),
                ));
                $result = $push->handle($newChanges, $data['device_id'], snapshotOnlyNew: true);
                $ackedSet = array_fill_keys([...array_keys($skipEnvelopeIds), ...$result['acked']], true);
                $result['acked'] = array_values(array_map(
                    fn (array $change): string => $change['id'],
                    array_filter($data['changes'], fn (array $change): bool => isset($ackedSet[$change['id']])),
                ));
                $allAcked = count($result['acked']) === count($data['changes']) && $result['rejected'] === [];
                if ($allAcked) {
                    DB::table('legacy_sync_previews')->where('id', $preview->id)->update([
                        'committed_at' => now(),
                        'acked_count' => count($result['acked']),
                        'updated_at' => now(),
                    ]);
                }

                $complete = $this->snapshotComplete($preview);

                return response()->json([
                    ...$result,
                    'snapshot_complete' => $complete,
                    'summary' => [
                        'imported' => count($result['acked']) - $already,
                        'already_imported' => $already,
                        'rejected' => count($result['rejected']),
                        'snapshot_complete' => $complete,
                    ],
                ]);
            });
        } finally {
            StoreContext::set($previousContext);
            $registrar->setPermissionsTeamId($previousTeam);
        }
    }

    /** @return array<string,mixed> */
    private function validatePreview(Request $request): array
    {
        return $request->validate([
            'store_id' => ['required', 'integer', 'min:1'],
            'device_id' => ['required', 'string', 'max:191'],
            'source' => ['required', 'array'],
            'source.user_id' => ['nullable', 'integer', 'min:1'],
            'source.store_id' => ['nullable', 'integer', 'min:1'],
            'source.had_previous_sync' => ['required', 'boolean'],
            'attest_target' => ['required', 'boolean'],
            'password' => ['nullable', 'string'],
            'id_token' => ['nullable', 'string'],
            'manifest' => ['required', 'array'],
            'manifest.snapshot_id' => ['required', 'uuid'],
            'manifest.batch_index' => ['required', 'integer', 'min:0'],
            'manifest.batch_count' => ['required', 'integer', 'min:1', 'max:1000'],
            'manifest.snapshot_entities' => ['required', 'array'],
            'manifest.batch_entities' => ['required', 'array'],
            'manifest.payment_evidence_count' => ['required', 'integer', 'min:0'],
            'manifest.unsupported_count' => ['required', 'integer', 'min:0'],
            'changes' => ['required', 'array', 'min:1', 'max:'.self::MAX_BATCH],
            'changes.*.id' => ['required', 'string', 'max:191'],
            'changes.*.entity' => ['required', 'string'],
            'changes.*.entityId' => ['required', 'string'],
            'changes.*.op' => ['required', 'string', 'in:insert,update,delete'],
            'changes.*.payload' => ['required', 'array'],
        ]);
    }

    private function ownerStore(User $user, int $storeId): Store
    {
        $store = Store::query()->whereKey($storeId)->whereNull('archived_at')->first();
        abort_unless($store !== null && (int) $store->owner_id === (int) $user->id
            && $user->stores()->whereKey($storeId)->wherePivot('role', 'owner')
                ->whereNull('stores.archived_at')->exists(), 403, 'Hanya Owner toko aktif dapat memindahkan data.');

        return $store;
    }

    /** Require a current Owner password or fresh verified Google token. */
    private function reauthenticate(User $user, array $data): void
    {
        $password = $data['password'] ?? null;
        $idToken = $data['id_token'] ?? null;
        if (filled($password) === filled($idToken)) {
            throw ValidationException::withMessages(['password' => 'Pilih password Owner atau login ulang Google.']);
        }
        if (filled($password)) {
            if (! $user->password || ! Hash::check($password, $user->password)) {
                throw ValidationException::withMessages(['password' => 'Password Owner tidak sesuai.']);
            }

            return;
        }

        $claims = $this->google->verify($idToken);
        $issuedAt = $claims['issued_at'] ?? null;
        if (! $claims || ! $user->google_id || ! hash_equals($user->google_id, $claims['sub'] ?? '')
            || ($claims['email_verified'] ?? false) !== true
            || ! hash_equals(mb_strtolower($user->email), mb_strtolower($claims['email'] ?? ''))
            || ! is_int($issuedAt) || $issuedAt < now()->timestamp - 300
            || $issuedAt > now()->timestamp + 60) {
            throw ValidationException::withMessages(['id_token' => 'Login Google ulang diperlukan untuk memindahkan data.']);
        }
    }

    private function assertDeviceHeader(Request $request, string $deviceId): void
    {
        if (! is_string($request->header('X-Device-Id'))
            || ! hash_equals($deviceId, (string) $request->header('X-Device-Id'))) {
            throw ValidationException::withMessages(['device_id' => 'ID perangkat berbeda dari request sinkronisasi.']);
        }
    }

    private function assertManifest(array $manifest): void
    {
        if ($manifest['batch_index'] >= $manifest['batch_count']) {
            throw ValidationException::withMessages(['manifest.batch_index' => 'Nomor batch melebihi jumlah batch.']);
        }
        foreach (['snapshot_entities', 'batch_entities'] as $key) {
            $counts = $manifest[$key];
            $receivedNames = array_keys($counts);
            sort($receivedNames);
            $legacyNames = self::LEGACY_ENTITIES;
            $currentNames = self::CURRENT_ENTITIES;
            sort($legacyNames);
            sort($currentNames);
            if (! in_array($receivedNames, [$legacyNames, $currentNames], true)
                || collect($counts)->contains(fn ($count) => ! is_int($count) || $count < 0)) {
                throw ValidationException::withMessages(["manifest.$key" => 'Jumlah entitas tidak lengkap atau tidak valid.']);
            }
        }
        if (array_sum($manifest['batch_entities']) < 1
            || array_sum($manifest['batch_entities']) > self::MAX_BATCH) {
            throw ValidationException::withMessages(['manifest.batch_entities' => 'Ukuran batch tidak valid.']);
        }
    }

    /**
     * Normalize the exact eight-entity manifest emitted by existing APKs.
     * Modifier tables did not exist in those clients, so their declared
     * snapshot counts are unambiguously zero.
     *
     * @return array<string,mixed>
     */
    private function normalizeManifest(array $manifest): array
    {
        $legacyNames = self::LEGACY_ENTITIES;
        $currentNames = self::CURRENT_ENTITIES;
        sort($legacyNames);
        sort($currentNames);
        foreach (['snapshot_entities', 'batch_entities'] as $key) {
            $counts = $manifest[$key] ?? null;
            if (! is_array($counts)) {
                continue;
            }
            $names = array_keys($counts);
            sort($names);
            if ($names === $legacyNames) {
                $manifest[$key] = array_merge($counts, [
                    'modifier_groups' => 0,
                    'modifier_options' => 0,
                    'product_modifier_groups' => 0,
                ]);
            } elseif ($names !== $currentNames) {
                throw ValidationException::withMessages([
                    "manifest.$key" => 'Manifest harus memuat delapan entitas APK lama atau sebelas entitas saat ini.',
                ]);
            }
        }

        return $manifest;
    }

    /** @return array{0:array<string,int>,1:int,2:list<array{id:string|null,reason:string}>,3:list<array{entity:string,id:string}>,4:list<array{entity:string,id:string,envelope_id:string}>} */
    private function inspect(User $user, Store $store, array $changes): array
    {
        $counts = array_fill_keys(self::CURRENT_ENTITIES, 0);
        $already = 0;
        $blocked = [];
        $conflicts = [];
        $identical = [];
        $seenRows = [];
        $seenEnvelopes = [];
        foreach ($changes as $change) {
            $entity = $change['entity'];
            $envelopeId = $change['id'];
            $id = $change['payload']['id'] ?? null;
            $class = config("sync.entities.$entity");
            if (! in_array($entity, self::CURRENT_ENTITIES, true) || $class === null
                || in_array($entity, (array) config('sync.device_local'), true)) {
                $blocked[] = ['id' => $envelopeId, 'reason' => 'unsupported_entity'];

                continue;
            }
            $counts[$entity]++;
            $updatedAt = $change['payload']['updated_at'] ?? null;
            $deletedAt = $change['payload']['deleted_at'] ?? null;
            if ($change['op'] !== 'insert' || ! is_string($id) || $id === ''
                || ($change['entityId'] ?? null) !== $id
                || ! is_int($updatedAt) || $updatedAt < 1
                || ($deletedAt !== null && (! is_int($deletedAt) || $deletedAt < 1 || $deletedAt > $updatedAt))) {
                $blocked[] = ['id' => $envelopeId, 'reason' => 'invalid_snapshot_row'];

                continue;
            }
            $rowKey = $entity.'|'.$id;
            if (isset($seenRows[$rowKey]) || isset($seenEnvelopes[$envelopeId])) {
                $blocked[] = ['id' => $envelopeId, 'reason' => 'duplicate_snapshot_row'];

                continue;
            }
            $seenRows[$rowKey] = true;
            $seenEnvelopes[$envelopeId] = true;

            if ($entity === 'media' && $deletedAt === null) {
                $base64 = $change['payload']['data'] ?? null;
                if (! is_string($base64) || $base64 === ''
                    || strlen($base64) > (int) config('sync.media_max_bytes')
                    || base64_decode($base64, true) === false) {
                    // A copied remote_url or device-local file path is not a
                    // portable image. Never ACK a broken product photograph.
                    $blocked[] = ['id' => $envelopeId, 'reason' => 'media_bytes_required'];

                    continue;
                }
            }

            $hash = $this->envelopeHash($change);
            $prior = DB::table('sync_accepted_envelopes')
                ->where('store_id', $store->id)
                ->where('actor_user_id', $user->id)
                ->where('envelope_id', $envelopeId)->first();
            if ($prior && hash_equals($prior->payload_hash, $hash)) {
                $already++;
                $identical[] = ['entity' => $entity, 'id' => $id, 'envelope_id' => $envelopeId];

                continue;
            }
            if ($prior) {
                $conflicts[] = ['entity' => $entity, 'id' => $id];

                continue;
            }

            $existing = $class::withoutGlobalScopes()->whereKey($id)->first();
            if ($existing !== null) {
                if ($this->isExactExistingSnapshotRow($entity, $class, $existing, $change['payload'], $store)) {
                    $already++;
                    $identical[] = ['entity' => $entity, 'id' => $id, 'envelope_id' => $envelopeId];
                } else {
                    $conflicts[] = ['entity' => $entity, 'id' => $id];
                }
            }
        }

        return [$counts, $already, $blocked, $conflicts, $identical];
    }

    /**
     * Existing rows from a previous cashier login can be safely skipped only
     * when their normalized business columns still match exactly. In
     * particular, server-side stock changes remain a conflict; recovery must
     * never overwrite them with an older device snapshot.
     *
     * @param class-string $class
     * @param array<string,mixed> $payload
     */
    private function isExactExistingSnapshotRow(string $entity, string $class, object $existing, array $payload, Store $store): bool
    {
        if ((int) $existing->store_id !== (int) $store->id) {
            return false;
        }

        $schema = \Illuminate\Support\Facades\Schema::getColumns($existing->getTable());
        $columnMetadata = collect($schema)->keyBy('name');
        $columns = array_flip(array_keys($columnMetadata->all()));
        $candidate = array_intersect_key($payload, $columns);
        $requiredColumns = array_diff(array_keys($columns), [
            'store_id', 'origin_device', 'sync_version', 'created_by_user_id',
        ]);
        if ($entity === 'media') {
            $requiredColumns = array_diff($requiredColumns, ['data', 'remote_url']);
        }

        if ($entity === 'media') {
            $isDeleted = ($payload['deleted_at'] ?? null) !== null;
            $data = $payload['data'] ?? null;
            if (! $isDeleted && is_string($data) && $data !== '') {
                $binary = base64_decode($data, true);
                if ($binary === false) {
                    return false;
                }
                $mime = $payload['mime'] ?? 'image/jpeg';
                $extension = match ($mime) {
                    'image/png' => 'png',
                    'image/webp' => 'webp',
                    'image/jpeg' => 'jpg',
                    default => null,
                };
                if ($extension === null) {
                    return false;
                }
                $path = "media/stores/{$store->id}/".hash('sha256', $binary).".$extension";
                if (! \Illuminate\Support\Facades\Storage::disk(
                    (string) config('sync.media_disk', 'public'),
                )->exists($path)) {
                    return false;
                }
                $candidate['remote_url'] = \Illuminate\Support\Facades\Storage::disk(
                    (string) config('sync.media_disk', 'public'),
                )->url($path);
                $candidate['data'] = null;
            } elseif ($isDeleted) {
                unset($candidate['remote_url'], $candidate['data']);
            }
        }

        unset($candidate['store_id'], $candidate['origin_device'], $candidate['sync_version'], $candidate['created_by_user_id']);

        $probe = new $class;
        try {
            // Local SQLite clients serialize JSON columns as JSON text in the
            // full snapshot. Convert those values back to their model shape
            // before exact comparison; otherwise identical old rows appear
            // different solely because the API and SQLite use different wire
            // representations.
            $casts = $probe->getCasts();
            foreach ($candidate as $column => $value) {
                if (! is_string($value) || ! in_array($casts[$column] ?? null, ['array', 'json'], true)) {
                    continue;
                }

                $candidate[$column] = json_decode($value, true, 512, JSON_THROW_ON_ERROR);
            }
            $probe->forceFill($candidate);
            foreach ($candidate as $column => $_) {
                if ($this->canonicalValue($probe->getAttribute($column))
                    !== $this->canonicalValue($existing->getAttribute($column))) {
                    return false;
                }
            }

            foreach (array_diff($requiredColumns, array_keys($candidate)) as $column) {
                $metadata = $columnMetadata->get($column);
                $stored = $existing->getAttribute($column);
                if (($metadata['nullable'] ?? false) && $stored === null) {
                    continue;
                }
                if (array_key_exists('default', $metadata ?? []) && $metadata['default'] !== null) {
                    $default = $metadata['default'];
                    if (is_string($default) && strlen($default) >= 2
                        && $default[0] === "'" && str_ends_with($default, "'")) {
                        $default = str_replace("''", "'", substr($default, 1, -1));
                    }
                    $probe->forceFill([$column => $default]);
                    if ($this->canonicalValue($probe->getAttribute($column))
                        === $this->canonicalValue($stored)) {
                        continue;
                    }
                }

                return false;
            }
        } catch (\Throwable) {
            return false;
        }

        return true;
    }

    private function canonicalValue(mixed $value): mixed
    {
        if (is_array($value)) {
            foreach ($value as $key => $item) {
                $value[$key] = $this->canonicalValue($item);
            }
            return $value;
        }

        if (is_object($value)) {
            return $this->canonicalValue((array) $value);
        }

        return $value;
    }

    /** @return array{string,string} */
    private function rememberPreview(User $user, Store $store, array $data, string $provenance): array
    {
        $manifest = $data['manifest'];
        $hash = $this->changesHash($data['changes']);
        $expires = now()->addMinutes(self::TOKEN_MINUTES);

        return DB::transaction(function () use ($user, $store, $data, $manifest, $hash, $expires, $provenance): array {
            $previous = DB::table('legacy_sync_previews')
                ->where('user_id', $user->id)->where('store_id', $store->id)
                ->where('snapshot_id', $manifest['snapshot_id'])->lockForUpdate()->get();
            foreach ($previous as $row) {
                abort_unless((int) $row->batch_count === $manifest['batch_count']
                    && hash_equals($row->device_id, $data['device_id'])
                    && json_decode($row->snapshot_entities, true, 512, JSON_THROW_ON_ERROR) == $manifest['snapshot_entities']
                    && json_decode($row->source, true, 512, JSON_THROW_ON_ERROR) == $data['source'],
                    409, 'Snapshot berubah. Buat salinan baru sebelum mencoba lagi.');
            }

            $sameBatch = $previous->firstWhere('batch_index', $manifest['batch_index']);
            if ($sameBatch) {
                abort_unless(hash_equals($sameBatch->payload_hash, $hash)
                    && json_decode($sameBatch->batch_entities, true, 512, JSON_THROW_ON_ERROR) == $manifest['batch_entities'],
                    409, 'Batch berubah. Buat salinan baru sebelum mencoba lagi.');
                DB::table('legacy_sync_previews')->where('id', $sameBatch->id)
                    ->update(['expires_at' => $expires, 'updated_at' => now()]);

                return [$sameBatch->id, $expires->toIso8601String()];
            }

            $token = (string) Str::uuid();
            DB::table('legacy_sync_previews')->insert([
                'id' => $token,
                'user_id' => $user->id,
                'store_id' => $store->id,
                'device_id' => $data['device_id'],
                'snapshot_id' => $manifest['snapshot_id'],
                'batch_index' => $manifest['batch_index'],
                'batch_count' => $manifest['batch_count'],
                'snapshot_entities' => json_encode($manifest['snapshot_entities'], JSON_THROW_ON_ERROR),
                'batch_entities' => json_encode($manifest['batch_entities'], JSON_THROW_ON_ERROR),
                'source' => json_encode($data['source'], JSON_THROW_ON_ERROR),
                'provenance' => $provenance,
                'owner_attested' => (bool) $data['attest_target'],
                'payload_hash' => $hash,
                'expires_at' => $expires,
                'committed_at' => null,
                'acked_count' => 0,
                'created_at' => now(),
                'updated_at' => now(),
            ]);

            return [$token, $expires->toIso8601String()];
        });
    }

    private function snapshotComplete(object $preview): bool
    {
        $batches = DB::table('legacy_sync_previews')
            ->where('user_id', $preview->user_id)->where('store_id', $preview->store_id)
            ->where('device_id', $preview->device_id)->where('snapshot_id', $preview->snapshot_id)->get();
        if ($batches->count() !== (int) $preview->batch_count
            || $batches->contains(fn ($batch) => $batch->committed_at === null
                || (int) $batch->acked_count !== array_sum(json_decode($batch->batch_entities, true, 512, JSON_THROW_ON_ERROR)))) {
            return false;
        }

        $actual = array_fill_keys(self::CURRENT_ENTITIES, 0);
        foreach ($batches as $batch) {
            foreach (json_decode($batch->batch_entities, true, 512, JSON_THROW_ON_ERROR) as $entity => $count) {
                $actual[$entity] += $count;
            }
        }

        return $actual == json_decode($preview->snapshot_entities, true, 512, JSON_THROW_ON_ERROR);
    }

    private function envelopeHash(array $change): string
    {
        return hash('sha256', json_encode([
            'entity' => $change['entity'], 'op' => $change['op'], 'payload' => $change['payload'],
        ], JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE));
    }

    private function changesHash(array $changes): string
    {
        return hash('sha256', json_encode($changes, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE));
    }
}
