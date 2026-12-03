<?php

namespace Tests\Feature\Security;

use App\Providers\AppServiceProvider;
use ReflectionMethod;
use RuntimeException;
use Tests\TestCase;

/**
 * Fail-fast di production hanya untuk secret yang membuat pembayaran mati total
 * (Midtrans server key). Secret integrasi LMS/APL yang kosong tidak boleh
 * mematikan seluruh website: endpoint terkait cukup menjawab 401 + warning log.
 */
class RequiredSecretsTest extends TestCase
{
    private function cekSecretWajib(): void
    {
        $provider = new AppServiceProvider($this->app);
        $method = new ReflectionMethod($provider, 'ensureRequiredSecrets');
        $method->setAccessible(true);
        $method->invoke($provider);
    }

    private function production(): void
    {
        $this->app->detectEnvironment(fn () => 'production');
    }

    public function test_hanya_midtrans_server_key_yang_wajib(): void
    {
        $this->assertSame(['midtrans.server_key'], AppServiceProvider::REQUIRED_PRODUCTION_CONFIG);
    }

    public function test_production_tanpa_midtrans_server_key_gagal_boot(): void
    {
        $this->production();
        config(['midtrans.server_key' => '']);

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('midtrans.server_key');

        $this->cekSecretWajib();
    }

    public function test_production_tanpa_secret_lms_dan_apl_tetap_boot(): void
    {
        $this->production();
        config([
            'midtrans.server_key' => 'Mid-server-asli',
            'services.apl.api_key' => '',
            'services.lms.webhook_secret' => '',
        ]);

        $this->cekSecretWajib();

        $this->assertTrue(true); // tidak melempar
    }

    public function test_bukan_production_tidak_mengecek_apa_pun(): void
    {
        config(['midtrans.server_key' => '']);

        $this->cekSecretWajib();

        $this->assertTrue(true);
    }
}
