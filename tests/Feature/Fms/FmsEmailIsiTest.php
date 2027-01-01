<?php

use App\Mail\InvoicePesertaMail;
use App\Models\PembayaranPesanan;
use App\Models\PesanProgram;
use App\Models\Program;
use App\Models\ProgramSchedule;
use App\Models\PromoCode;
use App\Models\Schema as SkemaSertifikasi;
use App\Services\Fms\FmsEmailIsi;
use App\Services\Fms\FmsKonfigurasi;
use App\Services\Fms\FmsPdf;
use App\Services\LmsService;
use App\Services\Payment\PanelPembayaran;
use App\Support\Rupiah;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Str;
use Tests\Support\FmsFixtures as FX;
use Tests\Support\PembayaranFixtures as F;

/**
 * Isi email invoice DP dan kwitansi (F-3): blok sisa pembayaran + batas pelunasan + tombol WhatsApp pada invoice DP, blok
 * "Langkah berikutnya" pada kwitansi, satu baris ajakan, dan versi text/plain yang memuat nilai yang SAMA dengan HTML.
 * Data pesanan dibuat lewat PembayaranService (jalur nyata), dokumen PDF disusun langsung (tanpa HTTP), dan tidak ada jaringan.
 */
beforeEach(function () {
    F::siapkanPeran();
    Cache::flush();
    Mail::fake();
    // "Hari ini" = 8 Des 2026 10:00 WIB.
    $this->travelTo(Carbon::parse('2026-12-08 10:00:00', 'Asia/Jakarta'));
    config([
        'contact.whatsapp' => '6281200000000',
        'contact.email' => 'info@example.test',
        'contact.phone' => '6281300000000',
        'services.lms.url' => '',
        'services.lms.login_url' => '',
        'fms.email_pelunasan_hari' => 1,
    ]);
});

// ---------------------------------------------------------------------------------------------------------------------
// Bantuan
// ---------------------------------------------------------------------------------------------------------------------

/**
 * Pesanan + buku pembayaran lewat PembayaranService. Opsi: jenis (DP|FULL), jadwal ([mulai, selesai] atau null), lms (bool),
 * nama, judul, pelunasan (nominal pelunasan sebagian yang ikut dicatat), atribut (menimpa atribut pesanan).
 *
 * @param  array<string, mixed>  $o
 * @return array{0: PesanProgram, 1: PembayaranPesanan}
 */
function eiSiapkan(array $o = []): array
{
    $o += ['jenis' => 'DP', 'jadwal' => ['2027-02-10 09:00:00', '2027-02-12 17:00:00'], 'lms' => false, 'nama' => 'Budi Santoso', 'judul' => 'Program Uji Pembayaran', 'pelunasan' => 0, 'atribut' => [], 'catatan_jadwal' => null];

    $program = F::program(judul: $o['judul']);

    if ($o['lms']) {
        $program->forceFill(['lms_course_id' => 4321])->save();
    }

    $jadwal = $o['jadwal'] === null ? null : ProgramSchedule::create([
        'program_id' => $program->id,
        'start_time' => $o['jadwal'][0],
        'end_time' => $o['jadwal'][1],
        'status' => 'open',
        'notes' => $o['catatan_jadwal'],
    ]);

    $pesanan = F::pesanan($o['jenis'], $o['atribut'] + [
        'id_program' => $program->id,
        'program_schedule_id' => $jadwal?->id,
        'nama' => $o['nama'],
        'email' => 'peserta.contoh@example.test',
    ]);

    $buku = $o['jenis'] === 'DP'
        ? F::layanan()->catat($pesanan, F::data(['jenis' => 'dp', 'nominal' => 500000]))
        : F::layanan()->catat($pesanan, F::data(['jenis' => 'penuh', 'nominal' => 1500000]));

    if ($o['pelunasan'] > 0) {
        F::layanan()->catat($pesanan->fresh(), F::data(['jenis' => 'pelunasan', 'nominal' => $o['pelunasan'], 'metode' => 'transfer_langsung']));
    }

    return [$pesanan->fresh(), $buku->fresh()];
}

function eiPdf(string $dokumen = 'INVOICE', ?string $nomor = '00457'): FmsPdf
{
    return new FmsPdf(FX::pdfIsi(), $dokumen.'_'.($nomor ?? 'x').'.pdf', $dokumen, $nomor, $dokumen === 'KWITANSI' ? 'PAID' : 'PARTIAL', hash('sha256', FX::pdfIsi()));
}

/** Isi email seperti yang dibangun pengirim (pesanan dimuat dengan relasi program dan jadwal). */
function eiIsi(PesanProgram $pesanan, PembayaranPesanan $buku, string $dokumen = 'INVOICE', ?string $nomor = '00457', ?string $cadangan = null): FmsEmailIsi
{
    $muat = PesanProgram::withTrashed()->with(['program', 'schedule'])->findOrFail($pesanan->id);

    return FmsEmailIsi::dari($muat, $buku->fresh(), eiPdf($dokumen, $nomor), $cadangan);
}

function eiHtml(FmsEmailIsi $isi): string
{
    return (new InvoicePesertaMail($isi, eiPdf($isi->jenisDokumen, $isi->nomorDokumen)))->render();
}

function eiTeks(FmsEmailIsi $isi): string
{
    return view(InvoicePesertaMail::VIEW_TEKS, ['isi' => $isi])->render();
}

/** href tombol (a.button) pertama pada HTML email, sudah di-decode seperti yang dibuka klien email; null bila tidak ada. */
function eiHrefTombol(string $html): ?string
{
    $dom = new DOMDocument;
    @$dom->loadHTML('<?xml encoding="utf-8"?>'.$html);

    foreach ((new DOMXPath($dom))->query('//a[contains(concat(" ", normalize-space(@class), " "), " button ")]') as $a) {
        return $a->getAttribute('href');
    }

    return null;
}

/** @return list<string> semua href pada HTML email */
function eiSemuaHref(string $html): array
{
    $dom = new DOMDocument;
    @$dom->loadHTML('<?xml encoding="utf-8"?>'.$html);
    $hasil = [];

    foreach ((new DOMXPath($dom))->query('//a[@href]') as $a) {
        $hasil[] = $a->getAttribute('href');
    }

    return $hasil;
}

/** Teks pesan WhatsApp (parameter text) dari tautan wa.me, setelah di-decode SATU kali oleh penerima. */
function eiPesanWa(string $url): string
{
    $bagian = parse_url($url);
    parse_str((string) ($bagian['query'] ?? ''), $query);

    return (string) ($query['text'] ?? '');
}

/** Ambil nilai "Sisa pembayaran: Rp ..." dan batas "paling lambat ..." dari HTML atau teks. */
function eiSisaDanBatas(string $isi): array
{
    preg_match('/Sisa pembayaran: (Rp [\d.]+)/', strip_tags($isi), $sisa);
    preg_match('/paling lambat (.+?)(?: \([^)]*\))?\.(?:\s|$)/', strip_tags($isi), $batas);

    return [$sisa[1] ?? null, $batas[1] ?? null];
}

/**
 * Pola HTML kalimat batas: tebal pada tanggal (atribut style hasil inliner CSS ikut diperbolehkan), lalu keterangan dalam kurung
 * (bawaan "H-1 sebelum pelaksanaan diklat"; null untuk batas yang bukan tanggal, tanpa kurung sama sekali).
 */
function eiPolaBatas(string $batas, ?string $keterangan = 'H-1 sebelum pelaksanaan diklat'): string
{
    return '/Mohon dilunasi paling lambat <strong[^>]*>'.preg_quote($batas, '/').'<\/strong>'
        .($keterangan === null ? '' : ' \('.preg_quote($keterangan, '/').'\)').'\./';
}

/**
 * Muat berkas config dengan variabel env berawalan tertentu dikosongkan, supaya yang diuji adalah BAWAAN berkasnya, bukan isi
 * .env mesin yang menjalankan tes (mis. .env lama dengan FMS_EMAIL_PELUNASAN_HARI=7 atau CONTACT_ADDRESS lama).
 *
 * @param  list<string>  $awalan
 */
function eiConfigTanpaEnv(string $berkas, array $awalan): array
{
    $cocok = fn ($kunci) => is_string($kunci) && array_filter($awalan, fn ($a) => str_starts_with($kunci, $a)) !== [];
    $semula = ['env' => [], 'server' => [], 'proses' => []];

    foreach (['env' => $_ENV, 'server' => $_SERVER, 'proses' => getenv()] as $tempat => $isi) {
        foreach ($isi as $kunci => $nilai) {
            if ($cocok($kunci)) {
                $semula[$tempat][$kunci] = $nilai;
            }
        }
    }

    foreach (array_unique([...array_keys($semula['env']), ...array_keys($semula['server']), ...array_keys($semula['proses'])]) as $kunci) {
        unset($_ENV[$kunci], $_SERVER[$kunci]);
        putenv($kunci);
    }

    try {
        return require base_path($berkas);
    } finally {
        foreach ($semula['env'] as $kunci => $nilai) {
            $_ENV[$kunci] = $nilai;
        }

        foreach ($semula['server'] as $kunci => $nilai) {
            $_SERVER[$kunci] = $nilai;
        }

        foreach ($semula['proses'] as $kunci => $nilai) {
            putenv($kunci.'='.$nilai);
        }
    }
}

/** Semua varian dokumen yang dipakai pemeriksaan "tanpa promosi". @return array<string, FmsEmailIsi> */
function eiSemuaVarian(): array
{
    [$p1, $b1] = eiSiapkan();
    [$p2, $b2] = eiSiapkan(['jenis' => 'FULL', 'lms' => true, 'judul' => 'Program LMS Uji']);
    config(['services.lms.login_url' => 'https://lms.example.test/login']);
    [$p3, $b3] = eiSiapkan(['jenis' => 'FULL', 'judul' => 'Program Tatap Muka Uji']);

    return [
        'invoice DP' => eiIsi($p1, $b1),
        'kwitansi LMS' => eiIsi($p2, $b2, 'KWITANSI'),
        'kwitansi non-LMS' => eiIsi($p3, $b3, 'KWITANSI'),
    ];
}

// ---------------------------------------------------------------------------------------------------------------------
// Konfigurasi FMS_EMAIL_PELUNASAN_HARI
// ---------------------------------------------------------------------------------------------------------------------

it('config email_pelunasan_hari: bawaan 1 (H-1, keputusan CEO 1 Jan 2027), dan terbaca sebagai bilangan bulat', function () {
    $fms = eiConfigTanpaEnv('config/fms.php', ['FMS_']);
    config(['fms.email_pelunasan_hari' => $fms['email_pelunasan_hari']]);

    expect($fms['email_pelunasan_hari'])->toBe(1)
        ->and(FmsKonfigurasi::PELUNASAN_HARI_BAWAAN)->toBe(1)
        ->and(app(FmsKonfigurasi::class)->emailPelunasanHari())->toBe(1);
});

it('FMS_EMAIL_PELUNASAN_HARI dari env: angka dibaca sebagai int; kosong atau bukan angka kembali ke 1 tanpa melempar', function (?string $nilai, int $harapan) {
    $asli = [getenv('FMS_EMAIL_PELUNASAN_HARI'), $_ENV['FMS_EMAIL_PELUNASAN_HARI'] ?? null, $_SERVER['FMS_EMAIL_PELUNASAN_HARI'] ?? null];

    try {
        putenv($nilai === null ? 'FMS_EMAIL_PELUNASAN_HARI' : 'FMS_EMAIL_PELUNASAN_HARI='.$nilai);

        if ($nilai === null) {
            unset($_ENV['FMS_EMAIL_PELUNASAN_HARI'], $_SERVER['FMS_EMAIL_PELUNASAN_HARI']);
        } else {
            $_ENV['FMS_EMAIL_PELUNASAN_HARI'] = $_SERVER['FMS_EMAIL_PELUNASAN_HARI'] = $nilai;
        }

        $fms = require base_path('config/fms.php');

        expect($fms['email_pelunasan_hari'])->toBe($harapan);
    } finally {
        $asli[0] === false ? putenv('FMS_EMAIL_PELUNASAN_HARI') : putenv('FMS_EMAIL_PELUNASAN_HARI='.$asli[0]);
        $asli[1] === null ? null : $_ENV['FMS_EMAIL_PELUNASAN_HARI'] = $asli[1];
        $asli[2] === null ? null : $_SERVER['FMS_EMAIL_PELUNASAN_HARI'] = $asli[2];

        if ($asli[1] === null) {
            unset($_ENV['FMS_EMAIL_PELUNASAN_HARI']);
        }

        if ($asli[2] === null) {
            unset($_SERVER['FMS_EMAIL_PELUNASAN_HARI']);
        }
    }
})->with([
    'tidak diatur' => [null, 1],
    'tujuh' => ['7', 7],
    'tiga' => ['3', 3],
    'nol' => ['0', 0],
    'kosong (hasil salinan .env.example yang dikosongkan)' => ['', 1],
    'huruf' => ['abc', 1],
    // Jalur env sungguhan (bukan config() yang disuntik langsung): pecahan dan notasi ilmiah tidak boleh dipotong atau dihitung dulu.
    'pecahan' => ['3.5', 1],
    'pecahan yang dibulatkan ke bawah' => ['5.9', 1],
    'pecahan batas atas' => ['60.9', 1],
    'notasi ilmiah' => ['1e1', 1],
    'negatif' => ['-3', 1],
    'di atas batas' => ['61', 1],
    'sangat besar' => ['100', 1],
    'campuran angka dan huruf' => ['9O', 1],
    'dengan spasi' => [' 3 ', 3],
    'batas atas' => ['60', 60],
]);

it('emailPelunasanHari(): hanya bilangan bulat 0 sampai 60 yang dipakai; nilai tidak sah kembali ke 1', function (mixed $nilai, int $harapan) {
    config(['fms.email_pelunasan_hari' => $nilai]);

    expect(app(FmsKonfigurasi::class)->emailPelunasanHari())->toBe($harapan);
})->with([
    'nol' => [0, 0],
    'tiga' => [3, 3],
    'tujuh' => [7, 7],
    'string angka' => ['14', 14],
    'string angka dengan spasi' => [' 10 ', 10],
    'batas atas' => [60, 60],
    'negatif' => [-1, 1],
    'string negatif' => ['-5', 1],
    'di atas batas' => [61, 1],
    'sangat besar' => [999999, 1],
    'huruf' => ['abc', 1],
    'kosong' => ['', 1],
    'spasi saja' => ['  ', 1],
    'null' => [null, 1],
    'pecahan' => [3.5, 1],
    'string pecahan' => ['3.5', 1],
    'boolean' => [true, 1],
    'larik' => [[3], 1],
]);

// ---------------------------------------------------------------------------------------------------------------------
// F-3c: nomor dokumen dari FMS juga melewati satuBaris(), seperti nama dan judul
// ---------------------------------------------------------------------------------------------------------------------

it('nomor invoice melewati satuBaris(): pengatur arah (RLO), pemisah baris Unicode, dan karakter kontrol tidak lolos ke subjek, HTML, teks, maupun pesan WhatsApp', function (string $dokumen) {
    [$pesanan, $buku] = eiSiapkan(['jenis' => $dokumen === 'KWITANSI' ? 'FULL' : 'DP']);
    $kotor = "00457\u{202E}9\u{2028}Baris2\u{0085}X\u{2066}Y\u{0007}Z";

    $isi = eiIsi($pesanan, $buku, $dokumen, $kotor);

    expect($isi->nomorDokumen)->toBe('004579 Baris2 XY Z');

    $awal = $dokumen === 'KWITANSI' ? 'Kwitansi' : 'Invoice';
    $html = eiHtml($isi);
    $teks = eiTeks($isi);
    $semua = $isi->subjek()."\n".$html."\n".$teks.($isi->urlWaPelunasan ?? '').($isi->urlWaAdmin ?? '');

    expect($isi->subjek())->toBe('Pendaftaran terkonfirmasi – Program Uji Pembayaran ('.$awal.' 004579 Baris2 XY Z)');

    foreach (["\u{202E}", "\u{2028}", "\u{0085}", "\u{2066}", "\u{0007}"] as $terlarang) {
        expect(str_contains($semua, $terlarang))->toBeFalse('mengandung karakter terlarang U+'.dechex(mb_ord($terlarang)));
    }

    if ($dokumen === 'INVOICE') {
        expect(eiPesanWa((string) $isi->urlWaPelunasan))->toContain('(No. 004579 Baris2 XY Z)');
    }
})->with(['invoice DP' => ['INVOICE'], 'kwitansi' => ['KWITANSI']]);

it('nomor cadangan dari baris outbox juga disaring, dan nomor yang tinggal karakter terlarang dianggap kosong', function () {
    [$pesanan, $buku] = eiSiapkan();

    $dariCadangan = eiIsi($pesanan, $buku, 'INVOICE', null, "00458\u{202E}1");
    expect($dariCadangan->nomorDokumen)->toBe('004581')
        ->and($dariCadangan->subjek())->toBe('Pendaftaran terkonfirmasi – Program Uji Pembayaran (Invoice 004581)');

    $kosong = eiIsi($pesanan, $buku, 'INVOICE', "\u{202E}\u{2028}  \u{0007}");
    expect($kosong->nomorDokumen)->toBeNull()
        ->and($kosong->subjek())->toBe('Pendaftaran terkonfirmasi – Program Uji Pembayaran');
});

it('nomor invoice yang tidak wajar panjangnya dipotong 60 karakter di subjek dan rincian', function () {
    [$pesanan, $buku] = eiSiapkan();

    $isi = eiIsi($pesanan, $buku, 'INVOICE', str_repeat('9', 200));

    expect(mb_strlen((string) $isi->nomorDokumen))->toBe(60)
        ->and($isi->subjek())->toBe('Pendaftaran terkonfirmasi – Program Uji Pembayaran (Invoice '.str_repeat('9', 60).')');
});

// ---------------------------------------------------------------------------------------------------------------------
// F-3a: invoice DP, sisa pembayaran
// ---------------------------------------------------------------------------------------------------------------------

it('invoice DP (DP saja): sisa = tagihan - dibayar, batas H-1 jadwal (WIB) dengan keterangannya, tombol WhatsApp; HTML dan teks sama', function () {
    [$pesanan, $buku] = eiSiapkan();
    $isi = eiIsi($pesanan, $buku);
    $html = eiHtml($isi);
    $teks = eiTeks($isi);

    expect($isi->adaSisaPelunasan())->toBeTrue()
        ->and($isi->sisaPelunasan)->toBe(1000000)
        ->and($isi->batasPelunasan)->toBe('09 Februari 2027')
        ->and($isi->keteranganBatas)->toBe('H-1 sebelum pelaksanaan diklat')
        ->and($html)->toContain('Sisa pembayaran: Rp 1.000.000')
        ->and($html)->toMatch(eiPolaBatas('09 Februari 2027'))
        ->and($html)->toContain('Untuk pelunasan, hubungi admin melalui WhatsApp:')
        ->and($html)->toContain('Lunasi via WhatsApp')
        ->and($teks)->toContain("Sisa pembayaran: Rp 1.000.000\nMohon dilunasi paling lambat 09 Februari 2027 (H-1 sebelum pelaksanaan diklat).\nUntuk pelunasan, hubungi admin melalui WhatsApp:\nLunasi via WhatsApp: https://wa.me/6281200000000?text=");

    // Di bawah rincian dan di atas kontak.
    expect(strpos($html, 'Tanggal pembayaran'))->toBeLessThan(strpos($html, 'Sisa pembayaran'))
        ->and(strpos($html, 'Sisa pembayaran'))->toBeLessThan(strpos($html, 'Bila ada data yang tidak sesuai'));
});

it('sisa memakai angka resmi yang sama dengan daftar pendaftar (bukan rumus baru)', function () {
    [$pesanan, $buku] = eiSiapkan(['pelunasan' => 400000]);
    $isi = eiIsi($pesanan, $buku);

    expect($isi->sisaPelunasan)->toBe(PanelPembayaran::angkaDaftar($pesanan->load('program'))['sisa'])
        ->and($isi->sisaPelunasan)->toBe($pesanan->sisaTagihan())
        ->and($isi->sisaPelunasan)->toBe(600000);
});

it('invoice DP dengan pelunasan sebagian: sisa memperhitungkan pelunasan itu', function () {
    [$pesanan, $buku] = eiSiapkan(['pelunasan' => 400000]);
    $isi = eiIsi($pesanan, $buku);

    expect(eiHtml($isi))->toContain('Sisa pembayaran: Rp 600.000')
        ->and(eiTeks($isi))->toContain('Sisa pembayaran: Rp 600.000')
        ->and(eiSisaDanBatas(eiHtml($isi)))->toBe(eiSisaDanBatas(eiTeks($isi)));
});

it('refund sebagian menaikkan sisa (angka dari total_dibayar yang dijaga service)', function () {
    [$pesanan, $buku] = eiSiapkan();
    F::layanan()->catatRefund($pesanan->fresh(), 200000, 'Salah transfer', F::superAdmin());

    expect(eiIsi($pesanan->fresh(), $buku)->sisaPelunasan)->toBe(1200000);
});

it('sisa 0: blok hilang di HTML dan teks (lunas lewat pelunasan, kelebihan bayar, atau ditutup sebagai potongan)', function (string $skenario) {
    [$pesanan, $buku] = eiSiapkan($skenario === 'lunas' ? ['pelunasan' => 1000000] : []);

    if ($skenario === 'kelebihan') {
        DB::table('pesan_programs')->where('id', $pesanan->id)->update(['total_dibayar' => 1800000]);
    }

    if ($skenario === 'potongan') {
        F::layanan()->anggapLunas($pesanan->fresh(), 'Disepakati lunas', F::superAdmin());
    }

    $isi = eiIsi($pesanan->fresh(), $buku);
    $html = eiHtml($isi);
    $teks = eiTeks($isi);

    expect($isi->sisaPelunasan)->toBe(0)->and($isi->adaSisaPelunasan())->toBeFalse();

    foreach ([$html, $teks] as $badan) {
        expect($badan)->not->toContain('Sisa pembayaran')->not->toContain('paling lambat')->not->toContain('Lunasi via WhatsApp')
            ->and($badan)->toContain('Pembayaran DP')->toContain('Rp 500.000');
    }

    expect(eiHrefTombol($html))->toBeNull();
})->with(['lunas', 'kelebihan', 'potongan']);

it('pesanan dibatalkan tidak ditagih sisa walau total_dibayar masih di bawah tagihan', function () {
    [$pesanan, $buku] = eiSiapkan();
    DB::table('pesan_programs')->where('id', $pesanan->id)->update(['status' => 'canceled']);

    $isi = eiIsi($pesanan->fresh(), $buku);

    expect($isi->sisaPelunasan)->toBe(0)->and(eiHtml($isi))->not->toContain('Sisa pembayaran');
});

it('blok sisa hanya pada invoice DP: tidak pada kwitansi, dan tidak pada invoice pembayaran penuh', function () {
    [$dp, $bukuDp] = eiSiapkan();
    [$penuh, $bukuPenuh] = eiSiapkan(['jenis' => 'FULL', 'judul' => 'Program Penuh Uji']);

    $kwitansiDp = eiIsi($dp, $bukuDp, 'KWITANSI');
    $invoicePenuh = eiIsi($penuh, $bukuPenuh, 'INVOICE');

    // Pesanan DP ini MASIH punya sisa Rp 1.000.000, tetapi dokumennya kwitansi: tidak ada blok sisa.
    expect($dp->sisaTagihan())->toBe(1000000)
        ->and($kwitansiDp->adaSisaPelunasan())->toBeFalse()
        ->and(eiHtml($kwitansiDp))->not->toContain('Sisa pembayaran')->not->toContain('Lunasi via WhatsApp')
        ->and(eiTeks($kwitansiDp))->not->toContain('Sisa pembayaran')
        ->and($invoicePenuh->adaSisaPelunasan())->toBeFalse()
        ->and(eiHtml($invoicePenuh))->not->toContain('Sisa pembayaran')->not->toContain('paling lambat')
        ->and(eiTeks($invoicePenuh))->not->toContain('Sisa pembayaran')->not->toContain('paling lambat');
});

it('subjek tidak berubah oleh isi tambahan', function () {
    [$dp, $bukuDp] = eiSiapkan();
    [$penuh, $bukuPenuh] = eiSiapkan(['jenis' => 'FULL', 'judul' => 'Program Penuh Uji']);

    $subjek = fn (FmsEmailIsi $isi) => (new InvoicePesertaMail($isi, eiPdf($isi->jenisDokumen, $isi->nomorDokumen)))->envelope()->subject;

    expect($subjek(eiIsi($dp, $bukuDp)))->toBe('Pendaftaran terkonfirmasi – Program Uji Pembayaran (Invoice 00457)')
        ->and($subjek(eiIsi($dp, $bukuDp, 'KWITANSI')))->toBe('Pendaftaran terkonfirmasi – Program Uji Pembayaran (Kwitansi 00457)')
        ->and($subjek(eiIsi($penuh, $bukuPenuh, 'KWITANSI')))->toBe('Pendaftaran terkonfirmasi – Program Penuh Uji (Kwitansi 00457)')
        ->and($subjek(eiIsi($dp, $bukuDp, 'INVOICE', null)))->toBe('Pendaftaran terkonfirmasi – Program Uji Pembayaran');
});

// ---------------------------------------------------------------------------------------------------------------------
// F-3a: batas pelunasan
// ---------------------------------------------------------------------------------------------------------------------

it('batas = tanggal mulai jadwal dikurangi 1 hari (bawaan) dalam tanggal kalender WIB, termasuk tepi tengah malam', function (string $mulai, string $harapan) {
    [$pesanan, $buku] = eiSiapkan(['jadwal' => [$mulai, '2027-12-31 17:00:00']]);
    $isi = eiIsi($pesanan, $buku);

    expect($isi->batasPelunasan)->toBe($harapan)
        ->and($isi->keteranganBatas)->toBe('H-1 sebelum pelaksanaan diklat')
        ->and(eiSisaDanBatas(eiHtml($isi))[1])->toBe($harapan)
        ->and(eiSisaDanBatas(eiTeks($isi))[1])->toBe($harapan);
})->with([
    'contoh CEO: jadwal 9 Januari' => ['2027-01-09 09:00:00', '08 Januari 2027'],
    'pagi' => ['2027-02-10 09:00:00', '09 Februari 2027'],
    'tepat 00:00 WIB' => ['2027-02-10 00:00:00', '09 Februari 2027'],
    '00:30 WIB' => ['2027-02-10 00:30:00', '09 Februari 2027'],
    '23:30 WIB' => ['2027-02-10 23:30:00', '09 Februari 2027'],
    '23:59 WIB' => ['2027-02-10 23:59:59', '09 Februari 2027'],
    'melewati batas bulan' => ['2027-03-01 00:30:00', '28 Februari 2027'],
    'melewati batas tahun' => ['2027-01-01 23:30:00', '31 Desember 2026'],
]);

it('FMS_EMAIL_PELUNASAN_HARI mengubah batas dan keterangannya (0, 3, 7 hari); nilai tidak sah kembali ke 1; HTML dan teks sama', function (mixed $hari, string $tanggal, string $keterangan) {
    config(['fms.email_pelunasan_hari' => $hari]);
    [$pesanan, $buku] = eiSiapkan(['jadwal' => ['2027-01-09 09:00:00', '2027-01-11 17:00:00']]);
    $isi = eiIsi($pesanan, $buku);

    expect($isi->batasPelunasan)->toBe($tanggal)
        ->and($isi->keteranganBatas)->toBe($keterangan)
        ->and(eiHtml($isi))->toMatch(eiPolaBatas($tanggal, $keterangan))
        ->and(eiTeks($isi))->toContain('Mohon dilunasi paling lambat '.$tanggal.' ('.$keterangan.').'."\n");
})->with([
    'bawaan: satu hari' => [1, '08 Januari 2027', 'H-1 sebelum pelaksanaan diklat'],
    'nol hari: hari pelaksanaan' => [0, '09 Januari 2027', 'hari pelaksanaan diklat'],
    'tiga hari' => [3, '06 Januari 2027', 'H-3 sebelum pelaksanaan diklat'],
    'tujuh hari (nilai lama)' => [7, '02 Januari 2027', 'H-7 sebelum pelaksanaan diklat'],
    'negatif' => [-4, '08 Januari 2027', 'H-1 sebelum pelaksanaan diklat'],
    'huruf' => ['tujuh', '08 Januari 2027', 'H-1 sebelum pelaksanaan diklat'],
    'null' => [null, '08 Januari 2027', 'H-1 sebelum pelaksanaan diklat'],
]);

it('batas yang jatuh hari ini masih berlaku; sehari lewat menjadi "sebelum pelaksanaan diklat dimulai" (hari ini diukur dalam WIB)', function (string $sekarangUtc, string $harapan) {
    $this->travelTo(Carbon::parse($sekarangUtc, 'UTC'));
    // Kelas mulai 15 Des 2026, jadi batas H-1 = 14 Des 2026.
    [$pesanan, $buku] = eiSiapkan(['jadwal' => ['2026-12-15 09:00:00', '2026-12-17 17:00:00']]);
    $isi = eiIsi($pesanan, $buku);
    $keterangan = $harapan === 'sebelum pelaksanaan diklat dimulai' ? null : 'H-1 sebelum pelaksanaan diklat';

    expect($isi->batasPelunasan)->toBe($harapan)
        ->and($isi->keteranganBatas)->toBe($keterangan)
        ->and(eiHtml($isi))->toMatch(eiPolaBatas($harapan, $keterangan))
        ->and(eiTeks($isi))->toContain('paling lambat '.$harapan.($keterangan === null ? '' : ' ('.$keterangan.')').".\n");
})->with([
    '00:30 WIB tanggal batas' => ['2026-12-13 17:30:00', '14 Desember 2026'],
    '23:30 WIB tanggal batas' => ['2026-12-14 16:30:00', '14 Desember 2026'],
    '00:30 WIB sehari setelah batas' => ['2026-12-14 17:30:00', 'sebelum pelaksanaan diklat dimulai'],
    'jauh setelah batas' => ['2026-12-18 03:00:00', 'sebelum pelaksanaan diklat dimulai'],
]);

it('"sudah lewat" dinilai saat email DIBUAT, bukan saat pembayaran dilakukan', function () {
    [$pesanan, $buku] = eiSiapkan(['jadwal' => ['2026-12-20 09:00:00', '2026-12-22 17:00:00']]);

    // Saat DP dibayar (8 Des) batasnya 19 Des masih jauh; email baru disusun pada hari kelas (retry panjang): sudah lewat.
    expect(eiIsi($pesanan, $buku)->batasPelunasan)->toBe('19 Desember 2026');

    $this->travelTo(Carbon::parse('2026-12-20 08:00:00', 'Asia/Jakarta'));

    expect(eiIsi($pesanan, $buku)->batasPelunasan)->toBe(FmsEmailIsi::TEKS_SEBELUM_KELAS)->not->toContain('kelas');
});

it('tanpa jadwal, jadwal belajar mandiri, atau batas yang sudah lewat: "sebelum pelaksanaan diklat dimulai", tanpa keterangan tanggal', function (string $kasus) {
    $opsi = match ($kasus) {
        'tanpa jadwal' => ['jadwal' => null],
        'self-paced (catatan)' => ['jadwal' => ['2027-02-10 09:00:00', '2027-02-12 17:00:00'], 'catatan_jadwal' => ProgramSchedule::CATATAN_SELF_PACED],
        'self-paced (rentang 10 tahun)' => ['jadwal' => ['2026-12-20 00:00:00', '2036-12-20 00:00:00']],
        'kelas sudah berjalan' => ['jadwal' => ['2026-12-01 09:00:00', '2026-12-30 17:00:00']],
        'kelas hari ini' => ['jadwal' => ['2026-12-08 13:00:00', '2026-12-09 17:00:00']],
    };
    [$pesanan, $buku] = eiSiapkan($opsi);
    $isi = eiIsi($pesanan, $buku);
    $html = eiHtml($isi);
    $teks = eiTeks($isi);

    expect($isi->batasPelunasan)->toBe('sebelum pelaksanaan diklat dimulai')
        ->and($isi->keteranganBatas)->toBeNull()
        ->and($html)->toMatch(eiPolaBatas('sebelum pelaksanaan diklat dimulai', null))
        ->and($teks)->toContain("Mohon dilunasi paling lambat sebelum pelaksanaan diklat dimulai.\n")
        ->and($html)->not->toContain('2036')->not->toContain('sebelum kelas dimulai')->not->toContain('(H-')->not->toContain('hari pelaksanaan diklat')
        ->and($teks)->not->toContain('sebelum kelas dimulai')->not->toContain('(H-');
})->with(['tanpa jadwal', 'self-paced (catatan)', 'self-paced (rentang 10 tahun)', 'kelas sudah berjalan', 'kelas hari ini']);

it('batas dapat diuji dengan "hari ini" yang diberikan langsung ke FmsEmailIsi::dari', function () {
    [$pesanan, $buku] = eiSiapkan(['jadwal' => ['2027-02-10 09:00:00', '2027-02-12 17:00:00']]);
    $muat = PesanProgram::query()->with(['program', 'schedule'])->findOrFail($pesanan->id);

    $awal = FmsEmailIsi::dari($muat, $buku, eiPdf(), null, Carbon::parse('2027-02-09 23:00:00', 'Asia/Jakarta'));
    $lewat = FmsEmailIsi::dari($muat, $buku, eiPdf(), null, Carbon::parse('2027-02-10 00:01:00', 'Asia/Jakarta'));

    expect($awal->batasPelunasan)->toBe('09 Februari 2027')->and($awal->keteranganBatas)->toBe('H-1 sebelum pelaksanaan diklat')
        ->and($lewat->batasPelunasan)->toBe('sebelum pelaksanaan diklat dimulai')->and($lewat->keteranganBatas)->toBeNull();
});

// ---------------------------------------------------------------------------------------------------------------------
// F-3a: tombol WhatsApp
// ---------------------------------------------------------------------------------------------------------------------

it('tautan WhatsApp: nomor admin, pesan terisi persis, diencode satu kali (parse_url + parse_str)', function () {
    [$pesanan, $buku] = eiSiapkan();
    $isi = eiIsi($pesanan, $buku);
    $href = eiHrefTombol(eiHtml($isi));
    $bagian = parse_url((string) $href);

    expect($href)->toBe($isi->urlWaPelunasan)
        ->and($bagian['scheme'])->toBe('https')
        ->and($bagian['host'])->toBe('wa.me')
        ->and($bagian['path'])->toBe('/6281200000000')
        ->and(eiPesanWa($href))->toBe('Halo Admin, saya Budi Santoso ingin melunasi pembayaran program Program Uji Pembayaran (No. 00457).')
        ->and($href)->toContain('text=Halo%20Admin%2C%20saya%20Budi%20Santoso')
        ->and($href)->not->toContain('%25')
        ->and($href)->not->toMatch('/[ <>"\']/');
});

it('tautan WhatsApp tidak ter-encode dua kali ketika nama memuat persen dan karakter khusus URL', function () {
    [$pesanan, $buku] = eiSiapkan(['nama' => '100% Semangat & Rekan #1 ?x=y+z/a']);
    $isi = eiIsi($pesanan, $buku);
    $href = (string) eiHrefTombol(eiHtml($isi));

    expect(eiPesanWa($href))->toBe('Halo Admin, saya 100% Semangat & Rekan #1 ?x=y+z/a ingin melunasi pembayaran program Program Uji Pembayaran (No. 00457).')
        ->and($href)->toContain('100%25%20Semangat')
        ->and($href)->not->toContain('%2525')
        // Hanya satu parameter, tidak ada "&" atau "#" mentah yang memecah query.
        ->and(parse_url($href, PHP_URL_FRAGMENT))->toBeNull()
        ->and(substr_count($href, '&'))->toBe(0)
        ->and(substr_count($href, '?'))->toBe(1);
});

it('nama dan judul penuh karakter khusus (script, kutip, &, emoji, RTL) tidak merusak HTML maupun URL', function () {
    $nama = '<script>alert(1)</script> "Budi" & \'Sari\' 😀 שלום مرحبا';
    $judul = 'Kelas <b>Tebal</b> & "Kutip" 😀 [klik](https://jahat.example)';
    [$pesanan, $buku] = eiSiapkan(['nama' => $nama, 'judul' => $judul]);
    $isi = eiIsi($pesanan, $buku);
    $html = eiHtml($isi);
    $teks = eiTeks($isi);
    $href = (string) eiHrefTombol($html);

    expect($html)->not->toContain('<script>')->not->toContain('<b>Tebal</b>')
        ->and($html)->toContain('&lt;script&gt;')
        ->and(eiPesanWa($href))->toBe('Halo Admin, saya '.$nama.' ingin melunasi pembayaran program '.$judul.' (No. 00457).')
        ->and(mb_check_encoding(eiPesanWa($href), 'UTF-8'))->toBeTrue()
        ->and($href)->not->toMatch('/[ <>"\']/')
        ->and(parse_url($href, PHP_URL_HOST))->toBe('wa.me')
        // Tautan palsu dari teks Markdown tidak menjadi tautan; satu-satunya tautan WhatsApp adalah tombolnya.
        ->and(eiSemuaHref($html))->not->toContain('https://jahat.example')
        ->and(array_values(array_filter(eiSemuaHref($html), fn ($h) => str_starts_with($h, 'https://wa.me/6281200000000?text='))))->toHaveCount(1)
        // Teks biasa: URL polos yang sama, tanpa entitas HTML.
        ->and($teks)->toContain('Lunasi via WhatsApp: '.$href."\n")->not->toContain('&amp;')->not->toContain('&lt;');
});

it('karakter pengatur arah tulisan (RLO) dibuang dari nama, dan huruf RTL biasa tetap ada', function () {
    [$pesanan, $buku] = eiSiapkan(['nama' => "\u{202E}Budi\u{202C} Santoso \u{2067}مرحبا\u{2069}"]);
    $isi = eiIsi($pesanan, $buku);

    expect($isi->namaPeserta)->toBe('Budi Santoso مرحبا')
        ->and(eiPesanWa((string) $isi->urlWaPelunasan))->toStartWith('Halo Admin, saya Budi Santoso مرحبا ingin');
});

it('nilai dinamis pesan WhatsApp dibatasi panjangnya (nama 60, judul 80 karakter) tanpa memotong karakter multibyte', function (string $unit) {
    [$pesanan, $buku] = eiSiapkan(['nama' => str_repeat($unit, 200), 'judul' => str_repeat($unit, 250)]);
    $isi = eiIsi($pesanan, $buku);
    $pesan = eiPesanWa((string) $isi->urlWaPelunasan);

    expect(mb_check_encoding($pesan, 'UTF-8'))->toBeTrue()
        ->and(preg_match('/^Halo Admin, saya (.+) ingin melunasi pembayaran program (.+) \(No\. 00457\)\.$/su', $pesan, $m))->toBe(1)
        ->and(mb_strlen($m[1]))->toBe(60)->and($m[1])->toBe(str_repeat($unit, 57).'...')
        ->and(mb_strlen($m[2]))->toBe(80)->and($m[2])->toBe(str_repeat($unit, 77).'...')
        // Isi email sendiri tetap memakai nilai penuh (sampai batas satuBaris), bukan potongan WhatsApp.
        ->and(mb_strlen($isi->namaPeserta))->toBe(150);
})->with([
    'ASCII' => ['A'],
    'dua byte' => ['é'],
    'tiga byte' => ['語'],
    'emoji empat byte' => ['😀'],
]);

it('spasi, tab, dan baris baru pada nama atau judul dilipat jadi satu spasi di pesan WhatsApp', function () {
    [$pesanan, $buku] = eiSiapkan(['nama' => "Budi\n\r\n  Santoso\t\tJr", 'judul' => "Kelas\nBaru  \x00Uji"]);
    $pesan = eiPesanWa((string) eiIsi($pesanan, $buku)->urlWaPelunasan);

    expect($pesan)->toBe('Halo Admin, saya Budi Santoso Jr ingin melunasi pembayaran program Kelas Baru Uji (No. 00457).')
        ->and($pesan)->not->toMatch('/[\x00-\x1F]/');
});

it('nomor invoice kosong tidak menghasilkan "(No. )" yang janggal; nomor cadangan dari outbox dipakai bila PDF tanpa nomor', function () {
    [$pesanan, $buku] = eiSiapkan();

    $tanpaNomor = eiIsi($pesanan, $buku, 'INVOICE', null);
    $cadangan = eiIsi($pesanan, $buku, 'INVOICE', null, '00999');
    $kosong = eiIsi($pesanan, $buku, 'INVOICE', '   ');

    expect(eiPesanWa((string) $tanpaNomor->urlWaPelunasan))->toBe('Halo Admin, saya Budi Santoso ingin melunasi pembayaran program Program Uji Pembayaran.')
        ->and(eiPesanWa((string) $cadangan->urlWaPelunasan))->toBe('Halo Admin, saya Budi Santoso ingin melunasi pembayaran program Program Uji Pembayaran (No. 00999).')
        ->and(eiPesanWa((string) $kosong->urlWaPelunasan))->not->toContain('(No.')
        ->and(rawurldecode((string) $tanpaNomor->urlWaPelunasan))->not->toContain('(No. )');
});

it('nomor invoice dibatasi 40 karakter di pesan WhatsApp', function () {
    [$pesanan, $buku] = eiSiapkan();
    $pesan = eiPesanWa((string) eiIsi($pesanan, $buku, 'INVOICE', str_repeat('9', 100))->urlWaPelunasan);

    expect($pesan)->toEndWith('(No. '.str_repeat('9', 40).').');
});

it('nomor WhatsApp lembaga kosong: tombol dan tautan hilang di HTML dan teks, kalimatnya tetap benar', function () {
    config(['contact.whatsapp' => '']);
    [$pesanan, $buku] = eiSiapkan();
    $isi = eiIsi($pesanan, $buku);
    $html = eiHtml($isi);
    $teks = eiTeks($isi);

    expect($isi->urlWaPelunasan)->toBeNull()
        ->and(eiHrefTombol($html))->toBeNull()
        ->and($html)->toContain('Sisa pembayaran: Rp 1.000.000')->toContain('Untuk pelunasan, silakan hubungi admin kami melalui kontak di bawah ini.')
        ->and($html)->not->toContain('Lunasi via WhatsApp')->not->toContain('wa.me')->not->toContain('melalui WhatsApp')
        ->and($teks)->toContain('Sisa pembayaran: Rp 1.000.000')->toContain('Untuk pelunasan, silakan hubungi admin kami melalui kontak di bawah ini.')
        ->and($teks)->not->toContain('Lunasi via WhatsApp')->not->toContain('wa.me')->not->toContain('melalui WhatsApp')->not->toContain('WhatsApp');
});

it('tanpa kontak lembaga sama sekali: kalimat pelunasan tidak menunjuk ke kontak yang tidak ada', function () {
    config(['contact.whatsapp' => '', 'contact.email' => '', 'contact.phone' => '']);
    [$pesanan, $buku] = eiSiapkan();
    $isi = eiIsi($pesanan, $buku);

    expect($isi->caraPelunasan())->toBe('Untuk pelunasan, silakan hubungi admin kami.')
        ->and(eiHtml($isi))->toContain('Untuk pelunasan, silakan hubungi admin kami.')->not->toContain('kontak di bawah ini')
        ->and(eiTeks($isi))->toContain('Untuk pelunasan, silakan hubungi admin kami.')->not->toContain('kontak di bawah ini');
});

it('HTML dan teks memuat sisa dan batas yang sama (satu sumber nilai)', function () {
    [$pesanan, $buku] = eiSiapkan(['pelunasan' => 250000, 'jadwal' => ['2027-04-01 00:30:00', '2027-04-03 17:00:00']]);
    $isi = eiIsi($pesanan, $buku);

    $html = eiSisaDanBatas(eiHtml($isi));
    $teks = eiSisaDanBatas(eiTeks($isi));

    expect($html)->toBe($teks)
        ->and($html)->toBe(['Rp 750.000', '31 Maret 2027'])
        ->and($html[0])->toBe(Rupiah::format($isi->sisaPelunasan))
        ->and($html[1])->toBe($isi->batasPelunasan);
});

// ---------------------------------------------------------------------------------------------------------------------
// F-3b: kwitansi, langkah berikutnya
// ---------------------------------------------------------------------------------------------------------------------

it('kwitansi program LMS: URL login LMS dan petunjuk password, di HTML dan teks', function () {
    config(['services.lms.login_url' => 'https://lms.example.test/login']);
    [$pesanan, $buku] = eiSiapkan(['jenis' => 'FULL', 'lms' => true]);
    $isi = eiIsi($pesanan, $buku, 'KWITANSI');
    $html = eiHtml($isi);
    $teks = eiTeks($isi);

    expect($isi->urlLoginLms)->toBe('https://lms.example.test/login')
        ->and($html)->toContain('Langkah berikutnya')
        ->and($html)->toMatch('/Akses kelas online Anda di <a href="https:\/\/lms\.example\.test\/login"[^>]*>https:\/\/lms\.example\.test\/login<\/a>\./')
        ->and($html)->toContain("Bila belum punya password, cek email 'Atur password' dari LMS atau gunakan 'Lupa password'.")
        ->and($html)->not->toContain('Tim kami akan menghubungi Anda melalui WhatsApp')
        ->and($teks)->toContain("LANGKAH BERIKUTNYA\nAkses kelas online Anda di https://lms.example.test/login\nBila belum punya password, cek email 'Atur password' dari LMS atau gunakan 'Lupa password'.")
        ->and($teks)->not->toContain('Tim kami akan menghubungi Anda melalui WhatsApp')
        ->and(eiSemuaHref($html))->toContain('https://lms.example.test/login');
});

it('URL login LMS dengan "&": href di-escape di HTML dan URL tetap polos di teks', function () {
    config(['services.lms.login_url' => 'https://lms.example.test/login?next=/kelas&lang=id']);
    [$pesanan, $buku] = eiSiapkan(['jenis' => 'FULL', 'lms' => true]);
    $isi = eiIsi($pesanan, $buku, 'KWITANSI');

    expect(eiHtml($isi))->toContain('href="https://lms.example.test/login?next=/kelas&amp;lang=id"')
        ->and(eiSemuaHref(eiHtml($isi)))->toContain('https://lms.example.test/login?next=/kelas&lang=id')
        ->and(eiTeks($isi))->toContain('Akses kelas online Anda di https://lms.example.test/login?next=/kelas&lang=id')
        ->and(eiTeks($isi))->not->toContain('&amp;');
});

it('URL login LMS diturunkan dari LMS_API_URL bila LMS_LOGIN_URL kosong', function () {
    config(['services.lms.url' => 'https://lms.example.test/api', 'services.lms.login_url' => '']);
    [$pesanan, $buku] = eiSiapkan(['jenis' => 'FULL', 'lms' => true]);

    expect(eiIsi($pesanan, $buku, 'KWITANSI')->urlLoginLms)->toBe('https://lms.example.test/login');
});

it('kwitansi program LMS tanpa loginUrl: baris dan judul "Langkah berikutnya" dihilangkan (tidak ada judul menggantung)', function () {
    config(['services.lms.url' => '', 'services.lms.login_url' => '']);
    [$pesanan, $buku] = eiSiapkan(['jenis' => 'FULL', 'lms' => true]);
    $isi = eiIsi($pesanan, $buku, 'KWITANSI');
    $html = eiHtml($isi);
    $teks = eiTeks($isi);

    expect($isi->urlLoginLms)->toBeNull()->and($isi->adaLangkahBerikutnya())->toBeFalse();

    foreach ([$html, $teks] as $badan) {
        expect($badan)->not->toContain('Akses kelas online')->not->toContain('Atur password')
            ->not->toContain('Tim kami akan menghubungi')
            ->and(stripos($badan, 'langkah berikutnya'))->toBeFalse();
    }
});

it('URL login LMS yang tidak aman tidak pernah ditampilkan (skema bukan http/https, userinfo, spasi, kutip)', function (string $url) {
    app()->instance(LmsService::class, new class($url) extends LmsService
    {
        public function __construct(private string $palsu) {}

        public function loginUrl(): ?string
        {
            return $this->palsu;
        }
    });
    [$pesanan, $buku] = eiSiapkan(['jenis' => 'FULL', 'lms' => true]);
    $isi = eiIsi($pesanan, $buku, 'KWITANSI');
    $html = eiHtml($isi);

    expect($isi->urlLoginLms)->toBeNull()
        ->and($html)->not->toContain('Akses kelas online')->not->toContain('javascript:')->not->toContain('ftp://')->not->toContain('onmouseover')
        ->and(eiTeks($isi))->not->toContain('Akses kelas online');
})->with([
    'javascript' => ['javascript:alert(1)'],
    'data' => ['data:text/html,<b>x</b>'],
    'ftp' => ['ftp://lms.example.test/login'],
    'tanpa skema' => ['//lms.example.test/login'],
    'userinfo' => ['https://pengguna:sandi@lms.example.test/login'],
    'spasi' => ['https://lms.example.test/log in'],
    'kutip' => ['https://lms.example.test/login"onmouseover="x'],
    'tanpa host' => ['https:///login'],
    'kosong' => [''],
]);

it('kwitansi program non-LMS: kabar WhatsApp dan tautan WhatsApp admin; URL login LMS tidak tampil', function () {
    config(['services.lms.login_url' => 'https://lms.example.test/login']);
    [$pesanan, $buku] = eiSiapkan(['jenis' => 'FULL']);
    $isi = eiIsi($pesanan, $buku, 'KWITANSI');
    $html = eiHtml($isi);
    $teks = eiTeks($isi);

    expect($isi->programLms)->toBeFalse()
        ->and($html)->toContain('Langkah berikutnya')
        ->and($html)->toContain('Tim kami akan menghubungi Anda melalui WhatsApp sebelum kelas dimulai untuk informasi teknis.')
        ->and(eiSemuaHref($html))->toContain('https://wa.me/6281200000000')
        ->and($html)->not->toContain('lms.example.test')->not->toContain('Akses kelas online')
        ->and($teks)->toContain("LANGKAH BERIKUTNYA\nTim kami akan menghubungi Anda melalui WhatsApp sebelum kelas dimulai untuk informasi teknis.\nBila perlu, hubungi admin melalui WhatsApp: https://wa.me/6281200000000\n")
        ->and($teks)->not->toContain('lms.example.test');
});

it('kwitansi program non-LMS tanpa nomor WhatsApp lembaga: kalimat tetap benar, tanpa tautan yang menggantung', function () {
    config(['contact.whatsapp' => '']);
    [$pesanan, $buku] = eiSiapkan(['jenis' => 'FULL']);
    $isi = eiIsi($pesanan, $buku, 'KWITANSI');
    $html = eiHtml($isi);
    $teks = eiTeks($isi);

    expect($isi->urlWaAdmin)->toBeNull()
        ->and($html)->toContain('Tim kami akan menghubungi Anda melalui WhatsApp sebelum kelas dimulai untuk informasi teknis.')
        ->and($html)->not->toContain('wa.me')->not->toContain('Bila perlu, hubungi admin')
        ->and($teks)->toContain('Tim kami akan menghubungi Anda melalui WhatsApp sebelum kelas dimulai untuk informasi teknis.')
        ->and($teks)->not->toContain('wa.me')->not->toContain('Bila perlu, hubungi admin');
});

it('"Langkah berikutnya" hanya pada kwitansi, tidak pada invoice', function () {
    config(['services.lms.login_url' => 'https://lms.example.test/login']);
    [$pesanan, $buku] = eiSiapkan(['lms' => true]);
    $isi = eiIsi($pesanan, $buku, 'INVOICE');

    expect($isi->urlLoginLms)->toBeNull()->and($isi->adaLangkahBerikutnya())->toBeFalse()
        ->and(eiHtml($isi))->not->toContain('Langkah berikutnya')->not->toContain('lms.example.test')
        ->and(eiTeks($isi))->not->toContain('LANGKAH BERIKUTNYA')->not->toContain('lms.example.test');
});

// ---------------------------------------------------------------------------------------------------------------------
// F-3c: tanpa promosi
// ---------------------------------------------------------------------------------------------------------------------

it('tanpa kata diskon, promo, atau banner di HTML maupun teks (invoice DP, kwitansi LMS, kwitansi non-LMS)', function () {
    foreach (eiSemuaVarian() as $nama => $isi) {
        foreach ([eiHtml($isi), eiTeks($isi)] as $badan) {
            $kecil = mb_strtolower($badan);
            expect($kecil)->not->toContain('diskon', $nama)->not->toContain('promo', $nama)->not->toContain('banner', $nama);
        }
    }
});

it('pesanan dengan kode promo dan potongan: rincian email tidak memuat baris potongan/promo, sisa mengikuti total tagihan setelah potongan', function () {
    $promo = PromoCode::create(['code' => 'HEMAT10', 'name' => 'Promo Uji', 'value' => 100000, 'is_percentage' => false, 'is_active' => true]);
    [$pesanan, $buku] = eiSiapkan(['atribut' => ['total_tagihan' => 1400000, 'discount_amount' => 100000]]);
    DB::table('pesan_programs')->where('id', $pesanan->id)->update(['promo_code_id' => $promo->id]);

    $isi = eiIsi($pesanan->fresh(), $buku);
    $html = mb_strtolower(eiHtml($isi));
    $teks = mb_strtolower(eiTeks($isi));

    // Perilaku yang dicatat: potongan dari pesanan TIDAK ditampilkan di email (rincian hanya nominal, biaya layanan, total).
    expect($isi->sisaPelunasan)->toBe(900000)
        ->and($html)->toContain('sisa pembayaran: rp 900.000')
        ->and($html)->not->toContain('diskon')->not->toContain('promo')->not->toContain('hemat10')->not->toContain('potongan')
        ->and($teks)->not->toContain('diskon')->not->toContain('promo')->not->toContain('hemat10')->not->toContain('potongan');
});

it('satu baris ajakan hanya di bawah kwitansi (bukan invoice), dan hanya bila ada kontak yang bisa dihubungi', function () {
    [$dp, $bukuDp] = eiSiapkan();
    [$penuh, $bukuPenuh] = eiSiapkan(['jenis' => 'FULL', 'judul' => 'Program Penuh Uji']);

    $invoice = eiIsi($dp, $bukuDp);
    $kwitansi = eiIsi($penuh, $bukuPenuh, 'KWITANSI');

    expect(eiHtml($kwitansi))->toMatch('/<p[^>]*>Punya rekan yang butuh pelatihan serupa\? Hubungi kami\.<\/p>/')
        ->and(substr_count(eiHtml($kwitansi), 'Punya rekan'))->toBe(1)
        ->and(eiTeks($kwitansi))->toContain("\nPunya rekan yang butuh pelatihan serupa? Hubungi kami.\n\nSalam,")
        ->and(substr_count(eiTeks($kwitansi), 'Punya rekan'))->toBe(1)
        ->and(eiHtml($invoice))->not->toContain('Punya rekan')
        ->and(eiTeks($invoice))->not->toContain('Punya rekan');

    config(['contact.whatsapp' => '', 'contact.email' => '', 'contact.phone' => '']);
    $tanpaKontak = eiIsi($penuh, $bukuPenuh, 'KWITANSI');

    expect(eiHtml($tanpaKontak))->not->toContain('Punya rekan')->and(eiTeks($tanpaKontak))->not->toContain('Punya rekan');
});

// ---------------------------------------------------------------------------------------------------------------------
// Lewat jalur nyata: fms:kirim-email
// ---------------------------------------------------------------------------------------------------------------------

it('lewat fms:kirim-email: invoice DP memuat blok sisa, tombol, dan batas; subjek tetap; teks sama dengan HTML', function () {
    $program = F::program();
    $jadwal = ProgramSchedule::create(['program_id' => $program->id, 'start_time' => '2027-02-10 09:00:00', 'end_time' => '2027-02-12 17:00:00', 'status' => 'open']);
    $baris = FX::outboxTerkirim('DP', ['program_schedule_id' => $jadwal->id]);
    FX::palsukan([FX::pdf()]);

    Artisan::call('fms:kirim-email');

    Mail::assertSent(InvoicePesertaMail::class, function (InvoicePesertaMail $m) use ($baris) {
        $html = $m->render();
        $teks = view(InvoicePesertaMail::VIEW_TEKS, ['isi' => $m->isi])->render();
        $pesanan = PesanProgram::query()->findOrFail($baris->pesan_program_id);

        expect($m->hasSubject('Pendaftaran terkonfirmasi – Program Uji Pembayaran (Invoice 00457)'))->toBeTrue()
            ->and($m->isi->sisaPelunasan)->toBe($pesanan->sisaTagihan())->toBe(1000000)
            ->and($html)->toContain('Sisa pembayaran: Rp 1.000.000')->toMatch(eiPolaBatas('09 Februari 2027'))
            ->and(eiSisaDanBatas($html))->toBe(eiSisaDanBatas($teks))
            ->and(eiPesanWa((string) eiHrefTombol($html)))->toBe('Halo Admin, saya Budi Santoso ingin melunasi pembayaran program Program Uji Pembayaran (No. 00457).');

        return true;
    });
});

it('lewat pengirim sungguhan (transport array): bagian teks dan HTML memuat sisa, batas, dan tautan WhatsApp yang sama', function () {
    config(['mail.default' => 'array', 'mail.from.address' => 'noreply@trilogika.example']);
    app()->forgetInstance('mail.manager');
    app()->forgetInstance('mailer');
    Illuminate\Support\Facades\Facade::clearResolvedInstance('mail.manager');
    Illuminate\Support\Facades\Facade::clearResolvedInstance('mailer');

    $program = F::program();
    $jadwal = ProgramSchedule::create(['program_id' => $program->id, 'start_time' => '2027-02-10 00:30:00', 'end_time' => '2027-02-12 17:00:00', 'status' => 'open']);
    FX::outboxTerkirim('DP', ['program_schedule_id' => $jadwal->id, 'nama' => 'Budi & "Sari" <Uji>']);
    FX::palsukan([FX::pdf()]);

    Artisan::call('fms:kirim-email');

    $pesan = app('mail.manager')->mailer('array')->getSymfonyTransport()->messages();
    expect($pesan)->toHaveCount(1);

    $email = $pesan[0]->getOriginalMessage();
    $html = (string) $email->getHtmlBody();
    $teks = (string) $email->getTextBody();
    $href = (string) eiHrefTombol($html);

    expect($email->getSubject())->toBe('Pendaftaran terkonfirmasi – Program Uji Pembayaran (Invoice 00457)')
        ->and(eiSisaDanBatas($html))->toBe(['Rp 1.000.000', '09 Februari 2027'])
        ->and(eiSisaDanBatas($teks))->toBe(['Rp 1.000.000', '09 Februari 2027'])
        ->and(eiPesanWa($href))->toBe('Halo Admin, saya Budi & "Sari" <Uji> ingin melunasi pembayaran program Program Uji Pembayaran (No. 00457).')
        ->and($teks)->toContain('Lunasi via WhatsApp: '.$href);
});

it('lewat fms:kirim-email: kwitansi program LMS memuat URL login LMS', function () {
    config(['services.lms.login_url' => 'https://lms.example.test/login']);
    $program = F::program(judul: 'Program LMS Kirim');
    $program->forceFill(['lms_course_id' => 77])->save();
    FX::outboxTerkirim('FULL', ['id_program' => $program->id]);
    FX::palsukan([FX::pdf(['documentType' => 'KWITANSI', 'invoiceNumber' => '00777', 'filename' => 'Kwitansi_00777.pdf'])]);

    Artisan::call('fms:kirim-email');

    Mail::assertSent(InvoicePesertaMail::class, function (InvoicePesertaMail $m) {
        expect($m->hasSubject('Pendaftaran terkonfirmasi – Program LMS Kirim (Kwitansi 00777)'))->toBeTrue()
            ->and($m->render())->toContain('Akses kelas online Anda di')->toContain('https://lms.example.test/login')->not->toContain('Sisa pembayaran')
            ->and(view(InvoicePesertaMail::VIEW_TEKS, ['isi' => $m->isi])->render())->toContain('Akses kelas online Anda di https://lms.example.test/login');

        return true;
    });
});

// ---------------------------------------------------------------------------------------------------------------------
// "Pendaftaran Anda terkonfirmasi" (instruksi Developer Web utama, 31 Des 2026): teks B1 dan B2, status, subjek, tata letak
// ---------------------------------------------------------------------------------------------------------------------

/** Salinan FmsEmailIsi dengan beberapa nilai diubah (properti publik bernama sama dengan parameter konstruktor). */
function eiSalin(FmsEmailIsi $isi, array $ubah): FmsEmailIsi
{
    return new FmsEmailIsi(...array_merge(get_object_vars($isi), $ubah));
}

/** Teks yang terlihat pembaca: tag, gaya, dan judul dokumen dibuang, entitas di-decode, spasi dilipat. */
function eiTeksHtml(string $html): string
{
    $tanpaGaya = (string) preg_replace('#<style.*?</style>|<title>.*?</title>#s', '', $html);

    return trim((string) preg_replace('/\s+/u', ' ', html_entity_decode(strip_tags($tanpaGaya), ENT_QUOTES | ENT_HTML5, 'UTF-8')));
}

/** Potongan teks muncul dalam urutan yang diberikan (posisi menaik tegas). */
function eiBerurutan(string $badan, array $potongan): void
{
    $posisi = -1;

    foreach ($potongan as $p) {
        $ketemu = mb_strpos($badan, $p, $posisi + 1);
        expect($ketemu)->not->toBeFalse('tidak ditemukan setelah posisi sebelumnya: '.$p);
        $posisi = (int) $ketemu;
    }
}

it('B1 invoice DP: judul, pembuka, rincian berurutan dengan "Status kepesertaan", sisa, lampiran, kontak, dan salam; HTML dan teks sama', function () {
    [$pesanan, $buku] = eiSiapkan();
    $isi = eiIsi($pesanan, $buku);
    $html = eiHtml($isi);
    $teks = eiTeks($isi);
    $polos = eiTeksHtml($html);
    $pembuka = 'Terima kasih. Pembayaran DP Anda sudah kami terima dan tempat Anda di program Program Uji Pembayaran sudah kami catat.';

    expect($isi->statusKepesertaan())->toBe('Terdaftar – menunggu pelunasan')
        ->and($html)->toMatch('#<h1[^>]*>Pendaftaran Anda terkonfirmasi</h1>#')
        ->and($html)->toContain('<strong>Program Uji Pembayaran</strong> sudah kami catat.')
        ->and($polos)->toContain($pembuka)->toContain('Yth. Budi Santoso,')
        ->and($polos)->toContain('Program Program Uji Pembayaran Jadwal 10 Februari 2027 sampai 12 Februari 2027 Status kepesertaan Terdaftar – menunggu pelunasan Nomor invoice 00457 Jenis pembayaran Pembayaran DP Nominal pembayaran Rp 500.000')
        ->and($polos)->toContain('Tanggal pembayaran '.$isi->dibayarPada->translatedFormat('d F Y, H:i').' WIB')
        ->and($teks)->toStartWith('PENDAFTARAN ANDA TERKONFIRMASI')
        ->and($teks)->toContain($pembuka)->toContain("Jadwal             : 10 Februari 2027 sampai 12 Februari 2027\nStatus kepesertaan : Terdaftar – menunggu pelunasan\nNomor invoice      : 00457");

    $tanggalBayar = $isi->dibayarPada->translatedFormat('d F Y, H:i').' WIB';
    expect($teks)->toContain('Tanggal pembayaran : '.$tanggalBayar);

    foreach ([[$polos, 'Pendaftaran Anda terkonfirmasi'], [$teks, 'PENDAFTARAN ANDA TERKONFIRMASI']] as [$badan, $judul]) {
        eiBerurutan($badan, [$judul, 'Yth. Budi Santoso,', 'Terima kasih.', 'Status kepesertaan', 'Tanggal pembayaran', 'Sisa pembayaran: Rp 1.000.000', 'Invoice terlampir pada email ini dalam format PDF. Mohon simpan sebagai arsip Anda.', 'Bila ada data yang tidak sesuai', 'Salam,']);
        expect($badan)->not->toContain('Kwitansi terlampir')->not->toContain('Terkonfirmasi – lunas');
    }
});

it('B2 kwitansi lunas (program LMS dan non-LMS): judul, pembuka, "Terkonfirmasi – lunas", langkah berikutnya, lampiran, kontak, ajakan, salam; HTML dan teks sama', function (bool $lms) {
    config(['services.lms.login_url' => 'https://lms.example.test/login']);
    [$pesanan, $buku] = eiSiapkan(['jenis' => 'FULL', 'lms' => $lms, 'judul' => 'Program Lunas Uji']);
    $isi = eiIsi($pesanan, $buku, 'KWITANSI');
    $html = eiHtml($isi);
    $teks = eiTeks($isi);
    $polos = eiTeksHtml($html);
    $pembuka = 'Terima kasih. Pembayaran Anda sudah lunas dan kepesertaan Anda di program Program Lunas Uji sudah terkonfirmasi.';
    $langkah = $lms ? 'Akses kelas online Anda di https://lms.example.test/login' : 'Tim kami akan menghubungi Anda melalui WhatsApp sebelum kelas dimulai';

    expect($isi->statusKepesertaan())->toBe('Terkonfirmasi – lunas')
        ->and($html)->toMatch('#<h1[^>]*>Pendaftaran Anda terkonfirmasi</h1>#')
        ->and($html)->toContain('<strong>Program Lunas Uji</strong> sudah terkonfirmasi.')
        ->and($polos)->toContain($pembuka)->toContain('Status kepesertaan Terkonfirmasi – lunas Nomor kwitansi 00457 Jenis pembayaran Pembayaran Penuh')
        ->and($teks)->toStartWith('PENDAFTARAN ANDA TERKONFIRMASI')->toContain($pembuka)->toContain('Status kepesertaan : Terkonfirmasi – lunas');

    foreach ([[$polos, 'Pendaftaran Anda terkonfirmasi'], [$teks, 'PENDAFTARAN ANDA TERKONFIRMASI']] as [$badan, $judul]) {
        eiBerurutan($badan, [$judul, 'Yth. Budi Santoso,', 'Terima kasih.', 'Status kepesertaan', $lms ? 'Akses kelas online Anda di' : 'Tim kami akan menghubungi Anda', 'Kwitansi terlampir pada email ini dalam format PDF. Mohon simpan sebagai bukti pembayaran Anda.', 'Bila ada data yang tidak sesuai', FmsEmailIsi::AJAKAN_REKAN, 'Salam,']);
        expect($badan)->toContain($langkah)->not->toContain('Sisa pembayaran')->not->toContain('Invoice terlampir')->not->toContain('Uji Kompetensi');
    }
})->with(['program LMS' => [true], 'program non-LMS' => [false]]);

it('invoice tanpa sisa tagihan (FMS masih invoice, atau DP sudah dilunasi): status "Terdaftar" saja, tidak "menunggu pelunasan", dan pembuka tidak menyebut DP untuk pembayaran penuh', function (string $skenario) {
    [$pesanan, $buku] = $skenario === 'penuh' ? eiSiapkan(['jenis' => 'FULL']) : eiSiapkan(['pelunasan' => 1000000]);
    $isi = eiIsi($pesanan, $buku);
    $badan = eiTeksHtml(eiHtml($isi)).' '.eiTeks($isi);

    expect($isi->statusKepesertaan())->toBe('Terdaftar')
        ->and($badan)->toContain('Status kepesertaan Terdaftar')->toContain('Status kepesertaan : Terdaftar')
        ->and($badan)->not->toContain('menunggu pelunasan')->not->toContain('Sisa pembayaran');

    if ($skenario === 'penuh') {
        expect($isi->pembukaSebelumProgram())->toBe('Terima kasih. Pembayaran Anda sudah kami terima dan tempat Anda di program ')->and($badan)->not->toContain('Pembayaran DP Anda');
    }
})->with(['pembayaran penuh' => 'penuh', 'DP sudah dilunasi' => 'dilunasi']);

/**
 * Apakah badan email memuat frasa Uji Kompetensi (atau kalimat tambahan lamanya) SELAIN sebagai bagian dari judul program?
 * Judul program adalah data admin dan boleh memuat kata itu ("Persiapan Uji Kompetensi K3"), jadi judul dibuang dulu
 * (apa adanya, ter-escape HTML, dan terpotong seperti di subjek 70 dan pratinjau 60 karakter).
 */
function eiMemuatUjiKompetensi(FmsEmailIsi $isi, string $badan): bool
{
    $judul = $isi->judulProgram;
    $varian = array_unique([$judul, e($judul), Str::limit($judul, 70, '...'), Str::limit($judul, 60, '...'), e(Str::limit($judul, 70, '...')), e(Str::limit($judul, 60, '...'))]);
    usort($varian, fn ($a, $b) => mb_strlen($b) <=> mb_strlen($a));

    $sisa = mb_strtolower(str_ireplace($varian, '', $badan));

    return str_contains($sisa, 'uji kompetensi') || str_contains($sisa, 'tetap dapat mengikuti kelas');
}

it('kalimat Uji Kompetensi tidak pernah muncul: email DP dan kwitansi, HTML dan teks polos, subjek dan pratinjau, walau program bertanda bnsp dan bersekema (keputusan CEO 1 Jan 2027)', function () {
    // Program yang "berujian" menurut semua kandidat penanda lama (setifikasi bnsp, skema terisi): tetap tanpa kalimat itu.
    $skema = SkemaSertifikasi::create(['jenis' => 'Pelatihan', 'nomor' => 'SKM-UJI-1', 'judul' => 'Skema Uji']);
    [$pesanan, $buku] = eiSiapkan(['judul' => 'Program Tata Boga Bersertifikat']);
    Program::query()->where('title', 'Program Tata Boga Bersertifikat')->firstOrFail()->forceFill(['setifikasi' => 'bnsp', 'schema_id' => $skema->id])->save();
    [$penuh, $bukuPenuh] = eiSiapkan(['jenis' => 'FULL', 'judul' => 'Program Penuh Bersertifikat']);
    [$judulUji, $bukuJudulUji] = eiSiapkan(['judul' => 'Persiapan Uji Kompetensi K3']);

    $dp = eiIsi($pesanan, $buku);
    $varian = [
        'invoice DP berskema dan bertanda bnsp' => $dp,
        'invoice DP tanpa sisa' => eiSalin($dp, ['sisaPelunasan' => 0]),
        'kwitansi DP berskema' => eiIsi($pesanan, $buku, 'KWITANSI'),
        'invoice pembayaran penuh' => eiIsi($penuh, $bukuPenuh),
        'invoice DP berjudul memuat kata Uji Kompetensi' => eiIsi($judulUji, $bukuJudulUji),
        'kwitansi berjudul memuat kata Uji Kompetensi' => eiIsi($judulUji, $bukuJudulUji, 'KWITANSI'),
    ] + eiSemuaVarian();

    foreach ($varian as $nama => $isi) {
        $html = eiHtml($isi);

        foreach (['HTML' => $html, 'teks HTML' => eiTeksHtml($html), 'teks polos' => eiTeks($isi), 'subjek' => $isi->subjek(), 'pratinjau' => $isi->preheader()] as $bagian => $badan) {
            expect(eiMemuatUjiKompetensi($isi, $badan))->toBeFalse("{$nama} / {$bagian} memuat frasa Uji Kompetensi di luar judul program");
        }
    }

    // Kontrol positif: pemeriksa memang menangkap kalimat lama bila disisipkan, dan tidak tertipu judul program yang memuat frasa itu.
    $kalimatLama = 'Anda tetap dapat mengikuti kelas meskipun pembayaran belum lunas. Uji Kompetensi baru bisa dilaksanakan setelah pelunasan.';
    $berjudulUji = $varian['invoice DP berjudul memuat kata Uji Kompetensi'];

    expect(eiMemuatUjiKompetensi($dp, eiTeks($dp)."\n".$kalimatLama))->toBeTrue()
        ->and(eiMemuatUjiKompetensi($berjudulUji, eiTeks($berjudulUji)."\n".$kalimatLama))->toBeTrue()
        ->and(str_contains(mb_strtolower($berjudulUji->subjek()), 'uji kompetensi'))->toBeTrue()
        ->and(eiMemuatUjiKompetensi($berjudulUji, $berjudulUji->subjek()))->toBeFalse();
});

it('tidak ada sisa fitur Uji Kompetensi di kode: tanpa partial, konstanta, properti, dan metode penanda program berujian', function () {
    expect(file_exists(resource_path('views/emails/fms/partials/uji-kompetensi.blade.php')))->toBeFalse()
        ->and(defined(FmsEmailIsi::class.'::KALIMAT_UJI_KOMPETENSI'))->toBeFalse()
        ->and(property_exists(FmsEmailIsi::class, 'programBerujian'))->toBeFalse()
        ->and(method_exists(FmsEmailIsi::class, 'programBerujian'))->toBeFalse()
        ->and(method_exists(FmsEmailIsi::class, 'adaKalimatUjiKompetensi'))->toBeFalse();
});

it('subjek: judul program dipotong 70 karakter, nomor dokumen utuh di akhir, dan tanpa nomor tidak ada kurung kosong', function () {
    [$pesanan, $buku] = eiSiapkan(['judul' => str_repeat('A', 100)]);

    expect(eiIsi($pesanan, $buku)->subjek())->toBe('Pendaftaran terkonfirmasi – '.str_repeat('A', 70).'... (Invoice 00457)')
        ->and(eiIsi($pesanan, $buku, 'KWITANSI')->subjek())->toBe('Pendaftaran terkonfirmasi – '.str_repeat('A', 70).'... (Kwitansi 00457)')
        ->and(eiIsi($pesanan, $buku, 'INVOICE', null)->subjek())->toBe('Pendaftaran terkonfirmasi – '.str_repeat('A', 70).'...');
});

it('tata letak: logo header dan footer, bahasa Indonesia, teks pratinjau, tanpa skrip, ukuran jauh di bawah batas pemotongan Gmail', function () {
    config(['contact.address' => 'Jl. Contoh No. 1, Sleman']);

    foreach (eiSemuaVarian() as $nama => $isi) {
        $html = eiHtml($isi);

        $harusAda = [
            '<html lang="id"',
            'src="'.asset('image/te-logo-email.png').'"',
            'src="'.asset('image/te-logo-2.png').'"',
            'alt="'.e(config('app.name')).'"',
            'Konfirmasi kepesertaan',
            'Jl. Contoh No. 1, Sleman',
            'href="'.route('page.privacy_policy').'"',
            '&copy; '.now()->year.' '.e(config('app.name')),
            e($isi->preheader()),
            'display:none',
        ];

        foreach ($harusAda as $potongan) {
            expect(str_contains($html, $potongan))->toBeTrue($nama.': tidak memuat '.$potongan);
        }

        expect($html)->not->toContain('<script')->not->toContain('javascript:')->and(strlen($html))->toBeLessThan(60000);
    }
});

it('footer: alamat hilang bila CONTACT_ADDRESS kosong, tetapi nama lembaga dan Kebijakan Privasi tetap ada', function () {
    config(['contact.address' => '']);
    [$pesanan, $buku] = eiSiapkan();
    $html = eiHtml(eiIsi($pesanan, $buku));

    expect($html)->not->toContain('Grha Trilogika')->and($html)->toContain(e(config('app.name')).' Training Institute')->toContain('Kebijakan Privasi');
});

it('email FMS memakai tata letak sendiri (HTML Blade), bukan komponen Markdown: email Laravel lain tidak ikut berubah', function () {
    [$pesanan, $buku] = eiSiapkan();
    $isi = eiIsi($pesanan, $buku);
    $isi2 = new InvoicePesertaMail($isi, eiPdf());

    expect($isi2->content()->view)->toBe(InvoicePesertaMail::VIEW_INVOICE)->and($isi2->content()->markdown)->toBeNull()
        ->and($isi2->content()->text)->toBe(InvoicePesertaMail::VIEW_TEKS);

    // Header Markdown bawaan (dipakai email reset password dan undangan) tidak disentuh.
    expect(file_get_contents(resource_path('views/vendor/mail/html/header.blade.php')))->toContain("asset('image/te-logo-1.png')");
});

it('kwitansi: nama dan judul bermuatan HTML atau Markdown di-escape di HTML dan tampil apa adanya di teks (templat kwitansi punya salinan sendiri)', function () {
    $nama = '[Klik](https://jahat.example/login) <script>alert(1)</script> **tebal**';
    $judul = 'Kelas <b>Tebal</b> & "Kutip" [klik](https://jahat.example)';
    [$pesanan, $buku] = eiSiapkan(['jenis' => 'FULL', 'nama' => $nama, 'judul' => $judul]);
    $isi = eiIsi($pesanan, $buku, 'KWITANSI');
    $html = eiHtml($isi);
    $teks = eiTeks($isi);

    expect($isi->kwitansi())->toBeTrue()
        ->and($html)->not->toContain('<script>')->not->toContain('<b>Tebal</b>')->not->toContain('<strong>tebal</strong>')
        ->and($html)->toContain('&lt;script&gt;')->toContain('&lt;b&gt;Tebal&lt;/b&gt;')->toContain('[Klik](https://jahat.example/login)')
        ->and(eiSemuaHref($html))->not->toContain('https://jahat.example')->not->toContain('https://jahat.example/login')
        ->and($teks)->toContain($nama)->toContain($judul);
});

it('judul program tidak terbaca: kalimat tetap wajar ("pelatihan Anda"), tidak "program program pelatihan Anda"', function () {
    [$pesanan, $buku] = eiSiapkan();
    $isi = eiSalin(eiIsi($pesanan, $buku), ['judulProgram' => 'pelatihan Anda']);
    $polos = eiTeksHtml(eiHtml($isi));

    expect(FmsEmailIsi::dari(PesanProgram::withTrashed()->with(['program', 'schedule'])->findOrFail($pesanan->id)->setRelation('program', null), $buku->fresh(), eiPdf())->judulProgram)->toBe('pelatihan Anda')
        ->and($polos)->toContain('tempat Anda di program pelatihan Anda sudah kami catat.')->not->toContain('program program')
        ->and($isi->subjek())->toBe('Pendaftaran terkonfirmasi – pelatihan Anda (Invoice 00457)');
});

it('tanpa kontak lembaga sama sekali: kalimat "hubungi kami melalui" tidak menggantung di HTML maupun teks', function () {
    config(['contact.email' => '', 'contact.whatsapp' => '', 'contact.phone' => '']);
    [$pesanan, $buku] = eiSiapkan();
    $isi = eiIsi($pesanan, $buku);

    expect($isi->adaKontak)->toBeFalse()
        ->and(eiTeksHtml(eiHtml($isi)))->not->toContain('Bila ada data yang tidak sesuai')->toContain('Salam,')
        ->and(eiTeks($isi))->not->toContain('Bila ada data yang tidak sesuai')->toContain('Salam,');
});

it('kontak: email dan telepon berupa tautan mailto dan tel yang dapat diketuk; teks yang tampil tidak berubah', function () {
    [$pesanan, $buku] = eiSiapkan();
    $html = eiHtml(eiIsi($pesanan, $buku));

    expect(eiSemuaHref($html))->toContain('mailto:info@example.test')->toContain('tel:+6281300000000')->toContain('https://wa.me/6281200000000')
        ->and(eiTeksHtml($html))->toContain('Email: info@example.test WhatsApp: 6281200000000 Telepon: 6281300000000');
});

it('warna tanda status: hijau untuk lunas, kuning hanya bila menunggu pelunasan, netral untuk "Terdaftar"', function () {
    [$pesanan, $buku] = eiSiapkan();
    [$penuh, $bukuPenuh] = eiSiapkan(['jenis' => 'FULL', 'judul' => 'Program Penuh Warna']);

    expect(eiIsi($pesanan, $buku)->statusWarna())->toBe('menunggu')
        ->and(eiIsi($pesanan, $buku, 'KWITANSI')->statusWarna())->toBe('lunas')
        ->and(eiIsi($penuh, $bukuPenuh)->statusWarna())->toBe('netral');

    expect(eiHtml(eiIsi($pesanan, $buku)))->toContain('background-color:#fdeccd')
        ->and(eiHtml(eiIsi($pesanan, $buku, 'KWITANSI')))->toContain('background-color:#dcf3e3')
        ->and(eiHtml(eiIsi($penuh, $bukuPenuh)))->toContain('background-color:#e6ecf4')->not->toContain('background-color:#fdeccd');
});

it('logo: header memakai logo berlatar putih (tetap terbaca di mode gelap paksaan), footer logo abu-abu', function () {
    foreach (['te-logo-1', 'te-logo-2', 'te-logo-email'] as $berkas) {
        expect(file_exists(public_path('image/'.$berkas.'.png')))->toBeTrue($berkas);
    }

    // te-logo-email.png harus buram (tanpa transparansi): piksel sudut kiri atas putih penuh.
    $gambar = imagecreatefrompng(public_path('image/te-logo-email.png'));
    $sudut = imagecolorsforindex($gambar, imagecolorat($gambar, 0, 0));
    expect($sudut)->toBe(['red' => 255, 'green' => 255, 'blue' => 255, 'alpha' => 0]);
});

it('alamat bawaan email = alamat resmi (keputusan CEO 1 Jan 2027), sama dengan Kebijakan Privasi, dan tampil di footer email', function () {
    $resmi = 'Grha Trilogika, Jl. Ontoseno no. 47, Jambon 01/21, Trihanggo, Gamping, Sleman, DI Yogyakarta 55291';

    $bawaan = eiConfigTanpaEnv('config/contact.php', ['CONTACT_'])['address'];
    expect($bawaan)->toBe($resmi);

    // Footer email memakai config('contact.address'); pakai bawaan berkasnya, bukan nilai CONTACT_ADDRESS di .env mesin ini.
    config(['contact.address' => $bawaan]);

    $kebijakan = preg_replace('/\s+/', ' ', strip_tags((string) file_get_contents(resource_path('views/guest/privacy-policy.blade.php'))));
    expect($kebijakan)->toContain($resmi);

    [$pesanan, $buku] = eiSiapkan();
    $isi = eiIsi($pesanan, $buku);
    expect(config('contact.address'))->toBe($resmi)
        ->and(eiTeksHtml(eiHtml($isi)))->toContain($resmi)
        ->and(eiHtml($isi))->not->toContain('Jl. Kabupaten');
});
