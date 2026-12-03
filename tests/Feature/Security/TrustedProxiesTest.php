<?php

namespace Tests\Feature\Security;

use App\Providers\RouteServiceProvider;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Review T1: rate limit memakai $request->ip(), jadi harus benar di belakang
 * reverse proxy tanpa bisa dipalsukan lewat X-Forwarded-For.
 */
class TrustedProxiesTest extends TestCase
{
    use RefreshDatabase;

    private const PROXY = '10.0.0.5';

    private function kirim(string $remote, string $forwardedFor)
    {
        return $this->withServerVariables(['REMOTE_ADDR' => $remote])
            ->postJson(route('pesan.program.store'), [], ['X-Forwarded-For' => $forwardedFor]);
    }

    public function test_tanpa_proxy_tepercaya_x_forwarded_for_diabaikan(): void
    {
        config(['app.trusted_proxies' => null]);

        // Penyerang memutar X-Forwarded-For, tetapi tetap satu counter (REMOTE_ADDR sama).
        for ($i = 1; $i <= RouteServiceProvider::PUBLIC_FORM_PER_MINUTE; $i++) {
            $this->kirim('198.51.100.7', "203.0.113.".($i % 250 + 1))->assertStatus(422);
        }

        $this->kirim('198.51.100.7', '203.0.113.99')->assertStatus(429);
    }

    public function test_di_belakang_proxy_tepercaya_limit_dihitung_per_pengunjung(): void
    {
        config(['app.trusted_proxies' => self::PROXY]);

        // Satu pengunjung menghabiskan jatahnya...
        for ($i = 1; $i <= RouteServiceProvider::PUBLIC_FORM_PER_MINUTE; $i++) {
            $this->kirim(self::PROXY, '203.0.113.10')->assertStatus(422);
        }
        $this->kirim(self::PROXY, '203.0.113.10')->assertStatus(429);

        // ...pengunjung lain di belakang proxy yang sama tidak ikut terblokir.
        $this->kirim(self::PROXY, '203.0.113.11')->assertStatus(422);
    }

    public function test_proxy_tidak_tepercaya_tidak_bisa_memalsukan_ip(): void
    {
        config(['app.trusted_proxies' => self::PROXY]);

        // REMOTE_ADDR bukan proxy yang terdaftar -> header dari klien diabaikan.
        for ($i = 1; $i <= RouteServiceProvider::PUBLIC_FORM_PER_MINUTE; $i++) {
            $this->kirim('198.51.100.7', "203.0.113.".($i % 250 + 1))->assertStatus(422);
        }

        $this->kirim('198.51.100.7', '203.0.113.99')->assertStatus(429);
    }
}
