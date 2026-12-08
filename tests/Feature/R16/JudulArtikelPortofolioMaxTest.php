<?php

use App\Models\Article;
use App\Models\Portofolio;
use App\Models\User;
use Illuminate\Http\UploadedFile;
use Spatie\Permission\Models\Role;

/**
 * R16: judul artikel dan portofolio tanpa batas panjang membuat kolom varchar(255) MySQL
 * menolak data (500). Harus divalidasi max:255 di store dan update.
 */
beforeEach(function () {
    foreach (['super-admin', 'admin', 'guest', 'alumni'] as $nama) {
        Role::findOrCreate($nama);
    }
    $this->adminR16 = User::factory()->create();
    $this->adminR16->assignRole('admin');
});

function r16Artikel(): Article
{
    return Article::create(['title' => 'Artikel Lama', 'content' => '<p>isi</p>', 'image' => '', 'slug' => 'artikel-lama']);
}

function r16Portofolio(): Portofolio
{
    return Portofolio::create(['title' => 'Porto Lama', 'content' => '<p>isi</p>', 'image' => '', 'slug' => 'porto-lama']);
}

test('R16: simpan artikel dengan judul lebih dari 255 karakter ditolak', function () {
    $this->actingAs($this->adminR16)->post(route('admin.article.store'), [
        'title' => str_repeat('a', 256),
        'content' => '<p>isi</p>',
        'image' => UploadedFile::fake()->image('a.jpg'),
    ])->assertSessionHasErrors('title');

    expect(Article::count())->toBe(0);
});

test('R16: ubah artikel dengan judul lebih dari 255 karakter ditolak dan judul lama tetap', function () {
    $artikel = r16Artikel();

    $this->actingAs($this->adminR16)->put(route('admin.article.update', $artikel->id), [
        'title' => str_repeat('a', 256),
        'content' => '<p>isi</p>',
        'created_at' => '2026-12-01',
    ])->assertSessionHasErrors('title');

    expect($artikel->fresh()->title)->toBe('Artikel Lama');
});

test('R16: ubah artikel dengan judul tepat 255 karakter diterima', function () {
    $artikel = r16Artikel();
    $judul = str_repeat('a', 255);

    $this->actingAs($this->adminR16)->put(route('admin.article.update', $artikel->id), [
        'title' => $judul,
        'content' => '<p>isi</p>',
        'created_at' => '2026-12-01',
    ])->assertSessionHasNoErrors();

    expect($artikel->fresh()->title)->toBe($judul);
});

test('R16: simpan portofolio dengan judul lebih dari 255 karakter ditolak', function () {
    $this->actingAs($this->adminR16)->post(route('admin.portofolio.store'), [
        'title' => str_repeat('p', 256),
        'content' => '<p>isi</p>',
        'image' => UploadedFile::fake()->image('p.jpg'),
    ])->assertSessionHasErrors('title');

    expect(Portofolio::count())->toBe(0);
});

test('R16: ubah portofolio dengan judul lebih dari 255 karakter ditolak dan judul lama tetap', function () {
    $porto = r16Portofolio();

    $this->actingAs($this->adminR16)->put(route('admin.portofolio.update', $porto->id), [
        'title' => str_repeat('p', 256),
        'content' => '<p>isi</p>',
    ])->assertSessionHasErrors('title');

    expect($porto->fresh()->title)->toBe('Porto Lama');
});

test('R16: ubah portofolio dengan judul tepat 255 karakter diterima', function () {
    $porto = r16Portofolio();
    $judul = str_repeat('p', 255);

    $this->actingAs($this->adminR16)->put(route('admin.portofolio.update', $porto->id), [
        'title' => $judul,
        'content' => '<p>isi</p>',
    ])->assertSessionHasNoErrors();

    expect($porto->fresh()->title)->toBe($judul);
});

test('R16: judul bukan string (array) ditolak di artikel dan portofolio', function () {
    $artikel = r16Artikel();
    $porto = r16Portofolio();

    $this->actingAs($this->adminR16)->put(route('admin.article.update', $artikel->id), [
        'title' => ['x'], 'content' => '<p>isi</p>', 'created_at' => '2026-12-01',
    ])->assertSessionHasErrors('title');

    $this->actingAs($this->adminR16)->put(route('admin.portofolio.update', $porto->id), [
        'title' => ['x'], 'content' => '<p>isi</p>',
    ])->assertSessionHasErrors('title');
});
