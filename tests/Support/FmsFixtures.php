<?php

namespace Tests\Support;

use App\Models\FmsOutbox;
use App\Models\PembayaranPesanan;
use App\Models\PesanProgram;
use ArrayObject;
use Closure;
use Illuminate\Http\Client\Factory as HttpFactory;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Throwable;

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

    /**
     * Pesanan berbayar lewat jalur nyata (PembayaranService::catatDariMidtrans) dengan FMS menyala, lengkap dengan baris
     * outbox yang ditulis hook (PENDING, jatuh tempo sekarang). Mengembalikan baris outbox itu. Data peserta sah dan tidak
     * ambigu supaya payload lolos validasi; $atribut dan $transaksi menimpa.
     *
     * @param  array<string, mixed>  $atribut
     * @param  array<string, mixed>  $transaksi
     */
    public static function outboxSiap(string $jenis = 'FULL', array $atribut = [], array $transaksi = []): FmsOutbox
    {
        self::aktifkan();

        $pesanan = PembayaranFixtures::pesanan($jenis, $atribut + [
            'admin_fee' => 4440,
            'nama' => 'Budi Santoso',
            'email' => 'budi@example.com',
            'no_hp' => '081234567890',
            'instansi' => 'PT Maju Jaya',
        ]);

        $buku = self::catat($pesanan, $transaksi);

        return FmsOutbox::query()->where('pembayaran_pesanan_id', $buku->id)->sole();
    }

    /**
     * Pesanan berbayar yang sinkronnya SUDAH tercatat di FMS (status_sinkron SENT) lewat jalur nyata: hook outbox, lalu
     * fms:kirim-outbox dengan balasan 201 palsu. Dengan $emailAktif (bawaan) sakelar email menyala sebelum pengiriman,
     * sehingga barisnya berstatus_email PENDING dan siap dikerjakan fms:kirim-email. Mengembalikan baris yang sudah disegarkan.
     *
     * @param  array<string, mixed>  $atribut  menimpa atribut pesanan
     * @param  array<string, mixed>  $invoice  menimpa field invoice pada balasan sukses (mis. documentType)
     */
    public static function outboxTerkirim(string $jenis = 'FULL', array $atribut = [], array $invoice = [], bool $emailAktif = true): FmsOutbox
    {
        $baris = self::outboxSiap($jenis, $atribut);

        if ($emailAktif) {
            config(['fms.email_enabled' => true]);
        }

        self::palsukan([self::sukses(201, $invoice)]);
        \Illuminate\Support\Facades\Artisan::call('fms:kirim-outbox');

        return FmsOutbox::query()->findOrFail($baris->id);
    }

    /** Isi PDF palsu yang lolos verifikasi (berawalan %PDF). */
    public static function pdfIsi(): string
    {
        return "%PDF-1.4\n1 0 obj<</Type/Catalog>>endobj\ntrailer<</Root 1 0 R>>\n%%EOF\n";
    }

    /**
     * Balasan GET .../pdf yang sah (kontrak v1.1 §5.3). $data menimpa field (mis. documentType KWITANSI, sha256 salah).
     *
     * @param  array<string, mixed>  $data
     * @param  array<string, string>  $header
     * @return array{0: int, 1: array<string, mixed>, 2: array<string, string>}
     */
    public static function pdf(array $data = [], int $status = 200, array $header = []): array
    {
        $isi = self::pdfIsi();

        return [$status, ['data' => $data + [
            'filename' => 'Invoice_00457_Budi_Santoso.pdf',
            'contentType' => 'application/pdf',
            'documentType' => 'INVOICE',
            'invoiceNumber' => '00457',
            'paymentStatus' => 'PARTIAL',
            'sha256' => hash('sha256', $isi),
            'paidAsOf' => 500000,
            'contentBase64' => base64_encode($isi),
        ]], $header + ['X-Request-Id' => 'req-pdf-1']];
    }

    /**
     * Palsukan seluruh panggilan ke FMS dengan antrean respons: elemen ke-i menjawab panggilan ke-i (elemen terakhir
     * diulang bila panggilan lebih banyak). Elemen = [status, badan, header] (lihat sukses()/galat()), Throwable
     * (dilempar, mis. ConnectionException), atau Closure(Request): mixed. Mengembalikan penampung permintaan yang masuk.
     *
     * @param  list<array{0: int, 1: array<string, mixed>, 2?: array<string, string>}|Throwable|Closure>  $antrian
     * @return ArrayObject<int, Request>
     */
    public static function palsukan(array $antrian): ArrayObject
    {
        $rekam = new ArrayObject;
        $urutan = 0;

        // Http::fake MENUMPUK stub (yang pertama cocok menang): pabrik baru supaya pemanggilan berikutnya benar-benar mengganti.
        Http::swap(new HttpFactory);

        Http::fake(function (Request $request) use ($rekam, $antrian, &$urutan) {
            $rekam->append($request);
            $item = $antrian[min($urutan, count($antrian) - 1)];
            $urutan++;

            if ($item instanceof Throwable) {
                throw $item;
            }

            if ($item instanceof Closure) {
                return $item($request);
            }

            return Http::response($item[1], $item[0], $item[2] ?? []);
        });

        return $rekam;
    }

    /**
     * Balasan sukses POST sesuai kontrak v1.1 §5.1.
     *
     * @param  array<string, mixed>  $invoice  menimpa field invoice
     * @return array{0: int, 1: array<string, mixed>, 2: array<string, string>}
     */
    public static function sukses(int $status = 201, array $invoice = [], array $header = []): array
    {
        return [$status, ['data' => [
            'invoice' => $invoice + [
                'id' => '0f6a7e1b-2c3d-4c0e-9d3b-9b1f2c1e3a45',
                'number' => '00457',
                'status' => 'ISSUED',
                'documentType' => 'INVOICE',
                'paymentStatus' => 'PARTIAL',
                'issuedAt' => '2026-12-08',
                'dueDate' => '2026-12-08',
                'total' => 1500000,
                'paid' => 500000,
                'balance' => 1000000,
                'credited' => 0,
                'payable' => 1000000,
                'settledByCreditNote' => false,
            ],
            'payment' => ['id' => 'a1b2c3d4-0000-4000-8000-000000000001', 'externalId' => 'midtrans:x', 'amount' => 500000, 'paidAt' => '2026-12-08T09:30:00+07:00'],
            'customer' => ['id' => 'a1b2c3d4-0000-4000-8000-000000000002', 'name' => 'Budi Santoso', 'email' => 'budi@example.com'],
            'created' => ['invoice' => true, 'payment' => true, 'customer' => true, 'product' => true],
        ]], $header + ['X-Request-Id' => 'req-sukses-1']];
    }

    /**
     * Balasan galat sesuai kontrak v1.1 §7. Pesan bebasnya SENGAJA memuat alamat email peserta: tes membuktikan teks bebas
     * FMS tidak pernah masuk kolom outbox, riwayat, maupun log.
     *
     * @param  array<string, mixed>  $tambahan  field tambahan di dalam error (mis. fieldErrors, serverTime)
     * @return array{0: int, 1: array<string, mixed>, 2: array<string, string>}
     */
    public static function galat(int $status, string $code, ?string $reason = null, array $tambahan = [], array $header = []): array
    {
        $galat = ['code' => $code, 'message' => 'Pesan bebas FMS untuk budi@example.com (Budi Santoso)'] + $tambahan;

        if ($reason !== null) {
            $galat['reason'] = $reason;
        }

        return [$status, ['error' => $galat], $header + ['X-Request-Id' => 'req-galat-1']];
    }
}
