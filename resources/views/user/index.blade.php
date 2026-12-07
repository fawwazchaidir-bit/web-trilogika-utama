@extends('layouts.admin.main')
@section('meta')
    <meta name="csrf-token" content="{{ csrf_token() }}">
@endsection
@section('style')
    {{--
    <link href="https://cdn.datatables.net/1.10.16/css/jquery.dataTables.min.css" rel="stylesheet"> --}}
    <link rel="stylesheet"
        href="{{ asset('mazer') }}/assets/extensions/datatables.net-bs5/css/dataTables.bootstrap5.min.css">
    <link rel="stylesheet" href="{{ asset('mazer') }}/assets/compiled/css/table-datatable-jquery.css">
    <style>
        body.theme-dark p {
            margin-bottom: 0rem;
            margin-top: 0;
        }
    </style>
@endsection
@section('content')
    <div class="row justify-content-center">
        <div class="col-md-12">
            <div class="card">
                <div class="card-header">
                    <h3>Daftar User</h3>
                    <hr style="border: 2px solid #94bde9;">
                    @if($isSuperAdmin)
                        <a href="#" class="btn btn-primary mb-2" data-bs-toggle="modal" data-bs-target="#large">+ Tambah
                            User</a>
                    @endif
                </div>
                <!-- <div class="card-body">
                            @if($isSuperAdmin)
                                <a href="#" class="btn btn-primary mb-2" data-bs-toggle="modal" data-bs-target="#large">+ Tambah
                                    User</a>
                            @endif -->
                <div class="card-body">
                    <table id="tbl_list" class="table table-striped" cellspacing="0" width="100%">
                        <thead>
                            <tr>
                                <th>No</th>
                                <th>Nama</th>
                                <th>Email</th>
                                <th>Role</th>
                                <th>Status</th>
                                <th>Aksi</th>
                            </tr>
                        </thead>
                        <tbody>
                        </tbody>
                    </table>
                </div>
            </div>
        </div>
    </div>

    @if($isSuperAdmin)
        {{-- Modal Tambah Data --}}
        <div class="me-1 mb-1 d-inline-block">
            <form action="{{ route('admin.user.store') }}" method="post" id="">
                @csrf
                <div class="modal fade text-left" id="large" tabindex="-1" role="dialog" aria-labelledby="myModalLabel17"
                    aria-hidden="true">
                    <div class="modal-dialog modal-dialog-centered modal-dialog-scrollable" role="document">
                        <div class="modal-content">
                            <div class="modal-header">
                                <h4 class="modal-title" id="myModalLabel17">Tambah User</h4>
                                <button type="button" class="close" data-bs-dismiss="modal" aria-label="Close">
                                    <i data-feather="x"></i>
                                </button>
                            </div>
                            <div class="modal-body">
                                <div class="form-group mb-3">
                                    <label for="name">Nama</label>
                                    <input type="text" name="name" class="form-control" required>
                                </div>
                                <div class="form-group mb-3">
                                    <label for="email">Email</label>
                                    <input type="email" name="email" class="form-control" required>
                                </div>
                                <div class="form-group mb-3">
                                    <label for="role">Role</label>
                                    <select name="role" class="form-control" required>
                                        @foreach($roles as $role)
                                            <option value="{{ $role->name }}">{{ ucfirst($role->name) }}</option>
                                        @endforeach
                                    </select>
                                </div>
                                <div class="alert alert-light-info mb-0">
                                    Password tidak diketik di sini. Sistem mengirim <strong>email undangan</strong>
                                    berisi link untuk mengatur password sendiri (berlaku 24 jam).
                                </div>
                            </div>
                            <div class="modal-footer">
                                <button type="button" class="btn btn-light-secondary" data-bs-dismiss="modal">
                                    <i class="bx bx-x d-block d-sm-none"></i>
                                    <span class="d-none d-sm-block">Close</span>
                                </button>
                                <button type="submit" class="btn btn-primary ms-1">
                                    <i class="bx bx-check d-block d-sm-none"></i>
                                    <span class="d-none d-sm-block">Simpan &amp; Kirim Undangan</span>
                                </button>
                            </div>
                        </div>
                    </div>
                </div>
            </form>
        </div>
    @endif

    @if($isSuperAdmin || $isAdmin)
        {{-- Modal Edit --}}
        <div class="me-1 mb-1 d-inline-block">
            <form action="" method="post" id="formEdit">
                @csrf
                @method('PUT')
                <div class="modal fade text-left" id="modal-edit" tabindex="-1" role="dialog" aria-labelledby="myModalLabelEdit"
                    aria-hidden="true">
                    <div class="modal-dialog modal-dialog-centered modal-dialog-scrollable" role="document">
                        <div class="modal-content">
                            <div class="modal-header">
                                <h4 class="modal-title" id="myModalLabelEdit">Edit User</h4>
                                <button type="button" class="close" data-bs-dismiss="modal" aria-label="Close">
                                    <i data-feather="x"></i>
                                </button>
                            </div>
                            <div class="modal-body">
                                <div class="form-group mb-3">
                                    <label for="edit_name">Nama</label>
                                    <input type="text" name="name" class="form-control" id="edit_name" required>
                                </div>
                                <div class="form-group mb-3">
                                    <label for="edit_email">Email</label>
                                    <input type="email" name="email" class="form-control" id="edit_email" required>
                                </div>
                                <div class="alert alert-light-secondary mb-0">
                                    Password tidak diubah dari sini. Untuk mengatur ulang password, gunakan tombol
                                    <strong>Kirim Link Reset Password</strong> (ikon kunci) di daftar user.
                                </div>
                            </div>
                            <div class="modal-footer">
                                <button type="button" class="btn btn-light-secondary" data-bs-dismiss="modal">
                                    <i class="bx bx-x d-block d-sm-none"></i>
                                    <span class="d-none d-sm-block">Close</span>
                                </button>
                                <button type="submit" class="btn btn-primary ms-1">
                                    <i class="bx bx-check d-block d-sm-none"></i>
                                    <span class="d-none d-sm-block">Simpan</span>
                                </button>
                            </div>
                        </div>
                    </div>
                </div>
            </form>
        </div>
    @endif

    {{-- Modal Ubah Role (Super Admin/Admin) --}}
    @if($isSuperAdmin)
        <div class="modal fade" id="modal-role" tabindex="-1" aria-labelledby="modalRoleLabel" aria-hidden="true">
            <div class="modal-dialog modal-dialog-centered">
                <div class="modal-content">
                    <div class="modal-header">
                        <h5 class="modal-title" id="modalRoleLabel">Ubah Role User</h5>
                        <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
                    </div>
                    <div class="modal-body">
                        <input type="hidden" id="role-user-id">
                        <div class="mb-3">
                            <label class="form-label fw-bold">Nama User:</label>
                            <p id="role-user-name" class="mb-0"></p>
                        </div>
                        <div class="mb-3">
                            <label class="form-label fw-bold">Role Saat Ini:</label>
                            <p id="role-user-current" class="mb-0"></p>
                        </div>
                        <div class="mb-3">
                            <label for="role-select" class="form-label fw-bold">Pilih Role Baru:</label>
                            <select id="role-select" class="form-select">
                                @foreach($roles as $role)
                                    <option value="{{ $role->name }}">{{ ucfirst($role->name) }}</option>
                                @endforeach
                            </select>
                        </div>
                    </div>
                    <div class="modal-footer">
                        <button type="button" class="btn btn-light-secondary" data-bs-dismiss="modal">Batal</button>
                        <button type="button" class="btn btn-primary" id="btn-save-role">
                            <span class="spinner-border spinner-border-sm d-none" id="role-spinner"></span>
                            Simpan Role
                        </button>
                    </div>
                </div>
            </div>
        </div>
    @endif

    @if($isSuperAdmin || $isAdmin)
        {{-- Modal link sekali tampil (undangan/reset password): fallback bila email gagal --}}
        <div class="modal fade" id="modal-action-link" tabindex="-1" aria-hidden="true">
            <div class="modal-dialog modal-dialog-centered">
                <div class="modal-content">
                    <div class="modal-header">
                        <h5 class="modal-title"><span id="action-link-title">Link</span> <span id="action-link-name"></span></h5>
                        <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
                    </div>
                    <div class="modal-body">
                        <p class="mb-2">Kirim link ini lewat kanal pribadi yang aman. Link hanya tampil <strong>sekali</strong>,
                            berlaku <span id="action-link-expire">24 jam</span>, dan hanya untuk mengatur password
                            (bukan password itu sendiri). Membuat link baru mencabut link sebelumnya.
                            Jangan bagikan di tempat umum.</p>
                        <input type="text" id="action-link-url" class="form-control" readonly>
                    </div>
                    <div class="modal-footer">
                        <button type="button" class="btn btn-light-secondary" data-bs-dismiss="modal">Tutup</button>
                        <button type="button" class="btn btn-primary" id="btn-copy-action-link">Salin Link</button>
                    </div>
                </div>
            </div>
        </div>
    @endif
@endsection
@section('script')
    {{--
    <script src="{{asset('mazer')}}/assets/extensions/datatables.net/js/jquery.dataTables.min.js"></script> --}}
    <script src="https://cdn.datatables.net/1.10.16/js/jquery.dataTables.min.js"></script>
    <script src="{{ asset('mazer') }}/assets/extensions/datatables.net-bs5/js/dataTables.bootstrap5.min.js"></script>
    <script>
        var isSuperAdmin = @json($isSuperAdmin);
        var isAdmin = @json($isAdmin);

        $(document).ready(function () {
            $('body').on('click', '.updateStatusBtn', function () {
                event.preventDefault();
                var id = $(this).data('id');
                $.ajax({
                    url: '/admin/schema-status/' + id,
                    type: 'POST',
                    headers: {
                        'X-CSRF-TOKEN': '{{ csrf_token() }}',
                    },
                    data: {
                        _method: 'PATCH',
                    },
                    success: function (response) {
                        $(this).toggleClass('btn-primary btn-secondary');
                        $(this).find('i').toggleClass('bi-eye bi-eye-slash');
                    }.bind(this),
                    error: function (xhr, status, error) {
                        console.error('There has been a problem with your AJAX request:', error);
                    }
                });
            });
        });

        $(document).ready(function () {
            var table = $('#tbl_list').DataTable({
                processing: true,
                serverSide: true,
                ajax: {
                    url: "{{ route('admin.user.index') }}",
                    type: 'GET',
                },
                order: [
                    [0, "desc"]
                ],
                columns: [{
                    data: "DT_RowIndex"
                },
                {
                    data: 'name'
                },
                {
                    data: 'email'
                },
                {
                    data: 'role',
                    orderable: false,
                    searchable: false
                },
                {
                    data: 'status',
                    orderable: false,
                    searchable: false
                },
                {
                    data: 'action',
                    orderable: false,
                    searchable: false
                },
                ]
            });

            // Role edit button click handler
            @if($isSuperAdmin || $isAdmin)
                $('body').on('click', '.btn-edit-role', function () {
                    var userId = $(this).data('id');
                    var userName = $(this).data('name');
                    var userRole = $(this).data('role');

                    $('#role-user-id').val(userId);
                    $('#role-user-name').text(userName);
                    $('#role-user-current').text(userRole ? userRole.charAt(0).toUpperCase() + userRole.slice(1) : 'No Role');
                    $('#role-select').val(userRole);
                    $('#modal-role').modal('show');
                });

                // Save role button
                $('#btn-save-role').on('click', function () {
                    var userId = $('#role-user-id').val();
                    var newRole = $('#role-select').val();
                    var $btn = $(this);
                    var $spinner = $('#role-spinner');

                    $btn.prop('disabled', true);
                    $spinner.removeClass('d-none');

                    $.ajax({
                        url: '/admin/user/' + userId + '/update-role',
                        type: 'PATCH',
                        headers: {
                            'X-CSRF-TOKEN': '{{ csrf_token() }}',
                        },
                        data: {
                            role: newRole
                        },
                        success: function (response) {
                            $('#modal-role').modal('hide');
                            table.ajax.reload(null, false);
                            Toastify({
                                text: response.message,
                                duration: 3000,
                                close: true,
                                gravity: "top",
                                position: "right",
                                style: { background: "linear-gradient(to right, #00b09b, #96c93d)" }
                            }).showToast();
                        },
                        error: function (xhr) {
                            var msg = xhr.responseJSON?.error || xhr.responseJSON?.message || 'Terjadi kesalahan';
                            Toastify({
                                text: msg,
                                duration: 3000,
                                close: true,
                                gravity: "top",
                                position: "right",
                                style: { background: "linear-gradient(to right, #e74c3c, #c0392b)" }
                            }).showToast();
                        },
                        complete: function () {
                            $btn.prop('disabled', false);
                            $spinner.addClass('d-none');
                        }
                    });
                });
            @endif

            @if($isSuperAdmin || $isAdmin)
                var csrf = document.querySelector('meta[name="csrf-token"]').getAttribute('content');

                function toast(text, ok) {
                    Toastify({
                        text: text, duration: 4000, close: true, gravity: "top", position: "right",
                        style: { background: ok ? "linear-gradient(to right, #00b09b, #96c93d)" : "linear-gradient(to right, #e74c3c, #c0392b)" }
                    }).showToast();
                }

                // POST JSON ke aksi user; menampilkan pesan dari server dan memuat ulang tabel.
                function aksiUser(url, method) {
                    return fetch(url, {
                        method: method || 'POST',
                        headers: { 'X-CSRF-TOKEN': csrf, 'Accept': 'application/json', 'X-Requested-With': 'XMLHttpRequest' },
                    }).then(function (res) {
                        return res.json().catch(function () { return {}; }).then(function (body) {
                            return { ok: res.ok, body: body };
                        });
                    });
                }

                function jalankan(url, konfirmasi) {
                    if (konfirmasi && !confirm(konfirmasi)) { return; }
                    aksiUser(url).then(function (r) {
                        toast(r.body.message || r.body.error || (r.ok ? 'Berhasil.' : 'Terjadi kesalahan.'), r.ok);
                        table.ajax.reload(null, false);
                    }).catch(function () { toast('Terjadi kesalahan jaringan.', false); });
                }

                function tampilkanLink(judul, nama, r) {
                    if (!r.ok) { toast(r.body.message || r.body.error || 'Gagal membuat link.', false); return; }
                    $('#action-link-title').text(judul);
                    $('#action-link-name').text('— ' + nama);
                    var mnt = r.body.expires_in_minutes || 60;
                    $('#action-link-expire').text(mnt >= 120 ? Math.round(mnt / 60) + ' jam' : mnt + ' menit');
                    $('#action-link-url').val(r.body.url);
                    $('#modal-action-link').modal('show');
                }

                // Kirim link reset password ke email pemilik akun (admin tidak membuat/melihat password).
                $('body').on('click', '.btn-send-reset', function () {
                    var id = $(this).data('id'), nama = $(this).data('name');
                    jalankan('/admin/user/' + id + '/send-reset-link',
                        'Kirim link reset password ke ' + nama + '? Link berlaku 60 menit; link reset sebelumnya tidak berlaku lagi.');
                });
                $('body').on('click', '.btn-reset-link', function () {
                    var id = $(this).data('id'), nama = $(this).data('name');
                    if (!confirm('Buat link reset untuk ' + nama + '? Link sebelumnya tidak berlaku lagi dan hanya tampil sekali.')) { return; }
                    aksiUser('/admin/user/' + id + '/copy-reset-link').then(function (r) {
                        tampilkanLink('Link Reset Password', nama, r);
                    }).catch(function () { toast('Terjadi kesalahan jaringan.', false); });
                });
                $('#btn-copy-action-link').on('click', function () {
                    var el = document.getElementById('action-link-url');
                    el.select();
                    (navigator.clipboard ? navigator.clipboard.writeText(el.value) : Promise.resolve(document.execCommand('copy')))
                        .then(function () { toast('Link disalin.', true); });
                });
                // Link tidak tersisa di DOM setelah modal ditutup.
                $('#modal-action-link').on('hidden.bs.modal', function () { $('#action-link-url').val(''); });
            @endif

            @if($isSuperAdmin)
                $('body').on('click', '.btn-suspend-user', function () {
                    var id = $(this).data('id'), nama = $(this).data('name');
                    jalankan('/admin/user/' + id + '/suspend',
                        'Suspend akun ' + nama + '? Ia tidak bisa login dan sesinya langsung terputus. Data tetap tersimpan.');
                });
                $('body').on('click', '.btn-activate-user', function () {
                    var id = $(this).data('id'), nama = $(this).data('name');
                    jalankan('/admin/user/' + id + '/activate', 'Aktifkan kembali akun ' + nama + '?');
                });
                $('body').on('click', '.btn-resend-invitation', function () {
                    var id = $(this).data('id'), nama = $(this).data('name');
                    jalankan('/admin/user/' + id + '/resend-invitation', 'Kirim ulang undangan ke ' + nama + '? Link undangan sebelumnya tidak berlaku lagi.');
                });
                $('body').on('click', '.btn-invitation-link', function () {
                    var id = $(this).data('id'), nama = $(this).data('name');
                    if (!confirm('Buat link undangan untuk ' + nama + '? Link sebelumnya tidak berlaku lagi dan hanya tampil sekali.')) { return; }
                    aksiUser('/admin/user/' + id + '/invitation-link').then(function (r) {
                        tampilkanLink('Link Undangan', nama, r);
                    }).catch(function () { toast('Terjadi kesalahan jaringan.', false); });
                });

                window.deleteUser = function (id) {
                    if (!confirm('Hapus permanen user ini? Hanya akun tanpa riwayat data yang bisa dihapus; selain itu gunakan Suspend.')) { return; }
                    aksiUser('/admin/user/' + id, 'DELETE').then(function (r) {
                        toast(r.body.message || r.body.error || (r.ok ? 'Berhasil dihapus.' : 'Gagal menghapus.'), r.ok);
                        table.ajax.reload(null, false);
                    }).catch(function () { toast('Terjadi kesalahan jaringan.', false); });
                };
            @endif
                                    });


        $('body').on('click', '#btn-edit-post', function () {

            let id = $(this).data('id');

            //fetch detail post with ajax
            $.ajax({
                url: `/admin/user/${id}/edit`,
                type: "GET",
                cache: false,
                success: function (response) {

                    //fill data to form
                    $('#formEdit').attr('action', `/admin/user/${response.data.id}`)
                    $('#edit_name').val(response.data.name);
                    $('#edit_email').val(response.data.email);

                    //open modal
                    $('#modal-edit').modal('show');
                }
            });
        });


        document.addEventListener('DOMContentLoaded', function () {
            if ("{{ session('success') }}") {
                Toastify({
                    text: "{{ session('success') }}",
                    duration: 3000,
                    close: true,
                    gravity: "top",
                    position: "right",
                }).showToast();
            }
            if ("{{ session('error') }}") {
                Toastify({
                    text: "{{ session('error') }}",
                    duration: 3000,
                    close: true,
                    gravity: "top",
                    position: "right",
                    style: { background: "linear-gradient(to right, #e74c3c, #c0392b)" }
                }).showToast();
            }
            @if ($errors->any())
                @foreach ($errors->all() as $error)
                    Toastify({
                        text: "{{ $error }}",
                        duration: 5000,
                        close: true,
                        gravity: "top",
                        position: "right",
                        style: { background: "linear-gradient(to right, #e74c3c, #c0392b)" }
                    }).showToast();
                @endforeach
            @endif
                                    });

    </script>
@endsection