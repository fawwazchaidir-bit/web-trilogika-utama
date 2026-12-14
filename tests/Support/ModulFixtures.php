<?php

namespace Tests\Support;

use App\Models\Surat;
use App\Models\User;
use App\Services\SuratService;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Mockery;
use Spatie\Permission\Models\Role;

/**
 * Persiapan bersama test tombol ON/OFF modul: peran, pengguna, dan surat (draft maupun terbit). Nama pengguna sengaja
 * memuat apostrof dan ampersand supaya assertion HTML yang lupa e() ketahuan setiap kali, bukan sesekali.
 */
final class ModulFixtures
{
    public const NAMA_SUPER_ADMIN = "Super O'Brien & Rekan";

    public const NAMA_ADMIN = "Admin O'Reilly & Sons";

    /** Pesan penolakan halaman dan JSON yang ditetapkan (docs/TUGAS-DEVELOPER-TOGGLE-FITUR-SURAT.md bagian 1). */
    public const PESAN_HALAMAN = 'Fitur Surat Digital sedang nonaktif. Pembuatan surat dilakukan di Portal.';

    public const PESAN_JSON = 'Fitur Surat Digital sedang nonaktif.';

    /** PNG 1x1 piksel yang sah: pembuat PDF menolak berkas QR palsu yang bukan gambar. */
    public const PNG_1PX = 'iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mP8z8BQDwAEhQGAhKmMIQAAAABJRU5ErkJggg==';

    public static function png(): string
    {
        return base64_decode(self::PNG_1PX);
    }

    public static function siapkanPeran(): void
    {
        foreach (['super-admin', 'admin', 'alumni', 'guest'] as $peran) {
            Role::findOrCreate($peran);
        }
    }

    public static function pengguna(string $peran, ?string $nama = null): User
    {
        self::siapkanPeran();

        $user = User::factory()->create($nama === null ? [] : ['name' => $nama]);
        $user->assignRole($peran);

        return $user;
    }

    public static function superAdmin(): User
    {
        return self::pengguna('super-admin', self::NAMA_SUPER_ADMIN);
    }

    public static function admin(): User
    {
        return self::pengguna('admin', self::NAMA_ADMIN);
    }

    public static function alumni(): User
    {
        return self::pengguna('alumni');
    }

    /** Isian form surat yang lolos validasi store/update. */
    public static function payload(array $lain = []): array
    {
        return array_merge([
            'tipe' => 'external', 'perihal' => 'Penawaran Kerja Sama', 'tanggal_surat' => '2026-12-14',
            'tujuan_nama' => 'Bapak Uji', 'isi_surat' => '<p>Isi surat</p>',
            'penandatangan_nama' => 'CEO', 'penandatangan_jabatan' => 'Direktur',
        ], $lain);
    }

    /** Surat langsung di database (bukan lewat form). Surat terbit mendapat nomor, UUID, dan berkas QR palsu. */
    public static function surat(string $status = 'draft', array $lain = []): Surat
    {
        $atribut = self::payload(['status' => $status, 'created_by' => User::factory()->create()->id]);

        if ($status === 'published') {
            $uuid = (string) Str::uuid();
            $atribut += [
                'nomor_surat' => '001/TE-EKS/XII/2026', 'uuid' => $uuid, 'qr_code_path' => "qrcodes/surat_{$uuid}.png",
            ];
            Storage::disk('public')->put($atribut['qr_code_path'], self::png());
        }

        return Surat::forceCreate(array_merge($atribut, $lain));
    }

    /**
     * Ekstensi imagick (pembuat PNG QR) tidak terpasang di lingkungan test: hanya QR yang ditiru; penomoran dan alur
     * publish memakai kode asli. Panggil di beforeEach test yang menerbitkan surat.
     */
    public static function tiruQr(): void
    {
        Storage::fake('public');

        $tiruan = Mockery::mock(SuratService::class)->makePartial();
        $tiruan->shouldReceive('generateQRCode')->andReturnUsing(function (string $uuid) {
            Storage::disk('public')->put($path = "qrcodes/surat_{$uuid}.png", self::png());

            return $path;
        });

        app()->instance(SuratService::class, $tiruan);
    }
}
