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
                <div class="card-header">Data FB Ads Message</div>
                <div class="card-body">
                    <table id="tbl_list" class="table table-striped" cellspacing="0" width="100%">
                        <thead>
                            <tr>
                                <th>No</th>
                                <th>Name</th>
                                <th>Ads Name</th>
                                <th>Time</th>
                                <th>Respon Time</th>
                                <th>Action</th>
                            </tr>
                        </thead>
                        <tbody>
                        </tbody>
                    </table>
                </div>
            </div>
        </div>
    </div>
@endsection

@section('script')
    <script src="https://cdn.datatables.net/1.10.16/js/jquery.dataTables.min.js"></script>
    <script src="{{ asset('mazer') }}/assets/extensions/datatables.net-bs5/js/dataTables.bootstrap5.min.js"></script>
    <script>
        $(document).on('click', '.btn-status', function(e) {
            e.preventDefault();

            let button = $(this);
            let id = button.data('id');
            // console.log(button);
            $.ajax({
                url: "/admin/fbMessage/update-status/" + id,
                method: "POST",
                data: {
                    _token: "{{ csrf_token() }}",
                    id: id
                },
                success: function(response) {
                    console.log(response.success);
                    if (response.success) {
                        // Ubah kelas dan ikon tombol berdasarkan status terbaru
                        button.toggleClass('btn-secondary btn-primary');
                        let icon = button.find('i');
                        icon.toggleClass('bi-x-circle bi-check-circle');
                    } else {
                        alert(response.message);
                    }
                },
                error: function(xhr) {
                    alert('Error occurred!');
                }
            });
        });
        $(document).ready(function() {
            $('#tbl_list').DataTable({
                processing: true,
                serverSide: true,
                ajax: '{{ url()->current() }}',
                order: [
                    [0, "asc"]
                ],
                columns: [{
                        data: "DT_RowIndex"
                    },
                    {
                        data: 'name'
                    },
                    {
                        data: 'fbads.title'
                    },
                    {
                        data: 'created_at'
                    },
                    {
                        data: 'updated_at'
                    },
                    {
                        data: 'action'
                    },
                ]
            });
        });

        function deletePost(postId) {
            var data = {};
            if (confirm('Apakah Anda yakin ingin menghapus posting ini?')) {
                // Menggunakan Fetch API untuk mengirim permintaan DELETE
                fetch('/admin/fbMessage/' + postId, {
                        method: 'DELETE',
                        headers: {
                            'X-CSRF-TOKEN': document.querySelector('meta[name="csrf-token"]').getAttribute('content'),
                        },
                    })
                    .then(response => {
                        if (response.ok) {
                            // Handle respons dari server jika diperlukan
                            console.log(response);

                        } else {
                            // Handle kesalahan jika diperlukan
                            console.error('Terjadi kesalahan:', response.statusText);
                        }
                    })
                    .catch(error => {
                        // Handle kesalahan jika diperlukan
                        console.error(error);
                    });
            }
            location.reload();
        }
    </script>
@endsection
