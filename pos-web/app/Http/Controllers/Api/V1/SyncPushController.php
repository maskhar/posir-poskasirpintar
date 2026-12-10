<?php

namespace App\Http\Controllers\Api\V1;

use App\Actions\Sync\PushChanges;
use App\Http\Controllers\Controller;
use App\Http\Requests\SyncPushRequest;
use App\Support\StoreContext;
use Illuminate\Http\JsonResponse;
use Spatie\RouteAttributes\Attributes\Middleware;
use Spatie\RouteAttributes\Attributes\Post;
use Spatie\RouteAttributes\Attributes\Prefix;

#[Prefix('api/v1')]
#[Middleware(['auth:sanctum', 'active_user', 'onboarding_complete', 'store', 'permission:sync.push'])]
class SyncPushController extends Controller
{
    /**
     * Kirim perubahan lokal (batch ChangeEnvelope) → PushResult { acked, rejected }.
     */
    #[Post('sync/push')]
    public function __invoke(SyncPushRequest $request, PushChanges $action): JsonResponse
    {
        $activeStoreId = (int) StoreContext::id();
        foreach ($request->validated('changes') as $change) {
            abort_unless(
                (int) $change['sourceStoreId'] === $activeStoreId,
                409,
                'Antrean transaksi berasal dari outlet lain. Pilih outlet asal untuk menyelesaikan sinkronisasi.'
            );
        }

        $result = $action->handle(
            $request->validated('changes'),
            $request->header('X-Device-Id'),
        );

        return response()->json($result);
    }
}
