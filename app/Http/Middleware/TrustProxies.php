<?php

namespace App\Http\Middleware;

use Illuminate\Http\Middleware\TrustProxies as Middleware;
use Illuminate\Http\Request;

class TrustProxies extends Middleware
{
    /**
     * The trusted proxies for this application.
     *
     * Diisi lewat config('app.trusted_proxies') / env TRUSTED_PROXIES (lihat proxies()).
     * Default kosong = tidak ada proxy tepercaya, sehingga X-Forwarded-For dari klien
     * diabaikan dan rate limit tidak bisa dihindari dengan header palsu.
     *
     * @var array<int, string>|string|null
     */
    protected $proxies;

    /**
     * The headers that should be used to detect proxies.
     *
     * @var int
     */
    protected $headers =
        Request::HEADER_X_FORWARDED_FOR |
        Request::HEADER_X_FORWARDED_HOST |
        Request::HEADER_X_FORWARDED_PORT |
        Request::HEADER_X_FORWARDED_PROTO |
        Request::HEADER_X_FORWARDED_AWS_ELB;

    /**
     * IP/CIDR proxy tepercaya dari env TRUSTED_PROXIES (dipisah koma).
     *
     * @return array<int, string>|string|null
     */
    protected function proxies()
    {
        $configured = config('app.trusted_proxies');

        if (is_string($configured)) {
            $configured = trim($configured);

            return $configured === '' ? null : $configured;
        }

        return $configured ?: $this->proxies;
    }
}
