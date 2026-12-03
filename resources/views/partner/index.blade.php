@extends('layouts.admin.main')

@section('meta')
<meta name="csrf-token" content="{{ csrf_token() }}">
@endsection

@section('style')
<link rel="stylesheet" href="{{asset('mazer')}}/assets/extensions/datatables.net-bs5/css/dataTables.bootstrap5.min.css">
<link rel="stylesheet" href="{{asset('mazer')}}/assets/compiled/css/table-datatable-jquery.css">
@endsection

@section('content')
<div class="row justify-content-center">
    <div class="col-md-12">
        <div class="card">

            <div class="card-header">
                <h3>Partner</h3>
                <hr style="border: 2px solid #94bde9;">
                <a href="{{ route('admin.partner.create') }}" class="btn btn-primary mt-2">
                    + Tambah Partner
                </a>
            </div>

            <div class="card-body">
                <table id="dataTable" class="table table-striped" width="100%"
                       data-base-url="{{ asset('image/partner') }}">
                    <thead>
                        <tr>
                            <th>No</th>
                            <th>Title</th>
                            <th>Image</th>
                            <th>Content</th>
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
    let baseUrl = $('#dataTable').data('base-url');

    $('#dataTable').DataTable({
        processing: true,
        ajax: "{{ route('admin.partner.index') }}",
        columns: [
            { data: 'DT_RowIndex', name: 'DT_RowIndex' },
            { data: 'title', name: 'title' },
            {
                data: 'image',
                name: 'image',
                orderable: false,
                searchable: false,
                render: function (data) {
                    return `<img src="${baseUrl}/${data}" width="80">`;
                }
            },
            { data: 'content', name: 'content' },
            {
                data: 'action',
                name: 'action',
                orderable: false,
                searchable: false
            }
        ]
    });
});

function deletePartner(id) {
    if (!confirm('Hapus data ini?')) return;

    fetch(`/admin/partner/${id}`, {
        method: 'DELETE',
        headers: {
            'X-CSRF-TOKEN': document
                .querySelector('meta[name="csrf-token"]')
                .getAttribute('content')
        }
    }).then(() => {
        $('#dataTable').DataTable().ajax.reload();
    });
}
</script>
@endsection

