@extends('layouts.admin.main')

@section('title', 'Manajemen Surat')

@section('style')
    <link rel="stylesheet" href="https://cdn.datatables.net/1.13.7/css/dataTables.bootstrap5.min.css">
    <style>
        .td-aksi {
            width: 180px;
            min-width: 180px;
            white-space: nowrap;
        }

        .text-truncate-2 {
            max-width: 250px;
            white-space: nowrap;
            overflow: hidden;
            text-overflow: ellipsis;
        }

        .text-truncate-2:hover {
            cursor: help;
        }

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
                    <h3>Daftar Surat</h3>
                    <hr style="border: 2px solid #94bde9;">
                    {{-- Mode arsip (fitur Surat nonaktif): pembuatan surat dilakukan di Portal, tombol dan banner mengikuti. --}}
                    @unless ($modeArsip ?? false)
                        <a href="{{ route('admin.surat.create') }}" class="btn btn-primary">
                            <i class="bi bi-plus-circle"></i> Buat Surat Baru
                        </a>
                    @endunless
                </div>
                <div class="card-body">
                    @include('surat.partials.banner-arsip')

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
                        <table class="table table-hover text-sm" id="table-surat">
                            <thead>
                                <tr>
                                    <th>No</th>
                                    <th>No. Surat</th>
                                    <th>Tipe</th>
                                    <th>Perihal</th>
                                    <th>Tujuan</th>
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
            $('#table-surat').DataTable({
                processing: true,
                serverSide: true,
                ajax: "{{ route('admin.surat.index') }}",
                columns: [{
                    data: 'DT_RowIndex',
                    name: 'DT_RowIndex',
                    orderable: false,
                    searchable: false
                },
                {
                    data: 'nomor_surat',
                    name: 'nomor_surat'
                },
                {
                    data: 'tipe',
                    name: 'tipe'
                },
                {
                    data: 'perihal',
                    name: 'perihal'
                },
                {
                    data: 'tujuan',
                    name: 'tujuan_nama'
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
                    // Default: No. Surat menurun. Draft surat (belum bernomor) tetap tampil paling atas:
                    // ditegakkan server lewat App\Support\UrutanDaftarSurat.
                    [1, 'desc']
                ]
            });
        });
    </script>
@endsection