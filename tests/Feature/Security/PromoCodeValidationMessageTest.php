<?php

namespace Tests\Feature\Security;

use App\Models\PesanProgram;
use App\Models\Program;
use App\Models\PromoCode;
use App\Models\ReferralCode;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Review PR #2: kode yang tidak ditemukan dijawab generik (anti enumerasi),
 * tetapi kode yang ditemukan dijawab dengan alasan spesifik supaya peserta
 * tahu harus berbuat apa (bukan sekadar "Kode tidak valid").
 */
class PromoCodeValidationMessageTest extends TestCase
{
    use RefreshDatabase;

    private const KUOTA_PENUH = 'Kuota kode ini sedang penuh. Coba lagi nanti atau gunakan kode lain.';

    private const KEDALUWARSA = 'Kode ini sudah kedaluwarsa.';

    private const TIDAK_BERLAKU = 'Kode ini tidak berlaku untuk program ini.';

    private const TIDAK_AKTIF = 'Kode ini sedang tidak aktif.';

    private function program(string $judul = 'Program Uji'): Program
    {
        return Program::create(['title' => $judul, 'harga' => 1000000, 'content' => 'x', 'status' => 'active']);
    }

    private function promo(array $atribut = []): PromoCode
    {
        return PromoCode::create(array_merge([
            'code' => 'HEMAT', 'name' => 'Hemat', 'value' => 1000, 'is_percentage' => false,
            'is_active' => true, 'used_count' => 0, 'created_by' => User::factory()->create()->id,
        ], $atribut));
    }

    private function referral(array $atribut = []): ReferralCode
    {
        return ReferralCode::create(array_merge([
            'code' => 'REF', 'type' => 'cashback', 'name' => 'Ref', 'value' => 10, 'is_percentage' => true,
            'is_active' => true, 'used_count' => 0, 'created_by' => User::factory()->create()->id,
        ], $atribut));
    }

    private function cek(string $code, Program $program)
    {
        return $this->postJson(route('promo-code.validate'), [
            'code' => $code,
            'price' => 1000000,
            'program_id' => $program->id,
        ]);
    }

    private function pesananBelumBayar(string $kolomKode, int $kodeId, $dibuat = null): PesanProgram
    {
        $order = new PesanProgram([
            'id_program' => 1, 'nama' => 'Peserta', 'email' => 'p@example.com', 'no_hp' => '0812',
            'tempat_lahir' => 'Yogyakarta', 'tgl_lahir' => '1995-01-01', 'jenis_kelamin' => 'L',
            'alamat_ktp' => 'Jl. Uji', 'alamat_domisili' => 'Jl. Uji', 'pendidikan' => 'S1',
        ]);
        $order->forceFill([
            'harga' => 900000, 'admin_fee' => 4440, 'status' => 'process_full', $kolomKode => $kodeId,
            'created_at' => $dibuat ?? now(),
        ])->save();

        return $order;
    }

    // ------------------------------------------------------------------
    // Tidak ditemukan -> tetap generik
    // ------------------------------------------------------------------

    public function test_kode_yang_tidak_ada_tetap_dijawab_generik(): void
    {
        $this->cek('TIDAKADA', $this->program())
            ->assertStatus(422)
            ->assertExactJson(['valid' => false, 'message' => 'Kode tidak valid']);
    }

    // ------------------------------------------------------------------
    // Kode promo: alasan spesifik
    // ------------------------------------------------------------------

    public function test_promo_kuota_penuh(): void
    {
        $this->promo(['max_usage' => 1, 'used_count' => 1]);

        $this->cek('HEMAT', $this->program())
            ->assertStatus(422)
            ->assertExactJson(['valid' => false, 'message' => self::KUOTA_PENUH]);
    }

    public function test_promo_kuota_penuh_karena_slot_direservasi_pesanan_belum_bayar(): void
    {
        $promo = $this->promo(['max_usage' => 1, 'used_count' => 0]);
        $this->pesananBelumBayar('promo_code_id', $promo->id);

        $this->cek('HEMAT', $this->program())
            ->assertStatus(422)
            ->assertExactJson(['valid' => false, 'message' => self::KUOTA_PENUH]);
    }

    public function test_promo_reservasi_kedaluwarsa_melepas_slot(): void
    {
        $promo = $this->promo(['max_usage' => 1, 'used_count' => 0]);
        $this->pesananBelumBayar('promo_code_id', $promo->id, now()->subHours(25));

        $this->cek('HEMAT', $this->program())->assertOk()->assertJson(['valid' => true]);
    }

    public function test_promo_kedaluwarsa(): void
    {
        $this->promo(['expired_at' => now()->subDay()]);

        $this->cek('HEMAT', $this->program())
            ->assertStatus(422)
            ->assertExactJson(['valid' => false, 'message' => self::KEDALUWARSA]);
    }

    public function test_promo_tidak_berlaku_untuk_program_ini(): void
    {
        $lain = $this->program('Program Lain');
        $target = $this->program('Program Target');
        $this->promo()->programs()->attach($lain->id);

        $this->cek('HEMAT', $target)
            ->assertStatus(422)
            ->assertExactJson(['valid' => false, 'message' => self::TIDAK_BERLAKU]);

        $this->cek('HEMAT', $lain)->assertOk()->assertJson(['valid' => true]);
    }

    public function test_promo_tidak_aktif(): void
    {
        $this->promo(['is_active' => false]);

        $this->cek('HEMAT', $this->program())
            ->assertStatus(422)
            ->assertExactJson(['valid' => false, 'message' => self::TIDAK_AKTIF]);
    }

    // ------------------------------------------------------------------
    // Kode referral: aturan yang sama
    // ------------------------------------------------------------------

    public function test_referral_kuota_penuh_termasuk_reservasi(): void
    {
        $referral = $this->referral(['max_usage' => 1, 'used_count' => 0]);
        $this->pesananBelumBayar('referral_code_id', $referral->id);

        $this->cek('REF', $this->program())
            ->assertStatus(422)
            ->assertExactJson(['valid' => false, 'message' => self::KUOTA_PENUH]);
    }

    public function test_referral_kedaluwarsa(): void
    {
        $this->referral(['expired_at' => now()->subDay()]);

        $this->cek('REF', $this->program())
            ->assertStatus(422)
            ->assertExactJson(['valid' => false, 'message' => self::KEDALUWARSA]);
    }

    public function test_referral_tidak_berlaku_untuk_program_ini(): void
    {
        $lain = $this->program('Program Lain');
        $target = $this->program('Program Target');
        $this->referral()->programs()->attach($lain->id);

        $this->cek('REF', $target)
            ->assertStatus(422)
            ->assertExactJson(['valid' => false, 'message' => self::TIDAK_BERLAKU]);
    }

    public function test_referral_tidak_aktif(): void
    {
        $this->referral(['is_active' => false]);

        $this->cek('REF', $this->program())
            ->assertStatus(422)
            ->assertExactJson(['valid' => false, 'message' => self::TIDAK_AKTIF]);
    }

    public function test_alasan_spesifik_tetap_dibatasi_throttle(): void
    {
        // Pengecekan alasan spesifik membuka bahwa kode ada; brute force ditahan throttle 10/menit.
        $this->promo(['expired_at' => now()->subDay()]);
        $program = $this->program();

        for ($i = 1; $i <= 10; $i++) {
            $this->cek('HEMAT', $program)->assertStatus(422);
        }

        $this->cek('HEMAT', $program)->assertStatus(429);
    }

    // ------------------------------------------------------------------
    // Model yang sama dipakai pendaftaran (pesanProgramStore); pesannya di PesanProgramStoreQuotaTest
    // ------------------------------------------------------------------

    public function test_model_mengembalikan_pesan_yang_sama_untuk_promo_dan_referral(): void
    {
        $program = $this->program();
        $promo = $this->promo(['max_usage' => 1, 'used_count' => 1]);
        $referral = $this->referral(['max_usage' => 1, 'used_count' => 1]);

        $this->assertSame(self::KUOTA_PENUH, $promo->getValidationError($program->id));
        $this->assertSame(self::KUOTA_PENUH, $referral->getValidationError($program->id));
    }
}
