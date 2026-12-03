<?php

namespace Tests\Feature\Security;

use App\Models\Article;
use App\Models\Portofolio;
use App\Models\Program;
use App\Models\Surat;
use App\Models\User;
use App\Services\SuratService;
use App\Support\HtmlSanitizer;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

/**
 * TUGAS 2.3 - W1: sanitasi HTML WYSIWYG saat SIMPAN (mews/purifier lewat mutator model).
 */
class HtmlSanitizationTest extends TestCase
{
    use RefreshDatabase;

    /** Payload XSS umum yang harus netral di semua kolom WYSIWYG. */
    public static function payloadBerbahaya(): array
    {
        return [
            'script tag' => ['<p>Halo</p><script>alert(1)</script>', ['<script', 'alert(1)']],
            'onerror pada img' => ['<img src="x" onerror="alert(1)">', ['onerror']],
            'onclick pada p' => ['<p onclick="alert(1)">teks</p>', ['onclick']],
            'onload pada svg' => ['<svg onload="alert(1)"><p>x</p></svg>', ['onload', '<svg']],
            'javascript url' => ['<a href="javascript:alert(1)">klik</a>', ['javascript:']],
            'javascript url bertab' => ["<a href=\"jav\tascript:alert(1)\">klik</a>", ['javascript:', 'jav ascript:', "\t"]],
            'javascript url entity' => ['<a href="&#106;avascript:alert(1)">klik</a>', ['javascript:', 'href="alert']],
            'data html' => ['<a href="data:text/html;base64,PHNjcmlwdD5hbGVydCgxKTwvc2NyaXB0Pg==">x</a>', ['data:text/html']],
            'iframe asing' => ['<iframe src="https://evil.example/phish"></iframe>', ['evil.example', '<iframe']],
            'iframe javascript' => ['<iframe src="javascript:alert(1)"></iframe>', ['javascript:', '<iframe']],
            'style tag' => ['<style>body{display:none}</style><p>x</p>', ['<style']],
            'form' => ['<form action="https://evil.example"><input name="x"></form>', ['<form', '<input']],
            'meta refresh' => ['<meta http-equiv="refresh" content="0;url=https://evil.example"><p>x</p>', ['<meta']],
            'object embed' => ['<object data="x.swf"></object><embed src="x.swf">', ['<object', '<embed']],
            'css expression' => ['<p style="width: expression(alert(1)); background: url(javascript:alert(1))">x</p>', ['expression', 'javascript:', 'url(']],
        ];
    }

    private function modelsDenganKolomWysiwyg(): array
    {
        $user = User::factory()->create();

        return [
            'Program.content' => fn (string $html) => Program::create([
                'title' => 'Program XSS '.uniqid(), 'content' => $html, 'status' => 'active',
            ])->fresh()->content,
            'Article.content' => fn (string $html) => Article::create([
                'title' => 'Artikel XSS '.uniqid(), 'content' => $html, 'image' => 'x.jpg',
            ])->fresh()->content,
            'Portofolio.content' => fn (string $html) => Portofolio::create([
                'title' => 'Porto XSS '.uniqid(), 'content' => $html, 'image' => 'x.jpg',
            ])->fresh()->content,
            'Surat.isi_surat' => fn (string $html) => $this->buatSurat($user, $html)->fresh()->isi_surat,
        ];
    }

    private function buatSurat(User $user, string $isi): Surat
    {
        return Surat::create([
            'tipe' => 'external',
            'perihal' => 'Uji',
            'tanggal_surat' => now()->toDateString(),
            'tujuan_nama' => 'Bapak Uji',
            'salam_pembuka' => 'Salam,',
            'isi_surat' => $isi,
            'penandatangan_nama' => 'Direktur',
            'penandatangan_jabatan' => 'Direktur',
            'created_by' => $user->id,
        ]);
    }

    /**
     * @dataProvider payloadBerbahaya
     */
    public function test_payload_xss_dibuang_di_semua_kolom_wysiwyg_saat_create(string $payload, array $terlarang): void
    {
        foreach ($this->modelsDenganKolomWysiwyg() as $nama => $simpan) {
            $tersimpan = strtolower($simpan($payload));

            foreach ($terlarang as $kata) {
                $this->assertStringNotContainsString(strtolower($kata), $tersimpan, "{$nama} masih memuat '{$kata}': {$tersimpan}");
            }
        }
    }

    public function test_sanitasi_berlaku_juga_untuk_update_dan_fill(): void
    {
        $program = Program::create(['title' => 'Program Aman', 'content' => '<p>aman</p>', 'status' => 'active']);

        $program->update(['content' => '<p>baru</p><script>alert(1)</script>']);
        $this->assertSame('<p>baru</p>', $program->fresh()->content);

        $program->fill(['content' => '<img src="x" onerror="alert(1)">'])->save();
        $this->assertStringNotContainsString('onerror', $program->fresh()->content);

        $program->content = '<a href="javascript:alert(1)">x</a>';
        $program->save();
        $this->assertStringNotContainsString('javascript:', $program->fresh()->content);

        $article = Article::create(['title' => 'Artikel', 'content' => '<p>a</p>', 'image' => 'x.jpg']);
        $article->update(['content' => '<p>b</p><script>alert(2)</script>']);
        $this->assertSame('<p>b</p>', $article->fresh()->content);

        $porto = Portofolio::create(['title' => 'Porto', 'content' => '<p>a</p>', 'image' => 'x.jpg']);
        $porto->update(['content' => '<p>b</p><script>alert(3)</script>']);
        $this->assertSame('<p>b</p>', $porto->fresh()->content);

        $surat = $this->buatSurat(User::factory()->create(), '<p>a</p>');
        $surat->update(['isi_surat' => '<p onclick="alert(4)">b</p><script>alert(4)</script>']);
        $this->assertSame('<p>b</p>', $surat->fresh()->isi_surat);
    }

    public function test_konten_wajar_tetap_utuh(): void
    {
        $html = '<h2 style="text-align:center;color:rgb(230,0,0);">Judul Program</h2>'
            .'<p style="text-align:justify;">Paragraf dengan <strong>tebal</strong>, <em>miring</em>, <u>garis bawah</u> dan <s>coret</s>.</p>'
            .'<ul><li>Poin satu</li><li>Poin dua</li></ul>'
            .'<ol><li>Langkah satu</li><li>Langkah dua</li></ol>'
            .'<blockquote>Kutipan</blockquote>'
            .'<table class="table table-bordered" border="1"><thead><tr><th>Hari</th><th>Materi</th></tr></thead>'
            .'<tbody><tr><td colspan="1" style="width:50%;">1</td><td>Pengantar</td></tr></tbody></table>'
            .'<p><img src="/image/program/foto.jpg" alt="foto" width="300" height="200"></p>'
            .'<p><a href="https://trilogika.co.id/kontak" target="_blank" rel="noreferrer noopener">Hubungi kami</a></p>'
            .'<iframe frameborder="0" src="//www.youtube.com/embed/abc123" width="640" height="360" class="note-video-clip"></iframe>'
            .'<iframe src="https://player.vimeo.com/video/12345" width="640" height="360"></iframe>';

        foreach ($this->modelsDenganKolomWysiwyg() as $nama => $simpan) {
            if ($nama === 'Surat.isi_surat') {
                continue; // profil surat sengaja lebih sempit, diuji terpisah
            }

            $this->assertSame($html, $simpan($html), "Konten wajar berubah di {$nama}");
        }
    }

    public function test_konten_quill_tetap_utuh(): void
    {
        // Pola keluaran Quill 1.3.x (kelas ql-*, warna inline, iframe video).
        $html = '<h1 class="ql-align-center">Judul</h1>'
            .'<p><span style="color:rgb(230,0,0);">merah</span> <span style="background-color:rgb(255,255,0);">kuning</span></p>'
            .'<ol><li>satu</li></ol>'
            .'<iframe class="ql-video" frameborder="0" allowfullscreen src="https://www.youtube.com/embed/abc"></iframe>';

        $this->assertSame($html, Article::create(['title' => 'Q', 'content' => $html, 'image' => 'x.jpg'])->fresh()->content);
    }

    public function test_link_target_blank_mendapat_rel_noopener(): void
    {
        $hasil = HtmlSanitizer::clean('<a href="https://contoh.id" target="_blank">x</a>');

        $this->assertStringContainsString('target="_blank"', $hasil);
        $this->assertStringContainsString('noopener', $hasil);
    }

    public function test_iframe_hanya_youtube_dan_vimeo(): void
    {
        $this->assertStringContainsString('youtube.com/embed/abc', HtmlSanitizer::clean('<iframe src="https://www.youtube.com/embed/abc"></iframe>'));
        $this->assertStringContainsString('player.vimeo.com/video/1', HtmlSanitizer::clean('<iframe src="https://player.vimeo.com/video/1"></iframe>'));
        $this->assertSame('', HtmlSanitizer::clean('<iframe src="https://youtube.com.evil.example/embed/abc"></iframe>'));
        $this->assertSame('', HtmlSanitizer::clean('<iframe src="https://evil.example/https://www.youtube.com/embed/abc"></iframe>'));
        $this->assertSame('', HtmlSanitizer::clean('<iframe src="https://evil.example/x"></iframe>'));
    }

    public function test_gambar_data_uri_valid_tetap_hanya_gambar(): void
    {
        // PNG 1x1 valid
        $png = 'iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mP8z8BQDwAEhQGAhKmMIQAAAABJRU5ErkJggg==';

        $this->assertStringContainsString('data:image/png;base64,', HtmlSanitizer::clean('<img src="data:image/png;base64,'.$png.'">'));
        $this->assertStringNotContainsString('data:text/html', HtmlSanitizer::clean('<img src="data:text/html;base64,PHNjcmlwdD4=">'));
    }

    public function test_hasil_sanitasi_stabil_dijalankan_dua_kali(): void
    {
        $html = '<h2 style="text-align:center;">x</h2><p>a&nbsp;b &amp; c<br>d</p><table border="1"><tr><td>1</td></tr></table>'
            .'<a href="https://x.id" target="_blank">l</a><iframe src="https://www.youtube.com/embed/a"></iframe>';

        $sekali = HtmlSanitizer::clean($html);

        $this->assertSame($sekali, HtmlSanitizer::clean($sekali));
        $this->assertSame(
            HtmlSanitizer::clean($html, HtmlSanitizer::PROFILE_SURAT),
            HtmlSanitizer::clean(HtmlSanitizer::clean($html, HtmlSanitizer::PROFILE_SURAT), HtmlSanitizer::PROFILE_SURAT)
        );
    }

    public function test_null_dan_kosong_tidak_merusak_model_dan_slug_tetap_dibuat(): void
    {
        $this->assertNull(HtmlSanitizer::clean(null));
        $this->assertSame('', HtmlSanitizer::clean(''));

        $program = Program::create(['title' => 'Judul Untuk Slug', 'content' => '<p>isi</p>', 'status' => 'active']);
        $this->assertSame('judul-untuk-slug', $program->fresh()->slug);

        $article = Article::create(['title' => 'Artikel Untuk Slug', 'content' => '<p>isi</p>', 'image' => 'x.jpg']);
        $this->assertSame('artikel-untuk-slug', $article->fresh()->slug);

        $program->update(['content_images' => ['a.jpg', 'b.jpg'], 'kurikulum' => [['judul' => 'Bab 1']]]);
        $this->assertSame(['a.jpg', 'b.jpg'], $program->fresh()->content_images);
        $this->assertSame([['judul' => 'Bab 1']], $program->fresh()->kurikulum);
    }

    public function test_cache_purifier_memakai_folder_storage_yang_bisa_ditulis(): void
    {
        $path = config('purifier.cachePath');

        $this->assertSame(storage_path('app/purifier'), $path);

        HtmlSanitizer::clean('<p>pemanasan cache</p>');

        $this->assertDirectoryExists($path);
        $this->assertTrue(is_writable($path));
    }

    public function test_style_inline_surat_tetap_lolos_dan_pdf_tidak_rusak(): void
    {
        $user = User::factory()->create();
        $isi = '<p style="text-align: justify; text-indent: 30px; line-height: 1.5;">Dengan hormat,&nbsp;kami mengundang <strong>Bapak/Ibu</strong> '
            .'<em>miring</em> <u>garis</u>.</p>'
            .'<p style="margin-left: 40px;">Butir:</p>'
            .'<ol><li>Satu</li><li>Dua</li></ol><ul><li>Poin</li></ul>'
            .'<p style="font-family: Cambria; font-size: 12pt;">Teks dari Word</p>'
            .'<script>alert(1)</script>';

        $surat = $this->buatSurat($user, $isi)->fresh();

        // Style yang dipakai surat tetap ada, script hilang
        $this->assertStringContainsString('text-align:justify', $surat->isi_surat);
        $this->assertStringContainsString('margin-left:40px', $surat->isi_surat);
        $this->assertStringContainsString('<ol><li>Satu</li><li>Dua</li></ol>', $surat->isi_surat);
        $this->assertStringContainsString('<strong>Bapak/Ibu</strong>', $surat->isi_surat);
        $this->assertStringNotContainsString('<script', $surat->isi_surat);

        // PDF (layout pdf_v2 + Html2Pdf) tetap bisa dibuat
        $response = app(SuratService::class)->generatePDF($surat->id);

        $this->assertSame(200, $response->getStatusCode());
        $this->assertStringStartsWith('%PDF', $response->getContent());
    }

    public function test_simpan_surat_lewat_controller_membersihkan_atribut_berbahaya(): void
    {
        Role::findOrCreate('admin');
        $admin = User::factory()->create();
        $admin->assignRole('admin');

        $response = $this->actingAs($admin)->post(route('admin.surat.store'), [
            'tipe' => 'external',
            'perihal' => 'Uji XSS',
            'tanggal_surat' => now()->toDateString(),
            'tujuan_nama' => 'Bapak Uji',
            'salam_pembuka' => 'Salam,',
            // strip_tags di controller meloloskan atribut; purifier di model yang membuangnya
            'isi_surat' => '<p onclick="alert(1)" style="text-align: justify;">Isi <b onmouseover="alert(2)">surat</b></p>',
            'penandatangan_nama' => 'Direktur',
            'penandatangan_jabatan' => 'Direktur',
        ]);

        $response->assertSessionHasNoErrors();

        $surat = Surat::where('perihal', 'Uji XSS')->firstOrFail();
        $this->assertStringNotContainsString('onclick', $surat->isi_surat);
        $this->assertStringNotContainsString('onmouseover', $surat->isi_surat);
        $this->assertStringContainsString('text-align:justify', $surat->isi_surat);
    }
}
