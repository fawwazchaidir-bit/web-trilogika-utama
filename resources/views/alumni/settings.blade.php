@extends('alumni.layout')

@section('title', 'Pengaturan')

@section('content')
    <h4 class="mb-4">Pengaturan Akun</h4>
    
    {{-- Profile Info --}}
    <div class="card mb-4">
        <div class="card-header">
            <h5 class="mb-0"><i class="fas fa-user me-2"></i> Informasi Profil</h5>
        </div>
        <div class="card-body">
            <div class="row">
                <div class="col-md-6">
                    <p class="mb-2"><strong>Nama:</strong></p>
                    <p class="text-muted">{{ $user->name }}</p>
                </div>
                <div class="col-md-6">
                    <p class="mb-2"><strong>Email:</strong></p>
                    <p class="text-muted">{{ $user->email }}</p>
                </div>
            </div>
        </div>
    </div>

    {{-- Change Password --}}
    <div class="card">
        <div class="card-header">
            <h5 class="mb-0"><i class="fas fa-key me-2"></i> Ubah Password</h5>
        </div>
        <div class="card-body">
            @if (blank($user->password))
                <p class="text-muted mb-0">Akun Anda belum memiliki password karena masuk lewat Google. Untuk membuat password, keluar lalu gunakan tautan lupa password di halaman login.</p>
            @else
            <form action="{{ route('alumni.update-password') }}" method="POST">
                @csrf
                @method('PUT')
                
                <div class="mb-3">
                    <label for="current_password" class="form-label">Password Saat Ini</label>
                    <x-password-input variant="bootstrap" :class="$errors->has('current_password') ? 'is-invalid' : ''"
                           id="current_password" name="current_password" autocomplete="current-password" required />
                    @error('current_password')
                        <div class="invalid-feedback d-block">{{ $message }}</div>
                    @enderror
                </div>
                
                <div class="mb-3">
                    <label for="password" class="form-label">Password Baru</label>
                    <x-password-input variant="bootstrap" :class="$errors->has('password') ? 'is-invalid' : ''"
                           id="password" name="password" autocomplete="new-password" required />
                    @error('password')
                        <div class="invalid-feedback d-block">{{ $message }}</div>
                    @enderror
                </div>
                
                <div class="mb-3">
                    <label for="password_confirmation" class="form-label">Konfirmasi Password Baru</label>
                    <x-password-input variant="bootstrap"
                           id="password_confirmation" name="password_confirmation" autocomplete="new-password" required />
                </div>
                
                <button type="submit" class="btn btn-primary">
                    <i class="fas fa-save me-1"></i> Simpan Password
                </button>
            </form>
            @endif
        </div>
    </div>
@endsection
