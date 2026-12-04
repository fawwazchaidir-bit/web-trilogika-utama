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
                    <h3>Manajemen Kode Referral</h3>
                    <hr style="border: 2px solid #94bde9;">
                    <a href="{{ route('admin.referral-code.create') }}" class="btn btn-primary mb-3">
                        <i class="bi bi-plus-circle"></i> Tambah Kode Referral
                    </a>
                    <a href="{{ route('admin.cashback-report.index') }}" class="btn btn-info mb-3 ms-2">
                        <i class="bi bi-file-earmark-text"></i> Laporan Cashback
                    </a>
                    <button type="button" class="btn btn-secondary mb-3 ms-2" data-bs-toggle="modal" data-bs-target="#configModal">
                        <i class="bi bi-gear"></i> Konfigurasi
                    </button>
                </div>
                <div class="card-body">
                    @if (session('success'))
                        <div class="alert alert-success alert-dismissible fade show" role="alert">
                            {{ session('success') }}
                            <button type="button" class="btn-close" data-bs-dismiss="alert"></button>
                        </div>
                    @endif

                    <div class="table-responsive">
                        <table class="table table-striped table-hover" id="tbl_referral">
                            <thead>
                                <tr>
                                    <th width="5%">No</th>
                                    <th>Kode</th>
                                    <th>Nama</th>
                                    <th>Nilai Cashback</th>
                                    <th>Pemilik (Alumni)</th>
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
    </div>

    <!-- Configuration Modal -->
    <div class="modal fade" id="configModal" tabindex="-1">
        <div class="modal-dialog">
            <div class="modal-content">
                <div class="modal-header">
                    <h5 class="modal-title">Konfigurasi Global Referral</h5>
                    <button type="button" class="btn-close" data-bs-dismiss="modal"></button>
                </div>
                <form action="{{ route('admin.referral-code.update-config') }}" method="POST">
                    @csrf
                    <div class="modal-body">
                        <div class="alert alert-info">
                            <i class="bi bi-info-circle"></i> Pengaturan ini akan menjadi nilai default untuk kode referral yang dibuat oleh Alumni.
                        </div>
                        <div class="mb-3">
                            <label for="cashback_percentage" class="form-label">Persentase Cashback Alumni (%)</label>
                            <input type="number" class="form-control" id="cashback_percentage" name="cashback_percentage" 
                                value="{{ $defaultCashback }}" min="0" max="100" required>
                        </div>
                    </div>
                    <div class="modal-footer">
                        <button type="button" class="btn btn-secondary" data-bs-dismiss="modal">Batal</button>
                        <button type="submit" class="btn btn-primary">Simpan Perubahan</button>
                    </div>
                </form>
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
                table = $('#tbl_referral').DataTable({
                    processing: true,
                    serverSide: true,
                    ajax: {
                        url: "{{ route('admin.referral-code.index') }}",
                        type: 'GET'
                    },
                    columns: [
                        { data: 'DT_RowIndex', name: 'DT_RowIndex', orderable: false, searchable: false },
                        { data: 'code', name: 'code' },
                        { data: 'name', name: 'name' },
                        { data: 'value_formatted', name: 'value' },
                        { data: 'owner_name', name: 'user.name' },
                        { data: 'used_count', name: 'used_count' },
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

            window.deleteReferral = async function (id) {
                if (!confirm('Apakah Anda yakin ingin menghapus kode referral ini?')) return;
                try {
                    const res = await fetch(`{{ url('admin/referral-code') }}/${id}`, { 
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
                    showToast('Gagal menghapus kode referral', false);
                }
            };

            window.resetPassword = async function (userId, userName) {
                if (!confirm(`Reset password untuk alumni "${userName}"?`)) return;
                try {
                    const res = await fetch(`{{ url('admin/alumni-reset-password') }}/${userId}`, { 
                        method: 'POST',
                        headers: {
                            'X-CSRF-TOKEN': csrfToken,
                            'Accept': 'application/json',
                        }
                    });
                    const data = await res.json();
                    if (data.success) {
                        // Show modal with new credentials
                        const modalHtml = `
                            <div class="modal fade" id="credentialsModal" tabindex="-1">
                                <div class="modal-dialog">
                                    <div class="modal-content">
                                        <div class="modal-header bg-success text-white">
                                            <h5 class="modal-title"><i class="bi bi-check-circle me-2"></i>Password Berhasil Direset</h5>
                                            <button type="button" class="btn-close btn-close-white" data-bs-dismiss="modal"></button>
                                        </div>
                                        <div class="modal-body">
                                            <div class="alert alert-warning">
                                                <i class="bi bi-exclamation-triangle me-1"></i>
                                                <strong>Penting!</strong> Salin informasi ini sebelum menutup modal.
                                            </div>
                                            <div class="mb-3">
                                                <label class="form-label fw-bold">Email</label>
                                                <div class="input-group">
                                                    <input type="text" class="form-control" readonly id="emailToCopy">
                                                    <button class="btn btn-outline-secondary" type="button" onclick="copyToClipboard('emailToCopy')">
                                                        <i class="bi bi-clipboard"></i>
                                                    </button>
                                                </div>
                                            </div>
                                            <div class="mb-3">
                                                <label class="form-label fw-bold">Password Baru</label>
                                                <div class="input-group">
                                                    <input type="text" class="form-control" readonly id="pwdToCopy">
                                                    <button class="btn btn-outline-secondary" type="button" onclick="copyToClipboard('pwdToCopy')">
                                                        <i class="bi bi-clipboard"></i>
                                                    </button>
                                                </div>
                                            </div>
                                        </div>
                                        <div class="modal-footer">
                                            <button type="button" class="btn btn-secondary" data-bs-dismiss="modal">Tutup</button>
                                        </div>
                                    </div>
                                </div>
                            </div>
                        `;
                        // Remove old modal if exists
                        $('#credentialsModal').remove();
                        $('body').append(modalHtml);
                        // Email berasal dari pendaftaran alumni: diisi lewat .val(), bukan disisipkan ke string HTML
                        $('#emailToCopy').val(data.email);
                        $('#pwdToCopy').val(data.password);
                        const modal = new bootstrap.Modal(document.getElementById('credentialsModal'));
                        modal.show();
                        showToast(data.message, true);
                    } else {
                        showToast(data.message || 'Gagal reset password', false);
                    }
                } catch (err) {
                    console.error(err);
                    showToast('Gagal reset password', false);
                }
            };

            window.copyToClipboard = function(elementId) {
                const input = document.getElementById(elementId);
                input.select();
                document.execCommand('copy');
                showToast('Tersalin ke clipboard!', true);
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
