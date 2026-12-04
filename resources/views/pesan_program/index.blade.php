@extends('layouts.admin.main')

@section('meta')
    <meta name="csrf-token" content="{{ csrf_token() }}">
@endsection

@section('style')
    <link rel="stylesheet" href="{{asset('mazer')}}/assets/extensions/datatables.net-bs5/css/dataTables.bootstrap5.min.css">
    <link rel="stylesheet" href="{{asset('mazer')}}/assets/compiled/css/table-datatable-jquery.css">
    <style>
        body.theme-dark p {
            margin-bottom: 0rem;
            margin-top: 0;
        }

        .btn-konfirmasi {
            background-color: #6c757d;
            /* Default color */
        }

        .btn-konfirmasi.active {
            background-color: #28a745;
            /* Green color */
            border-color: #28a745;
        }
    </style>
@endsection

@section('content')
    <div class="row justify-content-center">
        <div class="col-md-12">
            <div class="card">
                <div class="card-header">
                    <h3>Data Pendaftaran Langsung (PBK)</h3>
                    <hr style="border: 2px solid #94bde9;">
                    <div class="row mb-3">
                        <div class="col-md-3">
                            <select id="filter-lms-type" class="form-select">
                                <option value="">Semua Tipe Program</option>
                                <option value="lms">LMS</option>
                                <option value="non_lms">Non-LMS</option>
                            </select>
                        </div>
                        <div class="col-md-9 text-end">
                            <button type="button" class="btn btn-primary block" data-bs-toggle="modal"
                                data-bs-target="#default">
                                Export Excel
                            </button>
                        </div>
                    </div>
                </div>
                <div class="card-body">
                    <table id="tbl_list" class="table table-striped" cellspacing="0" width="100%">
                        <thead>
                            <tr>
                                <th>No</th>
                                <th>Nama</th>
                                <th>Tanggal</th>
                                <th>Program</th>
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


    <!--Basic Modal -->
    <div class="modal fade text-left" id="default" tabindex="-1" role="dialog" aria-labelledby="myModalLabel1"
        aria-hidden="true">
        <div class="modal-dialog modal-dialog-scrollable" role="document">
            <form action="{{ route('admin.pesan-program.export') }}" method="POST">
                @csrf
                <div class="modal-content">
                    <div class="modal-header">
                        <h5 class="modal-title" id="myModalLabel1">Date Range Filter</h5>
                        <button type="button" class="close rounded-pill" data-bs-dismiss="modal" aria-label="Close">
                            <i data-feather="x"></i>
                        </button>
                    </div>
                    <div class="modal-body">
                        <div class="form-group">
                            <label for="start_date">Start Date</label>
                            <input type="date" name="start_date" class="form-control" id="start_date" required>
                        </div>
                        <div class="form-group">
                            <label for="end_date">End Date</label>
                            <input type="date" name="end_date" class="form-control" id="end_date" required>
                        </div>
                    </div>
                    <div class="modal-footer">
                        <button type="button" class="btn" data-bs-dismiss="modal">
                            <i class="bx bx-x d-block d-sm-none"></i>
                            <span class="d-none d-sm-block">Close</span>
                        </button>
                        <button type="submit" name="submit" class="btn btn-primary ms-1" data-bs-dismiss="modal">
                            <i class="bx bx-check d-block d-sm-none"></i>
                            <span class="d-none d-sm-block">Export</span>
                        </button>
                    </div>
            </form>
        </div>
    </div>
    </div>
    {{-- end modal --}}

    {{-- Alumni Credential Modal --}}
    <div class="modal fade" id="alumniCredentialModal" tabindex="-1" aria-labelledby="alumniCredentialModalLabel" aria-hidden="true">
        <div class="modal-dialog">
            <div class="modal-content">
                <div class="modal-header bg-success text-white">
                    <h5 class="modal-title" id="alumniCredentialModalLabel">
                        <i class="bi bi-mortarboard-fill me-2"></i>Alumni Berhasil Dibuat!
                    </h5>
                    <button type="button" class="btn-close btn-close-white" data-bs-dismiss="modal" aria-label="Close"></button>
                </div>
                <div class="modal-body">
                    <div class="alert alert-warning">
                        <i class="bi bi-exclamation-triangle-fill me-2"></i>
                        <strong>Penting!</strong> Simpan kredensial ini. Password hanya ditampilkan sekali.
                    </div>
                    <div class="mb-3">
                        <label class="form-label fw-bold"><i class="bi bi-envelope me-1"></i>Email</label>
                        <div class="input-group">
                            <input type="text" class="form-control" id="alumni-cred-email" readonly>
                            <button class="btn btn-outline-primary" type="button" onclick="copyAlumniField('alumni-cred-email', this)">
                                <i class="bi bi-clipboard"></i> Copy
                            </button>
                        </div>
                    </div>
                    <div class="mb-3">
                        <label class="form-label fw-bold"><i class="bi bi-key me-1"></i>Password</label>
                        <div class="input-group">
                            <input type="text" class="form-control" id="alumni-cred-password" readonly>
                            <button class="btn btn-outline-primary" type="button" onclick="copyAlumniField('alumni-cred-password', this)">
                                <i class="bi bi-clipboard"></i> Copy
                            </button>
                        </div>
                    </div>
                    <hr>
                    <button class="btn btn-primary w-100" type="button" onclick="copyAllAlumniCredentials()">
                        <i class="bi bi-clipboard-check me-1"></i> Copy Semua
                    </button>
                </div>
                <div class="modal-footer">
                    <button type="button" class="btn btn-secondary" data-bs-dismiss="modal">Tutup</button>
                </div>
            </div>
        </div>
    </div>

    <script>
        function copyAlumniField(elementId, btn) {
            const input = document.getElementById(elementId);
            navigator.clipboard.writeText(input.value).then(() => {
                btn.innerHTML = '<i class="bi bi-check-lg"></i> Copied!';
                btn.classList.remove('btn-outline-primary');
                btn.classList.add('btn-success');
                setTimeout(() => {
                    btn.innerHTML = '<i class="bi bi-clipboard"></i> Copy';
                    btn.classList.remove('btn-success');
                    btn.classList.add('btn-outline-primary');
                }, 2000);
            });
        }

        function copyAllAlumniCredentials() {
            const email = document.getElementById('alumni-cred-email').value;
            const password = document.getElementById('alumni-cred-password').value;
            const text = 'Akun Alumni Trilogika Edutama\n\nEmail: ' + email + '\nPassword: ' + password + '\n\nSilakan login di: {{ url('/login') }}';
            navigator.clipboard.writeText(text).then(() => {
                Toastify({ text: 'Kredensial berhasil dicopy!', duration: 3000, close: true, gravity: "top", position: "right", style: { background: "#28a745" } }).showToast();
            });
        }
    </script>
@endsection

@section('script')
    <script src="https://cdn.datatables.net/1.10.16/js/jquery.dataTables.min.js"></script>
    <script src="{{asset('mazer')}}/assets/extensions/datatables.net-bs5/js/dataTables.bootstrap5.min.js"></script>
    <script>
        $(document).ready(function () {
            var table = $('#tbl_list').DataTable({
                processing: true,
                serverSide: true, // paging, pencarian, dan sorting dikerjakan di SQL
                ordering: true,
                ajax: {
                    url: '{{ url()->current() }}',
                    data: function (d) {
                        d.lms_type = $('#filter-lms-type').val();
                    }
                },
                pageLength: 10,

                columns: [{
                    data: "DT_RowIndex",
                    orderable: false,
                    searchable: false
                },
                {
                    data: 'nama'
                },
                {
                    data: 'created_at'
                },
                {
                    data: 'program.title',
                },
                {
                    data: 'status',
                    className: 'status-column',
                    render: function (data, type, row) {
                        return `
                                <div class="d-flex flex-column gap-1">
                                    <div class="d-flex gap-1 align-items-center">
                                        ${row.tipe_lms}
                                        ${data}
                                    </div>
                                    <div>${row.jadwal}</div>
                                </div>
                            `;
                    }
                },
                {
                    data: 'action',
                    orderable: false,
                    searchable: false
                },
                ],

                paging: true,
            });

            // Reload table when filter changes
            $('#filter-lms-type').on('change', function () {
                table.ajax.reload();
            });

            // Handler untuk tombol export ke peserta
            $('#tbl_list tbody').on('click', '.export-to-peserta', function (e) {
                e.preventDefault();
                var id = $(this).data('id');
                if (!confirm('Export data pendaftar ini ke tabel peserta?')) return;

                $.ajax({
                    url: '{{ route("admin.pesan-program.export-to-peserta", [":id"]) }}'.replace(':id', id),
                    type: 'POST',
                    headers: {
                        'X-CSRF-TOKEN': $('meta[name="csrf-token"]').attr('content')
                    },
                    success: function (response) {
                        if (response.success) {
                            Toastify({ text: response.message, duration: 3000, close: true, gravity: "top", position: "right" }).showToast();
                            table.ajax.reload(null, false);
                        } else {
                            Toastify({ text: response.message || 'Gagal export', duration: 3000, close: true, gravity: "top", position: "right" }).showToast();
                        }
                    },
                    error: function (xhr) {
                        var msg = 'Terjadi kesalahan saat mengekspor.';
                        if (xhr.responseJSON && xhr.responseJSON.message) msg = xhr.responseJSON.message;
                        Toastify({ text: msg, duration: 4000, close: true, gravity: "top", position: "right" }).showToast();
                    }
                });
            });

            // Handler untuk tombol promote to alumni
            $('#tbl_list tbody').on('click', '.promote-to-alumni', function (e) {
                e.preventDefault();
                var id = $(this).data('id');
                if (!confirm('Jadikan peserta ini sebagai Alumni? Akun user akan dibuat/diaktifkan.')) return;

                $.ajax({
                    url: '{{ route("admin.pesan-program.promote-to-alumni", [":id"]) }}'.replace(':id', id),
                    type: 'POST',
                    headers: {
                        'X-CSRF-TOKEN': $('meta[name="csrf-token"]').attr('content')
                    },
                    success: function (response) {
                        if (response.success) {
                            // Show modal with credentials if password available
                            if (response.password && response.email) {
                                $('#alumni-cred-email').val(response.email);
                                $('#alumni-cred-password').val(response.password);
                                $('#alumniCredentialModal').modal('show');
                            } else {
                                Toastify({ text: response.message, duration: 5000, close: true, gravity: "top", position: "right", style: { background: "#28a745" } }).showToast();
                            }
                            table.ajax.reload(null, false);
                        } else {
                            Toastify({ text: response.message || 'Gagal mempromosikan ke alumni', duration: 3000, close: true, gravity: "top", position: "right" }).showToast();
                        }
                    },
                    error: function (xhr) {
                        var msg = 'Terjadi kesalahan saat mempromosikan.';
                        if (xhr.responseJSON && xhr.responseJSON.message) msg = xhr.responseJSON.message;
                        Toastify({ text: msg, duration: 4000, close: true, gravity: "top", position: "right" }).showToast();
                    }
                });
            });

            // Event listener untuk tombol konfirmasi
            $(document).on('click', '.btn-konfirmasi', function (event) {
                event.preventDefault(); // Prevent default action if necessary
                $(this).toggleClass('active');
            });

            // Event listener dengan delegasi untuk tombol updateStatusBtn
            $('#tbl_list tbody').on('click', '.updateStatusBtn', function (event) {
                event.preventDefault(); // Mencegah tindakan default dari link
                var id = $(this).data('id');

                // Kirim permintaan AJAX untuk memperbarui status
                $.ajax({
                    url: '{{ route("admin.pesan-program.update-status", ":id") }}'.replace(':id', id),
                    type: 'POST',
                    headers: {
                        'X-CSRF-TOKEN': '{{ csrf_token() }}',
                    },
                    data: {
                        _method: 'PATCH' // Menggunakan metode PUT
                    },
                    success: function (response) {
                        // Toggle kelas-kelas untuk tombol
                        $(this).toggleClass('btn-success btn-secondary');
                        // Toggle ikon tombol
                        $(this).find('i').toggleClass('bi-check-square bi-square');
                        $(this)
                            .closest('tr')
                            .find('.status-column')
                            .text(function (i, text) {
                                return text === 'paid' ? 'unpaid' : 'paid'
                            });

                        // Tampilkan pesan sukses atau perbarui tampilan jika perlu

                    }.bind(this), // Mengikat konteks klik tombol
                    error: function (xhr, status, error) {
                        console.error('There has been a problem with your AJAX request:', error);
                    }
                });
            });

        });

        $('body').on('click', '#btn-edit', function () {
            let id = $(this).data('id');
            // fetch detail post with ajax
            $.ajax({
                url: `/admin/pesan-program/${id}`,
                type: "GET",
                cache: false,
                success: function (response) {
                    //fill data to form
                    $('#nama_edit').val(response.data.nama);
                    $('#email_edit').val(response.data.email);
                    $('#tempat_lahir_edit').val(response.data.tempat_lahir);
                    $('#tgl_lahir_edit').val(response.data.tgl_lahir);
                    $('#no_hp_edit').val(response.data.no_hp);
                    $('#alamat_edit').val(response.data.alamat);
                    $('#pendidikan_edit').val(response.data.pendidikan);
                    $('#nama_sekolah_edit').val(response.data.nama_sekolah);
                    $('#program_edit').val(response.data.program);
                    $('#harga_edit').val(response.data.harga);
                    $('#status_edit').val(response.data.status);
                    $('#formEdit').attr('action', `/admin/pesan-program/${response.data.id}`);

                    //open modal
                    $('#modal-edit').modal('show');
                }
            });
        });

        document.addEventListener('DOMContentLoaded', function () {
            if ("{{session('success')}}") {
                Toastify({
                    text: "{{ session('success') }}",
                    duration: 3000, // Durasi toast dalam milidetik
                    close: true, // Menampilkan tombol tutup
                    gravity: "top", // Posisi toast (top, center, bottom)
                    position: "right", // Posisi horizontal toast (left, center, right)
                }).showToast();
            }
        });

        function deletePost(postId) {
            if (confirm('Apakah Anda yakin ingin menghapus posting ini?')) {
                fetch('/admin/pesan-program/' + postId, {
                    method: 'DELETE',
                    headers: {
                        'X-CSRF-TOKEN': document.querySelector('meta[name="csrf-token"]').getAttribute('content'),
                    },
                })
                    .then(response => {
                        if (response.ok) {
                            console.log(response);
                        } else {
                            console.error('Terjadi kesalahan:', response.statusText);
                        }
                    })
                    .catch(error => {
                        console.error(error);
                    });
            }
            location.reload();
        }
    </script>
@endsection