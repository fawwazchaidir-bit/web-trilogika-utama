<?php

namespace App\Models;

use App\Models\Concerns\AuditsChanges;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

class Certificate extends Model
{
    use HasFactory, AuditsChanges;

    /** Atribut yang dicatat ke log aktivitas (lihat AuditsChanges). */
    protected function auditAttributes(): array
    {
        return ['certificate_number', 'result', 'issue_date', 'signed_by', 'batch'];
    }

    protected $fillable = [
        'certificate_number',
        'participant_id',
        'schema_id',
        'result',
        'issue_date',
        'city',
        'qr_code_path',
        'signed_by',
        'signer_title',
        'signer_signature_path',
        'batch',
        'notes',
    ];

    protected $dates = ['issue_date'];

    public function participant()
    {
        return $this->belongsTo(Participant::class);
    }

    public function schema()
    {
        return $this->belongsTo(Schema::class);
    }

    public function units()
    {
        return $this->belongsToMany(Unit::class, 'certificate_unit')
            ->withPivot('order_number')
            ->orderBy('certificate_unit.order_number', 'asc');
    }
}
