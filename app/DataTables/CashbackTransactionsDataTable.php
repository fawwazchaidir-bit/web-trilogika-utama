<?php

namespace App\DataTables;

use App\Models\PesanProgram;
use Yajra\DataTables\Facades\DataTables;

/**
 * Respons DataTables laporan cashback lama (satu baris per pesanan lunas yang
 * memakai kode referral cashback), dengan saklar "sudah transfer".
 */
class CashbackTransactionsDataTable
{
    public function response()
    {
        // Get all PesanPrograms that used a cashback referral code and are paid
        $data = PesanProgram::with(['referralCode.user', 'program'])
            ->where('cashback_amount', '>', 0)
            ->whereIn('status', ['paid_full', 'paid_dp'])
            ->orderBy('created_at', 'desc');

        return DataTables::of($data)
            ->addIndexColumn()
            // Whitelist (bukan blacklist): hanya kolom yang tampil yang boleh dicari/diurutkan, sehingga
            // hash password (referralCode.user.password, dst.) tidak bisa dijadikan oracle pencarian
            ->whitelist([
                'nama', 'email', 'program.title', 'referralCode.code',
                'referralCode.user.name', 'referralCode.user.email',
                'cashback_amount', 'status', 'cashback_transferred', 'created_at',
            ])
            ->addColumn('user_info', function ($row) {
                return e($row->nama).'<br><small class="text-muted">'.e($row->email).'</small>';
            })
            ->addColumn('program_name', function ($row) {
                return $row->program->title ?? '-';
            })
            ->addColumn('referral_code', function ($row) {
                return $row->referralCode->code ?? '-';
            })
            ->addColumn('owner_info', function ($row) {
                if ($row->referralCode && $row->referralCode->user) {
                    $owner = $row->referralCode->user;

                    return e($owner->name).'<br><small class="text-muted">'.e($owner->email).'</small>';
                }

                return '<span class="text-muted">Belum ditentukan</span>';
            })
            ->addColumn('cashback_formatted', function ($row) {
                return 'Rp '.number_format($row->cashback_amount, 0, ',', '.');
            })
            ->addColumn('status_badge', function ($row) {
                if ($row->status === 'paid_full') {
                    return '<span class="badge bg-success">Lunas</span>';
                }

                return '<span class="badge bg-warning">DP</span>';
            })
            ->addColumn('transfer_status', function ($row) {
                $checked = $row->cashback_transferred ? 'checked' : '';
                $label = $row->cashback_transferred ? 'Sudah Transfer' : 'Belum Transfer';
                $badgeClass = $row->cashback_transferred ? 'bg-success' : 'bg-secondary';

                return '<div class="form-check form-switch">
                        <input class="form-check-input toggle-transfer" type="checkbox" data-id="'.$row->id.'" '.$checked.'>
                        <label class="badge '.$badgeClass.'">'.$label.'</label>
                    </div>';
            })
            ->addColumn('created_date', function ($row) {
                return $row->created_at->format('d M Y H:i');
            })
            ->rawColumns(['user_info', 'owner_info', 'status_badge', 'transfer_status'])
            ->make(true);
    }
}
