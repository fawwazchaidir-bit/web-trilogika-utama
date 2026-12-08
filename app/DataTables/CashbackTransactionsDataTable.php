<?php

namespace App\DataTables;

use App\Models\PesanProgram;
use App\Models\Program;
use App\Models\User;
use App\Services\Payment\MidtransPaymentService;
use App\Support\DataTableOrder;
use Illuminate\Support\Facades\DB;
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
        // Hanya kolom tabel sendiri dan kolom di-qualify: join relasi saat diurutkan tidak boleh membawa
        // users.* (hash password), menimpa id/created_at, atau membuat kolom 'status' ambigu (error 500 di MySQL)
        $data = PesanProgram::with(['referralCode.user', 'program'])
            ->select('pesan_programs.*')
            ->where('pesan_programs.cashback_amount', '>', 0)
            ->whereIn('pesan_programs.status', MidtransPaymentService::PAID_STATUSES);

        // Pemilik kode: pesan_programs.referral_code_id -> referral_codes.user_id -> users
        $pemilik = fn (string $kolom) => function ($q, $dir) use ($kolom) {
            $q->orderBy(
                User::select('users.'.$kolom)
                    ->join('referral_codes', 'referral_codes.user_id', '=', 'users.id')
                    ->whereColumn('referral_codes.id', 'pesan_programs.referral_code_id')
                    ->limit(1),
                $dir
            );
        };

        return DataTables::of($data)
            ->addIndexColumn()
            ->order(function ($q) use ($pemilik) {
                DataTableOrder::apply($q, [
                    'nama' => 'pesan_programs.nama $1',
                    'email' => 'pesan_programs.email $1',
                    'cashback_amount' => 'pesan_programs.cashback_amount $1',
                    'status' => 'pesan_programs.status $1',
                    'cashback_transferred' => 'pesan_programs.cashback_transferred $1',
                    'created_at' => 'pesan_programs.created_at $1',
                    'program.title' => function ($q, $dir) {
                        $q->orderBy(Program::withTrashed()->select('title')->whereColumn('programs.id', 'pesan_programs.id_program')->limit(1), $dir);
                    },
                    'referralCode.code' => function ($q, $dir) {
                        $q->orderBy(DB::table('referral_codes')->select('code')->whereColumn('referral_codes.id', 'pesan_programs.referral_code_id')->limit(1), $dir);
                    },
                    'referralCode.user.name' => $pemilik('name'),
                    'referralCode.user.email' => $pemilik('email'),
                ], 'pesan_programs.created_at desc, pesan_programs.id desc');
            })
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
                // Termasuk nilai lama 'full' (order sebelum status dibakukan)
                if (in_array($row->status, [MidtransPaymentService::STATUS_PAID_FULL, 'full'], true)) {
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
