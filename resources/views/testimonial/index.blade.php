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
</style>
@endsection
@section('content')
    <div class="row justify-content-center">
        <div class="col-md-12">
            <div class="card">
                <div class="card-header">
                        @if(session('success'))
                            <div style="color: green">{{ session('success') }}</div>
                        @endif
                    <h3>Testimoni Alumni</h3>
                    <hr style="border: 2px solid #94bde9;">
                    <a href="{{ route('admin.testimonial.create') }}" class="btn btn-primary mt-2">+ Tambah Testimoni</a>
                    {{-- <a href="{{ route('admin.testimonial.create') }}">+ Tambah Testimoni</a> --}}
                </div>
                 <div class="card-body">

                    <table id="dataTable" class="table table-striped" cellspacing="0" width="100%">
                        <thead>
                            <tr>
                                <th>No</th>
                                <th>Nama</th>
                                <th>Posisi</th>
                                <th>Perusahaan</th>
                                <th>Rating</th>
                                <th>Status</th>
                                <th>Aksi</th>
                            </tr>
                        </thead>
                        <tbody></tbody>
                    </table>
                </div>
            </div>
        </div>
    </div>

@endsection

@section('script')
<script src="https://cdn.datatables.net/1.10.16/js/jquery.dataTables.min.js"></script>
<script src="{{asset('mazer')}}/assets/extensions/datatables.net-bs5/js/dataTables.bootstrap5.min.js"></script>

<script>
$(document).ready(function () {
    $('#dataTable').DataTable({
        processing: true,
        serverSide: true, // paging, pencarian, dan sorting dikerjakan di SQL
        ajax: "{{ route('admin.testimonial.index') }}",
        columns: [
            { data: 'DT_RowIndex', name: 'DT_RowIndex' },
            { data: 'name', name: 'name' },
            { data: 'position', name: 'position' },
            { data: 'company', name: 'company' },
            { data: 'rating', name: 'rating' },
            { data: 'status', name: 'status' },
            {
                data: 'action',
                name: 'action',
                orderable: false,
                searchable: false
            }
        ]
    });
});

function deleteTestimonial(id) {
    if (!confirm('Yakin hapus data ini?')) return;

    fetch(`/admin/testimonial/${id}`, {
        method: 'DELETE',
        headers: {
            'X-CSRF-TOKEN': document.querySelector('meta[name="csrf-token"]').getAttribute('content')
        }
    }).then(() => {
        $('#dataTable').DataTable().ajax.reload();
    });
}
</script>
@endsection