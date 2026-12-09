<?php

namespace App\Console\Commands;

use App\Models\PembayaranPesanan;
use App\Models\PesanProgram;
use App\Models\Program;
use App\Services\Payment\MidtransPaymentService;
use App\Services\Payment\PembayaranService;
use App\Services\Payment\RencanaTagihan;
use App\Services\Payment\RingkasanPembayaran;
use App\Services\Payment\TagihanResolver;
use App\Support\AuditLog;
use App\Support\Rupiah;
use Illuminate\Console\Command;
use Illuminate\Support\Carbon;
use Throwable;

/**
 * Backfill riwayat pembayaran untuk pesanan LAMA (sebelum tabel pembayaran_pesanan ada), dijalankan manual di produksi:
 *   php artisan pembayaran:backfill --dry-run   (tidak menulis apa pun; hasilnya dikirim ke CEO dulu)
 *   php artisan pembayaran:backfill             (sungguhan)
 *
 * Aturan per pesanan ada di TagihanResolver (satu-satunya sumber, dipakai juga PembayaranService saat pesanan lama
 * disentuh sebelum backfill). Yang ditulis hanya total_tagihan, total_dibayar, lunas_at, dan baris pembayaran (sumber
 * migrasi). STATUS dan paid_at TIDAK diubah; pesanan yang statusnya tidak cocok dengan hasil hitung pembayaran hanya
 * dilaporkan.
 *
 * Idempoten: hanya pesanan dengan total_tagihan NULL yang diproses; pesanan yang sudah punya baris tidak dibuatkan baris
 * lagi. Pesanan soft-deleted ikut (withTrashed) dan program yang hilang ditangani. Diproses per potongan (chunkById),
 * satu transaksi per pesanan, tanpa memuat semua baris ke memori.
 */
class BackfillPembayaran extends Command
{
    protected $signature = 'pembayaran:backfill
                            {--dry-run : Hanya hitung dan tampilkan ringkasan; TIDAK menulis apa pun}';

    protected $description = 'Isi total_tagihan dan riwayat pembayaran untuk pesanan lama (gunakan --dry-run dulu)';

    private const UKURAN_POTONGAN = 200;

    public function handle(PembayaranService $service): int
    {
        $dryRun = (bool) $this->option('dry-run');

        $this->info($dryRun
            ? 'DRY-RUN: tidak ada data yang ditulis.'
            : 'Backfill sungguhan: menulis total_tagihan dan baris pembayaran (status dan paid_at tidak diubah).');

        $ringkasan = $this->ringkasanKosong();
        $perluRekonsiliasi = [];
        $dpLaluFull = [];
        $tidakCocok = [];
        $gagal = [];
        $dilewati = 0;

        PesanProgram::withTrashed()
            ->whereNull('total_tagihan')
            ->chunkById(self::UKURAN_POTONGAN, function ($potongan) use ($service, $dryRun, &$ringkasan, &$perluRekonsiliasi, &$dpLaluFull, &$tidakCocok, &$gagal, &$dilewati) {
                // Harga program satu potongan sekaligus (bukan satu query per pesanan); program soft-deleted ikut.
                $program = Program::withTrashed()
                    ->whereIn('id', $potongan->pluck('id_program')->filter()->unique()->all())
                    ->get(['id', 'title', 'harga']);
                $peta = $program->pluck('harga', 'id')->all();
                $judul = $program->pluck('title', 'id')->all();

                foreach ($potongan as $pesanan) {
                    try {
                        $rencana = $dryRun
                            ? $service->rencanaMigrasi($pesanan, $peta)
                            : $service->migrasikanPesananLama($pesanan, $peta);
                    } catch (Throwable $e) {
                        report($e);
                        $gagal[] = $pesanan->getKey();

                        continue;
                    }

                    // null: sudah diproses proses lain di antara pembacaan dan penguncian
                    if ($rencana === null) {
                        $dilewati++;

                        continue;
                    }

                    $this->catat($ringkasan, $rencana);

                    if ($rencana->adaPerluRekonsiliasi()) {
                        $perluRekonsiliasi[] = [$pesanan->getKey(), (string) $pesanan->order_id, (string) $pesanan->nama];
                    }

                    if ($rencana->kategori === TagihanResolver::KATEGORI_DP_LALU_FULL) {
                        $dpLaluFull[] = $this->barisPenilaianHargaNaik($pesanan, $rencana, $peta, $judul);
                    }

                    $cocok = $this->statusTidakCocok($pesanan, $rencana);
                    if ($cocok !== null) {
                        $tidakCocok[] = $cocok;
                    }
                }
            });

        $this->cetakRingkasan($ringkasan);
        $this->cetakPeringatanDpLaluFull($dpLaluFull);
        $this->cetakDaftar(
            'Perlu rekonsiliasi ('.count($perluRekonsiliasi).' pesanan): nominal/tanggal baris migrasi tidak pasti',
            ['ID', 'Order ID', 'Nama'],
            $perluRekonsiliasi,
        );
        $this->cetakDaftar(
            'Status tidak cocok dengan hasil hitung pembayaran ('.count($tidakCocok).' pesanan; status TIDAK diubah)',
            ['ID', 'Order ID', 'Nama', 'Status sekarang', 'Menurut pembayaran', 'Total tagihan', 'Total dibayar'],
            $tidakCocok,
        );

        $sudahDiproses = PesanProgram::withTrashed()->whereNotNull('total_tagihan')->count();
        $this->line('Pesanan yang sudah punya total_tagihan sebelum/di luar proses ini (dilewati): '.$sudahDiproses.($dryRun ? '' : ' (termasuk yang baru diproses)'));

        if ($dilewati > 0) {
            $this->warn($dilewati.' pesanan diproses proses lain selagi command berjalan (dilewati).');
        }

        if ($gagal !== []) {
            $this->error(count($gagal).' pesanan gagal diproses (id: '.implode(', ', array_slice($gagal, 0, 50)).(count($gagal) > 50 ? ', ...' : '').'). Jalankan ulang; yang sudah selesai dilewati otomatis.');
        }

        $jumlahPesanan = array_sum(array_column($ringkasan, 'pesanan'));

        // Run yang tidak memproses satu pesanan pun (mis. run kedua yang no-op) tidak menambah log; kegagalan tetap dicatat.
        if (! $dryRun && ($jumlahPesanan > 0 || $gagal !== [])) {
            // Satu catatan ringkasan menggantikan log per baris (baris migrasi disimpan tanpa log model)
            AuditLog::record(PembayaranService::EVENT_BACKFILL, null, [
                'pemicu' => 'command',
                'jumlah_pesanan' => $jumlahPesanan,
                'jumlah_baris' => array_sum(array_column($ringkasan, 'baris')),
                'perlu_rekonsiliasi' => count($perluRekonsiliasi),
                'status_tidak_cocok' => count($tidakCocok),
                'gagal' => count($gagal),
                'kategori' => $ringkasan,
            ]);
        }

        return $gagal === [] ? self::SUCCESS : self::FAILURE;
    }

    /** @return array<string, array{pesanan: int, tagihan: int, nominal: int, baris: int}> */
    private function ringkasanKosong(): array
    {
        $kosong = [];

        foreach (array_keys(TagihanResolver::LABEL_KATEGORI) as $kategori) {
            $kosong[$kategori] = ['pesanan' => 0, 'tagihan' => 0, 'nominal' => 0, 'baris' => 0];
        }

        return $kosong;
    }

    /** @param array<string, array{pesanan: int, tagihan: int, nominal: int, baris: int}> $ringkasan */
    private function catat(array &$ringkasan, RencanaTagihan $rencana): void
    {
        $ringkasan[$rencana->kategori]['pesanan']++;
        $ringkasan[$rencana->kategori]['tagihan'] += $rencana->totalTagihan;
        $ringkasan[$rencana->kategori]['nominal'] += $rencana->totalNominalBaris();
        $ringkasan[$rencana->kategori]['baris'] += count($rencana->baris);
    }

    /**
     * Satu baris bahan penilaian kategori "Lunas penuh, dulunya DP": harga pesanan, diskon, dan harga program SEKARANG
     * (program soft-deleted ikut), selisihnya = nominal pelunasan fiktif yang akan dibuat bila ternyata memang bukan
     * pelunasan, serta tanggal lunas (paid_at) dan tanggal terakhir diubah (updated_at) sebagai pembanding riwayat harga.
     *
     * @param  array<int|string, mixed>  $peta  id_program => programs.harga
     * @param  array<int|string, mixed>  $judul  id_program => programs.title
     * @return list<mixed>
     */
    private function barisPenilaianHargaNaik(PesanProgram $pesanan, RencanaTagihan $rencana, array $peta, array $judul): array
    {
        $pelunasan = collect($rencana->baris)->firstWhere('jenis', PembayaranPesanan::JENIS_PELUNASAN);

        return [
            $pesanan->getKey(),
            (string) $pesanan->order_id,
            (string) $pesanan->nama,
            (string) ($judul[$pesanan->id_program] ?? '-'),
            Rupiah::format($pesanan->harga),
            Rupiah::format($pesanan->discount_amount),
            Rupiah::format($peta[$pesanan->id_program] ?? 0),
            Rupiah::format($pelunasan['nominal'] ?? 0),
            $pesanan->paid_at ? substr((string) $pesanan->paid_at, 0, 10) : '-',
            $pesanan->updated_at ? Carbon::parse($pesanan->updated_at)->format('Y-m-d') : '-',
        ];
    }

    /**
     * Kategori "Lunas penuh, dulunya DP" bisa PALSU: aturan backfill membaca harga di bawah harga program sekarang sebagai DP
     * yang dilunasi, padahal bisa jadi harga program naik sesudah pesanan lunas. Dicetak di dry-run dan run nyata supaya
     * dinilai manusia (terhadap riwayat kenaikan harga program) SEBELUM backfill dijalankan, lengkap dengan jalan keluarnya.
     *
     * @param  list<list<mixed>>  $baris
     */
    private function cetakPeringatanDpLaluFull(array $baris): void
    {
        if ($baris === []) {
            return;
        }

        $selisih = array_sum(array_map(fn (array $b) => (int) preg_replace('/\D/', '', (string) $b[7]), $baris));

        $this->newLine();
        $this->warn('PERINGATAN: Lunas penuh, dulunya DP ('.count($baris).' pesanan) BISA PALSU.');
        // Satu kalimat per baris (tanpa pemenggalan manual) supaya terminal yang melipatnya dan frasa kunci tetap utuh
        $this->line('  Aturan backfill menganggap pesanan lunas yang harganya di bawah (harga program sekarang - diskon) sebagai DP yang dilunasi, lalu membuat baris pelunasan sebesar selisihnya (kolom "Selisih").');
        $this->line('  Bila yang terjadi sebenarnya harga program NAIK sesudah pesanan itu lunas, pelunasan tersebut tidak pernah ada dan omzet historis bertambah palsu sebesar selisihnya (total pada daftar ini: '.Rupiah::format($selisih).').');
        $this->line('  Nilai tiap baris: bandingkan "Harga pesanan" dengan harga program pada tanggal lunasnya (riwayat kenaikan harga), bukan dengan harga program sekarang.');
        $this->line('  Sesudah backfill sungguhan, di Pembayaran > Perlu Rekonsiliasi (super-admin): pilih "Bukan pelunasan (harga program naik)" untuk pesanan yang hanya terkena kenaikan harga, atau Konfirmasi / Ubah tanggal/nominal untuk DP yang memang dilunasi.');

        $this->table(
            ['ID', 'Order ID', 'Nama', 'Program', 'Harga pesanan', 'Diskon', 'Harga program sekarang', 'Selisih (pelunasan fiktif)', 'Lunas (paid_at)', 'Terakhir diubah'],
            $baris,
        );
    }

    /**
     * Pesanan lunas yang statusnya berbeda dari hasil hitung pembayaran hasil rencana (mis. paid_dp padahal DP sudah
     * sama dengan tagihan, atau lunas tanpa uang yang tercatat). Pesanan belum lunas/batal/gratis tidak diperiksa.
     *
     * @return list<mixed>|null
     */
    private function statusTidakCocok(PesanProgram $pesanan, RencanaTagihan $rencana): ?array
    {
        $status = (string) $pesanan->status;

        if (! in_array($status, MidtransPaymentService::PAID_STATUSES, true)
            || $pesanan->payment_type === MidtransPaymentService::PAYMENT_TYPE_FREE) {
            return null;
        }

        $normal = in_array($status, ['dp', MidtransPaymentService::STATUS_PAID_DP], true)
            ? MidtransPaymentService::STATUS_PAID_DP
            : MidtransPaymentService::STATUS_PAID_FULL;

        $hasil = RingkasanPembayaran::hitung($rencana->baris, $rencana->totalTagihan);
        $turunan = $hasil->statusTurunan();

        if ($turunan === $normal) {
            return null;
        }

        return [
            $pesanan->getKey(), (string) $pesanan->order_id, (string) $pesanan->nama, $status,
            $turunan ?? '(belum ada pembayaran)', Rupiah::format($rencana->totalTagihan), Rupiah::format($hasil->totalDibayar),
        ];
    }

    /** @param array<string, array{pesanan: int, tagihan: int, nominal: int, baris: int}> $ringkasan */
    private function cetakRingkasan(array $ringkasan): void
    {
        $this->newLine();
        $this->line('Ringkasan per kategori:');

        $baris = [];
        foreach (TagihanResolver::LABEL_KATEGORI as $kategori => $label) {
            $r = $ringkasan[$kategori];
            $baris[] = [$label, $r['pesanan'], Rupiah::format($r['tagihan']), Rupiah::format($r['nominal']), $r['baris']];
        }

        $baris[] = [
            'TOTAL',
            array_sum(array_column($ringkasan, 'pesanan')),
            Rupiah::format(array_sum(array_column($ringkasan, 'tagihan'))),
            Rupiah::format(array_sum(array_column($ringkasan, 'nominal'))),
            array_sum(array_column($ringkasan, 'baris')),
        ];

        $this->table(['Kategori', 'Pesanan', 'Total tagihan', 'Total nominal baris', 'Baris dibuat'], $baris);
    }

    /**
     * @param  list<string>  $judulKolom
     * @param  list<list<mixed>>  $baris
     */
    private function cetakDaftar(string $judul, array $judulKolom, array $baris): void
    {
        $this->newLine();
        $this->line($judul);

        if ($baris === []) {
            $this->line('  (kosong)');

            return;
        }

        $this->table($judulKolom, $baris);
    }
}
