<?php

namespace Tests\Feature\Security;

use App\Models\Program;
use App\Models\PromoCode;
use App\Models\ReferralCode;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * TUGAS 2.1 — W2: rate limit endpoint publik + pesan error kode seragam.
 */
class PublicRateLimitTest extends TestCase
{
    use RefreshDatabase;

    private function admin(): User
    {
        return User::factory()->create();
    }

    public function test_pesan_program_store_request_ke_6_per_menit_kena_429(): void
    {
        // Payload kosong -> 422 validasi; yang diuji adalah throttle-nya.
        for ($i = 1; $i <= 5; $i++) {
            $this->postJson(route('pesan.program.store'), [])->assertStatus(422);
        }

        $this->postJson(route('pesan.program.store'), [])->assertStatus(429);
    }

    public function test_meta_sukses_request_ke_6_per_menit_kena_429(): void
    {
        for ($i = 1; $i <= 5; $i++) {
            $this->postJson(route('meta.store'), [])->assertStatus(422);
        }

        $this->postJson(route('meta.store'), [])->assertStatus(429);
    }

    public function test_limit_form_tidak_dibagi_antar_route(): void
    {
        // 5 pesanan habis, tetapi form lead Meta dari IP yang sama masih boleh.
        for ($i = 1; $i <= 5; $i++) {
            $this->postJson(route('pesan.program.store'), [])->assertStatus(422);
        }

        $this->postJson(route('meta.store'), [])->assertStatus(422);
    }

    public function test_limit_form_per_ip_ip_lain_tidak_terkena(): void
    {
        for ($i = 1; $i <= 6; $i++) {
            $this->postJson(route('pesan.program.store'), []);
        }
        $this->postJson(route('pesan.program.store'), [])->assertStatus(429);

        $this->withServerVariables(['REMOTE_ADDR' => '203.0.113.9'])
            ->postJson(route('pesan.program.store'), [])
            ->assertStatus(422);
    }

    public function test_cek_kode_promo_request_ke_11_per_menit_kena_429(): void
    {
        for ($i = 1; $i <= 10; $i++) {
            $this->postJson(route('promo-code.validate'), [])->assertStatus(422);
        }

        $this->postJson(route('promo-code.validate'), [])->assertStatus(429);
    }

    public function test_pencarian_sertifikat_request_ke_31_per_menit_kena_429(): void
    {
        for ($i = 1; $i <= 30; $i++) {
            $this->get(route('sertifikat.search'))->assertOk();
        }

        $this->get(route('sertifikat.search'))->assertStatus(429);
    }

    // ------------------------------------------------------------------
    // Pesan error kode seragam (anti enumerasi)
    // ------------------------------------------------------------------

    private function cek(string $code, Program $program)
    {
        return $this->postJson(route('promo-code.validate'), [
            'code' => $code,
            'price' => 1000000,
            'program_id' => $program->id,
        ]);
    }

    public function test_semua_kegagalan_kode_dijawab_identik(): void
    {
        $program = Program::create(['title' => 'Program Uji', 'harga' => 1000000, 'content' => 'x', 'status' => 'active']);
        $admin = $this->admin();

        PromoCode::create([
            'code' => 'MATI', 'name' => 'Mati', 'value' => 1000, 'is_percentage' => false,
            'is_active' => false, 'used_count' => 0, 'created_by' => $admin->id,
        ]);
        PromoCode::create([
            'code' => 'KADALUARSA', 'name' => 'Lama', 'value' => 1000, 'is_percentage' => false,
            'is_active' => true, 'expired_at' => now()->subDay(), 'used_count' => 0, 'created_by' => $admin->id,
        ]);
        PromoCode::create([
            'code' => 'HABIS', 'name' => 'Habis', 'value' => 1000, 'is_percentage' => false,
            'is_active' => true, 'max_usage' => 1, 'used_count' => 1, 'created_by' => $admin->id,
        ]);
        ReferralCode::create([
            'code' => 'REFMATI', 'type' => 'cashback', 'name' => 'Ref', 'value' => 10, 'is_percentage' => true,
            'is_active' => false, 'used_count' => 0, 'created_by' => $admin->id,
        ]);
        ReferralCode::create([
            'code' => 'REFLAMA', 'type' => 'cashback', 'name' => 'Ref', 'value' => 10, 'is_percentage' => true,
            'is_active' => true, 'expired_at' => now()->subDay(), 'used_count' => 0, 'created_by' => $admin->id,
        ]);

        $jawaban = [];
        foreach (['TIDAKADA', 'MATI', 'KADALUARSA', 'HABIS', 'REFMATI', 'REFLAMA'] as $kode) {
            $res = $this->cek($kode, $program);
            $jawaban[$kode] = [$res->getStatusCode(), $res->json()];
        }

        $this->assertSame([422, ['valid' => false, 'message' => 'Kode tidak valid']], $jawaban['TIDAKADA']);
        // Semua jawaban gagal identik dengan "kode tidak ada".
        foreach ($jawaban as $kode => $hasil) {
            $this->assertSame($jawaban['TIDAKADA'], $hasil, "Jawaban untuk {$kode} membedakan penyebab gagal");
        }
    }

    public function test_kode_valid_tetap_diterima(): void
    {
        $program = Program::create(['title' => 'Program Uji', 'harga' => 1000000, 'content' => 'x', 'status' => 'active']);
        PromoCode::create([
            'code' => 'HEMAT50', 'name' => 'Hemat', 'value' => 50000, 'is_percentage' => false,
            'is_active' => true, 'used_count' => 0, 'created_by' => $this->admin()->id,
        ]);

        $this->cek('hemat50', $program)
            ->assertOk()
            ->assertJson(['valid' => true, 'type' => 'promo', 'final_price' => 950000]);
    }
}
