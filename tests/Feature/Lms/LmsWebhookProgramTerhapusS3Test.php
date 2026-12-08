<?php

use App\Models\Program;
use Illuminate\Support\Facades\Log;

/**
 * S3: webhook LMS tidak boleh menghidupkan lagi (membuat ulang) program yang sudah dihapus admin.
 * Event untuk kursus yang programnya ter-soft-delete diabaikan dan hanya dicatat sebagai log info.
 */
beforeEach(function () {
    config(['services.lms.webhook_secret' => 'lms-secret-s3-uji']);
});

function s3Webhook(string $event, array $course)
{
    $body = json_encode(['event' => $event, 'course' => $course]);
    $timestamp = (string) time();

    return test()->call('POST', '/api/webhooks/lms/course-update', [], [], [], [
        'CONTENT_TYPE' => 'application/json',
        'HTTP_ACCEPT' => 'application/json',
        'HTTP_X_LMS_TIMESTAMP' => $timestamp,
        'HTTP_X_LMS_SIGNATURE' => hash_hmac('sha256', $timestamp.'.'.$body, 'lms-secret-s3-uji'),
    ], $body);
}

function s3ProgramLms(array $atribut = []): Program
{
    return Program::unguarded(fn () => Program::create(array_merge([
        'title' => 'Kursus Dihapus',
        'content' => 'isi',
        'status' => 'active',
        'harga' => 250000,
        'link' => 'kursus-dihapus',
        'slug' => 'kursus-dihapus',
        'tipe_pelaksanaan' => 'online',
        'lms_course_id' => 800,
    ], $atribut)));
}

test('S3: course.updated untuk program yang dihapus admin diabaikan dan tidak membuat program baru', function () {
    $program = s3ProgramLms();
    $program->delete();

    $res = s3Webhook('course.updated', ['id' => 800, 'title' => 'Kursus Dihapus (diedit di LMS)', 'status' => 'published', 'price' => 900000]);

    $res->assertOk()->assertJson(['program_id' => $program->id]);
    expect(Program::withTrashed()->count())->toBe(1)
        ->and(Program::count())->toBe(0);

    $tersimpan = Program::withTrashed()->find($program->id);
    expect($tersimpan->trashed())->toBeTrue()
        ->and((float) $tersimpan->harga)->toBe(250000.0)
        ->and($tersimpan->status)->toBe('active');
});

test('S3: course.created untuk kursus yang programnya sudah dihapus tidak membuat program baru', function () {
    $program = s3ProgramLms();
    $program->delete();

    $res = s3Webhook('course.created', ['id' => 800, 'title' => 'Kursus Dihapus', 'status' => 'published', 'price' => 500000]);

    $res->assertOk();
    expect(Program::withTrashed()->count())->toBe(1)
        ->and(Program::count())->toBe(0)
        ->and(Program::withTrashed()->find($program->id)->trashed())->toBeTrue();
});

test('S3: course.updated tanpa title untuk program yang dihapus tetap diabaikan, bukan 422', function () {
    s3ProgramLms()->delete();

    s3Webhook('course.updated', ['id' => 800, 'status' => 'published'])->assertOk();

    expect(Program::withTrashed()->count())->toBe(1)->and(Program::count())->toBe(0);
});

test('S3: event yang diabaikan karena program dihapus dicatat sebagai log info', function () {
    $program = s3ProgramLms();
    $program->delete();
    Log::spy();

    s3Webhook('course.updated', ['id' => 800, 'title' => 'Kursus Dihapus', 'status' => 'published']);

    Log::shouldHaveReceived('info')
        ->withArgs(fn ($pesan, $konteks = []) => str_contains($pesan, 'diabaikan') && ($konteks['program_id'] ?? null) === $program->id)
        ->once();
});

test('S3: bila ada program terhapus dan program aktif untuk kursus yang sama, update masuk ke yang aktif', function () {
    $lama = s3ProgramLms();
    $lama->delete();
    $aktif = s3ProgramLms(['link' => 'kursus-dihapus-2', 'slug' => 'kursus-dihapus-2', 'harga' => 100000]);

    s3Webhook('course.updated', ['id' => 800, 'title' => 'Kursus Dihapus', 'status' => 'published', 'price' => 175000])->assertOk();

    expect((float) $aktif->fresh()->harga)->toBe(175000.0)
        ->and((float) Program::withTrashed()->find($lama->id)->harga)->toBe(250000.0)
        ->and(Program::withTrashed()->count())->toBe(2);
});

test('S3: program yang tidak dihapus tetap diperbarui dan kursus baru tetap dibuat', function () {
    $program = s3ProgramLms();

    s3Webhook('course.updated', ['id' => 800, 'title' => 'Judul Lain', 'status' => 'unpublished', 'price' => 300000])->assertOk();
    $program->refresh();
    expect($program->status)->toBe('inactive')->and((float) $program->harga)->toBe(300000.0)->and($program->title)->toBe('Kursus Dihapus');

    s3Webhook('course.created', ['id' => 801, 'title' => 'Kursus Baru LMS', 'status' => 'published', 'price' => 150000])->assertCreated();
    expect(Program::where('lms_course_id', 801)->count())->toBe(1);
});
