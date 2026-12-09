<?php

namespace App\Http\Controllers\Api\V1;

use App\Actions\Onboarding\CompleteOnboarding;
use App\Actions\Onboarding\GetOnboardingState;
use App\Actions\Onboarding\SaveOnboardingDraft;
use App\Http\Controllers\Controller;
use App\Support\AuthResponse;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Spatie\RouteAttributes\Attributes\Get;
use Spatie\RouteAttributes\Attributes\Middleware;
use Spatie\RouteAttributes\Attributes\Post;
use Spatie\RouteAttributes\Attributes\Prefix;
use Spatie\RouteAttributes\Attributes\Put;

#[Prefix('api/v1')]
#[Middleware(['auth:sanctum', 'active_user', 'throttle:20,1'])]
class OnboardingController extends Controller
{
    #[Get('onboarding')]
    public function show(Request $request, GetOnboardingState $action): JsonResponse
    {
        return response()->json($action->handle($request->user()));
    }

    #[Put('onboarding')]
    public function update(Request $request, SaveOnboardingDraft $action): JsonResponse
    {
        return response()->json($action->handle($request->user(), $request->all()));
    }

    #[Post('onboarding/complete')]
    public function complete(Request $request, CompleteOnboarding $action): JsonResponse
    {
        $action->handle($request->user());

        return response()->json(AuthResponse::payload($request->user()->fresh()));
    }
}
