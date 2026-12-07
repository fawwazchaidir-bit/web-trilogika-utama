<?php

namespace Tests\Feature\Security;

use App\Models\FbAds;
use App\Models\FbMessage;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * POST /meta/sukses: kolom fb_messages.instansi NOT NULL, sedangkan validasi
 * 'institution' nullable. Instansi kosong tidak boleh menghasilkan 500.
 */
class MetaLeadInstansiTest extends TestCase
{
    use RefreshDatabase;

    private function payload(array $extra = []): array
    {
        // fbads_id harus iklan yang ada (R16: exists:fb_ads,id).
        $iklan = FbAds::first() ?? FbAds::create([
            'title' => 'Iklan Uji', 'price' => 1000, 'image' => 'x.jpg', 'pixels' => '123', 'link' => 'iklan-uji',
        ]);

        return array_merge([
            'phone' => '+628123456789',
            'fbads_id' => $iklan->id,
            'name' => 'Lead Uji',
        ], $extra);
    }

    public static function instansiKosong(): array
    {
        return [
            'tidak dikirim' => [[]],
            'null' => [['institution' => null]],
            'string kosong' => [['institution' => '']],
            'spasi saja' => [['institution' => '   ']],
        ];
    }

    /**
     * @dataProvider instansiKosong
     */
    public function test_instansi_kosong_tersimpan_sebagai_string_kosong(array $extra): void
    {
        $this->postJson(route('meta.store'), $this->payload($extra))
            ->assertOk()
            ->assertExactJson(['message' => 'Data berhasil disimpan!', 'success' => true]);

        $lead = FbMessage::firstOrFail();
        $this->assertSame('', $lead->instansi);
        $this->assertSame('Lead Uji', $lead->name);
        $this->assertSame('+628123456789', $lead->no_tlp);
    }

    public function test_instansi_terisi_tetap_tersimpan_apa_adanya(): void
    {
        $this->postJson(route('meta.store'), $this->payload(['institution' => 'PT Uji Coba']))
            ->assertOk()
            ->assertExactJson(['message' => 'Data berhasil disimpan!', 'success' => true]);

        $this->assertSame('PT Uji Coba', FbMessage::firstOrFail()->instansi);
    }

    public function test_instansi_bukan_string_tetap_ditolak(): void
    {
        $this->postJson(route('meta.store'), $this->payload(['institution' => ['a']]))
            ->assertStatus(422)->assertJsonValidationErrors('institution');
        $this->assertSame(0, FbMessage::count());
    }

    public function test_validasi_lain_tetap_berlaku_walau_instansi_kosong(): void
    {
        $this->postJson(route('meta.store'), [])
            ->assertStatus(422)
            ->assertJsonValidationErrors(['phone', 'fbads_id', 'name'])
            ->assertJsonMissingValidationErrors('institution');

        $this->postJson(route('meta.store'), $this->payload(['phone' => 'abc']))
            ->assertStatus(422)->assertJsonValidationErrors('phone');
        $this->assertSame(0, FbMessage::count());
    }
}
