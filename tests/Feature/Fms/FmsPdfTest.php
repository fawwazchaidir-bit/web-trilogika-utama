<?php

use App\Services\Fms\FmsClient;
use App\Services\Fms\FmsPdf;
use App\Services\Fms\FmsPdfHasil;
use App\Services\Fms\FmsSigner;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Carbon;
use Tests\Support\FmsFixtures as FX;

/**
 * FmsClient::ambilPdf (dipakai pengirim email tahap berikutnya): PDF dari FMS hanya dianggap sah bila base64 ketat, sha256
 * cocok, berawalan %PDF, dalam batas ukuran, dan jenis dokumen dikenal. Selain itu tidak ada lampiran. Tidak ada jaringan nyata.
 */
const PDF_ORDER_ID = '9b1f2c1e-3a45-4c0e-9d3b-0f6a7e1b2c3d';

beforeEach(function () {
    $this->travelTo(Carbon::parse('2026-12-08 10:00:00', 'Asia/Jakarta'));
});

function pdfIsi(): string
{
    return "%PDF-1.4\n1 0 obj<</Type/Catalog>>endobj\ntrailer<</Root 1 0 R>>\n%%EOF\n";
}

/** @return array{0: int, 1: array<string, mixed>, 2: array<string, string>} */
function pdfBalasan(array $data = [], int $status = 200): array
{
    $isi = pdfIsi();

    return [$status, ['data' => $data + [
        'filename' => 'Invoice_00457_Budi_Santoso.pdf',
        'contentType' => 'application/pdf',
        'documentType' => 'INVOICE',
        'invoiceNumber' => '00457',
        'paymentStatus' => 'PARTIAL',
        'sha256' => hash('sha256', $isi),
        'paidAsOf' => 500000,
        'contentBase64' => base64_encode($isi),
    ]], ['X-Request-Id' => 'req-pdf-1']];
}

function pdfKlien(): FmsClient
{
    return new FmsClient(FX::BASE_URL, FX::KEY_ID, FX::RAHASIA);
}

it('PDF sah: byte, nama, jenis dokumen, nomor, status, dan sha256 terverifikasi; permintaan GET bertanda tangan ke .../pdf', function () {
    $rekam = FX::palsukan([pdfBalasan()]);

    $hasil = pdfKlien()->ambilPdf(strtoupper(PDF_ORDER_ID));
    $r = $rekam[0];

    expect($hasil->berhasil())->toBeTrue()
        ->and($hasil->galat)->toBeNull()
        ->and($hasil->pdf)->toBeInstanceOf(FmsPdf::class)
        ->and($hasil->pdf->isi)->toBe(pdfIsi())
        ->and($hasil->pdf->namaBerkas)->toBe('Invoice_00457_Budi_Santoso.pdf')
        ->and($hasil->pdf->jenisDokumen)->toBe('INVOICE')
        ->and($hasil->pdf->nomorInvoice)->toBe('00457')
        ->and($hasil->pdf->statusPembayaran)->toBe('PARTIAL')
        ->and($hasil->pdf->sha256)->toBe(hash('sha256', pdfIsi()))
        ->and($hasil->pdf->ukuran())->toBe(strlen(pdfIsi()))
        ->and($hasil->respons->requestId)->toBe('req-pdf-1')
        ->and($r->method())->toBe('GET')
        ->and($r->url())->toBe('https://keuangan.example.id/api/integration/v1/participant-payments/'.PDF_ORDER_ID.'/pdf')
        ->and($r->header('X-FMS-Signature'))->toBe([FmsSigner::tandaTangan(FX::RAHASIA, 'GET', '/api/integration/v1/participant-payments/'.PDF_ORDER_ID.'/pdf', '', $r->header('X-FMS-Timestamp')[0], $r->header('X-FMS-Nonce')[0], '')]);
});

it('jenis dokumen KWITANSI dibaca dari respons PDF (bukan dari jenis pembayaran)', function () {
    FX::palsukan([pdfBalasan(['documentType' => 'kwitansi', 'filename' => 'Kwitansi_00458_Budi.pdf', 'paymentStatus' => 'PAID'])]);

    $hasil = pdfKlien()->ambilPdf(PDF_ORDER_ID);

    expect($hasil->pdf->jenisDokumen)->toBe('KWITANSI')->and($hasil->pdf->statusPembayaran)->toBe('PAID');
});

it('PDF tidak lolos verifikasi -> RUSAK, tidak ada lampiran', function (array $data) {
    FX::palsukan([pdfBalasan($data)]);

    $hasil = pdfKlien()->ambilPdf(PDF_ORDER_ID);

    expect($hasil->berhasil())->toBeFalse()->and($hasil->pdf)->toBeNull()->and($hasil->galat)->toBe(FmsPdfHasil::RUSAK)->and($hasil->detail)->not->toBeNull();
})->with([
    'sha256 tidak cocok' => [['sha256' => str_repeat('a', 64)]],
    'sha256 bukan heksa 64' => [['sha256' => 'abc']],
    'sha256 hilang' => [['sha256' => null]],
    'base64 rusak' => [['contentBase64' => '%%%bukan-base64%%%']],
    'base64 kosong' => [['contentBase64' => '']],
    'bukan PDF (awalan salah)' => [['contentBase64' => base64_encode('<html>halaman proxy</html>'), 'sha256' => hash('sha256', '<html>halaman proxy</html>')]],
    'jenis dokumen tidak dikenal' => [['documentType' => 'FAKTUR']],
    'jenis dokumen hilang' => [['documentType' => null]],
    'isi bukan string' => [['contentBase64' => ['x']]],
]);

it('PDF melebihi batas ukuran ditolak', function () {
    $besar = '%PDF-'.str_repeat('x', FmsPdfHasil::MAKS_BYTE);
    FX::palsukan([pdfBalasan(['contentBase64' => base64_encode($besar), 'sha256' => hash('sha256', $besar)])]);

    $hasil = pdfKlien()->ambilPdf(PDF_ORDER_ID);

    expect($hasil->galat)->toBe(FmsPdfHasil::RUSAK)->and($hasil->pdf)->toBeNull();
});

it('balasan tanpa data PDF ditolak', function () {
    FX::palsukan([[200, ['data' => null], []]]);

    expect(pdfKlien()->ambilPdf(PDF_ORDER_ID)->galat)->toBe(FmsPdfHasil::RUSAK);
});

it('404 = BELUM_ADA; gangguan, otentikasi, batas laju, dan jaringan = GAGAL_HTTP', function (array|Throwable $balasan, string $galat) {
    FX::palsukan([$balasan]);

    $hasil = pdfKlien()->ambilPdf(PDF_ORDER_ID);

    expect($hasil->galat)->toBe($galat)->and($hasil->pdf)->toBeNull();
})->with([
    '404' => [fn () => FX::galat(404, 'NOT_FOUND', 'INVOICE_NOT_FOUND'), FmsPdfHasil::BELUM_ADA],
    '500' => [fn () => FX::galat(500, 'INTERNAL'), FmsPdfHasil::GAGAL_HTTP],
    '401' => [fn () => FX::galat(401, 'AUTH_FAILED'), FmsPdfHasil::GAGAL_HTTP],
    '429' => [fn () => FX::galat(429, 'RATE_LIMITED'), FmsPdfHasil::GAGAL_HTTP],
    'jaringan' => [fn () => new ConnectionException('timeout'), FmsPdfHasil::GAGAL_HTTP],
]);

it('orderId yang bukan UUID dilempar sebagai kesalahan program (path ikut ditandatangani)', function () {
    FX::palsukan([pdfBalasan()]);

    expect(fn () => pdfKlien()->ambilPdf('../etc/passwd'))->toThrow(InvalidArgumentException::class);
});

it('nama lampiran dibersihkan: tanpa path, tanpa karakter aneh, selalu berakhiran .pdf', function (mixed $masuk, string $jenis, string $keluar) {
    expect(FmsPdfHasil::namaAman($masuk, $jenis))->toBe($keluar);
})->with([
    ['Invoice_00457_Budi_Santoso.pdf', 'INVOICE', 'Invoice_00457_Budi_Santoso.pdf'],
    ['../../etc/passwd', 'INVOICE', 'passwd.pdf'],
    ['..\\..\\windows\\sistem.pdf', 'INVOICE', 'sistem.pdf'],
    ['Kwitansi 00458 Budi (1).PDF', 'KWITANSI', 'Kwitansi_00458_Budi__1_.pdf'],
    ['<script>alert(1)</script>.pdf', 'INVOICE', 'script_.pdf'],
    ['<b>x</b>y.pdf', 'INVOICE', 'b_y.pdf'],
    ['a<b>c.pdf', 'INVOICE', 'a_b_c.pdf'],
    ['', 'INVOICE', 'Invoice.pdf'],
    [null, 'KWITANSI', 'Kwitansi.pdf'],
    ['....', 'KWITANSI', 'Kwitansi.pdf'],
    [['x'], 'INVOICE', 'Invoice.pdf'],
    [str_repeat('a', 300).'.pdf', 'INVOICE', str_repeat('a', 120).'.pdf'],
]);

it('objek PDF tidak membocorkan isi lewat var_dump', function () {
    FX::palsukan([pdfBalasan()]);
    $hasil = pdfKlien()->ambilPdf(PDF_ORDER_ID);

    ob_start();
    var_dump($hasil->pdf);
    $keluaran = (string) ob_get_clean();

    expect($keluaran)->not->toContain('%PDF')->and($keluaran)->toContain('Invoice_00457_Budi_Santoso.pdf');
});
