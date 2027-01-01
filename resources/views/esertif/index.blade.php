@extends('layouts.admin.main')

@section('title', 'Manajemen E-Sertifikat')

@section('style')
    <link rel="stylesheet" href="https://cdn.datatables.net/1.13.7/css/dataTables.bootstrap5.min.css">
    <style>
        /* === AKSI COLUMN FIX === */
        .td-aksi {
            width: 220px;
            min-width: 220px;
            white-space: nowrap;
        }

        /* === BATASI TEKS PANJANG === */
        .text-truncate-2 {
            max-width: 320px;
            white-space: nowrap;
            overflow: hidden;
            text-overflow: ellipsis;
        }

        /* Optional hover tooltip feel */
        .text-truncate-2:hover {
            cursor: help;
        }

        /* disable button */
        .btn-disabled {
            pointer-events: none;
            opacity: 0.5;
        }
    </style>
@endsection

@section('content')

    <div class="page-heading">
        <section class="section">
            <div class="card">
                <div class="card-header">
                    <h3>Daftar Sertifikat</h3>
                    <hr style="border: 2px solid #94bde9;">
                    <a href="{{ route('admin.esertif.create') }}" class="btn btn-primary">
                        <i class="bi bi-plus-circle"></i> Buat Sertifikat
                    </a>
                </div>
                <div class="card-body">
                    @if (session('success'))
                        <div class="alert alert-success alert-dismissible fade show" role="alert">
                            {{ session('success') }}
                            <button type="button" class="btn-close" data-bs-dismiss="alert" aria-label="Close"></button>
                        </div>
                    @endif

                    @if (session('error'))
                        <div class="alert alert-danger alert-dismissible fade show" role="alert">
                            {{ session('error') }}
                            <button type="button" class="btn-close" data-bs-dismiss="alert" aria-label="Close"></button>
                        </div>
                    @endif

                    <div class="table-responsive">
                        <table class="table table-hover" id="table-sertifikat">
                            <thead>
                                <tr>
                                    <th>No</th>
                                    <th>No. Sertifikat</th>
                                    <th>Nama Peserta</th>
                                    <th>Schema</th>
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
        </section>
    </div>
@endsection

@section('script')
    <script src="https://cdn.datatables.net/1.13.7/js/jquery.dataTables.min.js"></script>
    <script src="https://cdn.datatables.net/1.13.7/js/dataTables.bootstrap5.min.js"></script>
    <script>
        $(document).ready(function () {
            $('#table-sertifikat').DataTable({
                processing: true,
                serverSide: true,
                ajax: "{{ route('admin.esertif.index') }}",
                columns: [{
                    data: 'DT_RowIndex',
                    name: 'DT_RowIndex',
                    orderable: false,
                    searchable: false
                },
                {
                    data: 'no_sertifikat',
                    name: 'no_sertifikat'
                },
                {
                    data: 'peserta_nama',
                    name: 'peserta.nama'
                },
                {
                    data: 'schema_judul',
                    name: 'schema.judul'
                },
                {
                    data: 'status',
                    name: 'status',
                    className: 'text-center'
                },
                {
                    data: 'action',
                    name: 'action',
                    orderable: false,
                    searchable: false,
                    className: 'td-aksi'
                },
                ],
                order: [
                    // Default: No. Sertifikat menurun. Draft pengajuan (belum bernomor) tetap tampil paling atas:
                    // ditegakkan server lewat App\Support\UrutanDaftarSertifikat.
                    [1, 'desc']
                ]
            });
        });
    </script>
@endsection