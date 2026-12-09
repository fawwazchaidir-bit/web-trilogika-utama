<?php

namespace Tests\Feature\Payment;

use App\Exports\PesanProgramExport;
use App\Models\PesanProgram;
use App\Models\Program;
use App\Models\ProgramSchedule;
use App\Services\Payment\AdminFeeCalculator;
use App\Services\Payment\MidtransPaymentService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Process;
use Illuminate\Support\Facades\View;
use Tests\TestCase;

/**
 * Tugas QRIS: biaya layanan QRIS harus >= potongan Midtrans (MDR x (1 + PPN) dari TOTAL bayar),
 * satu rumus untuk server dan form, dan jenis pembayaran aktual tersimpan untuk rekonsiliasi.
 * (Alur HTTP promo + QRIS dan enabled_payments dikunci di CheckoutPricingTest.)
 */
class AdminFeeTest extends TestCase
{
    use RefreshDatabase;

    private const HARGA = [150000, 500000, 1000000, 2500000, 7500000];

    private function calc(): AdminFeeCalculator
    {
        return app(AdminFeeCalculator::class);
    }

    private function rate(): float
    {
        return $this->calc()->rate(config('payment.channels.qris'));
    }

    // ---- rumus ------------------------------------------------------------

    public function test_qris_satu_juta_menjadi_7831(): void
    {
        $this->assertSame(7831, $this->calc()->calculate(1000000, 'qris'));
        // Contoh di dokumen tugas: 150.000 -> 1.175
        $this->assertSame(1175, $this->calc()->calculate(150000, 'qris'));
    }

    public function test_default_config_mdr_0_7_persen_dan_ppn_11_persen(): void
    {
        $cfg = config('payment.channels.qris');

        $this->assertSame('percent_gross', $cfg['type']);
        $this->assertSame(0.007, $cfg['mdr']);
        $this->assertSame(0.11, $cfg['vat']);
        $this->assertSame(['other_qris'], $cfg['enabled_payments']);
    }

    public function test_biaya_tidak_pernah_rugi_dan_tidak_berlebihan(): void
    {
        $r = $this->rate();

        foreach (self::HARGA as $harga) {
            $biaya = $this->calc()->calculate($harga, 'qris');
            $potonganMidtrans = $r * ($harga + $biaya);

            $this->assertGreaterThanOrEqual($potonganMidtrans, $biaya, "rugi pada harga $harga");
            $this->assertLessThan(2, $biaya - $potonganMidtrans, "menagih berlebihan pada harga $harga");
        }
    }

    public function test_batas_harga_kecil_dan_nol(): void
    {
        $this->assertSame(0, $this->calc()->calculate(0, 'qris'));
        $this->assertSame(1, $this->calc()->calculate(1, 'qris'));
        $this->assertSame(1, $this->calc()->calculate(100, 'qris'));
    }

    public function test_transfer_bank_tetap_4440_berapa_pun_harganya(): void
    {
        foreach ([0, 150000, 1000000, 7500000] as $harga) {
            $this->assertSame(4440, $this->calc()->calculate($harga, 'bank_transfer'));
        }
    }

    public function test_ppn_nol_mengikuti_config(): void
    {
        config(['payment.channels.qris.vat' => 0.0]);

        // r = 0,007: ceil(1.000.000 x 0,007 / 0,993) = ceil(7.049,34)
        $this->assertSame(7050, $this->calc()->calculate(1000000, 'qris'));
        $this->assertSame(0.007, $this->rate());
    }

    public function test_mdr_dari_config_dipakai_rumus(): void
    {
        config(['payment.channels.qris.mdr' => 0.01]);

        // r = 0,0111: ceil(1.000.000 x 0,0111 / 0,9889) = ceil(11.224,6)
        $this->assertSame(11225, $this->calc()->calculate(1000000, 'qris'));
    }

    public function test_channel_atau_tipe_tidak_dikenal_ditolak(): void
    {
        config(['payment.channels.aneh' => ['label' => 'Aneh', 'type' => 'percent', 'fee' => 0.01]]);

        $this->expectException(\InvalidArgumentException::class);
        $this->calc()->calculate(1000, 'aneh');
    }

    public function test_channel_yang_tidak_ada_ditolak(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->calc()->calculate(1000, 'tidak-ada');
    }

    // ---- paritas JS (form) dan PHP (server) --------------------------------

    public function test_rumus_js_di_form_sama_dengan_php(): void
    {
        $node = Process::run('node --version');
        if ($node->failed()) {
            $this->markTestSkipped('node tidak tersedia di lingkungan ini');
        }

        $html = View::make('guest.partials.admin-fee-script')->render();
        $this->assertSame(1, preg_match('#<script>(.*)</script>#s', $html, $m));

        $hargaList = array_merge(self::HARGA, [0, 1, 100, 300000, 333333, 900000, 999999, 1000001, 1234567, 9999999]);
        $vatList = [0.11, 0.0, 0.12];
        $caseJson = [];
        $expected = [];

        foreach ($vatList as $vat) {
            config(['payment.channels.qris.vat' => $vat]);
            $cfg = config('payment.channels.qris');
            // Persis seperti atribut data-rate di form: json_encode memberi representasi yang round-trip
            $rate = json_decode(json_encode($this->calc()->rate($cfg)));

            foreach ($hargaList as $harga) {
                $caseJson[] = ['qris', $harga, null, $rate];
                $expected[] = $this->calc()->calculate($harga, 'qris');
            }
        }
        foreach ($hargaList as $harga) {
            $caseJson[] = ['bank_transfer', $harga, config('payment.channels.bank_transfer.fee'), null];
            $expected[] = $this->calc()->calculate($harga, 'bank_transfer');
        }

        $type = ['qris' => 'percent_gross', 'bank_transfer' => 'flat'];
        $script = $m[1].'
            const cases = '.json_encode($caseJson).';
            const types = '.json_encode($type).';
            console.log(JSON.stringify(cases.map(([ch, harga, flat, rate]) => adminFeeFor(harga, types[ch], flat, rate))));';

        $path = tempnam(sys_get_temp_dir(), 'fee').'.js';
        file_put_contents($path, $script);
        $out = Process::run(['node', $path]);
        @unlink($path);

        $this->assertTrue($out->successful(), $out->errorOutput());
        $this->assertSame($expected, json_decode(trim($out->output()), true), 'hasil JS berbeda dari PHP');
    }

    // ---- tampilan form ----------------------------------------------------

    public function test_form_memakai_rate_dari_config_dan_label_termasuk_ppn(): void
    {
        $program = Program::create([
            'title' => 'Program Uji', 'slug' => 'program-uji', 'link' => 'program-uji',
            'harga' => 1000000, 'harga_dp' => 300000, 'content' => 'c', 'image' => 'i.jpg', 'rundown' => 'r.jpg', 'status' => 'active',
        ]);
        ProgramSchedule::create([
            'program_id' => $program->id, 'start_time' => '2027-03-15 08:00:00', 'end_time' => '2027-03-16 16:00:00',
            'quota' => 10, 'status' => 'open',
        ]);

        $html = $this->get('/daftar/program-uji')->assertOk()->getContent();

        $rate = json_encode($this->calc()->rate(config('payment.channels.qris')));
        $this->assertStringContainsString('data-type="percent_gross"', $html);
        $this->assertStringContainsString('data-rate="'.$rate.'"', $html);
        $this->assertStringContainsString('data-type="flat"', $html);
        $this->assertStringContainsString('data-fee="4440"', $html);
        $this->assertStringContainsString('Biaya layanan QRIS (termasuk PPN)', $html);
        $this->assertStringContainsString('function adminFeeFor(', $html);
        // Tidak ada lagi tarif QRIS yang di-hardcode 0,7% dari harga di form
        $this->assertStringNotContainsString('data-type="percent"', $html);
    }

    // ---- jenis pembayaran dan export --------------------------------------

    private function pesanan(array $forced = []): PesanProgram
    {
        $program = Program::first() ?? Program::create(['title' => 'Program Uji', 'harga' => 1000000, 'content' => 'x', 'status' => 'active']);
        $order = PesanProgram::unguarded(fn () => PesanProgram::create([
            'id_program' => $program->id, 'nama' => 'Peserta Uji', 'email' => 'p@example.com', 'no_hp' => '0812',
            'tempat_lahir' => 'Bandung', 'tgl_lahir' => '1995-01-01', 'jenis_kelamin' => 'L',
            'alamat_ktp' => 'Jl. A', 'alamat_domisili' => 'Jl. B', 'pendidikan' => 'S1',
        ]));
        $order->forceFill(array_merge(['harga' => 1000000, 'admin_fee' => 7831, 'status' => 'process_full'], $forced))->save();
        $order->forceFill(['order_id' => $order->uuid])->save();

        return $order->fresh();
    }

    public function test_payment_type_tersimpan_setelah_sinkron_midtrans(): void
    {
        $order = $this->pesanan();
        $this->assertNull($order->payment_type);

        app(MidtransPaymentService::class)->apply($order, (object) [
            'order_id' => $order->order_id,
            'transaction_status' => 'settlement',
            'fraud_status' => 'accept',
            'payment_type' => 'qris',
            'gross_amount' => '1007831.00',
            'settlement_time' => '2026-12-03 10:00:00',
        ]);

        $order->refresh();
        $this->assertSame('qris', $order->payment_type);
        $this->assertSame('paid_full', $order->status);
    }

    public function test_payment_type_tidak_dihapus_bila_midtrans_tidak_mengirimnya(): void
    {
        $order = $this->pesanan(['payment_type' => 'gopay']);

        app(MidtransPaymentService::class)->apply($order, (object) [
            'order_id' => $order->order_id,
            'transaction_status' => 'pending',
            'fraud_status' => 'accept',
        ]);

        $this->assertSame('gopay', $order->fresh()->payment_type);
    }

    public function test_export_memuat_kolom_rekonsiliasi(): void
    {
        $order = $this->pesanan(['payment_type' => 'qris', 'paid_at' => '2026-12-03 10:05:00', 'status' => 'paid_full']);
        $export = new PesanProgramExport(now()->subDay()->toDateString(), now()->addDay()->toDateString());

        $headings = $export->headings();
        $row = $export->collection()->first();

        // Kolom riwayat pembayaran ditambahkan SETELAH Order ID, jadi lima kolom rekonsiliasi dibaca dari posisi lamanya
        // (indeks 17 sampai 21), bukan lagi dari lima kolom paling akhir.
        $this->assertSame(['Jenis Pembayaran', 'Biaya Layanan', 'Total Bayar', 'Tanggal Lunas', 'Order ID'], array_slice($headings, 17, 5));
        $this->assertCount(count($headings), $row);
        $this->assertSame('qris', $row['jenis_pembayaran']);
        $this->assertEquals(7831, $row['biaya_layanan']);
        $this->assertEquals(1007831, $row['total_bayar']);
        $this->assertEquals('2026-12-03 10:05:00', (string) $row['tanggal_lunas']);
        $this->assertSame((string) $order->uuid, (string) $row['order_id']);
        // Kolom lama tetap di urutannya semula
        $this->assertSame('Nama', $headings[0]);
        $this->assertSame('Created At', $headings[16]);
    }

    public function test_export_pesanan_belum_dibayar_memakai_nilai_aman(): void
    {
        $this->pesanan(['admin_fee' => null]);
        $row = (new PesanProgramExport(now()->subDay()->toDateString(), now()->addDay()->toDateString()))->collection()->first();

        $this->assertSame('-', $row['jenis_pembayaran']);
        $this->assertEquals(0, $row['biaya_layanan']);
        $this->assertEquals(1000000, $row['total_bayar']);
        $this->assertNull($row['tanggal_lunas']);
    }
}
