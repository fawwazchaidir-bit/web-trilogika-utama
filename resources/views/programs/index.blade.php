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
    
    /* Filter Section */
    .filter-section {
        background: #f8f9fa;
        border-radius: 8px;
        padding: 1rem 1.25rem;
        margin-bottom: 1.5rem;
    }
    
    body.theme-dark .filter-section {
        background: #2c3e50;
    }
    
    .filter-section .form-label {
        font-size: 0.8rem;
        font-weight: 600;
        margin-bottom: 0.3rem;
        color: #6c757d;
    }
    
    .filter-section .form-select {
        border-radius: 6px;
        font-size: 0.9rem;
    }
    
    .filter-section .btn {
        border-radius: 6px;
        font-size: 0.9rem;
    }
    
    /* Table Improvements */
    #dataTable img {
        border-radius: 6px;
        object-fit: cover;
    }
    
    #dataTable .badge {
        font-size: 0.75rem;
    }
    
    #dataTable td {
        vertical-align: middle;
    }
    
    /* Action Buttons */
    .btn-action-group .btn {
        margin-right: 0.25rem;
    }
    
    .btn-action-group .btn:last-child {
        margin-right: 0;
    }
</style>
@endsection
@section('content')

<div class="row justify-content-center">
    <div class="col-md-12">
        <div class="card">
            <div class="card-header pb-0">
                <div class="d-flex justify-content-between align-items-center">
                    <h4 class="mb-0">Data Program</h4>
                    <a href="{{ route('admin.program.create') }}" class="btn btn-primary">
                        <i class="bi bi-plus-lg me-1"></i> Tambah Program
                    </a>
                </div>
                <hr>
            </div>

            <div class="card-body pt-0">
                <!-- Filter Section -->
                <div class="filter-section">
                    <div class="row g-3 align-items-end">
                        <div class="col-md-4">
                            <label class="form-label">Filter Status</label>
                            <select class="form-select" id="filterStatus">
                                <option value="">Semua Status</option>
                                <option value="active">Active</option>
                                <option value="inactive">Inactive</option>
                            </select>
                        </div>
                        <div class="col-md-4">
                            <label class="form-label">Filter Kategori</label>
                            <select class="form-select" id="filterCategory">
                                <option value="">Semua Kategori</option>
                                @foreach($categories ?? [] as $cat)
                                    <optgroup label="{{ $cat->name }}">
                                        @foreach($cat->children as $child)
                                            <option value="{{ $child->id }}">{{ $child->name }}</option>
                                        @endforeach
                                    </optgroup>
                                @endforeach
                            </select>
                        </div>
                        <div class="col-md-4">
                            <div class="d-flex gap-2">
                                <button type="button" class="btn btn-primary flex-grow-1" id="btnApplyFilter">
                                    <i class="bi bi-funnel-fill me-1"></i> Terapkan
                                </button>
                                <button type="button" class="btn btn-outline-secondary" id="btnResetFilter">
                                    <i class="bi bi-arrow-counterclockwise"></i>
                                </button>
                            </div>
                        </div>
                    </div>
                </div>

                <!-- DataTable -->
                <div class="table-responsive">
                    <table id="dataTable" class="table table-striped table-hover" cellspacing="0" width="100%" data-base-url="{{ asset('image/program/')}}">
                        <thead class="table-light">
                            <tr>
                                <th width="5%">No</th>
                                <th width="35%">Nama Program</th>
                                <th width="12%">Tanggal</th>
                                <th width="15%">Jadwal</th>
                                <th width="10%">Status</th>
                                <th width="12%">Gambar</th>
                                <th width="11%">Aksi</th>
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
<script src="https://cdn.datatables.net/1.10.16/js/jquery.dataTables.min.js"></script>
<script src="{{asset('mazer')}}/assets/extensions/datatables.net-bs5/js/dataTables.bootstrap5.min.js"></script>
<script>
    let dataTable;
    
    $(document).ready(function() {
        let baseUrl = $('#dataTable').data('base-url');
        
        dataTable = $('#dataTable').DataTable({
            processing: true,
            serverSide: true, // paging, pencarian, dan sorting dikerjakan di SQL
            language: {
                processing: '<div class="spinner-border spinner-border-sm text-primary" role="status"><span class="visually-hidden">Loading...</span></div> Memuat...',
                search: 'Cari:',
                lengthMenu: 'Tampilkan _MENU_ data',
                info: 'Menampilkan _START_ - _END_ dari _TOTAL_ data',
                infoEmpty: 'Tidak ada data',
                infoFiltered: '(difilter dari _MAX_ total data)',
                zeroRecords: 'Data tidak ditemukan',
                emptyTable: 'Tidak ada data tersedia',
                paginate: {
                    first: 'Awal',
                    previous: 'Sebelumnya',
                    next: 'Selanjutnya',
                    last: 'Akhir'
                }
            },
            ajax: {
                url: "{{ route('admin.program.index') }}",
                data: function(d) {
                    d.status = $('#filterStatus').val();
                    d.category_id = $('#filterCategory').val();
                }
            },
            columns: [
                {
                    data: 'DT_RowIndex',
                    name: 'DT_RowIndex',
                    orderable: false,
                    searchable: false,
                    className: 'text-center'
                },
                {
                    data: 'title',
                    name: 'title'
                },
                {
                    data: 'created_at',
                    name: 'created_at',
                    className: 'text-center'
                },
                {
                    data: 'jadwal_info',
                    name: 'jadwal_info',
                    orderable: false,
                    searchable: false,
                    className: 'text-center'
                },
                {
                    data: 'status',
                    name: 'status',
                    className: 'text-center'
                },
                {
                    data: 'image',
                    name: 'image',
                    orderable: false,
                    searchable: false,
                    className: 'text-center',
                    render: function(data) {
                        return '<img src="' + baseUrl + '/' + data + '" width="80" height="50" style="object-fit: cover;"/>';
                    }
                },
                {
                    data: 'action',
                    name: 'action',
                    orderable: false,
                    searchable: false,
                    className: 'text-center'
                },
            ]
        });

        // Apply Filter
        $('#btnApplyFilter').on('click', function() {
            dataTable.ajax.reload();
        });

        // Reset Filter
        $('#btnResetFilter').on('click', function() {
            $('#filterStatus').val('');
            $('#filterCategory').val('');
            dataTable.ajax.reload();
        });

        // Filter on change
        $('#filterStatus, #filterCategory').on('change', function() {
            dataTable.ajax.reload();
        });
    });

    // Toast notification
    document.addEventListener('DOMContentLoaded', function() {
        @if(session('success'))
            Toastify({
                text: "{{ session('success') }}",
                duration: 3000,
                close: true,
                gravity: "top",
                position: "right",
                backgroundColor: "#198754"
            }).showToast();
        @endif
    });

    // Delete Program
    function deleteProgram(postId) {
        if (confirm('Apakah Anda yakin ingin menghapus program ini?')) {
            fetch('/admin/program/' + postId, {
                method: 'DELETE',
                headers: {
                    'X-CSRF-TOKEN': document.querySelector('meta[name="csrf-token"]').getAttribute('content'),
                },
            })
            .then(response => {
                if (response.ok) {
                    dataTable.ajax.reload();
                    Toastify({
                        text: "Program berhasil dihapus",
                        duration: 3000,
                        close: true,
                        gravity: "top",
                        position: "right",
                        backgroundColor: "#198754"
                    }).showToast();
                } else {
                    Toastify({
                        text: "Gagal menghapus program",
                        duration: 3000,
                        close: true,
                        gravity: "top",
                        position: "right",
                        backgroundColor: "#dc3545"
                    }).showToast();
                }
            })
            .catch(error => {
                console.error(error);
            });
        }
    }
</script>
@endsection
