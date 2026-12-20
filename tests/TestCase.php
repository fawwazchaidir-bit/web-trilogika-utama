<?php

namespace Tests;

use App\Models\DataSertifikasi;
use App\Models\FbMessage;
use App\Models\FmsOutbox;
use App\Models\FmsOutboxPercobaan;
use App\Models\Notification;
use App\Models\PembayaranPesanan;
use App\Models\PesanProgram;
use App\Models\SocialAccount;
use Illuminate\Database\Eloquent\MassAssignmentException;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Foundation\Testing\TestCase as BaseTestCase;

abstract class TestCase extends BaseTestCase
{
    use CreatesApplication;

    /**
     * Model sensitif yang kolomnya wajib di-set eksplisit (forceFill) di sisi
     * server, bukan lewat mass assignment (audit W10).
     */
    private const GUARDED_MODELS = [
        PesanProgram::class,
        PembayaranPesanan::class,
        DataSertifikasi::class,
        FbMessage::class,
        FmsOutbox::class,
        FmsOutboxPercobaan::class,
        Notification::class,
        SocialAccount::class,
    ];

    protected function setUp(): void
    {
        parent::setUp();

        // Guard mass assignment: kalau ada kode yang mengisi kolom non-$fillable
        // pada model di atas lewat create()/fill()/update(), test GAGAL
        // (MassAssignmentException) alih-alih datanya hilang diam-diam.
        // Hanya aktif di test, bukan production. Model lain dibiarkan seperti
        // semula (tidak ikut dilarang) agar test lama tidak berubah perilaku.
        Model::preventSilentlyDiscardingAttributes();
        Model::handleDiscardedAttributeViolationUsing(function (Model $model, array $keys) {
            if (in_array($model::class, self::GUARDED_MODELS, true)) {
                throw new MassAssignmentException(sprintf(
                    'Kolom [%s] bukan $fillable di [%s]; set eksplisit dengan forceFill().',
                    implode(', ', $keys),
                    $model::class
                ));
            }
        });
    }
}
