<?php

namespace App\Console\Commands;

use App\Models\User;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;

/**
 * Periksa (dan opsional rotasi) akun bawaan UserSeeder LAMA yang mungkin masih memakai
 * password bawaan yang dulu tertulis di repo. Password tersebut harus dianggap bocor.
 *
 * Default hanya melaporkan (tidak mencetak password apa pun). Dengan --rotate, password
 * diganti acak dan password baru dicetak SEKALI ke konsol.
 */
class AuditDefaultPasswords extends Command
{
    protected $signature = 'users:audit-default-passwords
                            {--rotate : Ganti password akun yang masih default dengan password acak (dicetak sekali)}';

    protected $description = 'Laporkan (atau --rotate) akun bawaan seeder lama yang masih memakai password default yang bocor di repo.';

    /**
     * Daftar password bawaan LAMA yang pernah ada di UserSeeder (kini sudah publik di
     * riwayat git). Disimpan hanya untuk dicocokkan; BUKAN rahasia dan jangan dipakai lagi.
     *
     * @var array<int, string>
     */
    private const OLD_DEFAULT_PASSWORDS = [
        'Superpasswd3logi',
        'passwd3logi',
        'password',
    ];

    /**
     * Email akun yang dulu dibuat oleh UserSeeder.
     *
     * @var array<int, string>
     */
    private const SEEDED_EMAILS = [
        'superadmin@trilogika.id',
        'trilogikaedutamayk@gmail.com',
        'test@gmail.com',
    ];

    public function handle(): int
    {
        $rotate = (bool) $this->option('rotate');
        $found = [];

        foreach (User::whereIn('email', self::SEEDED_EMAILS)->orderBy('id')->get() as $user) {
            if ($this->usesOldDefault($user)) {
                $found[] = $user;
            }
        }

        if ($found === []) {
            $this->info('Tidak ada akun bawaan seeder yang masih memakai password default lama.');

            return self::SUCCESS;
        }

        if (! $rotate) {
            $this->warn('Akun berikut MASIH memakai password default lama (anggap sudah bocor):');
            $this->table(['ID', 'Email'], array_map(fn (User $u) => [$u->id, $u->email], $found));
            $this->line('Jalankan ulang dengan --rotate untuk mengganti dengan password acak.');

            return self::FAILURE;
        }

        $rows = [];
        foreach ($found as $user) {
            $new = Str::random(20);
            $user->forceFill([
                'password' => Hash::make($new),
                'remember_token' => Str::random(60),
            ])->save();
            $rows[] = [$user->email, $new];
        }

        $this->warn('Password dirotasi. Password baru dicetak SEKALI ini saja, simpan sekarang:');
        $this->table(['Email', 'Password baru'], $rows);

        return self::SUCCESS;
    }

    private function usesOldDefault(User $user): bool
    {
        if (! is_string($user->password) || $user->password === '') {
            return false;
        }

        foreach (self::OLD_DEFAULT_PASSWORDS as $old) {
            if (Hash::check($old, $user->password)) {
                return true;
            }
        }

        return false;
    }
}
