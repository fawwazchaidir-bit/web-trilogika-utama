<?php

namespace App\Console\Commands;

use App\Services\Fms\FmsPencocokOutbox;
use App\Services\Fms\FmsRingkasan;
use Illuminate\Console\Command;
use Illuminate\Support\Carbon;
use Throwable;

/**
 * Pencocokan celah buku pembayaran Midtrans terhadap outbox FMS (lihat FmsPencocokOutbox). Baris susulan TIDAK memicu
 * email otomatis. --dry-run hanya mendaftar kandidat; --sejak mempersempit jendela (tidak pernah lebih awal dari go-live).
 * Dijadwalkan per jam. Exit code 1 (tanpa "terakhir berhasil") bila putaran dihentikan karena Midtrans tidak menjawab berturut-turut
 * (FmsPencocokOutbox::BATAS_TERTUNDA_BERUNTUN) atau bila tidak satu pun pembayaran yang perlu ditanyakan ke Midtrans dijawab.
 */
class FmsCocokkanOutbox extends Command
{
    protected $signature = 'fms:cocokkan-outbox
                            {--sejak= : Hanya pembayaran dibayar sejak tanggal ini (YYYY-MM-DD, WIB); tidak pernah lebih awal dari go-live}
                            {--dry-run : Daftarkan kandidat tanpa menulis apa pun}
                            {--limit=200 : Maksimal baris buku yang diperiksa per putaran}';

    protected $description = 'Buat baris outbox FMS untuk pembayaran Midtrans yang terlewat (tanpa email otomatis)';

    public function handle(FmsPencocokOutbox $pencocok): int
    {
        $sejak = null;

        if ($this->option('sejak') !== null && $this->option('sejak') !== '') {
            $sejak = $this->parseTanggal((string) $this->option('sejak'));

            if ($sejak === null) {
                $this->error('Opsi --sejak harus berupa tanggal YYYY-MM-DD yang sah.');

                return self::FAILURE;
            }
        }

        $dryRun = (bool) $this->option('dry-run');
        $hasil = $pencocok->jalankan($sejak, $dryRun, max(1, (int) $this->option('limit')));

        foreach ($hasil['kandidat'] as $kandidat) {
            $this->line(sprintf('  [dry-run] %s %s Rp%d dibayar %s', $kandidat['uuid'], $kandidat['jenis'], $kandidat['nominal'], $kandidat['dibayar_at']));
        }

        $this->info($hasil['ringkasan']->teks('FMS cocokkan-outbox'.($dryRun ? ' (dry-run)' : '')));

        if ($hasil['ringkasan']->berhenti === FmsRingkasan::BERHENTI_GALAT) {
            // Pencocokan tidak selesai karena Midtrans tidak menjawab; exit non-nol agar terlihat di log jadwal. Yang tertunda tidak
            // dibuat dan dicoba lagi pada putaran berikutnya.
            $this->warn('Pencocokan dihentikan: Midtrans tidak menjawab berturut-turut. Pembayaran yang tertunda dicoba lagi pada putaran berikutnya.');

            return self::FAILURE;
        }

        if ($hasil['semuaTertunda']) {
            // Kurang dari batas berturut-turut, tetapi TIDAK satu pun pembayaran yang perlu ditanyakan dijawab Midtrans: gangguan,
            // bukan kebetulan. Exit non-nol (tanpa "terakhir berhasil"), sama seperti payments:sync-pending bila semua yang dicek gagal.
            $this->warn('Midtrans tidak menjawab untuk semua pembayaran yang perlu ditanyakan. Dicoba lagi pada putaran berikutnya.');

            return self::FAILURE;
        }

        return self::SUCCESS;
    }

    private function parseTanggal(string $nilai): ?Carbon
    {
        try {
            $tanggal = Carbon::createFromFormat('!Y-m-d', trim($nilai), 'Asia/Jakarta');
        } catch (Throwable) {
            return null;
        }

        return $tanggal instanceof Carbon && $tanggal->format('Y-m-d') === trim($nilai) ? $tanggal : null;
    }
}
