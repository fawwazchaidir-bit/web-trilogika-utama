@extends('layouts.admin.main')

@section('meta')
<meta name="csrf-token" content="{{ csrf_token() }}">
@endsection

@section('style')
<link rel="stylesheet"
    href="{{ asset('mazer/assets/extensions/datatables.net-bs5/css/dataTables.bootstrap5.min.css') }}">
<link rel="stylesheet" href="{{ asset('mazer/assets/compiled/css/table-datatable-jquery.css') }}">
@endsection

@section('content')
@if(session('success'))
    <div class="alert alert-success">
        {{ session('success') }}
    </div>
@endif

@if(session('error'))
    <div class="alert alert-danger">
        {{ session('error') }}
    </div>
@endif

<div class="row justify-content-center">
    <div class="col-md-12">
        <div class="card shadow-lg rounded-3">
            <div class="card-header">
                <h5 class="mb-0">Data Iklan Facebook</h5>
            </div>
            <div class="card-body">
                <!-- Tambahkan tombol untuk menambah data -->
                <a href="{{ route('admin.fbAds.create') }}" class="btn btn-success mb-3">Tambah Iklan</a>

                <!-- Tabel data -->
                <table id="tbl_list" class="table table-striped" cellspacing="0" width="100%">
                    <thead>
                        <tr>
                            <th>No</th>
                            <th>Title</th>
                            <th>Price</th>
                            <th>Pixel ID</th>
                            <th>Link</th>
                            <th>Aksi</th>
                        </tr>
                    </thead>
                    <tbody>
                        <!-- DataTable rows will be inserted dynamically -->
                    </tbody>
                </table>
            </div>
        </div>
    </div>
</div>
@endsection

@section('script')
<script src="https://cdn.datatables.net/1.10.16/js/jquery.dataTables.min.js"></script>
<script src="{{ asset('mazer/assets/extensions/datatables.net-bs5/js/dataTables.bootstrap5.min.js') }}"></script>
<script>
    $(document).ready(function () {
    $('#tbl_list').DataTable({
        processing: true,
        serverSide: true,
        ajax: '{{ route('admin.fbAds.index') }}', // Mengambil data dari controller index()
        order: [[0, 'asc']], // Mengurutkan berdasarkan kolom pertama
        columns: [
        { data: 'DT_RowIndex', orderable: false },  // Kolom nomor urut
        { data: 'title' },       // Kolom judul
        {
            data: 'price', // Kolom harga
            render: function(data, type, row) {
                // format to IDR Rupiah
                return 'Rp ' + data.toString().replace(/\B(?=(\d{3})+(?!\d))/g, ".");
            }
        },// Kolom harga
        { data: 'pixels' },    // Kolom Pixel ID
        { data: 'link' },        // Kolom link
        { data: 'action', orderable: false },      // Kolom aksi (edit, delete)
    ]

    });
});

// Fungsi untuk menghapus data menggunakan Fetch API
function deletePost(postId) {
    if (confirm('Apakah Anda yakin ingin menghapus iklan ini?')) {
        // Jika pengguna mengonfirmasi, maka lanjutkan untuk menghapus data
        fetch('/admin/fbAds/' + postId, {
            method: 'DELETE',
            headers: {
                'X-CSRF-TOKEN': document.querySelector('meta[name="csrf-token"]').getAttribute('content'),
            },
        })
        .then(response => {
            if (response.ok) {
                // Jika berhasil, reload halaman untuk memperbarui data
                location.reload();
            } else {
                console.error('Terjadi kesalahan:', response.statusText);
            }
        })
        .catch(error => {
            console.error(error);
        });
    }
}
</script>
@endsection
