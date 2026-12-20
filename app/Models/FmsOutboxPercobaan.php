<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Riwayat satu panggilan ke FMS atau satu pengiriman email untuk sebuah baris outbox. Hanya metadata (status HTTP,
 * kode/alasan FMS, X-Request-Id, durasi, ringkasan pendek): tidak pernah badan permintaan, badan balasan, header, maupun
 * data pribadi peserta. Baris hanya bertambah (tanpa updated_at) dan dipangkas setelah FMS_PERCOBAAN_RETENSI_HARI.
 *
 * Tanpa $fillable: dibuat dengan forceFill([...]) (lihat FmsOutbox).
 */
class FmsOutboxPercobaan extends Model
{
    public const UPDATED_AT = null;

    public const TIPE_POST = 'POST';

    public const TIPE_STATUS = 'STATUS';

    public const TIPE_PDF = 'PDF';

    public const TIPE_EMAIL = 'EMAIL';

    /** Tombol "Kirim ulang" ditekan (siapa, kunci idempotensi baru, dibangun ulang atau tidak); bukan panggilan ke FMS. */
    public const TIPE_ULANG = 'ULANG';

    protected $table = 'fms_outbox_percobaan';

    protected $casts = [
        'http_status' => 'integer',
        'durasi_ms' => 'integer',
    ];

    public function outbox(): BelongsTo
    {
        return $this->belongsTo(FmsOutbox::class, 'fms_outbox_id');
    }
}
