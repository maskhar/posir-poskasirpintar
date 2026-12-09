<?php

namespace App\Http\Controllers\Api\V1;

use App\Actions\Report\MonthlyReportSummary;
use App\Http\Controllers\Controller;
use App\Support\ReportPeriod;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;
use Spatie\RouteAttributes\Attributes\Get;
use Spatie\RouteAttributes\Attributes\Middleware;
use Spatie\RouteAttributes\Attributes\Prefix;

#[Prefix('api/v1')]
#[Middleware(['auth:sanctum', 'active_user', 'onboarding_complete', 'store', 'permission:reports.view'])]
class MonthlyReportController extends Controller
{
    #[Get('reports/summary')]
    public function __invoke(Request $request, MonthlyReportSummary $report): JsonResponse
    {
        $validated = $request->validate([
            'from' => ['required', 'date_format:Y-m-d'],
            'to' => ['required', 'date_format:Y-m-d', 'after_or_equal:from'],
        ]);

        $period = ReportPeriod::make('custom', $validated['from'], $validated['to']);
        if ($period->days() > 366) {
            throw ValidationException::withMessages([
                'to' => 'Rentang laporan maksimal 366 hari.',
            ]);
        }

        return response()->json($report->handle($period));
    }
}
