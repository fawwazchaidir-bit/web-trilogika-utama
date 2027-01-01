<?php

use App\Console\Commands\CekJadwal;
use App\Console\Commands\SyncPendingPayments;
use App\Models\PesanProgram;
use App\Models\Program;
use App\Services\Payment\MidtransPaymentService;
use Carbon\Carbon;
use Illuminate\Support\Facades\Log;
use Mockery\MockInterface;

/**
 * payments:sync-pending dibatasi per putaran.
 *
 * Tanpa batas, banyak panggilan Midtrans yang lambat atau gagal menumpuk: satu putaran (tiap 10 menit, sampai 200 pesanan)
 * bisa memakan puluhan menit, dan pesanan yang terus gagal tetap di urutan terdepan tiap putaran.
 *
 * Yang dijamin: (1) anggaran waktu, satu pesanan selalu dicoba; (2) berhenti dan exit code 1 bila Midtrans gagal berturut-turut
 * atau semua pesanan yang dicek gagal; (3) pesanan gagal (error atau exception tak terduga) dipindah ke belakang antrean dan tidak
 * menghalangi yang lain; (4) putaran normal tidak berubah. Anggaran dan pemutus bekerja di ANTARA panggilan; batas waktu satu
 * panggilan curl adalah urusan MidtransPaymentService::fetchStatus. Midtrans selalu dipalsukan; tidak ada jaringan nyata.
 * Waktu dibekukan di Selasa 15 Des 2026 10:00 WIB.
 */
beforeEach(function () {
    Carbon::setTestNow(Carbon::parse('2026-12-15 10:00:00', 'Asia/Jakarta'));
    config(['midtrans.server_key' => 'SB-Mid-server-TEST', 'midtrans.reconcile_lookback_hours' => 72]);
});

afterEach(function () {
    Carbon::setTestNow();
});

/**
 * Pesanan menunggu bayar yang masuk antrean sinkron. $disinkronTerakhir null = belum pernah dicek (didahulukan).
 * updated_at ditanam 10 hari lalu: jam dibekukan, jadi tanpa itu penulisan yang menyentuh updated_at tidak terlihat.
 */
function spbPesanan(?Carbon $disinkronTerakhir = null): PesanProgram
{
    static $urut = 0;
    $urut++;

    $program = Program::firstOrCreate(['title' => 'Program Sync Pending'], ['harga' => 1000000, 'content' => 'x', 'status' => 'active']);

    return PesanProgram::unguarded(fn () => PesanProgram::create([
        'id_program' => $program->id,
        'nama' => 'Peserta SP '.$urut, 'email' => 'sp'.$urut.'@example.test', 'no_hp' => '0813100'.$urut,
        'tempat_lahir' => 'Bandung', 'tgl_lahir' => '1995-03-04', 'jenis_kelamin' => 'Perempuan',
        'alamat_ktp' => 'Jl. KTP 1', 'alamat_domisili' => 'Jl. Domisili 2', 'pendidikan' => 'S1',
        'status' => 'process_full', 'harga' => 1000000, 'admin_fee' => 0,
        'order_id' => 'spb-order-'.$urut,
        'payment_synced_at' => $disinkronTerakhir,
        'updated_at' => now()->subDays(10),
    ]));
}

/**
 * Palsukan MidtransPaymentService::sync(). $hasil: order_id => hasil sync (string) atau Throwable (dilempar).
 * Order tak terdaftar memakai $bawaan (string atau Throwable). Mengembalikan daftar order_id yang dicek, berurutan.
 *
 * @return ArrayObject<int, string>
 */
function spbPalsukanSync(array $hasil = [], string|Throwable $bawaan = MidtransPaymentService::RESULT_PAID, int $tidurMikrodetik = 0): ArrayObject
{
    $dicek = new ArrayObject;

    test()->partialMock(MidtransPaymentService::class, function (MockInterface $mock) use ($hasil, $bawaan, $dicek, $tidurMikrodetik) {
        $mock->shouldReceive('sync')->andReturnUsing(function (PesanProgram $order) use ($hasil, $bawaan, $dicek, $tidurMikrodetik) {
            $dicek[] = $order->order_id;

            if ($tidurMikrodetik > 0) {
                usleep($tidurMikrodetik);
            }

            $jawaban = $hasil[$order->order_id] ?? $bawaan;

            if ($jawaban instanceof Throwable) {
                throw $jawaban;
            }

            return $jawaban;
        });
    });

    return $dicek;
}

/** payment_synced_at pesanan, sebagai string (kolom tidak di-cast). */
function spbDisinkron(PesanProgram $pesanan): ?string
{
    return $pesanan->fresh()->payment_synced_at;
}

// ---------------------------------------------------------------------
// Putaran normal tidak berubah
// ---------------------------------------------------------------------

test('putaran normal mengecek semua pesanan, berhasil, tanpa peringatan', function () {
    Log::spy();
    $a = spbPesanan();
    $b = spbPesanan();
    $c = spbPesanan();
    $dicek = spbPalsukanSync();

    $this->artisan('payments:sync-pending')
        ->expectsOutput('Dicek: 3 pesanan. {"paid":3}')
        ->doesntExpectOutputToContain('DIHENTIKAN')
        ->doesntExpectOutputToContain('SEMUA')
        ->doesntExpectOutputToContain('Anggaran waktu')
        ->assertSuccessful();

    expect($dicek->getArrayCopy())->toBe([$a->order_id, $b->order_id, $c->order_id]);
    Log::shouldNotHaveReceived('warning');
});

test('tanpa pesanan menunggu, putaran selesai dengan 0 pesanan dan berhasil', function () {
    spbPalsukanSync();

    $this->artisan('payments:sync-pending')->expectsOutputToContain('Dicek: 0 pesanan.')->assertSuccessful();
});

test('opsi --limit dan --hours tetap berlaku', function () {
    spbPesanan();
    spbPesanan();
    spbPesanan();
    $dicek = spbPalsukanSync();

    $this->artisan('payments:sync-pending', ['--limit' => 2])->expectsOutputToContain('Dicek: 2 pesanan.')->assertSuccessful();
    expect($dicek)->toHaveCount(2);

    // Pesanan dibuat 100 jam lalu di luar jendela 72 jam.
    PesanProgram::query()->toBase()->update(['created_at' => now()->subHours(100)]);
    $this->artisan('payments:sync-pending')->expectsOutputToContain('Dicek: 0 pesanan.')->assertSuccessful();
    $this->artisan('payments:sync-pending', ['--hours' => 200])->expectsOutputToContain('Dicek: 3 pesanan.')->assertSuccessful();
});

test('urutan antrean: belum pernah dicek dahulu, lalu yang paling lama, seri diputus id', function () {
    $baru = spbPesanan(now()->subMinutes(5));
    $lama = spbPesanan(now()->subHours(3));
    $belumA = spbPesanan();
    $belumB = spbPesanan();
    $dicek = spbPalsukanSync();

    $this->artisan('payments:sync-pending')->assertSuccessful();

    expect($dicek->getArrayCopy())->toBe([$belumA->order_id, $belumB->order_id, $lama->order_id, $baru->order_id]);
});

// ---------------------------------------------------------------------
// Berhenti: gagal berturut-turut, atau semua yang dicek gagal
// ---------------------------------------------------------------------

test('berhenti dan exit code 1 setelah 5 panggilan gagal berturut-turut, sisanya dicoba putaran berikutnya', function () {
    Log::spy();
    foreach (range(1, 8) as $i) {
        spbPesanan();
    }
    $dicek = spbPalsukanSync(bawaan: MidtransPaymentService::RESULT_ERROR);

    $this->artisan('payments:sync-pending')
        ->expectsOutputToContain('Dicek: 5 pesanan.')
        ->expectsOutputToContain('DIHENTIKAN LEBIH AWAL: 5 panggilan gagal berturut-turut. 3 pesanan belum dicek, dilanjutkan putaran berikutnya.')
        ->assertExitCode(1);

    expect($dicek)->toHaveCount(5)
        ->and(SyncPendingPayments::BATAS_GAGAL_BERUNTUN)->toBe(5);
    // Kunci persis: hanya angka, tanpa data peserta.
    Log::shouldHaveReceived('warning')
        ->withArgs(fn (string $pesan, array $konteks = []) => str_contains($pesan, 'dihentikan')
            && $konteks == ['gagal_beruntun' => 5, 'dicek' => 5, 'belum_dicek' => 3])
        ->once();
});

test('lima galat berturut-turut tepat di pesanan terakhir tetap dihentikan dengan exit code 1, tanpa sisa', function () {
    foreach (range(1, 5) as $i) {
        spbPesanan();
    }
    spbPalsukanSync(bawaan: MidtransPaymentService::RESULT_ERROR);

    $this->artisan('payments:sync-pending')
        ->expectsOutputToContain('berturut-turut. 0 pesanan belum dicek')
        ->assertExitCode(1);
});

test('semua pesanan yang dicek gagal walau kurang dari 5: exit code 1 dan peringatan, bukan dicatat berhasil', function (int $jumlah) {
    Log::spy();
    foreach (range(1, $jumlah) as $i) {
        spbPesanan();
    }
    spbPalsukanSync(bawaan: MidtransPaymentService::RESULT_ERROR);

    $this->artisan('payments:sync-pending')
        ->expectsOutputToContain("SEMUA {$jumlah} pesanan yang dicek gagal")
        ->doesntExpectOutputToContain('DIHENTIKAN')
        ->assertExitCode(1);

    Log::shouldHaveReceived('warning')
        ->withArgs(fn (string $pesan, array $konteks = []) => str_contains($pesan, 'semua panggilan Midtrans gagal')
            && $konteks == ['dicek' => $jumlah, 'belum_dicek' => 0])
        ->once();
})->with(['satu pesanan' => 1, 'tiga pesanan' => 3, 'empat pesanan' => 4]);

test('sebagian gagal tetapi ada yang dijawab Midtrans: berhasil, tanpa peringatan', function () {
    Log::spy();
    $a = spbPesanan();
    $b = spbPesanan();
    $c = spbPesanan();
    spbPalsukanSync([
        $a->order_id => MidtransPaymentService::RESULT_ERROR,
        $b->order_id => MidtransPaymentService::RESULT_PENDING,
        $c->order_id => MidtransPaymentService::RESULT_ERROR,
    ]);

    $this->artisan('payments:sync-pending')
        ->doesntExpectOutputToContain('SEMUA')
        ->doesntExpectOutputToContain('DIHENTIKAN')
        ->assertSuccessful();

    Log::shouldNotHaveReceived('warning');
});

test('setiap hasil bukan-error mengulang hitungan gagal beruntun', function (string $bukanError) {
    Log::spy();
    // 4 gagal, 1 jawaban Midtrans, 4 gagal: maksimal 4 beruntun, tidak pernah mencapai 5. Urutan pasti lewat payment_synced_at.
    $pesanan = [];
    foreach (range(0, 8) as $i) {
        $pesanan[] = spbPesanan(now()->subMinutes(100 - $i));
    }
    $hasil = [];
    foreach ($pesanan as $i => $p) {
        $hasil[$p->order_id] = $i === 4 ? $bukanError : MidtransPaymentService::RESULT_ERROR;
    }
    $dicek = spbPalsukanSync($hasil);

    $this->artisan('payments:sync-pending')
        ->expectsOutputToContain('Dicek: 9 pesanan.')
        ->doesntExpectOutputToContain('DIHENTIKAN')
        ->assertSuccessful();

    expect($dicek)->toHaveCount(9);
    Log::shouldNotHaveReceived('warning');
})->with([
    'lunas' => MidtransPaymentService::RESULT_PAID,
    'sudah lunas' => MidtransPaymentService::RESULT_ALREADY_PAID,
    '404 belum ada transaksi' => MidtransPaymentService::RESULT_NOT_FOUND,
    'pending' => MidtransPaymentService::RESULT_PENDING,
    'dibatalkan' => MidtransPaymentService::RESULT_CANCELED,
]);

test('galat nyata dari sync(): fetchStatus melempar, 5 pesanan dicek lalu berhenti, tidak ada pesanan yang berubah', function () {
    $pesanan = array_map(fn () => spbPesanan(), range(1, 7));
    $panggilan = new ArrayObject;
    // Hanya jaringan yang dipalsukan: sync() asli menangkap exception dan menjadikannya RESULT_ERROR.
    $this->partialMock(MidtransPaymentService::class, function (MockInterface $mock) use ($panggilan) {
        $mock->shouldReceive('fetchStatus')->andReturnUsing(function (string $orderId) use ($panggilan) {
            $panggilan[] = $orderId;

            throw new RuntimeException('CURL Error: Operation timed out', 28);
        });
    });

    $this->artisan('payments:sync-pending')->assertExitCode(1);

    expect($panggilan)->toHaveCount(5);
    foreach ($pesanan as $p) {
        $segar = $p->fresh();
        expect($segar->status)->toBe('process_full')
            ->and($segar->midtrans_status)->toBeNull();
    }
});

test('exception tak terduga dari sync() tidak menghentikan putaran dan pesanannya digeser ke belakang', function () {
    $a = spbPesanan(now()->subDays(3));
    $b = spbPesanan(now()->subDays(2));
    $c = spbPesanan(now()->subDays(1));
    $dicek = spbPalsukanSync([$b->order_id => new RuntimeException('galat database di apply()')]);

    $this->artisan('payments:sync-pending')->expectsOutputToContain('Dicek: 3 pesanan.')->assertSuccessful();

    // Ketiganya dicek (b tidak menghentikan putaran); hanya b yang digeser, a dan c tidak disentuh oleh command.
    expect($dicek->getArrayCopy())->toBe([$a->order_id, $b->order_id, $c->order_id])
        ->and(spbDisinkron($b))->toBe(now()->toDateTimeString())
        ->and(spbDisinkron($a))->toBe(now()->subDays(3)->toDateTimeString())
        ->and(spbDisinkron($c))->toBe(now()->subDays(1)->toDateTimeString());
});

test('exception tak terduga berulang dihitung gagal beruntun: berhenti di 5 dengan exit code 1', function () {
    foreach (range(1, 7) as $i) {
        spbPesanan();
    }
    $dicek = spbPalsukanSync(bawaan: new RuntimeException('database mati'));

    $this->artisan('payments:sync-pending')
        ->expectsOutputToContain('DIHENTIKAN LEBIH AWAL: 5 panggilan gagal berturut-turut. 2 pesanan belum dicek')
        ->assertExitCode(1);

    expect($dicek)->toHaveCount(5);
});

// ---------------------------------------------------------------------
// Pesanan yang gagal digeser ke belakang antrean
// ---------------------------------------------------------------------

test('pesanan yang gagal dicek pindah ke belakang antrean, jadi tidak menghalangi pesanan lain di putaran berikutnya', function () {
    // 5 pesanan "beracun" belum pernah dicek (terdepan); 3 pesanan sehat pernah dicek sejam lalu (di belakang mereka).
    $beracun = array_map(fn () => spbPesanan(), range(1, 5));
    $sehat = array_map(fn () => spbPesanan(now()->subHour()), range(1, 3));
    $idBeracun = array_map(fn ($p) => $p->order_id, $beracun);
    $idSehat = array_map(fn ($p) => $p->order_id, $sehat);

    $hasil = [];
    foreach ($idBeracun as $id) {
        $hasil[$id] = MidtransPaymentService::RESULT_ERROR;
    }

    // Putaran 1: lima pesanan beracun gagal berturut-turut dan putaran berhenti sebelum pesanan sehat tersentuh.
    $dicek1 = spbPalsukanSync($hasil);
    $this->artisan('payments:sync-pending')->assertExitCode(1);
    expect($dicek1->getArrayCopy())->toBe($idBeracun);

    foreach ($beracun as $p) {
        $segar = $p->fresh();
        // Digeser: ditandai percobaan terakhir sekarang. updated_at (ditanam 10 hari lalu) tidak disentuh.
        expect($segar->payment_synced_at)->toBe(now()->toDateTimeString())
            ->and($segar->updated_at->toDateTimeString())->toBe(now()->subDays(10)->toDateTimeString())
            ->and($segar->status)->toBe('process_full');
    }
    foreach ($sehat as $p) {
        expect(spbDisinkron($p))->toBe(now()->subHour()->toDateTimeString());
    }

    // Putaran 2: pesanan sehat didahulukan, baru yang beracun.
    $dicek2 = spbPalsukanSync($hasil);
    $this->artisan('payments:sync-pending')->assertExitCode(1);

    expect(array_slice($dicek2->getArrayCopy(), 0, 3))->toBe($idSehat)
        ->and(array_slice($dicek2->getArrayCopy(), 3))->toBe($idBeracun);
});

test('yang digeser hanya pesanan yang gagal; pesanan yang dijawab Midtrans tidak disentuh command', function () {
    $a = spbPesanan();
    $b = spbPesanan();
    $dicek = spbPalsukanSync([$b->order_id => MidtransPaymentService::RESULT_ERROR]);

    $this->artisan('payments:sync-pending')->assertSuccessful();

    // sync() dipalsukan sehingga tidak mengisi payment_synced_at; hanya pesanan yang gagal yang ditandai oleh command.
    expect($dicek)->toHaveCount(2)
        ->and(spbDisinkron($a))->toBeNull()
        ->and(spbDisinkron($b))->toBe(now()->toDateTimeString())
        ->and($a->fresh()->updated_at->toDateTimeString())->toBe(now()->subDays(10)->toDateTimeString());
});

// ---------------------------------------------------------------------
// Anggaran waktu
// ---------------------------------------------------------------------

test('anggaran waktu habis: pesanan baru tidak dimulai, satu pesanan selalu dicoba, exit code tetap 0', function () {
    Log::spy();
    foreach (range(1, 4) as $i) {
        spbPesanan();
    }
    // Tiap panggilan 120 ms, anggaran 50 ms: pesanan pertama selalu dicoba, sesudahnya anggaran sudah habis.
    $dicek = spbPalsukanSync(tidurMikrodetik: 120_000);

    $this->artisan('payments:sync-pending', ['--detik' => '0.05'])
        ->expectsOutputToContain('Dicek: 1 pesanan.')
        ->expectsOutputToContain('Anggaran waktu 0.05 detik habis. 3 pesanan belum dicek, dilanjutkan putaran berikutnya.')
        ->assertSuccessful();

    expect($dicek)->toHaveCount(1);
    Log::shouldHaveReceived('warning')
        ->withArgs(fn (string $pesan, array $konteks = []) => str_contains($pesan, 'anggaran waktu habis')
            && $konteks == ['anggaran_detik' => 0.05, 'dicek' => 1, 'belum_dicek' => 3])
        ->once();
});

test('anggaran habis bersama --limit: belum dicek dihitung dari pesanan yang diambil', function () {
    foreach (range(1, 4) as $i) {
        spbPesanan();
    }
    spbPalsukanSync(tidurMikrodetik: 120_000);

    $this->artisan('payments:sync-pending', ['--limit' => 3, '--detik' => '0.05'])
        ->expectsOutputToContain('Dicek: 1 pesanan.')
        ->expectsOutputToContain('2 pesanan belum dicek')
        ->assertSuccessful();
});

test('sapu manual (--hours) yang terpotong menyuruh menjalankan lagi, bukan menunggu cron', function () {
    foreach (range(1, 3) as $i) {
        spbPesanan();
    }
    spbPalsukanSync(tidurMikrodetik: 120_000);

    $this->artisan('payments:sync-pending', ['--hours' => 168, '--detik' => '0.05'])
        ->expectsOutputToContain('2 pesanan belum dicek, jalankan lagi perintah yang sama untuk melanjutkan.')
        ->assertSuccessful();
});

test('sapu manual (--hours) yang berhenti karena gagal beruntun juga menyuruh menjalankan lagi', function () {
    foreach (range(1, 7) as $i) {
        spbPesanan();
    }
    spbPalsukanSync(bawaan: MidtransPaymentService::RESULT_ERROR);

    $this->artisan('payments:sync-pending', ['--hours' => 168])
        ->expectsOutputToContain('2 pesanan belum dicek, jalankan lagi perintah yang sama untuk melanjutkan.')
        ->assertExitCode(1);
});

test('anggaran sekecil apa pun tetap mencoba satu pesanan, tidak nol', function () {
    spbPesanan();
    spbPesanan();
    // Panggilan 1 ms melewati anggaran 1 nanodetik pada jam mana pun: yang menahan pesanan pertama hanya jaminan "selalu dicoba".
    $dicek = spbPalsukanSync(tidurMikrodetik: 1_000);

    $this->artisan('payments:sync-pending', ['--detik' => '0.000000001'])->expectsOutputToContain('Dicek: 1 pesanan.')->assertSuccessful();

    expect($dicek)->toHaveCount(1);
});

test('anggaran dihitung dalam detik: anggaran longgar maupun bawaan tidak memotong putaran yang cepat', function (array $opsi) {
    Log::spy();
    foreach (range(1, 6) as $i) {
        spbPesanan();
    }
    // 6 x 60 ms = sekitar 360 ms: anggaran yang salah dibaca sebagai milidetik (240 ms atau 5 ms) akan memotongnya, dalam detik tidak.
    $dicek = spbPalsukanSync(tidurMikrodetik: 60_000);

    $this->artisan('payments:sync-pending', $opsi)
        ->expectsOutputToContain('Dicek: 6 pesanan.')
        ->doesntExpectOutputToContain('Anggaran waktu')
        ->assertSuccessful();

    expect($dicek)->toHaveCount(6);
    Log::shouldNotHaveReceived('warning');
})->with([
    'tanpa --detik (bawaan)' => [[]],
    '--detik=5' => [['--detik' => '5']],
]);

test('putaran yang dihentikan anggaran dilanjutkan putaran berikutnya dari pesanan yang belum dicek (sync() dan apply() asli)', function () {
    $pesanan = array_map(fn () => spbPesanan(), range(1, 3));
    $idPesanan = array_map(fn ($p) => $p->order_id, $pesanan);
    $dicek = new ArrayObject;

    // Hanya jaringan yang dipalsukan: sync() dan apply() asli mengisi payment_synced_at, jadi antrean bergeser seperti nyata.
    $this->partialMock(MidtransPaymentService::class, function (MockInterface $mock) use ($dicek) {
        $mock->shouldReceive('fetchStatus')->andReturnUsing(function (string $orderId) use ($dicek) {
            $dicek[] = $orderId;
            usleep(120_000);

            return (object) ['order_id' => $orderId, 'transaction_status' => 'pending', 'status_code' => '201', 'fraud_status' => 'accept'];
        });
    });

    foreach ([1, 2, 3] as $putaran) {
        $this->artisan('payments:sync-pending', ['--detik' => '0.05'])->expectsOutputToContain('Dicek: 1 pesanan.')->assertSuccessful();
    }

    // Tiga putaran, satu pesanan tiap putaran, tiap pesanan tepat sekali dan berurutan (tidak ada yang kelaparan).
    expect($dicek->getArrayCopy())->toBe($idPesanan);
    foreach ($pesanan as $p) {
        expect($p->fresh()->midtrans_status)->toBe('pending');
    }
});

test('anggaran bawaan 240 detik: jauh di bawah jarak jadwal, dan jarak antar "terakhir berhasil" tetap di bawah batas basi app:cek-jadwal', function () {
    // 600 (jarak jadwal) + anggaran + satu panggilan terlama (batas curl 10 detik) harus kurang dari batas basi (15 menit).
    expect(SyncPendingPayments::ANGGARAN_DETIK_BAWAAN)->toBe(240)
        ->and(600 + SyncPendingPayments::ANGGARAN_DETIK_BAWAAN + 10)->toBeLessThan(CekJadwal::BATAS_BASI_MENIT * 60);
});

// ---------------------------------------------------------------------
// Opsi --detik
// ---------------------------------------------------------------------

test('--detik yang bukan angka berhingga lebih dari 0 ditolak tanpa memanggil Midtrans', function (string $nilai) {
    spbPesanan();
    $dicek = spbPalsukanSync();

    $this->artisan('payments:sync-pending', ['--detik' => $nilai])
        ->expectsOutput('Opsi --detik tidak valid: "'.$nilai.'". Harus berupa angka lebih dari 0.')
        ->assertExitCode(1);

    expect($dicek)->toHaveCount(0);
})->with([
    'huruf' => 'abc',
    'nol' => '0',
    'negatif' => '-5',
    'nol desimal' => '0.0',
    'tak hingga lewat notasi ilmiah' => '1e999',
    'kata INF' => 'INF',
    'kata NAN' => 'NAN',
]);

test('--detik yang sah diterima', function (string $nilai) {
    spbPesanan();
    $dicek = spbPalsukanSync();

    $this->artisan('payments:sync-pending', ['--detik' => $nilai])
        ->expectsOutputToContain('Dicek: 1 pesanan.')
        ->doesntExpectOutputToContain('melebihi jarak jadwal')
        ->assertSuccessful();

    expect($dicek)->toHaveCount(1);
})->with(['bulat' => '300', 'desimal' => '0.5', 'kecil sekali' => '0.001', 'persis jarak jadwal' => '600']);

test('--detik di atas jarak jadwal 10 menit diterima dengan peringatan', function () {
    spbPesanan();
    $dicek = spbPalsukanSync();

    $this->artisan('payments:sync-pending', ['--detik' => '900'])
        ->expectsOutputToContain('Anggaran 900 detik melebihi jarak jadwal 10 menit')
        ->expectsOutputToContain('Dicek: 1 pesanan.')
        ->assertSuccessful();

    expect($dicek)->toHaveCount(1);
});
