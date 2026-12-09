<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Support\AuthResponse;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Validation\Rules\Password;
use Illuminate\Validation\ValidationException;
use Spatie\RouteAttributes\Attributes\Middleware;
use Spatie\RouteAttributes\Attributes\Post;
use Spatie\RouteAttributes\Attributes\Prefix;

#[Prefix('api/v1')]
#[Middleware(['auth:sanctum', 'active_user', 'throttle:5,1'])]
class ChangePasswordController extends Controller
{
    /** Complete a required password change after an administrator set a temporary password. */
    #[Post('auth/password')]
    public function __invoke(Request $request): JsonResponse
    {
        $user = $request->user();
        abort_unless($user->must_change_password, 409, 'Password change is not required.');

        $data = $request->validate([
            'current_password' => ['required', 'string'],
            'password' => ['required', 'string', 'confirmed', Password::min(12)],
        ]);

        if (! Hash::check($data['current_password'], $user->password)) {
            throw ValidationException::withMessages([
                'current_password' => 'Password sementara tidak sesuai.',
            ]);
        }

        if (Hash::check($data['password'], $user->password)) {
            throw ValidationException::withMessages([
                'password' => 'Password baru harus berbeda dari password sementara.',
            ]);
        }

        DB::transaction(function () use ($user, $data): void {
            $locked = $user->newQuery()->whereKey($user->id)->lockForUpdate()->firstOrFail();
            abort_unless($locked->must_change_password, 409, 'Password change is not required.');
            if (! Hash::check($data['current_password'], $locked->password)) {
                throw ValidationException::withMessages([
                    'current_password' => 'Password sementara tidak sesuai.',
                ]);
            }

            $locked->forceFill([
                'password' => Hash::make($data['password']),
                'must_change_password' => false,
                'remember_token' => str()->random(60),
            ])->save();
            $locked->tokens()->delete();
            DB::table('sessions')->where('user_id', $locked->id)->delete();
        });

        $user->refresh();
        $token = $user->createToken('carubra-pos')->plainTextToken;

        return response()->json(AuthResponse::payload($user, $token));
    }
}
