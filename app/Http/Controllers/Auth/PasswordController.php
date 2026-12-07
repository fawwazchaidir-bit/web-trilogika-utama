<?php

namespace App\Http\Controllers\Auth;

use App\Http\Controllers\Controller;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use Illuminate\Validation\Rules\Password;

class PasswordController extends Controller
{
    /**
     * Update the user's password.
     */
    public function update(Request $request): RedirectResponse
    {
        $validated = $request->validateWithBag('updatePassword', [
            'current_password' => ['required', 'current_password'],
            'password' => ['required', Password::defaults(), 'confirmed'],
        ]);

        // Mengganti password harus memutus sesi lain (perangkat yang mungkin dipakai orang lain):
        // simpan password baru + rotasi remember_token, lalu logoutOtherDevices me-rehash password agar
        // sesi lain (yang menyimpan hash lama, lihat middleware auth.session) ditolak pada request berikutnya.
        // Sesi ini tetap hidup karena hash-nya diperbarui oleh auth.session setelah respons.
        $request->user()->forceFill([
            'password' => Hash::make($validated['password']),
            'password_set_at' => now(),
            'remember_token' => Str::random(60),
        ])->save();
        Auth::logoutOtherDevices($validated['password']);

        return back()->with('status', 'password-updated');
    }
}
