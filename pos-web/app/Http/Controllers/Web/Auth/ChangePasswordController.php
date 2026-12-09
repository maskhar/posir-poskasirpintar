<?php

namespace App\Http\Controllers\Web\Auth;

use App\Http\Controllers\Controller;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Validation\Rules\Password;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;

class ChangePasswordController extends Controller
{
    public function edit(): Response
    {
        return Inertia::render('Account/Password');
    }

    public function update(Request $request): RedirectResponse
    {
        $data = $request->validate([
            'current_password' => ['required', 'string'],
            'password' => ['required', 'string', 'confirmed', Password::min(12)],
        ]);
        $user = $request->user();

        if (! Hash::check($data['current_password'], $user->password)) {
            throw ValidationException::withMessages(['current_password' => 'Password saat ini tidak sesuai.']);
        }

        if (Hash::check($data['password'], $user->password)) {
            throw ValidationException::withMessages(['password' => 'Password baru harus berbeda dari password saat ini.']);
        }

        $wasRequired = (bool) $user->must_change_password;

        $user->forceFill([
            'password' => Hash::make($data['password']),
            'must_change_password' => false,
            'remember_token' => str()->random(60),
        ])->save();
        $user->tokens()->delete();
        DB::table('sessions')->where('user_id', $user->id)->where('id', '!=', $request->session()->getId())->delete();

        if ($wasRequired) {
            $hasStore = $user->stores()->whereNull('stores.archived_at')->exists();

            return redirect()->route($hasStore ? 'stores.select' : ($user->isSuperadmin() ? 'admin.dashboard' : 'stores.unavailable'))
                ->with('success', 'Password sementara diganti. Sesi di perangkat lain telah dicabut.');
        }

        return back()->with('success', 'Password berhasil diubah. Sesi di perangkat lain telah dicabut.');
    }
}
