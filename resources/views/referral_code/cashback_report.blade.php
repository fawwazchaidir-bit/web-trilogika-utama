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
                    <h3>Laporan Cashback</h3>
                    <hr style="border: 2px solid #94bde9;">
                    <a href="{{ route('admin.referral-code.index') }}" class="btn btn-secondary mb-3">
                        <i class="bi bi-arrow-left"></i> Kembali ke Kode Referral
                    </a>
                </div>
                <div class="card-body">
                    {{-- Summary Cards --}}
                    <div class="row mb-4">
                        <div class="col-md-6">
                            <div class="card bg-info text-white">
                                <div class="card-body">
                                    <h5 class="card-title">Total Cashback</h5>
                                    <h2 class="mb-0">Rp {{ number_format($totalCashback, 0, ',', '.') }}</h2>
                                </div>
                            </div>
                        </div>
                        <div class="col-md-6">
                            <div class="card bg-primary text-white">
                                <div class="card-body">
                                    <h5 class="card-title">Jumlah Transaksi</h5>
                                    <h2 class="mb-0">{{ $totalTransactions }} transaksi</h2>
                                </div>
                            </div>
                        </div>
                    </div>

                    <div class="alert alert-info">
                        <i class="bi bi-info-circle me-2"></i>
                        <strong>Petunjuk:</strong> Tabel di bawah menampilkan semua pendaftaran yang menggunakan kode referral dengan tipe cashback.
                        Cashback akan diberikan kepada <strong>Pemilik Kode</strong> secara manual.
                    </div>

                    <div class="table-responsive">
                        <table class="table table-striped table-hover" id="tbl_cashback">
                            <thead>
                                <tr>
                                    <th width="5%">No</th>
                                    <th>Pengguna Kode</th>
                                    <th>Program</th>
                                    <th>Kode Referral</th>
                                    <th>Pemilik Kode (Penerima)</th>
                                    <th>Cashback</th>
                                    <th>Status Bayar</th>
                                    <th>Status Transfer</th>
                                    <th>Tanggal</th>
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
        $(function () {
            var table = $('#tbl_cashback').DataTable({
                processing: true,
                serverSide: true,
                ajax: {
                    url: "{{ route('admin.referral-code.cashback-report') }}",
                    type: 'GET'
                },
                columns: [
                    { data: 'DT_RowIndex', name: 'DT_RowIndex', orderable: false, searchable: false },
                    { data: 'user_info', name: 'nama' },
                    { data: 'program_name', name: 'program.title' },
                    { data: 'referral_code', name: 'referralCode.code' },
                    { data: 'owner_info', name: 'referralCode.user.name' },
                    { data: 'cashback_formatted', name: 'cashback_amount' },
                    { data: 'status_badge', name: 'status' },
                    { data: 'transfer_status', name: 'cashback_transferred', orderable: false },
                    { data: 'created_date', name: 'created_at' }
                ],
                order: [[8, 'desc']],
                language: {
                    search: "Cari:",
                    lengthMenu: "Tampilkan _MENU_ data",
                    info: "Menampilkan _START_ - _END_ dari _TOTAL_ data",
                    processing: "Memuat...",
                    emptyTable: "Belum ada data cashback"
                }
            });

            // Toggle transfer status handler
            $('#tbl_cashback tbody').on('change', '.toggle-transfer', function() {
                var id = $(this).data('id');
                var checkbox = $(this);
                
                $.ajax({
                    url: "{{ url('/admin/referral-code-toggle-transfer') }}/" + id,
                    type: 'POST',
                    headers: {
                        'X-CSRF-TOKEN': $('meta[name="csrf-token"]').attr('content')
                    },
                    success: function(response) {
                        if (response.success) {
                            Toastify({
                                text: response.message,
                                duration: 3000,
                                close: true,
                                gravity: "top",
                                position: "right",
                                style: { background: response.transferred ? "#28a745" : "#6c757d" }
                            }).showToast();
                            table.ajax.reload(null, false);
                        }
                    },
                    error: function(xhr) {
                        checkbox.prop('checked', !checkbox.prop('checked'));
                        Toastify({
                            text: 'Gagal mengubah status transfer',
                            duration: 3000,
                            close: true,
                            gravity: "top",
                            position: "right",
                            style: { background: "#dc3545" }
                        }).showToast();
                    }
                });
            });
        });
    </script>
@endsection
