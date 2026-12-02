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
        background-color: #6c757d; /* Default color */
    }
    .btn-konfirmasi.active {
        background-color: #28a745; /* Green color */
        border-color: #28a745;
    }
</style>
@endsection

@section('content')
<div class="row justify-content-center">
    <div class="col-md-12">
        <div class="card">
            <div class="card-header">Data Pendaftaran Langsung</div>
            <div class="card-body">
                <table id="tbl_list" class="table table-striped" cellspacing="0" width="100%">
                    <thead>
                        <tr>
                            <th>No</th>
                            <th>Nama</th>
                            <th>Email</th>
                            <th>No HP/WA</th>
                            <th>Program</th>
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

<!-- Modal edit -->
<div class="modal fade" id="modal-edit" tabindex="-1" aria-labelledby="exampleModalLabel" aria-hidden="true">
    <div class="modal-dialog modal-lg">
        <div class="modal-content">
            <form id="formEdit" action="" method="post">
                <div class="modal-header">
                    <h5 class="modal-title" id="exampleModalLabel">Edit Assessment</h5>
                    <button type="button" class="close" data-bs-dismiss="modal" aria-label="Close">
                        <span aria-hidden="true">&times;</span>
                    </button>
                </div>
                <div class="modal-body">
                    @csrf
                    @method('PUT')
                    <!-- Form Fields -->
                    <!-- Add your input fields here -->
                </div>
                <div class="modal-footer">
                    <button type="button" class="btn btn-secondary" data-bs-dismiss="modal">TUTUP</button>
                    <button type="submit" class="btn btn-primary" id="update">UPDATE</button>
                    <!-- Tombol Hapus -->
                    <button type="button" class="btn btn-danger" onclick="deletePost('{{ $post->id }}')">Hapus</button>
                </div>
            </form>
        </div>
    </div>
</div>
@endsection

@section('script')
<script src="https://cdn.datatables.net/1.10.16/js/jquery.dataTables.min.js"></script>
<script src="{{asset('mazer')}}/assets/extensions/datatables.net-bs5/js/dataTables.bootstrap5.min.js"></script>
<script>
$(document).ready(function() {
    $('#tbl_list').DataTable({
        processing: true,
        serverSide: true,
        ajax: '{{ url()->current() }}',
        order: [[0, "desc"]],
        columns: [
            {data: "DT_RowIndex"},
            {data: 'nama'},
            {data: 'email'},
            {data: 'no_hp'},
            {data: 'program'},
            {data: 'action'},
        ]
    });
});

function deletePost(postId) {
    if (confirm('Apakah Anda yakin ingin menghapus posting ini?')) {
        fetch('/admin/pesan-program/' + postId, {
            method: 'DELETE',
            headers: {
                'X-CSRF-TOKEN': document.querySelector('meta[name="csrf-token"]').getAttribute('content'),
            },
        })
        .then(response => {
            if (response.ok) {
                alert('Data berhasil dihapus.');
                location.reload(); // Reload the page after successful deletion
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
