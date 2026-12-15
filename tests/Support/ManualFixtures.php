<?php

namespace Tests\Support;

use App\Models\PesanProgram;
use App\Models\Program;
use App\Models\ProgramSchedule;
use App\Models\PromoCode;
use App\Models\User;
use Illuminate\Support\Str;

/**
 * Persiapan bersama test Pendaftar Manual: program aktif, jadwal (terbuka, tutup, lewat), isian form yang sah, dan kode
 * promo. Peran dan pengguna memakai PembayaranFixtures (F::admin, F::superAdmin).
 */
final class ManualFixtures
{
    /** Program aktif: Full Rp1.500.000, DP Rp500.000. Judul unik per pemanggilan kecuali diberikan. */
    public static function program(array $atribut = []): Program
    {
        $kode = Str::lower(Str::random(8));

        return Program::create($atribut + [
            'title' => 'Program Manual '.$kode, 'slug' => 'program-manual-'.$kode, 'link' => 'program-manual-'.$kode,
            'harga' => 1500000, 'harga_dp' => 500000, 'content' => 'c',
            'image' => 'i.jpg', 'rundown' => 'r.jpg', 'status' => 'active',
        ]);
    }

    /**
     * @param  string  $keadaan  terbuka (status open, belum lewat) | tutup (status closed) | lewat (status open, end_time sudah lewat)
     */
    public static function jadwal(Program $program, string $keadaan = 'terbuka'): ProgramSchedule
    {
        [$mulai, $selesai, $status] = match ($keadaan) {
            'tutup' => [now()->addDays(10), now()->addDays(11), 'closed'],
            'lewat' => [now()->subDays(10), now()->subDays(9), 'open'],
            default => [now()->addDays(30), now()->addDays(31), 'open'],
        };

        return ProgramSchedule::create([
            'program_id' => $program->id,
            'start_time' => $mulai, 'end_time' => $selesai,
            'quota' => 20, 'status' => $status,
        ]);
    }

    /**
     * Isian form manual yang sah: FULL, sudah bayar tunai kemarin. Email memakai domain yang TIDAK ada (email:rfc tanpa dns).
     *
     * @param  array<string, mixed>  $o
     * @return array<string, mixed>
     */
    public static function data(Program $program, ProgramSchedule $jadwal, array $o = []): array
    {
        return $o + [
            'nama' => 'Peserta Manual', 'email' => 'peserta.manual@domain-tidak-ada-xyz.test', 'no_hp' => '081234567890',
            'tempat_lahir' => 'Bandung', 'tgl_lahir' => '1995-01-01', 'jenis_kelamin' => 'L',
            'profesi' => 'Guru', 'instansi' => 'SMA 1', 'alamat_ktp' => 'Jl. KTP 1', 'alamat_domisili' => 'Jl. Domisili 2',
            'pendidikan' => 'S1', 'nama_sekolah' => 'UGM',
            'id_program' => $program->id, 'program_schedule_id' => $jadwal->id,
            'jenis_bayar' => 'FULL', 'status_bayar' => 'sudah', 'metode_bayar_manual' => 'tunai',
            'tanggal_bayar' => now()->subDay()->toDateString(),
        ];
    }

    public static function promo(array $atribut = []): PromoCode
    {
        return PromoCode::create($atribut + [
            'code' => 'HEMAT10', 'name' => 'Hemat 10', 'value' => 10, 'is_percentage' => true,
            'is_active' => true, 'max_usage' => null, 'used_count' => 0,
            'created_by' => User::factory()->create()->id,
        ]);
    }

    /** Pesanan manual yang SUDAH tersimpan, dibuat lewat jalur sebenarnya (action), bukan factory. */
    public static function pesananManual(User $admin, array $o = [], ?Program $program = null, ?ProgramSchedule $jadwal = null): PesanProgram
    {
        $program ??= self::program();
        $jadwal ??= self::jadwal($program);

        return app(\App\Actions\Checkout\CreateManualRegistration::class)
            ->handle(self::data($program, $jadwal, $o), null, $admin)
            ->order;
    }
}
