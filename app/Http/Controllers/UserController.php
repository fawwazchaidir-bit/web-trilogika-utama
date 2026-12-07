<?php

namespace App\Http\Controllers;

use App\Models\User;
use App\Support\AdminInvitations;
use App\Support\AuditLog;
use App\Support\DataTableOrder;
use App\Support\PasswordResetLinks;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\HtmlString;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Spatie\Permission\Models\Role;

class UserController extends Controller
{
    /**
     * Display a listing of the resource.
     */
    public function index()
    {
        if(request()->ajax()){
            $users = User::with('roles')->select('users.*');
            return datatables()->eloquent($users)
            ->addIndexColumn()
            // Whitelist (bukan blacklist): hanya kolom yang tampil yang boleh dicari, sehingga
            // password/remember_token tidak bisa dijadikan oracle lewat nama berprefiks (users.password)
            ->whitelist(['name', 'email'])
            ->order(function ($q) {
                DataTableOrder::apply($q, [
                    'name' => 'users.name $1',
                    'email' => 'users.email $1',
                ], 'users.created_at desc, users.id desc');
            })
            ->addColumn('role', function ($row) {
                $roles = $row->roles->pluck('name');
                if ($roles->isEmpty()) {
                    return '<span class="badge bg-secondary">No Role</span>';
                }
                $badges = $roles->map(function ($role) {
                    $color = match($role) {
                        'super-admin' => 'bg-danger',
                        'admin' => 'bg-primary',
                        'alumni' => 'bg-success',
                        'guest' => 'bg-warning',
                        default => 'bg-secondary',
                    };
                    return '<span class="badge ' . $color . '">' . ucfirst($role) . '</span>';
                });
                return new HtmlString($badges->implode(' '));
            })
            ->addColumn('status', function ($row) {
                if ($row->isSuspended()) {
                    return '<span class="badge bg-secondary">Ter-suspend</span>';
                }
                if ($row->isAwaitingActivation()) {
                    return '<span class="badge bg-warning text-dark">Belum aktivasi</span>';
                }
                return '<span class="badge bg-success">Aktif</span>';
            })
            ->addColumn('action', function ($row) {
                // Tanpa Gate::check per baris (policy menghitung super-admin aktif = query per baris).
                // Aturan yang sama ditegakkan ulang di UserPolicy saat tombol ditekan.
                $authUser = auth()->user();
                $isSuperAdmin = $authUser->hasRole('super-admin');
                $isAdmin = $authUser->hasRole('admin');
                $isSelf = $authUser->id === $row->id;
                $targetIsStaff = $row->roles->pluck('name')->intersect(User::STAFF_ROLES)->isNotEmpty();
                $currentRole = $row->roles->pluck('name')->first() ?? '';
                $nama = e($row->name);

                $button = '';

                // Edit nama/email: super-admin semua; admin biasa hanya akun non-staf.
                if ($isSuperAdmin || ($isAdmin && ! $targetIsStaff)) {
                    $button .= '<a href="javascript:void(0)" id="btn-edit-post" class="btn icon btn-primary btn-edit" data-id=' .$row->id.' title="Edit User"><i class="bi bi-pencil"></i></a>';
                }

                // Kirim link reset: super-admin untuk semua, admin biasa hanya akun non-staf.
                // Akun ter-suspend atau belum aktivasi tidak ditawari (ada tombol lain untuk itu).
                if (($isSuperAdmin || ($isAdmin && ! $targetIsStaff)) && ! $row->isSuspended() && ! $row->isAwaitingActivation()) {
                    $button .= ' <a href="javascript:void(0)" class="btn icon btn-outline-primary btn-send-reset" data-id="'.$row->id.'" data-name="'.$nama.'" title="Kirim Link Reset Password"><i class="bi bi-key"></i></a>';
                    $button .= ' <a href="javascript:void(0)" class="btn icon btn-outline-secondary btn-reset-link" data-id="'.$row->id.'" data-name="'.$nama.'" title="Salin Link Reset"><i class="bi bi-link-45deg"></i></a>';
                }

                // Selebihnya hanya super-admin; tidak pernah untuk akun sendiri.
                if ($isSuperAdmin && ! $isSelf) {
                    $button .= ' <a href="javascript:void(0)" class="btn icon btn-warning btn-edit-role" data-id="'.$row->id.'" data-name="'.$nama.'" data-role="'.e($currentRole).'" title="Ubah Role"><i class="bi bi-shield-check"></i></a>';

                    if ($row->isSuspended()) {
                        $button .= ' <a href="javascript:void(0)" class="btn icon btn-success btn-activate-user" data-id="'.$row->id.'" data-name="'.$nama.'" title="Aktifkan Kembali"><i class="bi bi-play-circle"></i></a>';
                    } else {
                        $button .= ' <a href="javascript:void(0)" class="btn icon btn-secondary btn-suspend-user" data-id="'.$row->id.'" data-name="'.$nama.'" title="Suspend"><i class="bi bi-slash-circle"></i></a>';
                    }

                    if ($row->isAwaitingActivation() && ! $row->isSuspended()) {
                        $button .= ' <a href="javascript:void(0)" class="btn icon btn-info btn-resend-invitation" data-id="'.$row->id.'" data-name="'.$nama.'" title="Kirim Ulang Undangan"><i class="bi bi-envelope"></i></a>';
                        $button .= ' <a href="javascript:void(0)" class="btn icon btn-light-info btn-invitation-link" data-id="'.$row->id.'" data-name="'.$nama.'" title="Salin Link Undangan"><i class="bi bi-link-45deg"></i></a>';
                    }

                    $button .= ' <a href="javascript:void(0)" class="btn icon btn-danger" onclick="deleteUser('.$row->id.')" title="Hapus Permanen (hanya akun tanpa riwayat data)"><i class="bi bi-trash"></i></a>';
                }

                return new HtmlString($button);
            })
            ->rawColumns(['role', 'status', 'action'])
            ->make(true);
            
        }

        $roles = Role::all();
        $isSuperAdmin = auth()->user()->hasRole('super-admin');
        $isAdmin = auth()->user()->hasRole('admin');
        return view('user.index', compact('roles', 'isSuperAdmin', 'isAdmin'));
    }

    /**
     * Show the form for creating a new resource.
     */
    public function create()
    {
        //
    }

    /**
     * Tambah user lewat undangan: super-admin tidak mengetik password. Akun dibuat dengan password
     * acak yang tidak pernah ditampilkan; pemilik akun mengatur sendiri lewat link di email (24 jam).
     */
    public function store(Request $request)
    {
        $this->authorize('create', User::class);

        $data = $request->validate([
            'name' => 'required|string|max:255',
            'email' => 'required|string|email|max:255|unique:users',
            'role' => 'required|string|exists:roles,name',
        ]);

        $actor = $request->user();

        $user = DB::transaction(function () use ($data) {
            $user = User::create([
                'name' => $data['name'],
                'email' => $data['email'],
                'password' => Str::random(40),
                'email_verified_at' => now(),
            ]);
            $user->assignRole($data['role']);

            return $user;
        });

        AuditLog::record('user_dibuat', $user, ['role' => $data['role']]);

        if (AdminInvitations::send($user, $actor)) {
            AuditLog::record('undangan_dikirim', $user, ['role' => $data['role']]);

            return redirect()->route('admin.user.index')
                ->with('success', 'User ditambahkan. Undangan untuk mengatur password dikirim ke '.$user->email.'.');
        }

        AuditLog::record('undangan_gagal_dikirim', $user, ['role' => $data['role']]);

        return redirect()->route('admin.user.index')
            ->with('error', 'User ditambahkan, tetapi email undangan GAGAL terkirim. Gunakan tombol "Salin Link Undangan" pada baris user tersebut, atau "Kirim Ulang Undangan" setelah SMTP diperbaiki.');
    }

    /**
     * Display the specified resource.
     */
    public function show(string $id)
    {
        //
    }

    /**
     * Show the form for editing the specified resource.
     */
    public function edit(string $id)
    {
        $user = User::findOrFail($id);
        $this->authorize('update', $user);
        $role = $user->getRoleNames()->first() ?? '';
        return response()->json([
            'data' => [
                'id' => $user->id,
                'name' => $user->name,
                'email' => $user->email,
                'role' => $role
            ]
        ]);
    }

    /**
     * Update nama/email. Password TIDAK lagi bisa diubah dari sini (ada tombol reset khusus);
     * field password pada request diabaikan.
     */
    public function update(Request $request, string $id)
    {
        $user = User::findOrFail($id);
        $this->authorize('update', $user);

        $data = $request->validate([
            'name' => 'required|string|max:255',
            'email' => ['required', 'string', 'email', 'max:255', Rule::unique('users', 'email')->ignore($user->id)],
        ]);

        $emailLama = $user->email;

        $user->name = $data['name'];
        $user->email = $data['email'];
        $user->save();

        // Token undangan terikat ke email lama: cabut agar tidak tersisa link yang menunjuk alamat yang sudah diganti.
        if ($emailLama !== $user->email) {
            DB::table('admin_invitation_tokens')->where('email', $emailLama)->delete();
        }

        // Perubahan nama/email tercatat otomatis (log data).
        return redirect()->route('admin.user.index')->with('success', 'Data user berhasil diperbarui');
    }

    /**
     * Hapus permanen: hanya super-admin, bukan diri sendiri, bukan super-admin aktif terakhir,
     * dan hanya untuk akun TANPA data transaksi/riwayat (selebihnya: gunakan Suspend).
     */
    public function destroy(Request $request, User $user)
    {
        $this->authorize('delete', $user);

        $hasil = DB::transaction(function () use ($user) {
            $this->kunciSuperAdmin();
            $user->refresh();

            if ($user->isLastActiveSuperAdmin()) {
                return 'Super-admin aktif terakhir tidak bisa dihapus.';
            }

            if ($user->hasTransactionalData()) {
                return 'Akun ini punya riwayat data (promo, referral, surat, sertifikat, atau aktivitas). Gunakan Suspend, bukan hapus.';
            }

            AuditLog::record('user_dihapus', $user, ['nama' => $user->name, 'email' => $user->email, 'role' => $user->getRoleNames()->first()]);
            $user->delete();

            return null;
        });

        if ($hasil !== null) {
            return $request->expectsJson()
                ? response()->json(['success' => false, 'error' => $hasil, 'message' => $hasil], 422)
                : redirect()->back()->with('error', $hasil);
        }

        return $request->expectsJson()
            ? response()->json(['success' => true, 'message' => 'Data berhasil dihapus'])
            : redirect()->back()->with('success', 'data berhasil di hapus');
    }

    /**
     * Update user role (Super Admin only).
     */
    public function updateRole(Request $request, $id)
    {
        $request->validate([
            'role' => 'required|string|exists:roles,name',
        ]);

        $user = User::findOrFail($id);

        // Prevent Super Admin from changing their own role
        if ($user->id === $request->user()->id) {
            return response()->json(['error' => 'Anda tidak dapat mengubah role Anda sendiri.'], 403);
        }

        $this->authorize('changeRole', $user);

        $hasil = DB::transaction(function () use ($user, $request) {
            $this->kunciSuperAdmin();
            $user->refresh();

            if ($user->isLastActiveSuperAdmin()) {
                return 'Super-admin aktif terakhir tidak bisa diturunkan rolenya.';
            }

            $roleLama = $user->getRoleNames()->first() ?? '';
            $user->syncRoles([$request->role]);
            AuditLog::record('role_diubah', $user, ['role_lama' => $roleLama ?: null, 'role_baru' => $request->role]);

            return null;
        });

        if ($hasil !== null) {
            return response()->json(['error' => $hasil, 'message' => $hasil], 422);
        }

        return response()->json([
            'success' => true,
            'message' => 'Role berhasil diubah menjadi ' . ucfirst($request->role),
            'role' => $request->role,
        ]);
    }

    /**
     * Suspend akun (bukan hapus): tidak bisa login, sesi putus, token API dicabut.
     */
    public function suspend(Request $request, User $user): JsonResponse
    {
        $this->authorize('suspend', $user);

        $hasil = DB::transaction(function () use ($user, $request) {
            $this->kunciSuperAdmin();
            $user->refresh();

            if ($user->isSuspended()) {
                return 'Akun ini sudah ter-suspend.';
            }
            if ($user->isLastActiveSuperAdmin()) {
                return 'Super-admin aktif terakhir tidak bisa di-suspend.';
            }

            // remember_token diganti agar cookie "ingat saya" yang masih beredar tidak berlaku lagi.
            $user->forceFill([
                'suspended_at' => now(),
                'suspended_by' => $request->user()->id,
                'remember_token' => Str::random(60),
            ])->save();
            $user->tokens()->delete();

            AuditLog::record('akun_disuspend', $user, ['role' => $user->getRoleNames()->first()]);

            return null;
        });

        return $this->balasan($hasil, 'Akun '.$user->name.' di-suspend. Sesi aktifnya akan terputus pada request berikutnya.');
    }

    /** Aktifkan kembali akun yang ter-suspend. */
    public function activate(Request $request, User $user): JsonResponse
    {
        $this->authorize('activate', $user);

        if (! $user->isSuspended()) {
            return $this->balasan('Akun ini tidak sedang ter-suspend.', '');
        }

        $user->forceFill(['suspended_at' => null, 'suspended_by' => null])->save();
        AuditLog::record('akun_diaktifkan', $user, ['role' => $user->getRoleNames()->first()]);

        return $this->balasan(null, 'Akun '.$user->name.' diaktifkan kembali.');
    }

    /** Kirim ulang email undangan (token lama otomatis tidak berlaku). */
    public function resendInvitation(Request $request, User $user): JsonResponse
    {
        $this->authorize('invite', $user);

        if ($pesan = $this->tolakUndangan($user)) {
            return $this->balasan($pesan, '');
        }

        if (AdminInvitations::send($user, $request->user())) {
            AuditLog::record('undangan_dikirim', $user, ['ulang' => true]);

            return $this->balasan(null, 'Undangan dikirim ulang ke '.$user->email.'.');
        }

        AuditLog::record('undangan_gagal_dikirim', $user, ['ulang' => true]);

        return $this->balasan('Email gagal terkirim. Periksa pengaturan SMTP, atau gunakan "Salin Link Undangan".', '');
    }

    /**
     * Fallback bila email gagal: tampilkan link undangan SEKALI di layar. Yang ditampilkan adalah token
     * sekali pakai berumur 24 jam (bukan password). Tiap pemanggilan membuat token baru dan mencabut yang lama.
     */
    public function invitationLink(Request $request, User $user): JsonResponse
    {
        $this->authorize('invite', $user);

        if ($pesan = $this->tolakUndangan($user)) {
            return $this->balasan($pesan, '');
        }

        $url = AdminInvitations::createUrl($user);
        // Yang dicatat hanya kejadiannya; URL/token tidak pernah masuk log.
        AuditLog::record('undangan_link_disalin', $user);

        return response()->json([
            'success' => true,
            'url' => $url,
            'expires_in_minutes' => AdminInvitations::expireMinutes(),
        ]);
    }

    /** Kirim link reset password ke email pemilik akun (broker `users`, 60 menit). Tanpa password. */
    public function sendResetLink(Request $request, User $user): JsonResponse
    {
        $this->authorize('resetPassword', $user);

        $galat = PasswordResetLinks::kirim($user);

        return $this->balasan($galat, 'Link reset password dikirim ke '.$user->email.'.');
    }

    /**
     * Fallback bila email gagal: link reset tampil SEKALI (berlaku 60 menit). Token baru mencabut yang lama.
     */
    public function copyResetLink(Request $request, User $user): JsonResponse
    {
        $this->authorize('resetPassword', $user);

        $hasil = PasswordResetLinks::salin($user);

        if (isset($hasil['error'])) {
            return $this->balasan($hasil['error'], '');
        }

        return response()->json([
            'success' => true,
            'url' => $hasil['url'],
            'expires_in_minutes' => PasswordResetLinks::expireMinutes(),
        ]);
    }

    /** Undangan hanya untuk staf yang belum aktivasi dan tidak ter-suspend. */
    private function tolakUndangan(User $user): ?string
    {
        if ($user->isSuspended()) {
            return 'Akun ter-suspend. Aktifkan kembali dulu sebelum mengirim undangan.';
        }
        if (! $user->isAwaitingActivation()) {
            return 'Akun ini sudah aktif (password sudah diatur) atau bukan akun staf.';
        }

        return null;
    }

    /** Kunci baris super-admin aktif supaya dua permintaan serentak tidak sama-sama lolos pengecekan "terakhir". */
    private function kunciSuperAdmin(): void
    {
        User::role('super-admin')->whereNull('users.suspended_at')->lockForUpdate()->pluck('users.id');
    }

    private function balasan(?string $galat, string $sukses): JsonResponse
    {
        if ($galat !== null) {
            return response()->json(['success' => false, 'error' => $galat, 'message' => $galat], 422);
        }

        return response()->json(['success' => true, 'message' => $sukses]);
    }

    public function getUsers(){
        if (request()->ajax()) {
            // Dulunya Role::findById('2'): bergantung pada urutan id. Role yang dimaksud adalah 'admin'.
            $users = User::role('admin')->select('users.*');

            return datatables()->eloquent($users)
                ->addIndexColumn()
                // Whitelist (bukan blacklist): hanya kolom yang tampil yang boleh dicari, sehingga
            // password/remember_token tidak bisa dijadikan oracle lewat nama berprefiks (users.password)
            ->whitelist(['name', 'email'])
                ->order(function ($q) {
                    DataTableOrder::apply($q, [
                        'name' => 'users.name $1',
                        'email' => 'users.email $1',
                    ], 'users.created_at desc, users.id desc');
                })
                ->addColumn('action', function ($row) {
                    
                    $button ='
                    <a href="javascript:void(0)" id="btn-edit-post" class="btn icon btn-success btn-edit" data-id=' .$row->id.'><i class="bi bi-pencil"></i></a>
                    <a href="" class="btn icon btn-danger" onclick="deleteUser('.$row->id.')"><i class="bi bi-trash"></i></a>
                    <a href="'.route('admin.unit-kompetensi.index',$row->id).'" class="btn icon btn-primary">UK</a>
                    ';
                    return new HtmlString($button);
                })
                ->make(true);
        }
    }
}
