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
    {{-- Peringatan sesudah aksi (mis. pesanan dibatalkan padahal sudah menerima uang) tidak boleh hilang seperti toast --}}
    @include('pesan_program.partials.flash-pembayaran')
    <div class="row justify-content-center">
        <div class="col-md-12">
            <div class="card">
                <div class="card-header">
                    <h3>Data Pendaftaran Langsung (PBK)</h3>
                    <hr style="border: 2px solid #94bde9;">
                    <div class="row mb-3 g-2 align-items-center">
                        <div class="col-md-3">
                            <label for="filter-lms-type" class="visually-hidden">Tipe program</label>
                            <select id="filter-lms-type" class="form-select">
                                <option value="">Semua Tipe Program</option>
                                <option value="lms">LMS</option>
                                <option value="non_lms">Non-LMS</option>
                            </select>
                        </div>
                        <div class="col-md-3">
                            {{-- Sumber pendaftaran: Online = lewat Midtrans (termasuk gratis dan data lama), Manual = diinput admin.
                                 Kartu Belum bayar (manual) di dasbor menautkan ke sini dengan ?sumber=manual&belum_bayar=1 --}}
                            <label for="filter-sumber" class="visually-hidden">Sumber pendaftaran</label>
                            <select id="filter-sumber" class="form-select">
                                <option value="">Semua Sumber</option>
                                <option value="online" @selected(request('sumber') === 'online')>Online (Midtrans)</option>
                                <option value="manual" @selected(request('sumber') === 'manual')>Manual</option>
                            </select>
                        </div>
                        <div class="col-md-6 d-flex flex-wrap gap-2 justify-content-md-end">
                            <a href="{{ route('admin.pesan-program.create') }}" class="btn btn-primary">
                                <i class="bi bi-plus-lg"></i> Tambah Pendaftar Manual
                            </a>
                            <button type="button" class="btn btn-primary block" data-bs-toggle="modal"
                                data-bs-target="#default">
                                Export Excel
                            </button>
                        </div>
                        <div class="col-12 d-flex flex-wrap gap-3">
                            {{-- Kartu Piutang DP di dasbor menautkan ke halaman ini dengan ?ada_sisa=1 --}}
                            <div class="form-check">
                                <input class="form-check-input" type="checkbox" id="filter-ada-sisa" value="1" @checked(request()->boolean('ada_sisa'))>
                                <label class="form-check-label" for="filter-ada-sisa">Ada sisa tagihan</label>
                            </div>
                            <div class="form-check">
                                <input class="form-check-input" type="checkbox" id="filter-belum-bayar" value="1" @checked(request()->boolean('belum_bayar'))>
                                <label class="form-check-label" for="filter-belum-bayar">Belum bayar</label>
                            </div>
                            @if ($fmsTampil ?? false)
                                {{-- Status sinkron invoice otomatis ke FMS; ?fms=perlu_tindakan menautkan ke baris yang menunggu admin --}}
                                <div class="d-flex align-items-center gap-2">
                                    <label for="filter-fms" class="form-check-label mb-0">Status FMS</label>
                                    <select id="filter-fms" class="form-select form-select-sm w-auto">
                                        <option value="">Semua</option>
                                        @foreach (\App\Services\Fms\FmsTampilan::FILTER as $nilai => $label)
                                            <option value="{{ $nilai }}" @selected(request('fms') === $nilai)>{{ $label }}</option>
                                        @endforeach
                                    </select>
                                </div>
                            @endif
                        </div>
                    </div>
                </div>
                <div class="card-body">
                    {{-- Kolom Dibayar / Tagihan melebarkan tabel: tanpa pembungkus ini tombol Aksi keluar dari kartu dan halaman bergulir menyamping --}}
                    <div class="table-responsive">
                        <table id="tbl_list" class="table table-striped" cellspacing="0" width="100%">
                            <thead>
                                <tr>
                                    <th>No</th>
                                    <th>Nama</th>
                                    <th>Tanggal</th>
                                    <th>Program</th>
                                    <th>Dibayar / Tagihan</th>
                                    <th>Status</th>
                                    @if ($fmsTampil ?? false)
                                        <th>FMS</th>
                                    @endif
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

    {{-- Modal hasil promosi alumni baru (undangan atur password; tanpa password) --}}
    @include('pesan_program.partials.alumni-undangan-modal')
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
                        d.ada_sisa = $('#filter-ada-sisa').is(':checked') ? 1 : '';
                        d.sumber = $('#filter-sumber').val();
                        d.belum_bayar = $('#filter-belum-bayar').is(':checked') ? 1 : '';
                        @if ($fmsTampil ?? false)
                        d.fms = $('#filter-fms').val();
                        @endif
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
                    data: 'pembayaran',
                    orderable: false,
                    searchable: false
                },
                {
                    data: 'status',
                    className: 'status-column',
                    render: function (data, type, row) {
                        return `
                                <div class="d-flex flex-column gap-1">
                                    <div class="d-flex flex-wrap gap-1 align-items-center">
                                        ${row.tipe_lms}
                                        ${data}
                                    </div>
                                    <div>${row.jadwal}</div>
                                </div>
                            `;
                    }
                },
                @if ($fmsTampil ?? false)
                {
                    data: 'fms',
                    orderable: false,
                    searchable: false
                },
                @endif
                {
                    data: 'action',
                    orderable: false,
                    searchable: false
                },
                ],

                paging: true,
            });

            // Reload table when filter changes
            $('#filter-lms-type, #filter-ada-sisa, #filter-sumber, #filter-belum-bayar{{ ($fmsTampil ?? false) ? ', #filter-fms' : '' }}').on('change', function () {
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
                            // Akun baru: modal hasil undangan (email terkirim, atau link atur password bila email gagal)
                            if (response.akun_baru) {
                                tampilkanUndanganAlumni(response);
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
            // Pesanan yang sudah menerima uang membawa peringatan di tombolnya (data-peringatan-hapus).
            var tombol = document.querySelector('[data-hapus-id="' + postId + '"]');
            var peringatan = tombol ? tombol.getAttribute('data-peringatan-hapus') : null;
            var pesan = 'Apakah Anda yakin ingin menghapus posting ini?' + (peringatan ? '\n\n' + peringatan : '');
            if (!confirm(pesan)) return;

            // redirect: 'manual': balasan DELETE adalah redirect yang membawa flash (sukses dan peringatan "uang tetap di
            // omzet"). Bila fetch mengikutinya, GET daftar menghabiskan flash itu dan muat ulang di bawah tidak
            // menampilkannya. Muat ulang menunggu respons agar penghapusan pasti sudah diproses server.
            fetch('/admin/pesan-program/' + postId, {
                method: 'DELETE',
                redirect: 'manual',
                headers: {
                    'X-CSRF-TOKEN': document.querySelector('meta[name="csrf-token"]').getAttribute('content'),
                },
            })
                .then(function (response) {
                    if (!response.ok && response.type !== 'opaqueredirect') {
                        console.error('Terjadi kesalahan:', response.statusText);
                    }
                    location.reload();
                })
                .catch(function (error) {
                    console.error(error);
                    location.reload();
                });
        }
    </script>
@endsection