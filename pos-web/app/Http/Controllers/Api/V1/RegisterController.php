<?php

namespace App\Http\Controllers\Api\V1;

use App\Actions\Auth\RegisterWithPassword;
use App\Http\Controllers\Controller;
use App\Http\Requests\RegisterRequest;
use Illuminate\Http\JsonResponse;
use Spatie\RouteAttributes\Attributes\Post;
use Spatie\RouteAttributes\Attributes\Prefix;
use Spatie\RouteAttributes\Attributes\Middleware;

#[Prefix('api/v1')]
#[Middleware(['throttle:5,1'])]
class RegisterController extends Controller
{
    /**
     * Registrasi akun pending email/password tanpa toko dan terbitkan token.
     */
    #[Post('auth/register')]
    public function __invoke(RegisterRequest $request, RegisterWithPassword $action): JsonResponse
    {
        abort_unless(config('platform.public_registration'), 404);
        return response()->json(
            $action->handle(
                $request->validated('name'),
                $request->validated('email'),
                $request->validated('password'),
            ),
            201,
        );
    }
}
