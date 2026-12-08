<?php

use App\Models\FbAds;
use App\Models\FbMessage;

/**
 * R16 (MetaLeadController::store): name tanpa batas panjang memicu 500 di kolom varchar(255) MySQL,
 * dan fbads_id yang tidak ada menyimpan lead yatim.
 */
function r16IklanMeta(): FbAds
{
    return FbAds::create(['title' => 'Iklan Meta', 'price' => 1000, 'image' => 'x.jpg', 'pixels' => '123', 'link' => 'iklan-meta-r16']);
}

function r16PayloadLead(array $extra = []): array
{
    return array_merge([
        'phone' => '+628123456789',
        'fbads_id' => r16IklanMeta()->id,
        'name' => 'Lead Uji',
        'institution' => 'PT Uji',
    ], $extra);
}

test('R16: lead dengan fbads_id yang tidak ada ditolak 422 dan tidak tersimpan', function () {
    $this->postJson(route('meta.store'), r16PayloadLead(['fbads_id' => 987654]))
        ->assertStatus(422)
        ->assertJsonValidationErrors('fbads_id');

    expect(FbMessage::count())->toBe(0);
});

test('R16: lead dengan nama lebih dari 255 karakter ditolak 422 dan tidak tersimpan', function () {
    $this->postJson(route('meta.store'), r16PayloadLead(['name' => str_repeat('a', 256)]))
        ->assertStatus(422)
        ->assertJsonValidationErrors('name');

    expect(FbMessage::count())->toBe(0);
});

test('R16: lead dengan nama tepat 255 karakter dan iklan yang ada tetap tersimpan', function () {
    $nama = str_repeat('b', 255);

    $this->postJson(route('meta.store'), r16PayloadLead(['name' => $nama]))
        ->assertOk()
        ->assertJson(['success' => true]);

    expect(FbMessage::firstOrFail()->name)->toBe($nama);
});
