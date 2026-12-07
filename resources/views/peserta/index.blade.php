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
    </style>
@endsection

@section('content')
    <div class="row justify-content-center">
        <div class="col-md-12">
            <div class="card">
                <div class="card-header">
                    <h3>Manajemen Data Peserta</h3>
                    <hr style="border: 2px solid #94bde9;">
                    <a href="{{ route('admin.peserta.create') }}" class="btn btn-primary mb-3">
                        <i class="bi bi-plus-circle"></i> Tambah Peserta
                    </a>
                </div>
                <div class="card-body">
                    {{-- Success Message --}}
                    @if (session('success'))
                        <div class="alert alert-success alert-dismissible fade show" role="alert">
                            {{ session('success') }}
                            <button type="button" class="btn-close" data-bs-dismiss="alert"></button>
                        </div>
                    @endif

                    {{-- DataTable --}}
                    <div class="table-responsive">
                        <table class="table table-striped table-hover" id="tbl_peserta">
                            <thead>
                                <tr>
                                    <th width="5%">No</th>
                                    <th>Nama</th>
                                    <th>Email</th>
                                    <th width="10%">Status</th>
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

    <!-- Modal Pengajuan Sertifikat -->
    <div class="modal fade text-left" id="modal-submit-sertif" tabindex="-1" role="dialog"
        aria-labelledby="modalSubmitSertifLabel" aria-hidden="true">
        <div class="modal-dialog modal-dialog-centered" role="document">
            <div class="modal-content">
                <div class="modal-header bg-info">
                    <h4 class="modal-title text-white" id="modalSubmitSertifLabel">Pengajuan Sertifikat</h4>
                    <button type="button" class="close" data-bs-dismiss="modal" aria-label="Close">
                        <i data-feather="x"></i>
                    </button>
                </div>
                <form id="formSubmitSertif">
                    <div class="modal-body">
                        <input type="hidden" name="peserta_id" id="sertif_peserta_id">

                        <div class="form-group">
                            <label>Nama Peserta</label>
                            <input type="text" class="form-control" id="sertif_peserta_nama" readonly>
                        </div>

                        <div class="form-group">
                            <label for="sertif_program_id" class="form-label">Program <span
                                    class="text-danger">*</span></label>
                            <select name="program_id" id="sertif_program_id" class="form-select" required>
                                <option value="">Pilih Program</option>
                                @foreach($programs as $prog)
                                    <option value="{{ $prog->id }}" data-schema="{{ $prog->schema_id }}">{{ $prog->title }}
                                    </option>
                                @endforeach
                            </select>
                            <small class="text-muted" id="program_info" style="display:none;">Program sudah ditentukan dari
                                data pendaftaran.</small>
                        </div>

                        <div class="form-group">
                            <label for="sertif_program_schedule_id" class="form-label">Jadwal (Durasi)</label>
                            <select name="program_schedule_id" id="sertif_program_schedule_id" class="form-select">
                                <option value="">-- Gunakan Default Program --</option>
                            </select>
                            <small class="text-muted">Pilih jadwal spesifik jika ada.</small>
                        </div>

                        <div class="form-group">
                            <label for="sertif_schema_id" class="form-label">Skema <span
                                    class="text-danger">*</span></label>
                            <select name="schema_id" id="sertif_schema_id" class="form-select" required>
                                <option value="">Pilih Skema</option>
                                @foreach($schemas as $schema)
                                    <option value="{{ $schema->id }}">{{ $schema->judul }} ({{ $schema->nomor }})</option>
                                @endforeach
                            </select>
                            <small class="text-muted">Otomatis terpilih jika Program memiliki relasi Skema.</small>
                        </div>

                        <div class="form-group">
                            <label for="sertif_predikat" class="form-label">Predikat <span
                                    class="text-danger">*</span></label>
                            <select name="predikat" id="sertif_predikat" class="form-select" required>
                                <option value="">Pilih Predikat</option>
                                <option value="KOMPETEN" data-en="COMPETENT">KOMPETEN</option>
                                <option value="SANGAT BAIK" data-en="EXCELLENT">SANGAT BAIK</option>
                                <option value="BAIK" data-en="GOOD">BAIK</option>
                                <option value="CUKUP" data-en="SUFFICIENT">CUKUP</option>
                            </select>
                            <input type="hidden" name="predikat_en" id="sertif_predikat_en">
                            <small class="text-muted">Terjemahan bahasa Inggris akan terisi otomatis.</small>
                        </div>
                    </div>
                    <div class="modal-footer">
                        <button type="button" class="btn btn-light-secondary" data-bs-dismiss="modal">
                            <span class="d-none d-sm-block">Batal</span>
                        </button>
                        <button type="submit" class="btn btn-info ms-1">
                            <span class="d-none d-sm-block">Ajukan</span>
                        </button>
                    </div>
                </form>
            </div>
        </div>
    </div>

    <!-- Modal Pengajuan Sertifikat Kompetensi -->
    <div class="modal fade text-left" id="modal-submit-sertif-kompetensi" tabindex="-1" role="dialog"
        aria-labelledby="modalSubmitSertifKompetensiLabel" aria-hidden="true">
        <div class="modal-dialog modal-dialog-centered" role="document">
            <div class="modal-content">
                <div class="modal-header bg-primary">
                    <h4 class="modal-title text-white" id="modalSubmitSertifKompetensiLabel">Pengajuan Sertifikat Kompetensi
                    </h4>
                    <button type="button" class="close" data-bs-dismiss="modal" aria-label="Close">
                        <i data-feather="x"></i>
                    </button>
                </div>
                <form id="formSubmitSertifKompetensi">
                    <div class="modal-body">
                        <input type="hidden" name="peserta_id" id="sertif_kompetensi_peserta_id">

                        <div class="form-group">
                            <label>Nama Peserta</label>
                            <input type="text" class="form-control" id="sertif_kompetensi_peserta_nama" readonly>
                        </div>

                        <div class="form-group">
                            <label for="sertif_kompetensi_program_id" class="form-label">Program <span
                                    class="text-danger">*</span></label>
                            <select name="program_id" id="sertif_kompetensi_program_id" class="form-select" required>
                                <option value="">Pilih Program</option>
                                @foreach($programs as $prog)
                                    <option value="{{ $prog->id }}" data-schema="{{ $prog->schema_id }}">{{ $prog->title }}
                                    </option>
                                @endforeach
                            </select>
                            <small class="text-muted" id="kompetensi_program_info" style="display:none;">Program sudah
                                ditentukan dari data pendaftaran.</small>
                        </div>

                        <div class="form-group">
                            <label for="sertif_kompetensi_program_schedule_id" class="form-label">Batch (Durasi)</label>
                            <select name="program_schedule_id" id="sertif_kompetensi_program_schedule_id" class="form-select">
                                <option value="">-- Gunakan batch pertama program --</option>
                            </select>
                            <small class="text-muted">Pilih batch peserta agar durasi pada sertifikat sesuai.</small>
                        </div>

                        <div class="form-group">
                            <label for="sertif_kompetensi_schema_id" class="form-label">Skema <span
                                    class="text-danger">*</span></label>
                            <select name="schema_id" id="sertif_kompetensi_schema_id" class="form-select" required>
                                <option value="">Pilih Skema</option>
                                @foreach($schemas as $schema)
                                    <option value="{{ $schema->id }}">{{ $schema->judul }} ({{ $schema->nomor }})</option>
                                @endforeach
                            </select>
                            <small class="text-muted">Otomatis terpilih jika Program memiliki relasi Skema.</small>
                        </div>

                        <div class="form-group">
                            <label for="sertif_kompetensi_predikat" class="form-label">Predikat <span
                                    class="text-danger">*</span></label>
                            <select name="predikat" id="sertif_kompetensi_predikat" class="form-select" required>
                                <option value="">Pilih Predikat</option>
                                <option value="KOMPETEN" data-en="COMPETENT">KOMPETEN</option>
                                <option value="SANGAT BAIK" data-en="EXCELLENT">SANGAT BAIK</option>
                                <option value="BAIK" data-en="GOOD">BAIK</option>
                                <option value="CUKUP" data-en="SUFFICIENT">CUKUP</option>
                                {{-- <option value="BELUM KOMPETEN" data-en="NOT YET COMPETENT">BELUM KOMPETEN</option> --}}
                            </select>
                            <input type="hidden" name="predikat_en" id="sertif_kompetensi_predikat_en">
                        </div>
                    </div>
                    <div class="modal-footer">
                        <button type="button" class="btn btn-light-secondary" data-bs-dismiss="modal">
                            <span class="d-none d-sm-block">Batal</span>
                        </button>
                        <button type="submit" class="btn btn-primary ms-1">
                            <span class="d-none d-sm-block">Ajukan</span>
                        </button>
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
        (function () {
            const csrfToken = document.querySelector('meta[name="csrf-token"]').getAttribute('content');
            const baseUrl = "{{ url('admin/peserta') }}";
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
                table = $('#tbl_peserta').DataTable({
                    processing: true,
                    serverSide: true,
                    ajax: {
                        url: "{{ route('admin.peserta.index') }}",
                        type: 'GET'
                    },
                    order: [[0, 'desc']],
                    columns: [
                        { data: 'DT_RowIndex', name: 'DT_RowIndex', orderable: false, searchable: false },
                        { data: 'nama', name: 'nama' },
                        { data: 'email', name: 'email', defaultContent: '-' },
                        { data: 'status_badge', name: 'status', orderable: true, searchable: true },
                        { data: 'action', name: 'action', orderable: false, searchable: false }
                    ],
                    language: {
                        search: "Cari:",
                        lengthMenu: "Tampilkan _MENU_ data",
                        info: "Menampilkan _START_ - _END_ dari _TOTAL_ data",
                        infoEmpty: "Tidak ada data",
                        infoFiltered: "(difilter dari _MAX_ total data)",
                        paginate: {
                            first: "Pertama",
                            last: "Terakhir",
                            next: "Berikutnya",
                            previous: "Sebelumnya"
                        },
                        processing: "Memuat..."
                    }
                });
            }

            // Delete function
            window.deletePeserta = async function (id) {
                if (!confirm('Apakah Anda yakin ingin menghapus peserta ini?')) return;
                try {
                    const res = await fetch(`${baseUrl}/${id}`, {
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
                    showToast('Gagal menghapus peserta', false);
                }
            };

            // Initialize when DOM ready
            $(function () {
                initDataTable();

                @if (session('success'))
                    showToast("{{ session('success') }}", true);
                @endif

                @if (session('error'))
                    showToast(@json(session('error')), false);
                @endif

                // Submission Modal Handler
                $(document).on('click', '.btn-submit-sertif', function () {
                    const id = $(this).data('id');
                    const nama = $(this).data('nama');
                    const programId = $(this).data('program-id');

                    $('#sertif_peserta_id').val(id);
                    $('#sertif_peserta_nama').val(nama);

                    // Auto-select program if available from peserta data
                    if (programId) {
                        $('#sertif_program_id').val(programId).trigger('change');
                        // Disable program dropdown - sudah ditentukan dari data pendaftaran
                        $('#sertif_program_id').prop('disabled', true);
                        $('#program_info').show();
                    } else {
                        $('#sertif_program_id').val('').trigger('change');
                        // Enable program dropdown - belum ada data program
                        $('#sertif_program_id').prop('disabled', false);
                        $('#program_info').hide();
                    }

                    $('#modal-submit-sertif').modal('show');
                });

                // Handle Program change to auto-select Schema & Fetch Schedules
                $('#sertif_program_id').on('change', function() {
                    const selectedOption = $(this).find('option:selected');
                    const programId = $(this).val();
                    const schemaId = selectedOption.data('schema');
                    
                    if (schemaId) {
                        $('#sertif_schema_id').val(schemaId).trigger('change');
                    }

                    // Fetch Schedules
                    const scheduleSelect = $('#sertif_program_schedule_id');
                    scheduleSelect.html('<option value="">-- Gunakan Default Program --</option>');
                    
                    if (programId) {
                        fetch("{{ url('admin/program') }}/" + programId + "/json-schedules")
                            .then(response => response.json())
                            .then(json => {
                                if (json.success && json.data.length > 0) {
                                    json.data.forEach(schedule => {
                                        scheduleSelect.append(`<option value="${schedule.id}">${schedule.label}</option>`);
                                    });
                                }
                            })
                            .catch(err => console.error('Error fetching schedules:', err));
                    }
                });

                // Handle Predikat change to auto-fill English translation
                $('#sertif_predikat').on('change', function () {
                    const selectedOption = $(this).find('option:selected');
                    const predikatEn = selectedOption.data('en');
                    $('#sertif_predikat_en').val(predikatEn || '');
                });

                // Submit Form
                $('#formSubmitSertif').on('submit', async function (e) {
                    e.preventDefault();

                    // Enable disabled fields before collecting form data
                    const programSelect = $('#sertif_program_id');
                    const wasDisabled = programSelect.prop('disabled');
                    programSelect.prop('disabled', false);

                    const formData = new FormData(this);

                    // Restore disabled state
                    if (wasDisabled) {
                        programSelect.prop('disabled', true);
                    }

                    try {
                        const res = await fetch("{{ route('admin.esertif.store') }}", {
                            method: 'POST',
                            headers: {
                                'X-CSRF-TOKEN': csrfToken,
                                'Accept': 'application/json',
                            },
                            body: formData
                        });

                        const json = await res.json();

                        if (json.success) {
                            showToast(json.message, true);
                            $('#modal-submit-sertif').modal('hide');
                        } else {
                            showToast(json.message || 'Gagal mengajukan sertifikat', false);
                        }
                    } catch (err) {
                        console.error(err);
                        showToast('Terjadi kesalahan sistem', false);
                    }
                });

                // =================================================================
                // SERTIFIKAT KOMPETENSI
                // =================================================================

                // Handler click "Ajukan Sertifikat Kompetensi"
                $(document).on('click', '.btn-submit-sertif-kompetensi', function () {
                    const id = $(this).data('id');
                    const nama = $(this).data('nama');
                    const programId = $(this).data('program-id');

                    $('#sertif_kompetensi_peserta_id').val(id);
                    $('#sertif_kompetensi_peserta_nama').val(nama);

                    // Auto-select program if available
                    if (programId) {
                        $('#sertif_kompetensi_program_id').val(programId).trigger('change');
                        $('#sertif_kompetensi_program_id').prop('disabled', true);
                        $('#kompetensi_program_info').show();
                    } else {
                        $('#sertif_kompetensi_program_id').val('').trigger('change');
                        $('#sertif_kompetensi_program_id').prop('disabled', false);
                        $('#kompetensi_program_info').hide();
                    }

                    $('#modal-submit-sertif-kompetensi').modal('show');
                });

                // Handler Program change (Kompetensi)
                $('#sertif_kompetensi_program_id').on('change', function () {
                    const selectedOption = $(this).find('option:selected');
                    const programId = $(this).val();
                    const schemaId = selectedOption.data('schema');
                    if (schemaId) {
                        $('#sertif_kompetensi_schema_id').val(schemaId).trigger('change');
                    }

                    // Muat batch (jadwal) milik program yang dipilih
                    const scheduleSelect = $('#sertif_kompetensi_program_schedule_id');
                    scheduleSelect.html('<option value="">-- Gunakan batch pertama program --</option>');

                    if (programId) {
                        fetch("{{ url('admin/program') }}/" + programId + "/json-schedules")
                            .then(response => response.json())
                            .then(json => {
                                if (json.success && json.data.length > 0) {
                                    json.data.forEach(schedule => {
                                        scheduleSelect.append($('<option>').val(schedule.id).text(schedule.label));
                                    });
                                }
                            })
                            .catch(err => console.error('Error fetching schedules:', err));
                    }
                });

                // Handler Predikat change (Kompetensi)
                $('#sertif_kompetensi_predikat').on('change', function () {
                    const selectedOption = $(this).find('option:selected');
                    const predikatEn = selectedOption.data('en');
                    $('#sertif_kompetensi_predikat_en').val(predikatEn || '');
                });

                // Submit Form (Kompetensi)
                $('#formSubmitSertifKompetensi').on('submit', async function (e) {
                    e.preventDefault();

                    const programSelect = $('#sertif_kompetensi_program_id');
                    const wasDisabled = programSelect.prop('disabled');
                    programSelect.prop('disabled', false);

                    const formData = new FormData(this);

                    if (wasDisabled) programSelect.prop('disabled', true);

                    try {
                        const res = await fetch("{{ route('admin.sertifikat-kompetensi.store') }}", {
                            method: 'POST',
                            headers: {
                                'X-CSRF-TOKEN': csrfToken,
                                'Accept': 'application/json',
                            },
                            body: formData
                        });

                        const json = await res.json();

                        if (json.success) {
                            showToast(json.message, true);
                            $('#modal-submit-sertif-kompetensi').modal('hide');
                        } else {
                            showToast(json.message || 'Gagal mengajukan sertifikat', false);
                        }
                    } catch (err) {
                        console.error(err);
                        showToast('Terjadi kesalahan sistem', false);
                    }
                });
            });

        })();
    </script>
@endsection