<?php

use App\Models\ESertif;
use App\Models\Peserta;
use App\Models\Program;
use App\Models\Schema;
use App\Models\SertifikatKompetensi;
use App\Models\User;
use App\Services\SertifikatService;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Spatie\Permission\Models\Role;

/**
 * Catch di ESertifController dan SertifikatKompetensiController dulu menampilkan $e->getMessage()
 * (bisa berisi SQL, nama tabel, atau path server) ke admin. Sekarang pesan ke pengguna umum, detailnya
 * hanya masuk log server. Status HTTP dan bentuk respons (JSON/redirect) tidak berubah.
 */
const PE_RAHASIA = 'SQLSTATE[23000] RAHASIA_INTERNAL tabel_rahasia /var/www/secret.php';

function peBuatSertifikat(string $model): object
{
    $program = Program::unguarded(fn () => Program::firstOrCreate(['link' => 'program-pe'], [
        'title' => 'Program PE', 'harga' => 1000000, 'content' => 'isi', 'status' => 'active',
    ]));
    $schema = Schema::unguarded(fn () => Schema::firstOrCreate(['nomor' => 'SKM-PE'], ['jenis' => 'KKNI', 'judul' => 'Skema PE']));
    $peserta = Peserta::unguarded(fn () => Peserta::firstOrCreate(['email' => 'pe@example.test'], ['nama' => 'Peserta PE', 'alamat' => 'Jl. Uji 5']));

    return $model::unguarded(fn () => $model::create([
        'peserta_id' => $peserta->id, 'program_id' => $program->id, 'schema_id' => $schema->id,
        'status' => 'draft', 'predikat' => 'KOMPETEN', 'predikat_en' => 'COMPETENT',
    ]));
}

function peDataForm(object $sertifikat): array
{
    return [
        'peserta_id' => $sertifikat->peserta_id, 'program_id' => $sertifikat->program_id, 'schema_id' => $sertifikat->schema_id,
        'predikat' => 'BARU', 'predikat_en' => 'NEW',
    ];
}

beforeEach(function () {
    foreach (['super-admin', 'admin', 'alumni', 'guest'] as $role) {
        Role::findOrCreate($role);
    }
    $this->superAdmin = User::factory()->create();
    $this->superAdmin->assignRole('super-admin');
    $this->adminBiasa = User::factory()->create();
    $this->adminBiasa->assignRole('admin');

    // Listener model bersifat global selama proses test; saklar ini mematikannya setelah tiap test.
    $this->saklar = new stdClass;
    $this->saklar->aktif = false;
});

afterEach(function () {
    $this->saklar->aktif = false;
});

dataset('pengendali sertifikat', [
    'e-sertifikat' => [[
        'model' => ESertif::class,
        'rute' => 'admin.esertif.',
        'metodeBuat' => 'createSertifikat',
        'metodePublish' => 'publishSertifikat',
    ]],
    'sertifikat kompetensi' => [[
        'model' => SertifikatKompetensi::class,
        'rute' => 'admin.sertifikat-kompetensi.',
        'metodeBuat' => 'createSertifikatKompetensi',
        'metodePublish' => 'publishSertifikatKompetensi',
    ]],
]);

test('store gagal (redirect) menampilkan pesan umum, mencatat log, dan tidak membocorkan exception', function (array $cfg) {
    Log::spy();
    $sertifikat = peBuatSertifikat($cfg['model']);
    $this->mock(SertifikatService::class, fn ($m) => $m->shouldReceive($cfg['metodeBuat'])->andThrow(new RuntimeException(PE_RAHASIA)));

    $response = $this->actingAs($this->adminBiasa)->post(route($cfg['rute'].'store'), peDataForm($sertifikat));

    $response->assertRedirect();
    $response->assertSessionHas('error', 'Gagal membuat sertifikat. Silakan coba lagi.');
    expect(session('error'))->not->toContain('RAHASIA');
    Log::shouldHaveReceived('error')->once()->withArgs(fn ($pesan, $konteks = []) => ($konteks['exception'] ?? null) instanceof RuntimeException && str_contains($konteks['exception']->getMessage(), 'RAHASIA_INTERNAL'));
})->with('pengendali sertifikat');

test('store gagal (JSON) tetap 500 dengan pesan umum tanpa teks exception', function (array $cfg) {
    Log::spy();
    $sertifikat = peBuatSertifikat($cfg['model']);
    $this->mock(SertifikatService::class, fn ($m) => $m->shouldReceive($cfg['metodeBuat'])->andThrow(new RuntimeException(PE_RAHASIA)));

    $response = $this->actingAs($this->adminBiasa)->postJson(route($cfg['rute'].'store'), peDataForm($sertifikat));

    $response->assertStatus(500)->assertJson(['success' => false, 'message' => 'Gagal mengajukan sertifikat. Silakan coba lagi.']);
    expect($response->getContent())->not->toContain('RAHASIA');
    Log::shouldHaveReceived('error')->once();
})->with('pengendali sertifikat');

test('update gagal menampilkan pesan umum, mencatat log dengan id, dan tidak membocorkan exception', function (array $cfg) {
    Log::spy();
    $sertifikat = peBuatSertifikat($cfg['model']);
    $saklar = $this->saklar;
    $cfg['model']::updating(function () use ($saklar) {
        if ($saklar->aktif) {
            throw new RuntimeException(PE_RAHASIA);
        }
    });
    $saklar->aktif = true;

    $response = $this->actingAs($this->adminBiasa)->put(route($cfg['rute'].'update', $sertifikat->id), peDataForm($sertifikat));

    $response->assertRedirect();
    $response->assertSessionHas('error', 'Gagal mengupdate sertifikat. Silakan coba lagi.');
    expect(session('error'))->not->toContain('RAHASIA');
    Log::shouldHaveReceived('error')->once()->withArgs(fn ($pesan, $konteks = []) => (int) ($konteks['id'] ?? 0) === $sertifikat->id);
})->with('pengendali sertifikat');

test('publish gagal menampilkan pesan umum, mencatat log dengan id, dan tidak membocorkan exception', function (array $cfg) {
    Log::spy();
    $sertifikat = peBuatSertifikat($cfg['model']);
    $this->mock(SertifikatService::class, fn ($m) => $m->shouldReceive($cfg['metodePublish'])->andThrow(new RuntimeException(PE_RAHASIA)));

    $response = $this->actingAs($this->superAdmin)->post(route($cfg['rute'].'publish', $sertifikat->id));

    $response->assertRedirect();
    $response->assertSessionHas('error', 'Gagal mempublish sertifikat. Silakan coba lagi.');
    expect(session('error'))->not->toContain('RAHASIA');
    Log::shouldHaveReceived('error')->once()->withArgs(fn ($pesan, $konteks = []) => (int) ($konteks['id'] ?? 0) === $sertifikat->id);
})->with('pengendali sertifikat');

test('destroy gagal menampilkan pesan umum dan mencatat Log::error dengan id', function (array $cfg) {
    Log::spy();
    $sertifikat = peBuatSertifikat($cfg['model']);
    $saklar = $this->saklar;
    $cfg['model']::deleting(function () use ($saklar) {
        if ($saklar->aktif) {
            throw new RuntimeException(PE_RAHASIA);
        }
    });
    $saklar->aktif = true;

    $response = $this->actingAs($this->adminBiasa)->delete(route($cfg['rute'].'destroy', $sertifikat->id));

    $response->assertRedirect();
    $response->assertSessionHas('error', 'Gagal menghapus sertifikat. Silakan coba lagi.');
    expect(session('error'))->not->toContain('RAHASIA');
    Log::shouldHaveReceived('error')->once()->withArgs(fn ($pesan, $konteks = []) => (int) ($konteks['id'] ?? 0) === $sertifikat->id);
})->with('pengendali sertifikat');

test('guard abort 403 tetap lolos di luar try dan tidak tertelan catch', function (array $cfg) {
    Log::spy();
    $sertifikat = peBuatSertifikat($cfg['model']);
    $sertifikat->forceFill(['status' => 'published', 'uuid' => (string) Str::uuid(), 'no_sertifikat' => 'PE/001', 'tanggal_terbit' => '2026-01-01'])->save();

    $this->actingAs($this->adminBiasa)->put(route($cfg['rute'].'update', $sertifikat->id), peDataForm($sertifikat))->assertForbidden();
    $this->actingAs($this->adminBiasa)->delete(route($cfg['rute'].'destroy', $sertifikat->id))->assertForbidden();
    Log::shouldNotHaveReceived('error');
})->with('pengendali sertifikat');
