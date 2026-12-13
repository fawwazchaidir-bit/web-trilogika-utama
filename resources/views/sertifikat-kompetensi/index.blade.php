@extends('layouts.admin.main')

@section('title', 'Manajemen Sertifikat Kompetensi')

@section('style')
    <link rel="stylesheet" href="https://cdn.datatables.net/1.13.7/css/dataTables.bootstrap5.min.css">
    <style>
        /* === AKSI COLUMN FIX === */
        .td-aksi {
            width: 220px;
            min-width: 220px;
            white-space: nowrap;
        }

        .aksi-wrapper {
            display: flex;
            gap: 4px;
            flex-wrap: nowrap;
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
                    <h3>Daftar Sertifikat Kompetensi</h3>
                    <hr style="border: 2px solid #94bde9;">
                    <a href="{{ route('admin.sertifikat-kompetensi.create') }}" class="btn btn-primary">
                        <i class="bi bi-plus-circle"></i> Buat Sertifikat
                    </a>
                    <button type="button" class="btn btn-secondary ms-2" data-bs-toggle="modal" data-bs-target="#modalPengaturan">
                        <i class="bi bi-gear"></i> Pengaturan Penandatangan
                    </button>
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
                        <table class="table table-hover" id="table-sertifikat-kompetensi">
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

        <!-- Modal Pengaturan -->
        <div class="modal fade" id="modalPengaturan" tabindex="-1" aria-labelledby="modalPengaturanLabel" aria-hidden="true">
            <div class="modal-dialog">
                <div class="modal-content">
                    <form id="formPengaturan">
                        <div class="modal-header">
                            <h5 class="modal-title" id="modalPengaturanLabel">Pengaturan Penandatangan</h5>
                            <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
                        </div>
                        <div class="modal-body">
                            <div class="mb-3">
                                <label class="form-label">Nama Pejabat</label>
                                <input type="text" class="form-control" name="pejabat_nama" id="pejabat_nama" required>
                            </div>
                            <div class="mb-3">
                                <label class="form-label">Keterangan Instansi</label>
                                <input type="text" class="form-control" name="pejabat_instansi" id="pejabat_instansi" required>
                            </div>
                        </div>
                        <div class="modal-footer">
                            <button type="button" class="btn btn-secondary" data-bs-dismiss="modal">Tutup</button>
                            <button type="submit" class="btn btn-primary">Simpan Pengaturan</button>
                        </div>
                    </form>
                </div>
            </div>
        </div>

    </div>
@endsection

@section('script')
    <script src="https://cdn.datatables.net/1.13.7/js/jquery.dataTables.min.js"></script>
    <script src="https://cdn.datatables.net/1.13.7/js/dataTables.bootstrap5.min.js"></script>
    <script>
        $(document).ready(function () {
            $('#table-sertifikat-kompetensi').DataTable({
                processing: true,
                serverSide: true,
                ajax: "{{ route('admin.sertifikat-kompetensi.index') }}",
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

            // Load settings when modal is opened
            $('#modalPengaturan').on('show.bs.modal', function () {
                $.ajax({
                    url: "{{ route('admin.sertifikat-kompetensi.settings.get') }}",
                    method: 'GET',
                    success: function (res) {
                        $('#pejabat_nama').val(res.pejabat_nama);
                        $('#pejabat_instansi').val(res.pejabat_instansi);
                    }
                });
            });

            // Save settings
            $('#formPengaturan').on('submit', function (e) {
                e.preventDefault();
                let btn = $(this).find('button[type="submit"]');
                let originalText = btn.text();
                btn.prop('disabled', true).text('Menyimpan...');

                $.ajax({
                    url: "{{ route('admin.sertifikat-kompetensi.settings.save') }}",
                    method: 'POST',
                    data: $(this).serialize() + "&_token={{ csrf_token() }}",
                    success: function (res) {
                        if (res.success) {
                            alert(res.message);
                            $('#modalPengaturan').modal('hide');
                        }
                    },
                    error: function (xhr) {
                        alert('Gagal menyimpan pengaturan.');
                    },
                    complete: function () {
                        btn.prop('disabled', false).text(originalText);
                    }
                });
            });
        });
    </script>
@endsection