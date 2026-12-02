<?php

namespace Database\Seeders;

use Illuminate\Database\Seeder;
use App\Models\Certificate;

class CertificateSeeder extends Seeder
{
    public function run()
    {
        Certificate::create([
            'certificate_number' => 'CPT-2025-0001',
            'participant_id' => 1,
            'schema_id' => 1,
            'result' => 'KOMPETEN',
            'issue_date' => '2025-01-10',
            'city' => 'Yogyakarta',
            'signed_by' => 'Fawwaz Chaidir, S.Psi.',
            'signer_title' => 'Direktur Utama',
            'signer_signature_path' => 'signature/fawwaz.png',
            'batch' => 'Batch 23',
        ]);
    }
}
