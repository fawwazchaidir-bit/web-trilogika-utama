<x-guest-layout>
    @if (! empty($undanganTidakBerlaku))
        {{-- Tanpa form: undangan ini sudah mati. Teks sengaja umum (tidak menyebut penyebabnya). --}}
        <div class="mb-4 text-sm text-gray-600">
            <p class="font-semibold text-gray-800">{{ __('Link undangan ini sudah tidak berlaku.') }}</p>
            <p class="mt-2">
                {{ __('Link bisa sudah dipakai, kedaluwarsa, atau diganti dengan undangan yang lebih baru.') }}
            </p>
            <ul class="mt-2 list-disc ps-5">
                <li>{{ __('Jika Anda sudah mengatur password, silakan') }} <a class="underline" href="{{ route('login') }}">{{ __('masuk') }}</a>.</li>
                <li>{{ __('Jika lupa password, gunakan') }} <a class="underline" href="{{ route('password.request') }}">{{ __('Lupa Password') }}</a>.</li>
                <li>{{ __('Jika belum pernah mengatur password, hubungi administrator untuk meminta undangan baru.') }}</li>
            </ul>
        </div>
    @else
    <form method="POST" action="{{ route('password.store') }}">
        @csrf

        <!-- Password Reset Token -->
        <input type="hidden" name="token" value="{{ $request->route('token') }}">
        @if (! empty($invite))
            <input type="hidden" name="invite" value="1">
            <div class="mb-4 text-sm text-gray-600">
                {{ __('Selamat datang! Atur password Anda untuk mengaktifkan akun.') }}
            </div>
        @endif

        <!-- Email Address -->
        <div>
            <x-input-label for="email" :value="__('Email')" />
            <x-text-input id="email" class="block mt-1 w-full" type="email" name="email" :value="old('email', $request->email)" required autofocus autocomplete="username" />
            <x-input-error :messages="$errors->get('email')" class="mt-2" />
        </div>

        <!-- Password -->
        <div class="mt-4">
            <x-input-label for="password" :value="__('Password')" />
            <x-password-input id="password" class="block w-full" wrapper-class="mt-1" name="password" required autocomplete="new-password" />
            <p class="mt-1 text-xs text-gray-500">Minimal 8 karakter, mengandung huruf dan angka.</p>
            <x-input-error :messages="$errors->get('password')" class="mt-2" />
        </div>

        <!-- Confirm Password -->
        <div class="mt-4">
            <x-input-label for="password_confirmation" :value="__('Confirm Password')" />

            <x-password-input id="password_confirmation" class="block w-full" wrapper-class="mt-1"
                                name="password_confirmation" required autocomplete="new-password" />

            <x-input-error :messages="$errors->get('password_confirmation')" class="mt-2" />
        </div>

        <div class="flex items-center justify-end mt-4">
            <x-primary-button>
                {{ __('Reset Password') }}
            </x-primary-button>
        </div>
    </form>
    @endif
</x-guest-layout>
