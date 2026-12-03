<?php

namespace Tests\Feature\Security;

use App\Http\Middleware\ValidateApiKey;
use Illuminate\Http\Request;
use Tests\TestCase;

/**
 * TUGAS 1.2 — C4: API key APL/LMS tanpa nilai default, dibandingkan dengan hash_equals.
 */
class ApiKeyMiddlewareTest extends TestCase
{
    private function handle(?string $header): int
    {
        $request = Request::create('/api/peserta/check-email', 'GET');
        if ($header !== null) {
            $request->headers->set('X-API-Key', $header);
        }

        return (new ValidateApiKey)->handle($request, fn () => response('ok', 200))->getStatusCode();
    }

    public function test_tanpa_config_semua_request_ditolak(): void
    {
        config(['services.apl.api_key' => null]);

        $this->assertSame(401, $this->handle(null));
        $this->assertSame(401, $this->handle(''));
        // Nilai default lama tidak boleh lagi berlaku
        $this->assertSame(401, $this->handle('apl_secret_key_default'));
    }

    public function test_key_salah_ditolak_key_benar_diterima(): void
    {
        config(['services.apl.api_key' => 'kunci-rahasia-uji']);

        $this->assertSame(401, $this->handle(null));
        $this->assertSame(401, $this->handle('kunci-salah'));
        $this->assertSame(200, $this->handle('kunci-rahasia-uji'));
    }

    public function test_endpoint_peserta_menolak_tanpa_key(): void
    {
        config(['services.apl.api_key' => 'kunci-rahasia-uji']);

        $this->getJson('/api/peserta/check-email?email=a@b.c')->assertStatus(401);
    }
}
