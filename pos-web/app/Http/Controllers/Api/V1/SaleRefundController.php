<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Spatie\RouteAttributes\Attributes\Middleware;
use Spatie\RouteAttributes\Attributes\Post;
use Spatie\RouteAttributes\Attributes\Prefix;

#[Prefix('api/v1')]
#[Middleware(['auth:sanctum', 'active_user', 'onboarding_complete', 'store', 'throttle:5,1'])]
class SaleRefundController extends Controller
{
    #[Post('sales/{saleId}/refunds')]
    public function store(Request $request, string $saleId): JsonResponse
    {
        return response()->json([
            'message' => 'Pembuatan refund baru sudah dinonaktifkan. Gunakan Void transaksi dengan audit persetujuan.',
            'replacement' => '/api/v1/sales/'.$saleId.'/voids',
        ], 410);
    }
}
