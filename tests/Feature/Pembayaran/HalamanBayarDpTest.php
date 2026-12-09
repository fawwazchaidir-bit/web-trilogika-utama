<?php

use App\Models\PesanProgram;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Tests\Support\PembayaranFixtures as F;

/**
 * Halaman bayar peserta (GET /pay-program/{uuid}) untuk pesanan paid_dp: DP yang diterima, sisa pelunasan, dan tombol
 * WhatsApp admin (spesifikasi 5.2). Halaman ini publik (tautan berisi UUID), jadi yang tampil hanya angka pesanan itu sendiri.
 */
beforeEach(function () {
    F::siapkanPeran();
    $this->travelTo(Carbon::parse('2026-12-08 10:00:00', config('app.timezone')));
    config(['contact.whatsapp' => '6281200000000']);

    $this->admin = F::admin();
});

/** Teks halaman tanpa tag, spasi dirapatkan: aman terhadap indentasi Blade. */
function bayarTeks(string $html): string
{
    return trim(preg_replace('/\s+/u', ' ', html_entity_decode(strip_tags($html))));
}

/** Pesanan DP yang sudah menerima DP Rp500.000 (sisa Rp1.000.000). */
function bayarPesananDp($uji, array $atribut = []): PesanProgram
{
    $pesanan = F::pesanan('DP', $atribut + ['nama' => 'Siti Peserta']);
    F::layanan()->catat($pesanan, F::data(['dibayar_at' => '2026-11-20', 'no_kwitansi' => 'KW-RAHASIA-1', 'catatan' => 'CATATAN-RAHASIA']), $uji->admin);

    return $pesanan->fresh();
}

function bayarBuka($uji, PesanProgram $pesanan): string
{
    return $uji->get(route('pay.program', $pesanan->uuid))->assertOk()->getContent();
}

/** href tombol WhatsApp pelunasan (satu-satunya tautan wa.me yang pesannya memuat "melunasi"). */
function bayarHrefWa(string $html): ?string
{
    preg_match_all('/href="(https:\/\/wa\.me\/[^"]*)"/', $html, $m);

    foreach ($m[1] as $href) {
        if (str_contains(urldecode(html_entity_decode($href)), 'melunasi')) {
            return html_entity_decode($href);
        }
    }

    return null;
}

it('paid_dp: menampilkan DP yang diterima, sisa pelunasan, dan ajakan menghubungi admin', function () {
    $pesanan = bayarPesananDp($this);

    $html = bayarBuka($this, $pesanan);

    expect(bayarTeks($html))->toContain('DP Rp 500.000 sudah diterima. Sisa pelunasan Rp 1.000.000. Silakan hubungi admin untuk pelunasan.')
        ->and($html)->toContain('data-sisa-pelunasan')
        ->and(bayarTeks($html))->toContain('DP sudah diterima');
});

it('paid_dp: tombol WhatsApp memakai nomor dari satu sumber (config contact) dan pesan berisi program, nama, dan sisa', function () {
    $pesanan = bayarPesananDp($this);

    $href = bayarHrefWa(bayarBuka($this, $pesanan));

    expect($href)->not->toBeNull()
        ->and($href)->toStartWith('https://wa.me/6281200000000?text=');

    $pesan = urldecode(substr($href, strlen('https://wa.me/6281200000000?text=')));
    expect($pesan)->toContain($pesanan->program->title)
        ->and($pesan)->toContain('Siti Peserta')
        ->and($pesan)->toContain('Rp 1.000.000');
});

it('nomor WhatsApp mengikuti config contact: tidak ada nomor yang ditulis di view', function () {
    $pesanan = bayarPesananDp($this);
    config(['contact.whatsapp' => '6289900000000']);

    expect(bayarHrefWa(bayarBuka($this, $pesanan)))->toStartWith('https://wa.me/6289900000000?text=');
});

it('lebih dari satu pembayaran: label "Pembayaran", jumlah total, dan sisa yang benar', function () {
    $pesanan = bayarPesananDp($this);
    F::layanan()->catat($pesanan, F::data(['jenis' => 'pelunasan', 'nominal' => 400000, 'dibayar_at' => '2026-12-01']), $this->admin);

    $teks = bayarTeks(bayarBuka($this, $pesanan->fresh()));

    expect($teks)->toContain('Pembayaran Rp 900.000 sudah diterima. Sisa pelunasan Rp 600.000. Silakan hubungi admin untuk pelunasan.')
        ->and($teks)->not->toContain('DP Rp 900.000');
});

it('pembayaran yang di-void tidak dihitung pada angka yang diterima', function () {
    $pesanan = bayarPesananDp($this);
    $pelunasan = F::layanan()->catat($pesanan, F::data(['jenis' => 'pelunasan', 'nominal' => 400000, 'dibayar_at' => '2026-12-01']), $this->admin);
    F::layanan()->batalkan($pelunasan, 'Salah input', F::superAdmin());

    $teks = bayarTeks(bayarBuka($this, $pesanan->fresh()));

    expect($teks)->toContain('DP Rp 500.000 sudah diterima. Sisa pelunasan Rp 1.000.000.');
});

it('halaman publik tidak membocorkan kwitansi, catatan, nama pencatat, metode, bukti, atau pesanan lain', function () {
    $pesanan = bayarPesananDp($this);
    $lain = F::pesanan('DP', ['nama' => 'Orang Lain Banget', 'email' => 'lain@example.test']);
    F::layanan()->catat($lain, F::data(['dibayar_at' => '2026-11-21', 'no_kwitansi' => 'KW-LAIN-9']), $this->admin);

    $html = bayarBuka($this, $pesanan);

    expect($html)->not->toContain('KW-RAHASIA-1')
        ->and($html)->not->toContain('CATATAN-RAHASIA')
        ->and($html)->not->toContain(e($this->admin->name))
        ->and($html)->not->toContain('Orang Lain Banget')
        ->and($html)->not->toContain('KW-LAIN-9')
        ->and($html)->not->toContain('lain@example.test')
        ->and($html)->not->toContain('bukti-bayar')
        ->and($html)->not->toContain('/pembayaran/')
        ->and($html)->not->toContain('data-riwayat-pembayaran')
        ->and($html)->not->toContain('transfer_langsung');
});

it('halaman bayar dapat dibuka tamu tanpa login (tautan UUID), dan UUID tak dikenal 404', function () {
    $pesanan = bayarPesananDp($this);

    $this->get(route('pay.program', $pesanan->uuid))->assertOk();
    $this->get('/pay-program/00000000-0000-0000-0000-000000000000')->assertNotFound();
});

it('paid_full: teks lunas lama tanpa sisa dan tanpa tombol pelunasan', function () {
    $pesanan = F::pesanan('FULL', ['nama' => 'Budi Lunas']);
    F::layanan()->catat($pesanan, F::data(['jenis' => 'penuh', 'nominal' => 1500000]), $this->admin);

    $html = bayarBuka($this, $pesanan->fresh());

    expect(bayarTeks($html))->toContain('Pembayaran lunas')
        ->and(bayarTeks($html))->toContain('Tidak ada pembayaran yang perlu dilakukan')
        ->and($html)->not->toContain('data-sisa-pelunasan')
        ->and(bayarHrefWa($html))->toBeNull();
});

it('paid_dp yang sisanya sudah nol (data tidak biasa): kembali ke teks lama tanpa tombol pelunasan', function () {
    $pesanan = bayarPesananDp($this);
    DB::table('pesan_programs')->where('id', $pesanan->id)->update(['total_tagihan' => 500000]);

    $html = bayarBuka($this, $pesanan->fresh());

    expect(bayarTeks($html))->toContain('Tidak ada pembayaran yang perlu dilakukan')
        ->and($html)->not->toContain('data-sisa-pelunasan')
        ->and(bayarHrefWa($html))->toBeNull();
});

it('pesanan paid_dp lama (belum di-backfill) memakai sisa yang dihitung, tanpa error', function () {
    $lama = F::lama(['nama' => 'Dewi Lama', 'status' => 'paid_dp', 'harga' => 500000]);
    expect($lama->total_tagihan)->toBeNull();

    $html = bayarBuka($this, $lama);

    expect(bayarTeks($html))->toContain('DP Rp 500.000 sudah diterima. Sisa pelunasan Rp 1.000.000.')
        ->and(bayarHrefWa($html))->not->toBeNull();

    // Membuka halaman tidak menulis apa pun
    expect($lama->fresh()->total_tagihan)->toBeNull();
});

it('pesanan menunggu pembayaran dan dibatalkan tidak menampilkan blok sisa pelunasan', function (string $status) {
    $pesanan = F::pesanan('DP', ['status' => $status, 'nama' => 'Cici Menunggu']);

    $html = $this->get(route('pay.program', $pesanan->uuid))->assertOk()->getContent();

    expect($html)->not->toContain('data-sisa-pelunasan')
        ->and(bayarHrefWa($html))->toBeNull();
})->with(['process_dp', 'process_full', 'canceled']);

it('nilai dari database di halaman bayar di-escape (nama peserta berisi HTML)', function () {
    $pesanan = bayarPesananDp($this, ['nama' => '<script>alert(1)</script>']);

    $html = bayarBuka($this, $pesanan);

    expect($html)->not->toContain('<script>alert(1)</script>')
        ->and(bayarHrefWa($html))->not->toBeNull();
});
