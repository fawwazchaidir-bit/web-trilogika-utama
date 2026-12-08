<?php

namespace App\Http\Controllers;

use App\Models\User;
use App\Support\DataTableOrder;
use App\Support\DataTerkaitAkun;
use Illuminate\Http\Request;
use Illuminate\Support\HtmlString;
use Spatie\Permission\Models\Role;
use App\Support\AuditLog;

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
                $roles = $row->getRoleNames();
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
            ->addColumn('action', function ($row) {
                $authUser = auth()->user();
                $isSuperAdmin = $authUser->hasRole('super-admin');
                $isAdmin = $authUser->hasRole('admin');
                $currentRole = $row->getRoleNames()->first() ?? '';
                
                $button = '';
                
                // Allow edit for super-admin, or admin (if not editing super-admin)
                if ($isSuperAdmin || ($isAdmin && $currentRole !== 'super-admin')) {
                    $button .= '<a href="javascript:void(0)" id="btn-edit-post" class="btn icon btn-primary btn-edit" data-id=' .$row->id.' title="Edit User"><i class="bi bi-pencil"></i></a>';
                }
                
                if ($isSuperAdmin || $isAdmin) {
                    // Allow role edit for super-admin, or admin (if not editing super-admin)
                    if ($isSuperAdmin || ($isAdmin && $currentRole !== 'super-admin')) {
                        $button .= ' <a href="javascript:void(0)" class="btn icon btn-warning btn-edit-role" data-id="'.$row->id.'" data-name="'.e($row->name).'" data-role="'.$currentRole.'" title="Ubah Role"><i class="bi bi-shield-check"></i></a>';
                    }
                    
                    // Prevent deleting self, allow delete only for super admin
                    if ($isSuperAdmin && auth()->id() !== $row->id) {
                        $button .= ' <a href="javascript:void(0)" class="btn icon btn-danger" onclick="deleteUser('.$row->id.')" title="Hapus User"><i class="bi bi-trash"></i></a>';
                    }
                }
                
                return new HtmlString($button);
            })
            ->rawColumns(['role', 'action'])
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
     * Store a newly created resource in storage.
     */
    public function store(Request $request)
    {
        $this->authorize('create', User::class);

        $request->validate([
            'name' => 'required|string|max:255',
            'email' => 'required|string|email|max:255|unique:users',
            'password' => 'required|string|min:8|confirmed',
            'role' => 'required|string|exists:roles,name'
        ]);

        $user = User::create([
            'name' => $request->name,
            'email' => $request->email,
            'password' => \Illuminate\Support\Facades\Hash::make($request->password),
        ]);

        $user->assignRole($request->role);

        AuditLog::record('user_dibuat', $user, ['role' => $request->role]);

        return redirect()->route('admin.user.index')->with('success', 'User berhasil ditambahkan');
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
     * Update the specified resource in storage.
     */
    public function update(Request $request, string $id)
    {
        $user = User::findOrFail($id);
        $this->authorize('update', $user);

        $request->validate([
            'name' => 'required|string|max:255',
            'email' => 'required|string|email|max:255|unique:users,email,'.$id,
            'password' => 'nullable|string|min:8|confirmed',
        ]);

        $user->name = $request->name;
        $user->email = $request->email;
        if ($request->filled('password')) {
            $user->password = \Illuminate\Support\Facades\Hash::make($request->password);
        }
        $passwordDiganti = $request->filled('password');
        $user->save();

        // Perubahan nama/email tercatat otomatis (log data). Penggantian password dicatat sebagai kejadian, tanpa nilainya.
        if ($passwordDiganti) {
            AuditLog::record('password_diganti_admin', $user);
        }

        return redirect()->route('admin.user.index')->with('success', 'Data user berhasil diperbarui');
    }

    /**
     * Remove the specified resource from storage.
     */
    public function destroy(User $user)
    {
        $this->authorize('delete', $user);

        // T1: akun yang masih punya order, sertifikat, surat, atau kode tidak boleh dihapus.
        if (DataTerkaitAkun::ada($user)) {
            return request()->expectsJson()
                ? response()->json(['message' => DataTerkaitAkun::PESAN], 409)
                : redirect()->back()->with('error', DataTerkaitAkun::PESAN);
        }

        // Dicatat SETELAH guard dan SEBELUM delete(): hapus yang ditolak tidak boleh tampil di log sebagai
        // penghapusan, dan nama/email/role harus dibaca selagi akunnya masih ada.
        AuditLog::record('user_dihapus', $user, ['nama' => $user->name, 'email' => $user->email, 'role' => $user->getRoleNames()->first()]);

        $user->delete();

        // T1: fetch DELETE dari halaman daftar user tidak mengikuti redirect sebagai GET,
        // jadi permintaan JSON dijawab 200 agar tidak dianggap gagal oleh JS.
        if (request()->expectsJson()) {
            return response()->json(['message' => 'data berhasil di hapus']);
        }

        return redirect()->back()->with('success', 'data berhasil di hapus');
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
        $authUser = auth()->user();

        // Prevent Super Admin from changing their own role
        if ($user->id === $authUser->id) {
            return response()->json(['error' => 'Anda tidak dapat mengubah role Anda sendiri.'], 403);
        }

        // Prevent Admin from changing Super Admin role
        $currentRole = $user->getRoleNames()->first() ?? '';
        if ($authUser->hasRole('admin') && !$authUser->hasRole('super-admin') && $currentRole === 'super-admin') {
            return response()->json(['error' => 'Anda tidak dapat mengubah role Super User.'], 403);
        }

        $roleLama = $currentRole;
        $user->syncRoles([$request->role]);
        AuditLog::record('role_diubah', $user, ['role_lama' => $roleLama ?: null, 'role_baru' => $request->role]);

        return response()->json([
            'success' => true,
            'message' => 'Role berhasil diubah menjadi ' . ucfirst($request->role),
            'role' => $request->role,
        ]);
    }

    public function getUsers(){
        if (request()->ajax()) {
            $role = Role::findById('2');
            $users = User::role($role->name)->select('users.*');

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
