<?php

namespace Tests\Support;

use App\Exceptions\PembayaranDitolak;
use App\Models\PembayaranPesanan;
use App\Models\PesanProgram;
use App\Models\Program;
use App\Models\User;
use App\Services\Payment\PembayaranService;
use Closure;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\AssertionFailedError;
use Spatie\Activitylog\Models\Activity;
use Spatie\Permission\Models\Role;

/**
 * Persiapan bersama test Riwayat Pembayaran: peran, pengguna, program, dan pesanan (baru maupun "lama" yang belum
 * di-backfill). Pembayaran SELALU dicatat lewat PembayaranService di test, bukan lewat factory, kecuali test sengaja
 * meniru data lama.
 */
final class PembayaranFixtures
{
    /**
     * Nama tetap dan SENGAJA memuat apostrof dan ampersand: Blade meng-escape keduanya (O&#039;Reilly, &amp;), sehingga
     * assertion HTML yang membandingkan nama mentah gagal. Dengan nama acak dari Faker kegagalan itu hanya muncul sesekali
     * (tes flaky); dengan nama ini ia muncul SETIAP kali, jadi assertion yang lupa e() ketahuan seketika. Assertion juga
     * tidak lagi vakum: "not->toContain(nama)" selalu punya string yang nyata untuk dicari.
     */
    public const NAMA_ADMIN = "Admin O'Reilly & Sons";

    public const NAMA_SUPER_ADMIN = "Super O'Brien & Rekan";

    public static function siapkanPeran(): void
    {
        foreach (['super-admin', 'admin', 'alumni', 'guest'] as $peran) {
            Role::findOrCreate($peran);
        }
    }

    public static function superAdmin(): User
    {
        self::siapkanPeran();
        $user = User::factory()->create(['name' => self::NAMA_SUPER_ADMIN]);
        $user->assignRole('super-admin');

        return $user;
    }

    public static function admin(): User
    {
        self::siapkanPeran();
        $user = User::factory()->create(['name' => self::NAMA_ADMIN]);
        $user->assignRole('admin');

        return $user;
    }

    public static function program(int $harga = 1500000, int $hargaDp = 500000, string $judul = 'Program Uji Pembayaran'): Program
    {
        return Program::firstOrCreate(
            ['title' => $judul],
            ['harga' => $harga, 'harga_dp' => $hargaDp, 'content' => 'x', 'status' => 'active'],
        );
    }

    /**
     * Pesanan BARU (total_tagihan terisi) seperti hasil CreateRegistration. FULL: harga = tagihan. DP: harga = nominal DP,
     * tagihan = harga program.
     *
     * @param  array<string, mixed>  $atribut
     */
    public static function pesanan(string $jenis = 'FULL', array $atribut = []): PesanProgram
    {
        $program = isset($atribut['id_program']) ? null : self::program();

        $dasar = $jenis === 'DP'
            ? ['harga' => 500000, 'status' => 'process_dp', 'total_tagihan' => 1500000]
            : ['harga' => 1500000, 'status' => 'process_full', 'total_tagihan' => 1500000];

        return PesanProgram::factory()->create($atribut + $dasar + ($program ? ['id_program' => $program->id] : []));
    }

    /**
     * Pesanan LAMA yang belum di-backfill: total_tagihan NULL, total_dibayar 0, dibuat dan diubah pada tanggal tertentu
     * (updated_at ditulis langsung supaya tidak tertimpa now() oleh Eloquent).
     *
     * @param  array<string, mixed>  $atribut
     */
    public static function lama(array $atribut = []): PesanProgram
    {
        $waktu = [
            'created_at' => $atribut['created_at'] ?? '2026-10-01 09:00:00',
            'updated_at' => $atribut['updated_at'] ?? '2026-10-05 10:00:00',
        ];
        unset($atribut['created_at'], $atribut['updated_at']);

        $pesanan = PesanProgram::factory()->belumDibackfill()->create($atribut + [
            'id_program' => self::program()->id,
            'harga' => 1500000,
            'status' => 'paid_full',
            'paid_at' => '2026-10-05 10:00:00',
        ]);

        DB::table('pesan_programs')->where('id', $pesanan->id)->update($waktu + ['total_dibayar' => 0]);

        return $pesanan->fresh();
    }

    /** Hapus cache dashboard (array) agar tes tidak saling mewarisi. */
    public static function bersihkanCache(): void
    {
        Cache::flush();
    }

    /** Daftar jenis baris pembayaran berlaku suatu pesanan, urut waktu bayar: ['dp', 'pelunasan']. */
    public static function jenis(PesanProgram $pesanan, bool $semua = false): array
    {
        return PembayaranPesanan::query()
            ->where('pesan_program_id', $pesanan->id)
            ->when(! $semua, fn ($q) => $q->berlaku())
            ->orderBy('dibayar_at')->orderBy('id')
            ->pluck('jenis')->all();
    }

    public static function layanan(): PembayaranService
    {
        return app(PembayaranService::class);
    }

    /** Jalankan aksi yang HARUS ditolak dan kembalikan exception-nya untuk diperiksa pesan/kode/statusnya. */
    public static function tolak(Closure $aksi): PembayaranDitolak
    {
        try {
            $aksi();
        } catch (PembayaranDitolak $e) {
            return $e;
        }

        throw new AssertionFailedError('Aksi seharusnya ditolak dengan PembayaranDitolak, tetapi berhasil.');
    }

    /** Data catat() manual yang sah; timpa sebagian lewat $o. */
    public static function data(array $o = []): array
    {
        return $o + ['jenis' => 'dp', 'nominal' => 500000, 'metode' => 'tunai', 'dibayar_at' => now()->subDay()->toDateTimeString()];
    }

    /** Baris log aktivitas untuk satu nama event. */
    public static function log(string $event): Collection
    {
        return Activity::query()->where('event', $event)->get();
    }
}
