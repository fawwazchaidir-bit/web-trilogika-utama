<?php

use App\Models\PesanProgram;
use App\Models\Program;
use App\Models\ProgramSchedule;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Validator as BaseValidator;
use Midtrans\Config as MidtransConfig;
use Midtrans\MT_Tests;

require_once __DIR__.'/../../Support/MT_Tests.php';

/**
 * PR-0 (U1): checkbox "Saya menyetujui syarat dan ketentuan" di modal S&K digabung ke tombol bayar (satu klik, model
 * clickwrap) pada dua halaman berpola sama: form daftar program dan halaman bayar. Klik ganda dicegah dengan menonaktifkan
 * tombol di baris pertama handler, lalu mengaktifkannya lagi di setiap cabang yang gagal.
 */
const U1_TEKS_TOMBOL = 'Saya menyetujui syarat dan ketentuan yang berlaku - Lanjutkan Pembayaran';
const U1_TEKS_CLICKWRAP = 'Dengan menekan tombol di atas, Anda menyatakan telah membaca dan menyetujui Syarat dan Ketentuan di atas.';

beforeEach(function () {
    config(['midtrans.server_key' => 'SB-Mid-server-TEST']);
    MidtransConfig::$serverKey = 'SB-Mid-server-TEST';

    // Rule email:rfc,dns butuh jaringan; di test cukup cek format RFC.
    Validator::resolver(fn ($translator, $data, $rules, $messages, $attributes) => new class($translator, $data, $rules, $messages, $attributes) extends BaseValidator
    {
        public function validateEmail($attribute, $value, $parameters)
        {
            return parent::validateEmail($attribute, $value, ['rfc']);
        }
    });

    MT_Tests::reset();
    MT_Tests::$stubHttp = true;
    MT_Tests::$stubHttpStatus = 201;
    MT_Tests::$stubHttpResponse = json_encode(['token' => 'snap-token-uji', 'redirect_url' => 'https://example.test/pay']);
});

afterEach(function () {
    MT_Tests::reset();
});

function u1BuatProgram(array $atribut = []): array
{
    $program = Program::create(array_merge([
        'title' => 'Program Uji', 'slug' => 'program-uji', 'link' => 'program-uji',
        'harga' => 1000000, 'harga_dp' => 300000, 'content' => 'c',
        'image' => 'i.jpg', 'rundown' => 'r.jpg', 'status' => 'active',
    ], $atribut));
    $jadwal = ProgramSchedule::create([
        'program_id' => $program->id,
        'start_time' => '2099-03-15 08:00:00', 'end_time' => '2099-03-16 16:00:00',
        'quota' => 10, 'status' => 'open',
    ]);

    return [$program, $jadwal];
}

function u1BuatPesanan(Program $program, array $atribut = []): PesanProgram
{
    $pesanan = new PesanProgram([
        'nama' => 'Peserta Uji', 'email' => 'peserta@gmail.com', 'no_hp' => '081234567890',
        'tempat_lahir' => 'Yogyakarta', 'tgl_lahir' => '1995-01-01', 'jenis_kelamin' => 'L',
        'profesi' => 'Guru', 'instansi' => 'SMA 1', 'alamat_ktp' => 'Jl. Uji KTP', 'alamat_domisili' => 'Jl. Uji',
        'pendidikan' => 'S1', 'nama_sekolah' => 'UGM', 'id_program' => $program->id, 'payment_method' => 'bank_transfer',
    ]);
    $pesanan->forceFill(array_merge([
        'status' => 'process_full', 'harga' => 1000000, 'admin_fee' => 4000, 'snap_token' => 'snap-token-uji',
    ], $atribut))->save();

    return $pesanan;
}

/** HTML halaman: 'form' = form daftar program, 'bayar' = halaman bayar pesanan berbayar yang menunggu pembayaran. */
function u1Halaman(string $halaman): string
{
    [$program] = u1BuatProgram();

    $respons = $halaman === 'form'
        ? test()->get(route('mendaftar.program', $program->link))
        : test()->get(route('pay.program', u1BuatPesanan($program)->uuid));

    return $respons->assertOk()->getContent();
}

/** Potongan HTML modal S&K (dari pembuka modal sampai sebelum blok <script>/<section> berikutnya). */
function u1Modal(string $html): string
{
    $awal = strpos($html, 'id="termsModal"');
    expect($awal)->not->toBeFalse();
    $akhir = strpos($html, '</main>', $awal);

    return substr($html, $awal, $akhir === false ? null : $akhir - $awal);
}

/** Isi blok skrip yang memuat handler tombol konfirmasi. */
function u1Skrip(string $html): string
{
    preg_match_all('#<script(?![^>]*\bsrc=)[^>]*>(.*?)</script>#s', $html, $semua);
    $skrip = collect($semua[1])->first(fn ($s) => str_contains($s, "getElementById('confirm-pay-button')"));
    expect($skrip)->not->toBeNull();

    return $skrip;
}

/** Potongan teks dari $dari sampai $sampai (eksklusif) pada $teks; gagal bila penanda tidak ada. */
function u1Potong(string $teks, string $dari, ?string $sampai = null): string
{
    $awal = strpos($teks, $dari);
    test()->assertNotFalse($awal, "penanda tidak ditemukan: {$dari}");
    $akhir = $sampai === null ? false : strpos($teks, $sampai, $awal + strlen($dari));
    test()->assertTrue($sampai === null || $akhir !== false, "penanda akhir tidak ditemukan: {$sampai}");

    return substr($teks, $awal, $akhir === false ? null : $akhir - $awal);
}

dataset('halaman S&K', ['halaman daftar program' => 'form', 'halaman bayar' => 'bayar']);

test('U1: modal S&K tidak lagi memuat checkbox agreeTerms maupun JS yang merujuknya', function (string $halaman) {
    $html = u1Halaman($halaman);

    expect($html)->not->toContain('agreeTerms')   // id elemen, label for=, dan listener JS
        ->and(u1Modal($html))->not->toContain('type="checkbox"')
        ->and(u1Modal($html))->not->toContain('form-check');
})->with('halaman S&K');

test('U1: tombol konfirmasi bayar memuat teks persetujuan baru dan langsung aktif tanpa atribut disabled', function (string $halaman) {
    $html = u1Halaman($halaman);

    expect($html)->toContain(U1_TEKS_TOMBOL);

    // Hanya satu tombol konfirmasi, dan tag pembukanya tidak membawa atribut disabled.
    expect(substr_count($html, 'id="confirm-pay-button"'))->toBe(1);
    preg_match('#<button[^>]*id="confirm-pay-button"[^>]*>#s', $html, $tag);
    expect($tag[0] ?? '')->not->toContain('disabled')
        ->and($tag[0])->toContain('background-color: #198754');   // hijau; tidak ada lagi merah/cokelat bawaan

    // Teks tombol berada di dalam tombol itu sendiri (bukan label terpisah).
    preg_match('#<button[^>]*id="confirm-pay-button"[^>]*>(.*?)</button>#s', $html, $isi);
    expect($isi[1] ?? '')->toContain(U1_TEKS_TOMBOL)
        ->and($isi[1])->toContain('bi-check2-circle')
        ->and($isi[1])->toContain('bi-arrow-right-circle');
})->with('halaman S&K');

test('U1: teks clickwrap abu-abu muncul tepat di bawah tombol', function (string $halaman) {
    $modal = u1Modal(u1Halaman($halaman));

    $posisiTombol = strpos($modal, '</button>', strpos($modal, 'id="confirm-pay-button"'));
    $posisiTeks = strpos($modal, U1_TEKS_CLICKWRAP);

    expect($posisiTeks)->not->toBeFalse()
        ->and($posisiTeks)->toBeGreaterThan($posisiTombol)
        ->and(substr($modal, $posisiTombol, $posisiTeks - $posisiTombol))->toContain('text-secondary');
})->with('halaman S&K');

test('U1: isi S&K, pernyataan persetujuan, dan checkbox #persetujuan form tidak berubah', function (string $halaman) {
    $html = u1Halaman($halaman);
    $modal = u1Modal($html);

    foreach ([
        '1. STATUS PENDAFTARAN', '2. KETENTUAN KEHADIRAN', '3. KEBIJAKAN RESCHEDULE', '4. MATERI', '5. SERTIFIKASI',
        'Permintaan refund maksimal H-7 kegiatan akan dilaksanakan secara penuh 100%,',
        'Pernyataan Persetujuan:',
        'Saya telah membaca, memahami, dan menyetujui',
    ] as $penggalan) {
        expect(preg_replace('/\s+/', ' ', $modal))->toContain(preg_replace('/\s+/', ' ', $penggalan));
    }

    if ($halaman === 'form') {
        // Persetujuan privasi data tetap ada dan tercentang bawaan.
        preg_match('#<input[^>]*id="persetujuan"[^>]*>#s', $html, $tag);
        expect($tag[0] ?? '')->toContain('type="checkbox"')->toContain('checked');
    }
})->with('halaman S&K');

test('U1: handler klik tombol konfirmasi menonaktifkan tombol di baris pertamanya (cegah klik ganda)', function (string $halaman) {
    $skrip = u1Skrip(u1Halaman($halaman));

    $pola = $halaman === 'form'
        ? "/getElementById\('confirm-pay-button'\)\.addEventListener\('click', async function \(\) \{\s*\n\s*this\.disabled = true;/"
        : "/getElementById\('confirm-pay-button'\)\.onclick = function \(\) \{\s*\n\s*this\.disabled = true;/";

    expect(preg_match($pola, $skrip))->toBe(1);
})->with('halaman S&K');

test('U1: form daftar program membuka lagi tombol konfirmasi di setiap cabang yang gagal', function () {
    $skrip = u1Skrip(u1Halaman('form'));
    $buka = 'confirmBtn.disabled = false;';

    // Cabang gagal validasi/non-OK dari server (bukan sukses, bukan gratis, tanpa snap_token).
    $cabangGagal = u1Potong($skrip, '// Handle validation errors', '} catch (error) {');
    // Kegagalan jaringan / respons bukan JSON (500 HTML) / pengecualian lain.
    $cabangCatch = u1Potong($skrip, '} catch (error) {');
    // Snap melaporkan error pembayaran (pesanan sudah ada, peserta boleh coba lagi dari modal).
    $cabangOnError = u1Potong($skrip, 'onError: function (result) {', 'onClose: function () {');

    expect($cabangGagal)->toContain($buka)
        ->and($cabangCatch)->toContain($buka)
        ->and($cabangOnError)->toContain($buka);

    // Referensi tombol harus berupa variabel yang ditangkap di awal handler, bukan `this` di dalam callback.
    expect(preg_match('/this\.disabled = true;[^\n]*\n\s*const confirmBtn = this;/', $skrip))->toBe(1);
});

test('U1: cabang sukses form (gratis dan Snap) tidak membuka lagi tombol karena halaman berpindah', function () {
    $skrip = u1Skrip(u1Halaman('form'));

    $cabangGratis = u1Potong($skrip, 'if (data.success && data.free) {', '} else if (data.success && data.snap_token) {');
    $cabangSnap = u1Potong($skrip, '} else if (data.success && data.snap_token) {', '// Handle validation errors');
    $sukses = u1Potong($cabangSnap, 'onSuccess: function (result) {', 'onPending: function (result) {');

    expect($cabangGratis)->not->toContain('confirmBtn.disabled = false')
        ->and($sukses)->not->toContain('confirmBtn.disabled = false');
});

test('U1: halaman bayar membuka lagi tombol saat popup ditutup, pending, atau error, dan terkunci setelah sukses', function () {
    $skrip = u1Skrip(u1Halaman('bayar'));
    $buka = 'bukaKembaliTombolKonfirmasi();';

    $onSuccess = u1Potong($skrip, 'onSuccess: function (result) {', 'onPending: function (result) {');
    $onPending = u1Potong($skrip, 'onPending: function (result) {', 'onError: function (result) {');
    $onError = u1Potong($skrip, 'onError: function (result) {', 'onClose: function () {');
    $onClose = u1Potong($skrip, 'onClose: function () {');

    expect($onPending)->toContain($buka)
        ->and($onError)->toContain($buka)
        ->and($onClose)->toContain($buka)
        // Setelah sukses: tanda lunas diset dan tombol dimatikan, tidak pernah dibuka lagi.
        ->and($onSuccess)->toContain('sudahBayar = true;')
        ->and($onSuccess)->not->toContain($buka);

    // Fungsi pembuka tidak boleh mengaktifkan tombol bila pembayaran sudah selesai.
    $fungsi = u1Potong($skrip, 'function bukaKembaliTombolKonfirmasi() {', "document.getElementById('confirm-pay-button').onclick");
    expect($fungsi)->toContain('!sudahBayar')->toContain("dataset.waktuHabis !== '1'")->toContain('.disabled = false');
});

test('U1: halaman bayar tidak membiarkan tombol terkunci bila skrip Snap gagal dimuat', function () {
    $skrip = u1Skrip(u1Halaman('bayar'));

    $penjaga = u1Potong($skrip, "if (typeof snap === 'undefined') {", 'snap.pay(');

    expect($penjaga)->toContain('bukaKembaliTombolKonfirmasi();')
        ->and($penjaga)->toContain('return;');
});

test('U1: setiap id yang dirujuk getElementById di skrip kedua halaman ada di HTML (tanpa JS error null)', function (string $halaman) {
    $html = u1Halaman($halaman);

    preg_match_all('#<script(?![^>]*\bsrc=)[^>]*>(.*?)</script>#s', $html, $blokSkrip);
    // Baris komentar (mis. contoh bawaan Midtrans yang dinonaktifkan) tidak dieksekusi, jadi tidak dihitung.
    $skrip = preg_replace('#^\s*//.*$#m', '', implode("\n", $blokSkrip[1]));

    preg_match_all("/getElementById\('([^']+)'\)/", $skrip, $rujukan);
    $tanpaElemen = collect($rujukan[1])->unique()
        ->reject(fn ($id) => str_contains($html, 'id="'.$id.'"'))
        ->values()->all();

    expect($tanpaElemen)->toBe([]);
})->with('halaman S&K');

test('U1: program gratis Rp0 tetap langsung lunas tanpa Midtrans, tanpa token Snap', function () {
    [$program, $jadwal] = u1BuatProgram(['harga' => 0, 'harga_dp' => 0]);

    $res = $this->postJson(route('pesan.program.store'), [
        'nama' => 'Peserta Gratis', 'email' => 'gratis@gmail.com', 'no_hp' => '081234567890',
        'tempat_lahir' => 'Yogyakarta', 'tgl_lahir' => '1995-01-01', 'jenis_kelamin' => 'L',
        'profesi' => 'Guru', 'instansi' => 'SMA 1', 'alamat_ktp' => 'Jl. Uji KTP', 'alamat_domisili' => 'Jl. Uji',
        'pendidikan' => 'S1', 'nama_sekolah' => 'UGM',
        'id_program' => $program->id, 'program_schedule_id' => $jadwal->id,
        'harga' => 'FULL', 'payment_method' => 'bank_transfer',
    ])->assertOk()->assertJson(['success' => true, 'free' => true]);

    expect($res->json('redirect_url'))->not->toBeEmpty()
        ->and($res->json('snap_token'))->toBeNull()
        ->and(MT_Tests::$lastHttpRequest)->toBeNull();   // Snap tidak dipanggil

    $pesanan = PesanProgram::firstOrFail();
    expect($pesanan->payment_type)->toBe('free')->and($pesanan->status)->toBe('paid_full');
});

test('U1: JS form menangani cabang gratis (redirect ke halaman sukses) sebelum cabang Snap, tanpa memanggil snap.pay', function () {
    $skrip = u1Skrip(u1Halaman('form'));

    $cabangGratis = u1Potong($skrip, 'if (data.success && data.free) {', '} else if (data.success && data.snap_token) {');

    expect($cabangGratis)->toContain('window.location.href = data.redirect_url')
        ->and($cabangGratis)->not->toContain('snap.pay');
    expect(strpos($skrip, 'data.success && data.free'))->toBeLessThan(strpos($skrip, 'snap.pay(data.snap_token'));
});

test('U1: halaman bayar pesanan gratis tidak memuat modal S&K, tombol konfirmasi, maupun skrip Snap', function () {
    [$program] = u1BuatProgram(['harga' => 0, 'harga_dp' => 0]);
    $pesanan = u1BuatPesanan($program, [
        'status' => 'paid_full', 'payment_type' => 'free', 'harga' => 0, 'admin_fee' => 0, 'snap_token' => null,
    ]);

    $html = $this->get(route('pay.program', $pesanan->uuid))->assertOk()->getContent();

    expect($html)->not->toContain('termsModal')
        ->and($html)->not->toContain('confirm-pay-button')
        ->and($html)->not->toContain('agreeTerms')
        ->and($html)->not->toContain('snap.pay')
        ->and($html)->toContain('Pendaftaran berhasil');
});
