<?php

use App\Models\District;
use App\Models\Province;
use App\Models\Regency;
use App\Models\User;
use App\Models\Village;
use AzisHapidin\IndoRegion\RawDataGetter;
use Database\Seeders\IndoRegionProvinceSeeder;
use Illuminate\Support\Facades\DB;

/*
 * Model wilayah, seeder IndoRegion*, dan IndoRegionController bergantung pada
 * paket azishapidin/indoregion. Test ini gagal bila paket hilang dari
 * composer.json/composer.lock (mis. di server baru yang menjalankan composer install).
 */

test('kelas paket azishapidin/indoregion dapat di-autoload', function () {
    expect(class_exists(RawDataGetter::class))->toBeTrue()
        ->and(trait_exists(\AzisHapidin\IndoRegion\Traits\ProvinceTrait::class))->toBeTrue()
        ->and(trait_exists(\AzisHapidin\IndoRegion\Traits\RegencyTrait::class))->toBeTrue()
        ->and(trait_exists(\AzisHapidin\IndoRegion\Traits\DistrictTrait::class))->toBeTrue()
        ->and(trait_exists(\AzisHapidin\IndoRegion\Traits\VillageTrait::class))->toBeTrue();
});

test('composer.json dan composer.lock memuat paket azishapidin/indoregion', function () {
    $json = json_decode(file_get_contents(base_path('composer.json')), true);
    $lock = json_decode(file_get_contents(base_path('composer.lock')), true);

    expect($json['require'])->toHaveKey('azishapidin/indoregion');
    expect(collect($lock['packages'])->pluck('name'))->toContain('azishapidin/indoregion');
});

test('RawDataGetter menyediakan data provinsi dan kabupaten', function () {
    $provinces = RawDataGetter::getProvinces();
    $regencies = RawDataGetter::getRegencies();

    expect($provinces)->not->toBeEmpty()
        ->and($provinces[0])->toHaveKeys(['id', 'name'])
        ->and($regencies)->not->toBeEmpty()
        ->and($regencies[0])->toHaveKeys(['id', 'province_id', 'name']);
});

test('model wilayah dapat dimuat beserta relasinya', function () {
    Province::insert(['id' => '99', 'name' => 'PROVINSI UJI']);
    Regency::insert(['id' => '9901', 'province_id' => '99', 'name' => 'KABUPATEN UJI']);
    District::insert(['id' => '990101', 'regency_id' => '9901', 'name' => 'KECAMATAN UJI']);
    Village::insert(['id' => '9901011001', 'district_id' => '990101', 'name' => 'DESA UJI']);

    $province = Province::find('99');

    expect($province->name)->toBe('PROVINSI UJI')
        ->and($province->regencies)->toHaveCount(1)
        ->and($province->regencies->first()->name)->toBe('KABUPATEN UJI')
        ->and($province->regencies->first()->province->name)->toBe('PROVINSI UJI')
        ->and(Regency::find('9901')->districts)->toHaveCount(1)
        ->and(District::find('990101')->villages)->toHaveCount(1)
        ->and(Village::find('9901011001')->district->name)->toBe('KECAMATAN UJI');
});

test('seeder provinsi mengisi tabel provinces dari data paket', function () {
    (new IndoRegionProvinceSeeder)->run();

    expect(DB::table('provinces')->count())->toBe(count(RawDataGetter::getProvinces()));
});

test('endpoint wilayah mengembalikan daftar berjenjang untuk user login', function () {
    Province::insert(['id' => '99', 'name' => 'PROVINSI UJI']);
    Regency::insert(['id' => '9901', 'province_id' => '99', 'name' => 'KABUPATEN UJI']);
    District::insert(['id' => '990101', 'regency_id' => '9901', 'name' => 'KECAMATAN UJI']);
    Village::insert(['id' => '9901011001', 'district_id' => '990101', 'name' => 'DESA UJI']);
    $user = User::factory()->create();

    $this->actingAs($user)->post(route('get_regencies'), ['id_province' => '99'])
        ->assertOk()
        ->assertJson([0 => 'Pilih Kota/Kabupaten', '9901' => 'KABUPATEN UJI']);

    $this->actingAs($user)->post(route('get_districts'), ['id_regency' => '9901'])
        ->assertOk()
        ->assertJson([0 => 'Pilih Kecamatan', '990101' => 'KECAMATAN UJI']);

    $this->actingAs($user)->post(route('get_villages'), ['id_district' => '990101'])
        ->assertOk()
        ->assertJson([0 => 'Pilih Kalurahan', '9901011001' => 'DESA UJI']);
});

test('endpoint wilayah menolak tamu yang belum login', function () {
    $this->post(route('get_regencies'), ['id_province' => '99'])->assertRedirect(route('login'));
});
