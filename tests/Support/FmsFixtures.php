<?php

namespace Tests\Support;

use App\Models\PembayaranPesanan;
use App\Models\PesanProgram;
use Illuminate\Support\Str;

/**
 * Persiapan bersama test integrasi FMS: konfigurasi yang menyala, objek transaksi Midtrans yang cocok dengan pesanan, dan
 * pencatatan pembayaran lewat jalur sebenarnya (PembayaranService::catatDariMidtrans). Tidak ada jaringan nyata.
 */
final class FmsFixtures
{
    public const KEY_ID = 'fmsk_0123456789abcdef0123';

    public const RAHASIA = 'fmss_rahasia-uji-jangan-bocor';

    public const BASE_URL = 'https://keuangan.example.id';

    /** Go-live uji: sebelum tanggal "sekarang" yang dipakai tes (2026-12-08). */
    public const GO_LIVE = '2026-12-01';

    /**
     * Nyalakan integrasi dengan konfigurasi lengkap; $ubah menimpa sebagian (mis. ['go_live_date' => '']).
     *
     * @param  array<string, mixed>  $ubah
     */
    public static function aktifkan(array $ubah = []): void
    {
        config(['fms' => array_replace(config('fms'), [
            'enabled' => true,
            'base_url' => self::BASE_URL,
            'key_id' => self::KEY_ID,
            'secret' => self::RAHASIA,
            'go_live_date' => self::GO_LIVE,
        ], $ubah)]);
    }

    /**
     * Transaksi settlement yang cocok dengan pesanan (gross = harga + biaya admin), dengan transaction_id yang tetap untuk
     * pesanan yang sama. $ubah menimpa field mana pun.
     *
     * @param  array<string, mixed>  $ubah
     */
    public static function transaksi(PesanProgram $pesanan, array $ubah = []): object
    {
        $gross = (int) round((float) $pesanan->harga + (float) $pesanan->admin_fee);
        $hash = md5((string) $pesanan->uuid);

        return (object) ($ubah + [
            'order_id' => (string) $pesanan->order_id,
            'transaction_id' => Str::of($hash)->substr(0, 8).'-'.Str::of($hash)->substr(8, 4).'-4'.Str::of($hash)->substr(13, 3).'-a'.Str::of($hash)->substr(17, 3).'-'.Str::of($hash)->substr(20, 12),
            'transaction_status' => 'settlement',
            'fraud_status' => 'accept',
            'status_code' => '200',
            'gross_amount' => number_format($gross, 2, '.', ''),
            'payment_type' => 'qris',
            'settlement_time' => '2026-12-08 09:30:00',
        ]);
    }

    /**
     * Catat pembayaran Midtrans pesanan ini lewat PembayaranService (jalur nyata, termasuk hook outbox bila FMS menyala).
     *
     * @param  array<string, mixed>  $ubahTransaksi
     */
    public static function catat(PesanProgram $pesanan, array $ubahTransaksi = []): PembayaranPesanan
    {
        $baris = PembayaranFixtures::layanan()->catatDariMidtrans($pesanan, self::transaksi($pesanan, $ubahTransaksi));

        return $baris->fresh();
    }
}
