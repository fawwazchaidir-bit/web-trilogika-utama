@extends('layouts.admin.main')
@section('meta')
    <meta name="csrf-token" content="{{ csrf_token() }}">
@endsection
@section('style')
    <link rel="stylesheet"
        href="{{ asset('mazer') }}/assets/extensions/datatables.net-bs5/css/dataTables.bootstrap5.min.css">
    <link rel="stylesheet" href="{{ asset('mazer') }}/assets/compiled/css/table-datatable-jquery.css">
    <style>
        body.theme-dark p {
            margin-bottom: 0rem;
            margin-top: 0;
        }
        #detail-json {
            max-height: 50vh;
            overflow: auto;
            white-space: pre-wrap;
            word-break: break-word;
        }
    </style>
@endsection
@section('content')
    <div class="row justify-content-center">
        <div class="col-md-12">
            <div class="card">
                <div class="card-header">
                    <h3>Log Aktivitas</h3>
                    <hr style="border: 2px solid #94bde9;">
                    <p class="text-muted mb-0">Catatan hanya-baca: siapa melakukan apa, kapan, dan dari IP mana. Password dan rahasia tidak pernah disimpan.</p>
                </div>
                <div class="card-body">
                    <div class="row g-2 mb-3">
                        <div class="col-md-2">
                            <label class="form-label small mb-0" for="f-from">Dari tanggal</label>
                            <input type="date" id="f-from" class="form-control form-control-sm">
                        </div>
                        <div class="col-md-2">
                            <label class="form-label small mb-0" for="f-to">Sampai tanggal</label>
                            <input type="date" id="f-to" class="form-control form-control-sm">
                        </div>
                        <div class="col-md-3">
                            <label class="form-label small mb-0" for="f-causer">Pelaku (nama/email)</label>
                            <input type="text" id="f-causer" class="form-control form-control-sm" maxlength="100">
                        </div>
                        <div class="col-md-2">
                            <label class="form-label small mb-0" for="f-log">Jenis log</label>
                            <select id="f-log" class="form-select form-select-sm">
                                <option value="">Semua</option>
                                @foreach ($logNames as $key => $label)
                                    <option value="{{ $key }}">{{ $label }}</option>
                                @endforeach
                            </select>
                        </div>
                        <div class="col-md-2">
                            <label class="form-label small mb-0" for="f-event">Event</label>
                            <select id="f-event" class="form-select form-select-sm">
                                <option value="">Semua</option>
                                @foreach ($events as $event)
                                    <option value="{{ $event }}">{{ $eventLabel[$event] ?? $event }}</option>
                                @endforeach
                            </select>
                        </div>
                        <div class="col-md-1 d-flex align-items-end">
                            <button type="button" id="f-reset" class="btn btn-sm btn-light-secondary w-100">Reset</button>
                        </div>
                    </div>

                    <table id="tbl_log" class="table table-striped" cellspacing="0" width="100%">
                        <thead>
                            <tr>
                                <th>Waktu (WIB)</th>
                                <th>Pelaku</th>
                                <th>Jenis</th>
                                <th>Event</th>
                                <th>Objek</th>
                                <th>IP</th>
                                <th>Detail</th>
                            </tr>
                        </thead>
                        <tbody></tbody>
                    </table>
                </div>
            </div>
        </div>
    </div>

    <div class="modal fade" id="modal-detail" tabindex="-1" role="dialog" aria-hidden="true">
        <div class="modal-dialog modal-dialog-centered modal-lg modal-dialog-scrollable" role="document">
            <div class="modal-content">
                <div class="modal-header">
                    <h5 class="modal-title">Detail Log</h5>
                    <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Tutup"></button>
                </div>
                <div class="modal-body">
                    <p class="mb-2"><strong>Event:</strong> <span id="detail-event"></span></p>
                    <p class="mb-2"><strong>Browser:</strong> <span id="detail-ua" class="text-muted"></span></p>
                    <div class="row">
                        <div class="col-md-6">
                            <h6>Sebelum (old)</h6>
                            <pre id="detail-old" class="border rounded p-2 bg-light"></pre>
                        </div>
                        <div class="col-md-6">
                            <h6>Sesudah (attributes)</h6>
                            <pre id="detail-new" class="border rounded p-2 bg-light"></pre>
                        </div>
                    </div>
                    <h6 class="mt-2">Data lain</h6>
                    <pre id="detail-json" class="border rounded p-2 bg-light"></pre>
                </div>
            </div>
        </div>
    </div>
@endsection
@section('script')
    <script src="https://cdn.datatables.net/1.10.16/js/jquery.dataTables.min.js"></script>
    <script src="{{ asset('mazer') }}/assets/extensions/datatables.net-bs5/js/dataTables.bootstrap5.min.js"></script>
    <script>
        // Label terbaca per event (hanya tampilan; nilai dan filter tetap memakai kunci event)
        var EVENT_LABEL = @json($eventLabel);

        function labelEvent(event) {
            return Object.prototype.hasOwnProperty.call(EVENT_LABEL, event) ? EVENT_LABEL[event] : event;
        }

        $(document).ready(function () {
            var table = $('#tbl_log').DataTable({
                processing: true,
                serverSide: true,
                ajax: {
                    url: @json(route('admin.activity-log.index')),
                    type: 'GET',
                    data: function (d) {
                        d.date_from = $('#f-from').val();
                        d.date_to = $('#f-to').val();
                        d.causer = $('#f-causer').val();
                        d.log_name = $('#f-log').val();
                        d.event = $('#f-event').val();
                    }
                },
                order: [[0, 'desc']],
                columns: [
                    { data: 'created_at', name: 'created_at' },
                    { data: 'pelaku', orderable: false, searchable: false },
                    { data: 'jenis', name: 'log_name' },
                    {
                        data: 'event', name: 'event',
                        // textContent lewat jQuery .text(): nama event tidak boleh ditafsirkan sebagai HTML; kunci aslinya tetap di tooltip
                        render: function (data, type) {
                            if (type !== 'display') { return data; }
                            return $('<span>').text(labelEvent(data)).attr('title', data).prop('outerHTML');
                        }
                    },
                    { data: 'objek', orderable: false, searchable: false },
                    { data: 'ip_address', name: 'ip_address', defaultContent: '-' },
                    {
                        data: 'detail', orderable: false, searchable: false,
                        render: function () {
                            return '<button type="button" class="btn btn-sm btn-outline-primary btn-detail">Detail</button>';
                        }
                    }
                ]
            });

            $('#f-from, #f-to, #f-log, #f-event').on('change', function () { table.ajax.reload(); });
            var debounce;
            $('#f-causer').on('input', function () {
                clearTimeout(debounce);
                debounce = setTimeout(function () { table.ajax.reload(); }, 400);
            });
            $('#f-reset').on('click', function () {
                $('#f-from, #f-to, #f-causer, #f-log, #f-event').val('');
                table.ajax.reload();
            });

            function pretty(value) {
                if (value === undefined || value === null || (typeof value === 'object' && !Object.keys(value).length)) {
                    return '-';
                }
                return JSON.stringify(value, null, 2);
            }

            $('#tbl_log tbody').on('click', '.btn-detail', function () {
                var row = table.row($(this).closest('tr')).data();
                var detail = JSON.parse(row.detail);
                var props = detail.properties || {};
                var rest = Object.assign({}, props);
                delete rest.old;
                delete rest.attributes;

                // textContent (bukan html): isi log bisa memuat teks yang dikirim pengguna
                $('#detail-event').text(detail.event ? labelEvent(detail.event) + ' (' + detail.event + ')' : '-');
                $('#detail-ua').text(detail.user_agent || '-');
                $('#detail-old').text(pretty(props.old));
                $('#detail-new').text(pretty(props.attributes));
                $('#detail-json').text(pretty(rest));
                $('#modal-detail').modal('show');
            });
        });
    </script>
@endsection
