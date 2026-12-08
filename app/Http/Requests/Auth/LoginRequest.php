<?php

namespace App\Http\Requests\Auth;

use App\Http\Middleware\EnsureUserIsActive;
use App\Models\User;
use App\Support\AuditLog;
use Illuminate\Auth\Events\Lockout;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

class LoginRequest extends FormRequest
{
    /**
     * Determine if the user is authorized to make this request.
     */
    public function authorize(): bool
    {
        return true;
    }

    /**
     * Get the validation rules that apply to the request.
     *
     * @return array<string, \Illuminate\Contracts\Validation\Rule|array|string>
     */
    public function rules(): array
    {
        return [
            // max sebelum email (bail): isian raksasa ditolak murah, tanpa diparse sebagai alamat email,
            // dan tidak pernah sampai ke throttle key, pencarian akun, maupun log.
            'email' => ['bail', 'required', 'string', 'max:255', 'email'],
            'password' => ['required', 'string'],
        ];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'email.max' => 'Email terlalu panjang (maksimal 255 karakter).',
        ];
    }

    /**
     * Attempt to authenticate the request's credentials.
     *
     * @throws \Illuminate\Validation\ValidationException
     */
    public function authenticate(): void
    {
        $this->ensureIsNotRateLimited();

        // Akun ter-suspend: tolak SETELAH kredensial terbukti benar, supaya pesan "dinonaktifkan"
        // tidak membocorkan status akun kepada penebak password. Tidak ada sesi yang dibuat.
        $suspended = User::where('email', $this->input('email'))->first();
        if ($suspended && $suspended->isSuspended() && filled($suspended->password)
            && Hash::check((string) $this->input('password'), $suspended->password)) {
            RateLimiter::hit($this->throttleKey());
            AuditLog::record('login_ditolak_suspend', $suspended, ['email' => $suspended->email], 'auth', $suspended);

            throw ValidationException::withMessages([
                'email' => EnsureUserIsActive::PESAN,
            ]);
        }

        if (! Auth::attempt($this->only('email', 'password'), $this->boolean('remember'))) {
            RateLimiter::hit($this->throttleKey());

            // Akun tanpa password yang TERHUBUNG ke Google (login lewat Google, atau
            // password dicabut saat di-link) tidak akan pernah lolos dengan password.
            // Arahkan pengguna daripada hanya "kredensial salah". Pesan ini sengaja
            // dibatasi pada akun yang punya social account (admin tidak bisa di-link
            // ke Google, jadi tidak ikut terbuka). Konsekuensinya tetap membuka bahwa
            // email tsb terdaftar dan terhubung Google; percobaan dibatasi throttle login
            // (5x per kombinasi email+IP, bukan per IP).
            $akun = User::where('email', $this->input('email'))->first();
            if ($akun && blank($akun->password) && $akun->socialAccounts()->exists()) {
                throw ValidationException::withMessages([
                    'email' => 'Akun ini tidak memiliki password karena masuk lewat Google. Silakan klik "Login Google", atau atur password lewat menu "Lupa Password".',
                ]);
            }

            throw ValidationException::withMessages([
                'email' => trans('auth.failed'),
            ]);
        }

        RateLimiter::clear($this->throttleKey());
    }

    /**
     * Ensure the login request is not rate limited.
     *
     * @throws \Illuminate\Validation\ValidationException
     */
    public function ensureIsNotRateLimited(): void
    {
        if (! RateLimiter::tooManyAttempts($this->throttleKey(), 5)) {
            return;
        }

        event(new Lockout($this));

        $seconds = RateLimiter::availableIn($this->throttleKey());

        throw ValidationException::withMessages([
            'email' => trans('auth.throttle', [
                'seconds' => $seconds,
                'minutes' => ceil($seconds / 60),
            ]),
        ]);
    }

    /**
     * Get the rate limiting throttle key for the request.
     */
    public function throttleKey(): string
    {
        return Str::transliterate(Str::lower($this->input('email')).'|'.$this->ip());
    }
}
