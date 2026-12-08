<?php

namespace App\Http\Controllers\Auth;

use App\Http\Controllers\Controller;
use App\Support\GantiPasswordAktif;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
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

        // Perangkat ini tetap masuk, perangkat lain terputus. Alasan tidak memanggil logoutOtherDevices()
        // langsung (dan mengandalkan auth.session memperbarui hash sesi): lihat GantiPasswordAktif.
        GantiPasswordAktif::terapkan($request, $validated['password']);

        return back()->with('status', 'password-updated');
    }
}
