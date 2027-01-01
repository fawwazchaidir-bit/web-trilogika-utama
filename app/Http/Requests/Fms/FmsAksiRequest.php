<?php

namespace App\Http\Requests\Fms;

use App\Models\FmsOutbox;
use Illuminate\Foundation\Http\FormRequest;

/**
 * Dasar semua form tombol admin pada sinkron FMS (kirim ulang, bangun ulang, kirim ulang email, tandai ditangani manual,
 * perbaiki email peserta). Menyatukan: wewenang per peran (authorize di tiap turunan; layanan FmsPenanganan memeriksanya
 * lagi), ke mana admin dikembalikan (`kembali`: detail pesanan atau halaman daftar "Sinkron FMS"), dan pesan Indonesia.
 *
 * Aturan BISNIS (status baris, konfirmasi, email sah menurut FMS) tetap milik FmsPenanganan; di sini hanya bentuk isian.
 */
abstract class FmsAksiRequest extends FormRequest
{
    /**
     * Baris outbox hasil route model binding. Lewat parameter() agar tidak terbaca pemindai nama route (RouteStructureTest)
     * sebagai pemanggilan nama route "fmsOutbox".
     */
    public function baris(): FmsOutbox
    {
        return $this->route()->parameter('fmsOutbox');
    }

    /** Admin atau super-admin. */
    protected function staf(): bool
    {
        return (bool) $this->user()?->hasAnyRole(['admin', 'super-admin']);
    }

    /** Hanya super-admin. */
    protected function hanyaSuperAdmin(): bool
    {
        return (bool) $this->user()?->hasRole('super-admin');
    }

    /** "daftar" bila form dikirim dari halaman Sinkron FMS, selain itu detail pesanan. */
    public function kembaliKeDaftar(): bool
    {
        return $this->input('kembali') === 'daftar';
    }

    /** Tujuan setelah aksi (juga bila validasi gagal): halaman daftar atau panel FMS di detail pesanan. */
    public function tujuan(): string
    {
        if ($this->kembaliKeDaftar()) {
            return route('admin.fms.index');
        }

        return route('admin.pesan-program.show', $this->baris()->pesan_program_id).'#panel-fms';
    }

    protected function getRedirectUrl(): string
    {
        return $this->tujuan();
    }

    /** @return array<string, mixed> */
    protected function aturanDasar(): array
    {
        return [
            'kembali' => ['nullable', 'string', 'in:daftar,detail'],
            '_baris' => ['nullable', 'integer'],
        ];
    }

    /** @return array<string, string> */
    public function messages(): array
    {
        return [
            'alasan.required' => 'Alasan wajib diisi.',
            'alasan.min' => 'Alasan minimal 5 karakter.',
            'alasan.max' => 'Alasan maksimal 500 karakter.',
            'email.required' => 'Email wajib diisi.',
            'email.email' => 'Email tidak sah. Tulis alamat email lengkap, mis. nama@contoh.com.',
            'email.max' => 'Email maksimal 200 karakter.',
            'konfirmasi.accepted' => 'Centang konfirmasi untuk mengirim ulang email yang sudah pernah terkirim.',
        ];
    }
}
