<?php

namespace Midtrans;

/**
 * Stub HTTP bawaan SDK Midtrans (ApiRequestor memeriksa class ini).
 * Dengan $stubHttp = true, Snap::getSnapToken() tidak menyentuh jaringan dan
 * mengembalikan $stubHttpResponse. Nonaktif secara default; test yang butuh
 * wajib menyalakan di setUp dan mematikan di tearDown (MT_Tests::reset()).
 */
class MT_Tests
{
    public static $stubHttp = false;

    public static $stubHttpResponse;

    public static $stubHttpStatus;

    public static $lastHttpRequest;

    public static function reset(): void
    {
        self::$stubHttp = false;
        self::$stubHttpResponse = null;
        self::$lastHttpRequest = null;
    }
}
