<?php

namespace App\DataTables;

use App\Models\ReferralCode;
use App\Models\User;
use App\Support\DataTableOrder;
use Yajra\DataTables\Facades\DataTables;

/**
 * Respons DataTables daftar kode referral di admin (kolom HTML: badge, pemilik, tombol aksi).
 */
class ReferralCodeDataTable
{
    public function response()
    {
        // Hanya kolom tabel sendiri: tanpa ini, join relasi saat diurutkan ikut membawa users.* (hash password)
        // ke JSON dan menimpa id/created_at, sehingga tombol Edit/Hapus menunjuk baris yang salah
        $data = ReferralCode::with(['creator', 'user'])->select('referral_codes.*');

        return DataTables::of($data)
            ->addIndexColumn()
            // Urutan lewat subquery (bukan join users) dengan daftar kolom yang eksplisit
            ->order(function ($q) {
                DataTableOrder::apply($q, [
                    'code' => 'referral_codes.code $1',
                    'name' => 'referral_codes.name $1',
                    'value' => 'referral_codes.value $1',
                    'used_count' => 'referral_codes.used_count $1',
                    'is_active' => 'referral_codes.is_active $1',
                    'user.name' => function ($q, $dir) {
                        $q->orderBy(User::select('name')->whereColumn('users.id', 'referral_codes.user_id')->limit(1), $dir);
                    },
                    'user.email' => function ($q, $dir) {
                        $q->orderBy(User::select('email')->whereColumn('users.id', 'referral_codes.user_id')->limit(1), $dir);
                    },
                    'creator.name' => function ($q, $dir) {
                        $q->orderBy(User::select('name')->whereColumn('users.id', 'referral_codes.created_by')->limit(1), $dir);
                    },
                ], 'referral_codes.created_at desc, referral_codes.id desc');
            })
            // Whitelist (bukan blacklist): hanya kolom yang tampil yang boleh dicari/diurutkan, sehingga
            // hash password (user.password, creator.password) tidak bisa dijadikan oracle lewat nama berprefiks
            ->whitelist([
                'code', 'name', 'value', 'used_count', 'is_active',
                'user.name', 'user.email', 'creator.name',
            ])
            ->addColumn('type_badge', function ($row) {
                if ($row->type === 'discount') {
                    return '<span class="badge bg-success">Diskon</span>';
                }

                return '<span class="badge bg-info">Cashback</span>';
            })
            ->addColumn('value_formatted', function ($row) {
                if ($row->is_percentage) {
                    return number_format($row->value, 0).'%';
                }

                return 'Rp '.number_format($row->value, 0, ',', '.');
            })
            ->addColumn('status_badge', function ($row) {
                if ($row->is_active) {
                    return '<span class="badge bg-success">Aktif</span>';
                }

                return '<span class="badge bg-secondary">Nonaktif</span>';
            })
            ->addColumn('creator_name', function ($row) {
                return $row->creator->name ?? '-';
            })
            ->addColumn('owner_name', function ($row) {
                if ($row->user) {
                    return e($row->user->name).'<br><small class="text-muted">'.e($row->user->email).'</small>';
                }

                return '<span class="text-muted">-</span>';
            })
            ->addColumn('action', function ($row) {
                $editBtn = '<a href="'.route('admin.referral-code.edit', $row->id).'" class="btn btn-sm btn-warning" title="Edit"><i class="bi bi-pencil"></i></a>';
                $deleteBtn = '<button type="button" class="btn btn-sm btn-danger" onclick="deleteReferral('.$row->id.')" title="Hapus"><i class="bi bi-trash"></i></button>';
                $resetPwdBtn = '';
                if ($row->user) {
                    // Nama pemilik tidak boleh disisipkan ke JavaScript inline: lewat atribut data-* yang di-escape
                    $resetPwdBtn = '<button type="button" class="btn btn-sm btn-info" data-id="'.(int) $row->user->id.'" data-name="'.e($row->user->name).'" onclick="resetPassword(this.dataset.id, this.dataset.name)" title="Reset Password"><i class="bi bi-key"></i></button>';
                }

                return '<div class="btn-group">'.$editBtn.$resetPwdBtn.$deleteBtn.'</div>';
            })
            ->rawColumns(['type_badge', 'value_formatted', 'status_badge', 'owner_name', 'action'])
            ->make(true);
    }
}
