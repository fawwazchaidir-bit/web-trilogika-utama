<?php

namespace App\Helpers;

use App\Actions\Checkout\Registration;
use App\Models\FbAds;
use App\Models\PesanProgram;
use App\Models\Program;
use App\Services\Payment\MidtransPaymentService;
use Illuminate\Support\Facades\Log;

/**
 * Satu-satunya tempat yang menentukan (a) apakah Meta Pixel boleh aktif, (b) pixel
 * mana yang dipakai, dan (c) isi payload tiap event konversi.
 *
 * Semua jalur cetak pixel (komponen tracking, layout /meta) dan semua event
 * pendaftaran/pembayaran harus lewat sini, supaya server dan browser tidak pernah
 * berbeda pendapat dan `META_PIXEL_ENABLED=false` benar-benar mematikan semuanya.
 *
 * Peta event (keputusan D1/D2):
 * - Lead                 : pendaftaran berhasil dikirim (semua program), tanpa value.
 * - CompleteRegistration : pendaftaran gratis (payment_type = free), tanpa value.
 * - InitiateCheckout     : pembayaran dimulai (berbayar saja), value = pesan_programs.harga.
 * - Purchase             : pembayaran sukses (berbayar saja), value = pesan_programs.harga
 *                          (setelah promo, tanpa biaya layanan; DP = nominal DP).
 *
 * eventID = "{Event}:{ID numerik pesanan}". Sengaja bukan uuid: uuid adalah kunci akses
 * publik halaman bayar dan tidak boleh ikut dikirim ke pihak ketiga.
 */
class MetaPixelHelper
{
    /** Penanda agar peringatan "diblokir guard lingkungan" dicatat sekali per proses. */
    private static bool $guardWarned = false;

    /**
     * Saklar utama. Mati bila META_PIXEL_ENABLED bukan boolean true, atau bila aplikasi
     * tidak berjalan di production (kecuali META_PIXEL_ALLOW_NON_PRODUCTION=true).
     * Berlaku untuk SEMUA pixel: global, per program, dan per iklan.
     */
    public static function isActive(): bool
    {
        if (! filter_var(config('tracking.meta_pixel.enabled', false), FILTER_VALIDATE_BOOLEAN)) {
            return false;
        }

        if (app()->environment('production')
            || filter_var(config('tracking.meta_pixel.allow_non_production', false), FILTER_VALIDATE_BOOLEAN)) {
            return true;
        }

        if (! self::$guardWarned) {
            self::$guardWarned = true;
            Log::warning('Meta Pixel diaktifkan (META_PIXEL_ENABLED) tetapi dimatikan karena APP_ENV bukan production. '
                .'Pastikan APP_ENV=production di server produksi.');
        }

        return false;
    }

    /** Pixel global aktif: saklar utama menyala dan META_PIXEL_ID berformat valid. */
    public static function isEnabled(): bool
    {
        return self::isActive() && self::isValidPixelId(config('tracking.meta_pixel.pixel_id'));
    }

    /**
     * Pixel ID Meta selalu berupa 5-20 digit angka.
     */
    public static function isValidPixelId(mixed $id): bool
    {
        return (is_string($id) || is_int($id)) && preg_match('/^\d{5,20}$/', (string) $id) === 1;
    }

    /**
     * Pixel untuk sebuah program: pixel program (bila valid) > pixel global > tidak ada.
     * Mengembalikan null bila saklar utama mati. Nilai lama yang tidak valid (bukan 5-20
     * digit) diabaikan dan jatuh ke pixel global.
     */
    public static function getPixelIdForProgram(?Program $program = null): ?string
    {
        if (! self::isActive()) {
            return null;
        }

        if ($program && self::isValidPixelId($program->meta_pixel_id)) {
            return (string) $program->meta_pixel_id;
        }

        if (self::isValidPixelId(config('tracking.meta_pixel.pixel_id'))) {
            return (string) config('tracking.meta_pixel.pixel_id');
        }

        return null;
    }

    /** Pixel untuk landing iklan (/meta/{link}): pixel iklan bila valid, kalau tidak pixel global. */
    public static function pixelIdForFbAds(?FbAds $iklan): ?string
    {
        if (! self::isActive()) {
            return null;
        }

        if ($iklan && self::isValidPixelId($iklan->pixels)) {
            return (string) $iklan->pixels;
        }

        return self::isValidPixelId(config('tracking.meta_pixel.pixel_id'))
            ? (string) config('tracking.meta_pixel.pixel_id')
            : null;
    }

    /**
     * Event ViewContent halaman detail program.
     *
     * Urutan key dan tipe nilai dipertahankan persis seperti yang sebelumnya
     * dibangun di view, karena dipakai untuk optimasi iklan Meta.
     *
     * content_category: nama kategori program ("Induk > Anak" bila kategori
     * punya induk); 'Program' bila program tidak punya kategori.
     *
     * @return array<string, mixed>
     */
    public static function programViewContent(Program $program): array
    {
        // Eager load eksplisit (bukan lazy loading), aman dari preventLazyLoading.
        $program->loadMissing('category.parent');

        return [
            'content_name' => $program->title ?? 'Unknown Program',
            'content_ids' => [strval($program->id ?? 'unknown')],
            'content_type' => 'product',
            'content_category' => self::programCategoryName($program),
            'value' => (float) ($program->harga ?? 0),
            'currency' => 'IDR',
        ];
    }

    /**
     * Lead: pendaftaran berhasil dikirim. Tanpa value (D1).
     *
     * @return array{eventName: string, eventID: string, data: array<string, mixed>}|null
     */
    public static function lead(PesanProgram $order, Program $program): ?array
    {
        if (! self::dapatDikirim($order, $program)) {
            return null;
        }

        return self::event('Lead', $order, self::dasar($program) + ['content_category' => 'registration']);
    }

    /**
     * CompleteRegistration: hanya untuk pendaftaran gratis (payment_type = free), tanpa value.
     * "Gratis" ditentukan dari payment_type, bukan dari harga 0: promo 100% pada program
     * berbayar juga menghasilkan pesanan gratis.
     *
     * @return array{eventName: string, eventID: string, data: array<string, mixed>}|null
     */
    public static function completeRegistration(PesanProgram $order, Program $program): ?array
    {
        if (! self::dapatDikirim($order, $program) || ! self::isFreeOrder($order)) {
            return null;
        }

        return self::event('CompleteRegistration', $order, self::dasar($program) + ['status' => true]);
    }

    /**
     * InitiateCheckout: pesanan berbayar yang masih menunggu pembayaran dan belum lewat
     * masa berlaku pembayaran. Pesanan lunas, batal, gratis, atau kedaluwarsa tidak
     * menghasilkan event (mencegah event ulang saat halaman bayar dibuka kembali).
     *
     * @return array{eventName: string, eventID: string, data: array<string, mixed>}|null
     */
    public static function initiateCheckout(PesanProgram $order, Program $program): ?array
    {
        if (! self::dapatDikirimUntukBayar($order, $program) || self::masaBayarHabis($order)) {
            return null;
        }

        return self::event('InitiateCheckout', $order, self::dasar($program) + self::nilai($order) + ['num_items' => 1]);
    }

    /**
     * Purchase: payload yang dikirim browser saat pembayaran sukses. value = pesan_programs.harga
     * (D2): setelah promo, tanpa biaya layanan Midtrans; untuk DP = nominal DP. Pesanan
     * gratis tidak pernah menghasilkan Purchase.
     *
     * @return array{eventName: string, eventID: string, data: array<string, mixed>}|null
     */
    public static function purchase(PesanProgram $order, Program $program): ?array
    {
        if (! self::dapatDikirimUntukBayar($order, $program)) {
            return null;
        }

        return self::event('Purchase', $order, self::dasar($program) + self::nilai($order) + ['num_items' => 1]);
    }

    /**
     * Event yang dibawa respons JSON pendaftaran (CheckoutController::store).
     *
     * - events   : dikirim browser berurutan saat pendaftaran berhasil
     *              (berbayar: Lead + InitiateCheckout; gratis: Lead + CompleteRegistration)
     * - purchase : payload Purchase yang dikirim browser hanya saat Snap memanggil onSuccess
     *              (null untuk pesanan gratis)
     *
     * Mengembalikan null bila pixel tidak aktif untuk program ini.
     *
     * @return array{events: list<array<string, mixed>>, purchase: array<string, mixed>|null}|null
     */
    public static function forRegistration(Registration $registration): ?array
    {
        $order = $registration->order;
        $program = $registration->program;

        if (self::pixelIdFor($program) === null) {
            return null;
        }

        $events = $registration->isFree()
            ? [self::lead($order, $program), self::completeRegistration($order, $program)]
            : [self::lead($order, $program), self::initiateCheckout($order, $program)];

        return [
            'events' => array_values(array_filter($events)),
            'purchase' => self::purchase($order, $program),
        ];
    }

    /** Pixel valid yang dipakai untuk program ini, atau null bila pixel tidak aktif. */
    public static function pixelIdFor(?Program $program): ?string
    {
        return self::getPixelIdForProgram($program);
    }

    /** Pesanan total Rp0 yang langsung lunas tanpa Midtrans. */
    private static function isFreeOrder(PesanProgram $order): bool
    {
        return $order->payment_type === MidtransPaymentService::PAYMENT_TYPE_FREE;
    }

    /**
     * Syarat dasar semua event: pesanan sudah tersimpan dan pixel aktif untuk program ini. Pesanan manual (diinput admin
     * untuk peserta yang bayar langsung di kantor/lokasi) bukan konversi iklan, jadi tidak pernah mengirim event apa pun
     * (Lead, InitiateCheckout, Purchase, CompleteRegistration). Pesanan manual Rp0 bertipe free (aturan gratis menang),
     * jadi yang diperiksa juga penginputnya (diinputAdmin), bukan hanya payment_type manual.
     */
    private static function dapatDikirim(PesanProgram $order, Program $program): bool
    {
        return $order->getKey() !== null
            && ! $order->isManual()
            && ! $order->diinputAdmin()
            && self::pixelIdFor($program) !== null;
    }

    /** Syarat InitiateCheckout/Purchase: berbayar, masih menunggu pembayaran, dan bernilai > 0. */
    private static function dapatDikirimUntukBayar(PesanProgram $order, Program $program): bool
    {
        return self::dapatDikirim($order, $program)
            && ! self::isFreeOrder($order)
            && in_array($order->status, MidtransPaymentService::PENDING_STATUSES, true)
            && self::nilai($order)['value'] > 0;
    }

    /** Pesanan lebih tua dari masa berlaku pembayaran (sama dengan reservasi kuota promo, default 24 jam). */
    private static function masaBayarHabis(PesanProgram $order): bool
    {
        if ($order->created_at === null) {
            return false;
        }

        $jam = (int) config('payment.promo_reservation_hours', 24);

        return $order->created_at->copy()->addHours($jam)->isPast();
    }

    /**
     * Nilai konversi: SELALU float. Kolom decimal di MySQL terbaca sebagai string ("1250000.00"),
     * dan Meta menolak/menganggap lain nilai bertipe string.
     *
     * @return array{value: float, currency: string}
     */
    private static function nilai(PesanProgram $order): array
    {
        $harga = is_numeric($order->harga) ? (float) $order->harga : 0.0;

        return ['value' => max(0.0, $harga), 'currency' => 'IDR'];
    }

    /**
     * @return array<string, mixed>
     */
    private static function dasar(Program $program): array
    {
        return [
            'content_name' => (string) ($program->title ?? ''),
            'content_ids' => [strval($program->id)],
            'content_type' => 'product',
        ];
    }

    /**
     * @param  array<string, mixed>  $data
     * @return array{eventName: string, eventID: string, data: array<string, mixed>}
     */
    private static function event(string $name, PesanProgram $order, array $data): array
    {
        return [
            'eventName' => $name,
            'eventID' => $name.':'.$order->getKey(),
            'data' => $data,
        ];
    }

    /**
     * Nama kategori untuk content_category: "Induk > Anak" bila punya induk,
     * nama kategori bila tanpa induk, 'Program' bila tanpa kategori / nama kosong.
     */
    private static function programCategoryName(Program $program): string
    {
        $kategori = $program->category;
        $nama = trim((string) ($kategori->name ?? ''));
        if ($nama === '') {
            return 'Program';
        }

        $induk = trim((string) ($kategori->parent->name ?? ''));

        return $induk !== '' ? $induk.' > '.$nama : $nama;
    }
}
