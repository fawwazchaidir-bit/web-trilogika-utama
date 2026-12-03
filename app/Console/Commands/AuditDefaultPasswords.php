<?php

namespace App\Console\Commands;

use App\Models\User;
use App\Support\LeakedDefaultPasswords;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;

/**
 * Periksa (dan opsional rotasi) akun yang memakai password bawaan UserSeeder LAMA yang dulu
 * tertulis di repo. Password tersebut harus dianggap bocor.
 *
 * Default hanya memeriksa 3 akun bawaan seeder dan hanya melaporkan (tidak mencetak password
 * apa pun). Dengan --all, SELURUH user diperiksa (dibaca bertahap per chunk, termasuk semua
 * admin dan super-admin). Dengan --rotate, password diganti acak dan password baru dicetak
 * SEKALI ke konsol; hash/password lama tidak pernah dicetak atau dicatat ke log.
 *
 * PENTING: --rotate tidak menghapus sesi login yang sudah ada. Setelah rotasi, hapus sesi
 * lama (isi storage/framework/sessions, atau kosongkan tabel `sessions` bila SESSION_DRIVER=database)
 * agar pemakai akun yang bocor otomatis keluar.
 */
class AuditDefaultPasswords extends Command
{
    /** Jumlah user yang dibaca per query pada --all (agar tidak memuat seluruh tabel ke memori). */
    private const CHUNK_SIZE = 200;

    protected $signature = 'users:audit-default-passwords
                            {--all : Periksa SELURUH user (per chunk, termasuk semua admin & super-admin), bukan hanya 3 akun bawaan}
                            {--rotate : Ganti password akun yang masih default dengan password acak (dicetak sekali). Setelah itu HAPUS sesi lama (storage/framework/sessions atau tabel sessions)}';

    protected $description = 'Laporkan (atau --rotate) akun yang masih memakai password default seeder lama yang bocor di repo. Gunakan --all untuk semua user. Setelah --rotate, hapus sesi lama.';

    public function handle(): int
    {
        $rotate = (bool) $this->option('rotate');
        $found = [];

        $query = User::query()->select(['id', 'email', 'password']);

        if (! $this->option('all')) {
            $query->whereIn('email', LeakedDefaultPasswords::SEEDED_EMAILS);
        }

        // Hanya akun yang cocok yang disimpan (id + email); user lain dilepas per chunk.
        $query->chunkById(self::CHUNK_SIZE, function ($users) use (&$found) {
            foreach ($users as $user) {
                if ($this->usesOldDefault($user)) {
                    $found[] = ['id' => $user->id, 'email' => $user->email];
                }
            }
        });

        if ($found === []) {
            $this->info('Tidak ada akun bawaan seeder yang masih memakai password default lama.');

            return self::SUCCESS;
        }

        if (! $rotate) {
            $this->warn('Akun berikut MASIH memakai password default lama (anggap sudah bocor):');
            $this->table(['ID', 'Email'], array_map(fn (array $u) => [$u['id'], $u['email']], $found));
            $this->line('Jalankan ulang dengan --rotate untuk mengganti dengan password acak.');

            return self::FAILURE;
        }

        $rows = [];
        foreach ($found as $row) {
            $user = User::findOrFail($row['id']);
            $new = Str::random(20);
            $user->forceFill([
                'password' => Hash::make($new),
                'remember_token' => Str::random(60),
            ])->save();
            $rows[] = [$user->email, $new];
        }

        $this->warn('Password dirotasi. Password baru dicetak SEKALI ini saja, simpan sekarang:');
        $this->table(['Email', 'Password baru'], $rows);
        $this->warn('Sesi login lama TIDAK ikut dihapus. Hapus sekarang: kosongkan storage/framework/sessions (driver file) atau tabel `sessions` (driver database).');

        return self::SUCCESS;
    }

    private function usesOldDefault(User $user): bool
    {
        return LeakedDefaultPasswords::matches($user->password);
    }
}
