@extends('layouts.admin.main')

@section('style')
    <link rel="stylesheet" href="https://cdn.datatables.net/1.13.6/css/dataTables.bootstrap5.min.css">
    <style>
        .stat-card {
            border-radius: 12px;
            border: none;
            box-shadow: 0 2px 12px rgba(0,0,0,0.08);
        }
        .stat-icon {
            width: 40px;
            height: 40px;
            border-radius: 10px;
            display: flex;
            align-items: center;
            justify-content: center;
            font-size: 1.25rem;
        }
        .owner-card {
            background: linear-gradient(135deg, #667eea 0%, #764ba2 100%);
            color: white;
            border-radius: 12px;
        }
        .owner-card .badge {
            background: rgba(255,255,255,0.2);
        }
    </style>
@endsection

@section('content')
    <div class="row mb-4">
        <div class="col-12">
            <nav aria-label="breadcrumb">
                <ol class="breadcrumb">
                    <li class="breadcrumb-item"><a href="{{ route('admin.cashback-report.index') }}">Laporan Cashback</a></li>
                    <li class="breadcrumb-item active">Detail</li>
                </ol>
            </nav>
        </div>
    </div>

    <!-- Owner Info Card -->
    <div class="row mb-4">
        <div class="col-md-6">
            <div class="card owner-card">
                <div class="card-body">
                    <div class="d-flex align-items-center mb-3">
                        <div class="stat-icon bg-white text-primary me-3">
                            <i class="bi bi-person-circle"></i>
                        </div>
                        <div>
                            <h5 class="mb-0">{{ $referralCode->user?->name ?? 'Tidak ada pemilik' }}</h5>
                            <small class="opacity-75">{{ $referralCode->user?->email ?? '-' }}</small>
                        </div>
                    </div>
                    <div class="d-flex gap-3">
                        <span class="badge fs-6">
                            <i class="bi bi-tag me-1"></i>{{ $referralCode->code }}
                        </span>
                        <span class="badge fs-6">
                            <i class="bi bi-graph-up me-1"></i>{{ $referralCode->used_count }}x digunakan
                        </span>
                    </div>
                </div>
            </div>
        </div>
        <div class="col-md-6">
            <div class="row h-100">
                <div class="col-4">
                    <div class="card stat-card h-100">
                        <div class="card-body text-center">
                            <div class="stat-icon bg-primary text-white mx-auto mb-2">
                                <i class="bi bi-cash"></i>
                            </div>
                            <div class="fw-bold text-primary">Rp {{ number_format($totalCashback, 0, ',', '.') }}</div>
                            <small class="text-muted">Total</small>
                        </div>
                    </div>
                </div>
                <div class="col-4">
                    <div class="card stat-card h-100">
                        <div class="card-body text-center">
                            <div class="stat-icon bg-success text-white mx-auto mb-2">
                                <i class="bi bi-check"></i>
                            </div>
                            <div class="fw-bold text-success">Rp {{ number_format($transferredCashback, 0, ',', '.') }}</div>
                            <small class="text-muted">Sudah</small>
                        </div>
                    </div>
                </div>
                <div class="col-4">
                    <div class="card stat-card h-100">
                        <div class="card-body text-center">
                            <div class="stat-icon bg-warning text-dark mx-auto mb-2">
                                <i class="bi bi-clock"></i>
                            </div>
                            <div class="fw-bold text-warning">Rp {{ number_format($pendingCashback, 0, ',', '.') }}</div>
                            <small class="text-muted">Pending</small>
                        </div>
                    </div>
                </div>
            </div>
        </div>
    </div>

    <!-- Transactions Table -->
    <div class="row">
        <div class="col-12">
            <div class="card">
                <div class="card-header d-flex justify-content-between align-items-center">
                    <h5 class="mb-0"><i class="bi bi-list-ul me-2"></i>Riwayat Transaksi</h5>
                    @if($pendingCashback > 0)
                    <button class="btn btn-success btn-sm" id="btnTransferAll">
                        <i class="bi bi-check-all me-1"></i>Tandai Semua Sudah Transfer
                    </button>
                    @endif
                </div>
                <div class="card-body">
                    <div class="table-responsive">
                        <table class="table table-striped table-hover" id="tbl_transactions">
                            <thead>
                                <tr>
                                    <th width="5%">No</th>
                                    <th>Pelanggan</th>
                                    <th>Program</th>
                                    <th>Tanggal</th>
                                    <th>Nilai Order</th>
                                    <th>Cashback</th>
                                    <th>Status</th>
                                    <th width="15%">Aksi</th>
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

    <div class="mt-3">
        <a href="{{ route('admin.cashback-report.index') }}" class="btn btn-secondary">
            <i class="bi bi-arrow-left me-1"></i>Kembali
        </a>
    </div>
@endsection

@section('script')
    <script src="https://cdn.datatables.net/1.13.6/js/jquery.dataTables.min.js"></script>
    <script src="https://cdn.datatables.net/1.13.6/js/dataTables.bootstrap5.min.js"></script>
    <script src="https://cdn.jsdelivr.net/npm/toastify-js"></script>
    <script src="https://cdn.jsdelivr.net/npm/sweetalert2@11"></script>
    <script>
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

        $(document).ready(function() {
            table = $('#tbl_transactions').DataTable({
                processing: true,
                serverSide: true,
                ajax: {
                    url: "{{ route('admin.cashback-report.transactions-data', $referralCode->id) }}",
                    type: 'GET'
                },
                columns: [
                    { data: 'DT_RowIndex', name: 'DT_RowIndex', orderable: false, searchable: false },
                    { data: 'customer_name', name: 'nama' },
                    { data: 'program_title', name: 'program.title' },
                    { data: 'order_date', name: 'created_at' },
                    { data: 'order_amount', name: 'harga' },
                    { data: 'cashback_formatted', name: 'cashback_amount' },
                    { data: 'status_badge', name: 'cashback_transferred' },
                    { data: 'action', name: 'action', orderable: false, searchable: false }
                ],
                order: [[3, 'desc']],
                language: {
                    search: "Cari:",
                    lengthMenu: "Tampilkan _MENU_ data",
                    info: "Menampilkan _START_ - _END_ dari _TOTAL_ data",
                    processing: "Memuat..."
                }
            });

            // Single transfer button
            $(document).on('click', '.btn-transfer', async function() {
                const id = $(this).data('id');
                const btn = $(this);
                
                const result = await Swal.fire({
                    title: 'Konfirmasi',
                    text: 'Tandai cashback ini sudah ditransfer?',
                    icon: 'question',
                    showCancelButton: true,
                    confirmButtonText: 'Ya, Sudah Transfer',
                    cancelButtonText: 'Batal'
                });

                if (result.isConfirmed) {
                    btn.prop('disabled', true).html('<span class="spinner-border spinner-border-sm"></span>');
                    
                    try {
                        const res = await fetch(`{{ url('admin/cashback-report/mark-transferred') }}/${id}`, {
                            method: 'POST',
                            headers: {
                                'X-CSRF-TOKEN': '{{ csrf_token() }}',
                                'Accept': 'application/json'
                            }
                        });
                        const data = await res.json();
                        
                        if (data.success) {
                            showToast(data.message);
                            table.ajax.reload(null, false);
                        } else {
                            showToast(data.message, false);
                        }
                    } catch (error) {
                        showToast('Terjadi kesalahan', false);
                    }
                }
            });

            // Transfer all button
            $('#btnTransferAll').click(async function() {
                const result = await Swal.fire({
                    title: 'Konfirmasi',
                    text: 'Tandai SEMUA cashback untuk kode ini sudah ditransfer?',
                    icon: 'warning',
                    showCancelButton: true,
                    confirmButtonText: 'Ya, Transfer Semua',
                    cancelButtonText: 'Batal'
                });

                if (result.isConfirmed) {
                    const btn = $(this);
                    btn.prop('disabled', true).html('<span class="spinner-border spinner-border-sm me-1"></span>Memproses...');
                    
                    try {
                        const res = await fetch(`{{ route('admin.cashback-report.mark-all-transferred', $referralCode->id) }}`, {
                            method: 'POST',
                            headers: {
                                'X-CSRF-TOKEN': '{{ csrf_token() }}',
                                'Accept': 'application/json'
                            }
                        });
                        const data = await res.json();
                        
                        if (data.success) {
                            showToast(data.message);
                            setTimeout(() => location.reload(), 1000);
                        } else {
                            showToast(data.message, false);
                            btn.prop('disabled', false).html('<i class="bi bi-check-all me-1"></i>Tandai Semua Sudah Transfer');
                        }
                    } catch (error) {
                        showToast('Terjadi kesalahan', false);
                        btn.prop('disabled', false).html('<i class="bi bi-check-all me-1"></i>Tandai Semua Sudah Transfer');
                    }
                }
            });
        });
    </script>
@endsection
