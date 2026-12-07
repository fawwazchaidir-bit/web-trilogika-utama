<?php

namespace Tests\Support;

use App\Models\User;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Storage;
use Spatie\Permission\Models\Role;

/**
 * Persiapan bersama test form admin (PR-6): admin login, public_path() diarahkan ke folder
 * sementara supaya unggahan tidak mengotori public/image, dan disk "public" dipalsukan.
 */
trait SiapkanFormAdmin
{
    private User $admin;

    private string $publicDir;

    protected function siapkanFormAdmin(): void
    {
        $this->publicDir = sys_get_temp_dir().'/form-admin-'.bin2hex(random_bytes(6));
        foreach (['article', 'portofolio', 'program', 'fbadds', 'partner', 'category'] as $folder) {
            File::makeDirectory($this->publicDir.'/image/'.$folder, 0755, true);
        }
        $this->app->usePublicPath($this->publicDir);

        Storage::fake('public');
        Storage::fake('local');

        config(['services.lms.url' => null, 'services.lms.api_key' => null]);

        foreach (['super-admin', 'admin'] as $nama) {
            Role::findOrCreate($nama);
        }
        $this->admin = User::factory()->create();
        $this->admin->assignRole('admin');
    }

    protected function bersihkanFormAdmin(): void
    {
        File::deleteDirectory($this->publicDir);
    }

    /** @return array<int, string> nama file di public/image/<folder> */
    private function berkas(string $folder): array
    {
        return array_map('basename', File::files($this->publicDir.'/image/'.$folder));
    }
}
