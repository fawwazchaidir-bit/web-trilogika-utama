@extends('layouts.admin.main')

@section('meta')
    <meta name="csrf-token" content="{{ csrf_token() }}">
@endsection

@section('style')
    <link rel="stylesheet" href="{{ asset('mazer') }}/assets/extensions/datatables.net-bs5/css/dataTables.bootstrap5.min.css">
    <link rel="stylesheet" href="{{ asset('mazer') }}/assets/compiled/css/table-datatable-jquery.css">
@endsection

@section('content')
    <div class="row justify-content-center">
        <div class="col-md-12">
            <div class="card">
                <div class="card-header">
                    <h3>Manajemen Kode Promo</h3>
                    <hr style="border: 2px solid #94bde9;">
                    <a href="{{ route('admin.promo-code.create') }}" class="btn btn-primary mb-3">
                        <i class="bi bi-plus-circle"></i> Tambah Kode Promo
                    </a>
                </div>
                <div class="card-body">
                    @if (session('success'))
                        <div class="alert alert-success alert-dismissible fade show" role="alert">
                            {{ session('success') }}
                            <button type="button" class="btn-close" data-bs-dismiss="alert"></button>
                        </div>
                    @endif

                    <div class="table-responsive">
                        <table class="table table-striped table-hover" id="tbl_promo">
                            <thead>
                                <tr>
                                    <th width="5%">No</th>
                                    <th>Kode</th>
                                    <th>Nama</th>
                                    <th>Nilai Diskon</th>
                                    <th>Expired</th>
                                    <th>Dipakai</th>
                                    <th>Status</th>
                                    <th>Dibuat Oleh</th>
                                    <th width="10%">Aksi</th>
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
@endsection

@section('script')
    <script src="https://cdn.datatables.net/1.13.7/js/jquery.dataTables.min.js"></script>
    <script src="{{ asset('mazer') }}/assets/extensions/datatables.net-bs5/js/dataTables.bootstrap5.min.js"></script>

    <script>
        (function() {
            const csrfToken = document.querySelector('meta[name="csrf-token"]').getAttribute('content');
            let table;

            function showToast(text, success = true) {
                Toastify({
                    text,
                    duration: 3000,
                    close: true,
                    gravity: "top",
                    position: "right",
                    backgroundColor: success ? "#4fbe87" : "#e74c3c",
                }).showToast();
            }

            function initDataTable() {
                table = $('#tbl_promo').DataTable({
                    processing: true,
                    serverSide: true,
                    ajax: {
                        url: "{{ route('admin.promo-code.index') }}",
                        type: 'GET'
                    },
                    columns: [
                        { data: 'DT_RowIndex', name: 'DT_RowIndex', orderable: false, searchable: false },
                        { data: 'code', name: 'code' },
                        { data: 'name', name: 'name' },
                        { data: 'value_formatted', name: 'value' },
                        { data: 'expiry_info', name: 'expired_at' },
                        { data: 'usage_info', name: 'used_count' },
                        { data: 'status_badge', name: 'is_active' },
                        { data: 'creator_name', name: 'creator.name' },
                        { data: 'action', name: 'action', orderable: false, searchable: false }
                    ],
                    language: {
                        search: "Cari:",
                        lengthMenu: "Tampilkan _MENU_ data",
                        info: "Menampilkan _START_ - _END_ dari _TOTAL_ data",
                        processing: "Memuat..."
                    }
                });
            }

            window.deletePromo = async function (id) {
                if (!confirm('Apakah Anda yakin ingin menghapus kode promo ini?')) return;
                try {
                    const res = await fetch(`{{ url('admin/promo-code') }}/${id}`, { 
                        method: 'DELETE',
                        headers: {
                            'X-CSRF-TOKEN': csrfToken,
                            'Accept': 'application/json',
                        }
                    });
                    const data = await res.json();
                    if (data.success) {
                        showToast(data.success, true);
                        if (table) table.ajax.reload();
                    } else {
                        showToast(data.message || 'Terjadi kesalahan', false);
                    }
                } catch (err) {
                    console.error(err);
                    showToast('Gagal menghapus kode promo', false);
                }
            };

            $(function () {
                initDataTable();
                @if (session('success'))
                    showToast("{{ session('success') }}", true);
                @endif
            });
        })();
    </script>
@endsection
