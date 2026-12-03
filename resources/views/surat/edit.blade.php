@extends('layouts.admin.main')

@section('title', 'Edit Surat')

@section('style')
    <!-- Summernote CSS (Lite version for Bootstrap 5) -->
    <link href="https://cdn.jsdelivr.net/npm/summernote@0.8.18/dist/summernote-lite.min.css" rel="stylesheet">
    <style>
        .note-editor.note-frame {
            border: 1px solid #ced4da;
            border-radius: 0.375rem;
        }

        .note-editor.note-frame .note-editing-area .note-editable {
            font-family: 'Times New Roman', Times, serif;
            font-size: 14pt;
            line-height: 1.5;
        }

        .note-toolbar {
            background-color: #f8f9fa;
        }
    </style>
@endsection

@section('content')
    <div class="page-heading">
        <section class="section">
            <div class="card">
                <div class="card-header">
                    <h3>Edit Surat</h3>
                    <hr style="border: 2px solid #94bde9;">
                </div>
                <div class="card-body">
                    @if(session('error'))
                        <div class="alert alert-danger alert-dismissible fade show" role="alert">
                            {{ session('error') }}
                            <button type="button" class="btn-close" data-bs-dismiss="alert" aria-label="Close"></button>
                        </div>
                    @endif

                    <form action="{{ route('admin.surat.update', $surat->id) }}" method="POST">
                        @csrf
                        @method('PUT')

                        <div class="card-body border border-muted rounded p-4">
                            <div class="row">
                                <div class="col-md-6">
                                    <div class="form-group mb-3">
                                        <label for="tipe" class="form-label"><small>Tipe Surat <span
                                                    class="text-danger">*</span></small></label>
                                        <select name="tipe" id="tipe"
                                            class="form-select @error('tipe') is-invalid @enderror" required>
                                            <option value="external" {{ old('tipe', $surat->tipe) == 'external' ? 'selected' : '' }}>External</option>
                                            <option value="internal" {{ old('tipe', $surat->tipe) == 'internal' ? 'selected' : '' }}>Internal</option>
                                        </select>
                                        @error('tipe')
                                            <div class="invalid-feedback">{{ $message }}</div>
                                        @enderror
                                    </div>
                                </div>
                                <div class="col-md-6">
                                    <div class="form-group mb-3">
                                        <label for="tanggal_surat" class="form-label"><small>Tanggal Surat <span
                                                    class="text-danger">*</span></small></label>
                                        <input type="date" name="tanggal_surat" id="tanggal_surat"
                                            class="form-control @error('tanggal_surat') is-invalid @enderror"
                                            value="{{ old('tanggal_surat', $surat->tanggal_surat->format('Y-m-d')) }}"
                                            required>
                                        @error('tanggal_surat')
                                            <div class="invalid-feedback">{{ $message }}</div>
                                        @enderror
                                    </div>
                                </div>
                            </div>

                            <div class="form-group mb-3">
                                <label for="perihal" class="form-label"><small>Perihal <span
                                            class="text-danger">*</span></small></label>
                                <input type="text" name="perihal" id="perihal"
                                    class="form-control @error('perihal') is-invalid @enderror"
                                    value="{{ old('perihal', $surat->perihal) }}" required>
                                @error('perihal')
                                    <div class="invalid-feedback">{{ $message }}</div>
                                @enderror
                            </div>

                            <div class="form-group mb-3">
                                <label for="sequence" class="form-label"><small>Kode Perihal <span
                                            class="text-muted">(Opsional)</span></small></label>
                                <input type="text" name="sequence" id="sequence"
                                    class="form-control @error('sequence') is-invalid @enderror"
                                    value="{{ old('sequence', $surat->sequence) }}"
                                    placeholder="Contoh: 001, PEL-001, atau kosongkan jika tidak diperlukan">
                                @error('sequence')
                                    <div class="invalid-feedback">{{ $message }}</div>
                                @enderror
                                <small class="text-muted"><i class="bi bi-info-circle"></i> Jika diisi, akan muncul di
                                    format nomor surat: XXX/TE-EKS/<strong>KODE PERIHAL</strong>/BULAN/TAHUN. Kosongkan jika
                                    tidak diperlukan.</small>
                            </div>

                            <div class="form-group mb-3">
                                <label for="custom_number" class="form-label"><small>Nomor Surat Manual <span
                                            class="text-muted">(Opsional)</span></small></label>
                                <input type="number" name="custom_number" id="custom_number"
                                    class="form-control @error('custom_number') is-invalid @enderror"
                                    value="{{ old('custom_number', $surat->custom_number) }}"
                                    placeholder="Contoh: 1, 5, 10">
                                @error('custom_number')
                                    <div class="invalid-feedback">{{ $message }}</div>
                                @enderror
                                <small class="text-muted">
                                    <i class="bi bi-exclamation-triangle"></i>
                                    Isi hanya jika ingin menggunakan nomor manual. Kosongkan untuk otomatis.
                                </small>

                                <!-- Live Preview Badge -->
                                <div id="nomor-preview-container" class="alert alert-secondary mt-2 d-none">
                                    <div class="d-flex align-items-center">
                                        <span id="preview-icon" class="me-2 spinner-border spinner-border-sm"
                                            role="status"></span>
                                        <div>
                                            <strong>Format:</strong> <span id="preview-text">Checking...</span>
                                            <span id="preview-badge" class="badge bg-secondary ms-2">-</span>
                                        </div>
                                    </div>
                                </div>
                            </div>

                            <div class="form-group mb-3">
                                <label for="lampiran" class="form-label"><small>Lampiran</small></label>
                                <input type="text" name="lampiran" id="lampiran"
                                    class="form-control @error('lampiran') is-invalid @enderror"
                                    value="{{ old('lampiran', $surat->lampiran) }}">
                                @error('lampiran')
                                    <div class="invalid-feedback">{{ $message }}</div>
                                @enderror
                            </div>

                            <hr class="mt-5">
                            <h5 class="badge bg-info text-wrap">Tujuan Surat</h5>

                            <div class="form-group mb-3">
                                <label for="tujuan_nama" class="form-label"><small>Kepada Yth. <span
                                            class="text-danger">*</span></small></label>
                                <input type="text" name="tujuan_nama" id="tujuan_nama"
                                    class="form-control @error('tujuan_nama') is-invalid @enderror"
                                    value="{{ old('tujuan_nama', $surat->tujuan_nama) }}" required>
                                @error('tujuan_nama')
                                    <div class="invalid-feedback">{{ $message }}</div>
                                @enderror
                            </div>

                            <div class="row">
                                <div class="col-md-6">
                                    <div class="form-group mb-3">
                                        <label for="tujuan_perusahaan" class="form-label"><small>Nama
                                                Perusahaan/Instansi</small></label>
                                        <input type="text" name="tujuan_perusahaan" id="tujuan_perusahaan"
                                            class="form-control @error('tujuan_perusahaan') is-invalid @enderror"
                                            value="{{ old('tujuan_perusahaan', $surat->tujuan_perusahaan) }}">
                                        @error('tujuan_perusahaan')
                                            <div class="invalid-feedback">{{ $message }}</div>
                                        @enderror
                                    </div>
                                </div>
                                <div class="col-md-6">
                                    <div class="form-group mb-3">
                                        <label for="tujuan_tempat" class="form-label"><small>Tempat</small></label>
                                        <input type="text" name="tujuan_tempat" id="tujuan_tempat"
                                            class="form-control @error('tujuan_tempat') is-invalid @enderror"
                                            value="{{ old('tujuan_tempat', $surat->tujuan_tempat) }}">
                                        @error('tujuan_tempat')
                                            <div class="invalid-feedback">{{ $message }}</div>
                                        @enderror
                                    </div>
                                </div>
                            </div>

                            <hr class="mt-5">
                            <h5 class="badge bg-info text-wrap">Isi Surat</h5>

                            <div class="form-group mb-3">
                                <label for="salam_pembuka" class="form-label"><small>Salam Pembuka</small></label>
                                <input type="text" name="salam_pembuka" id="salam_pembuka"
                                    class="form-control @error('salam_pembuka') is-invalid @enderror"
                                    value="{{ old('salam_pembuka', $surat->salam_pembuka) }}">
                                @error('salam_pembuka')
                                    <div class="invalid-feedback">{{ $message }}</div>
                                @enderror
                            </div>

                            <div class="form-group mb-3">
                                <label for="isi_surat" class="form-label"><small>Isi Surat <span
                                            class="text-danger">*</span></small></label>
                                <textarea name="isi_surat" id="isi_surat" rows="12"
                                    class="form-control @error('isi_surat') is-invalid @enderror"
                                    required>{{ old('isi_surat', $surat->isi_surat) }}</textarea>
                                @error('isi_surat')
                                    <div class="invalid-feedback">{{ $message }}</div>
                                @enderror
                                <div class="d-flex justify-content-between align-items-center mt-2">
                                    <small class="text-muted"><i class="bi bi-info-circle"></i> Gunakan toolbar
                                        untuk memformat teks. Tekan Enter untuk paragraf baru.</small>
                                    <small id="lineCounter" class="badge bg-secondary">0 / 26 baris</small>
                                </div>
                                <div id="lineWarning" class="alert alert-warning mt-2 py-2 d-none">
                                    <i class="bi bi-exclamation-triangle"></i> Isi surat melebihi 26 baris. Konten mungkin
                                    terpotong di PDF.
                                </div>
                            </div>

                            <hr class="mt-5">
                            <h5 class="badge bg-info text-wrap">Penandatangan</h5>

                            <div class="row">
                                <div class="col-md-6">
                                    <div class="form-group mb-3">
                                        <label for="penandatangan_nama" class="form-label"><small>Nama Penandatangan <span
                                                    class="text-danger">*</span></small></label>
                                        <input type="text" name="penandatangan_nama" id="penandatangan_nama"
                                            class="form-control @error('penandatangan_nama') is-invalid @enderror"
                                            value="{{ old('penandatangan_nama', $surat->penandatangan_nama) }}" required>
                                        @error('penandatangan_nama')
                                            <div class="invalid-feedback">{{ $message }}</div>
                                        @enderror
                                    </div>
                                </div>
                                <div class="col-md-6">
                                    <div class="form-group mb-3">
                                        <label for="penandatangan_jabatan" class="form-label"><small>Jabatan <span
                                                    class="text-danger">*</span></small></label>
                                        <input type="text" name="penandatangan_jabatan" id="penandatangan_jabatan"
                                            class="form-control @error('penandatangan_jabatan') is-invalid @enderror"
                                            value="{{ old('penandatangan_jabatan', $surat->penandatangan_jabatan) }}"
                                            required>
                                        @error('penandatangan_jabatan')
                                            <div class="invalid-feedback">{{ $message }}</div>
                                        @enderror
                                    </div>
                                </div>
                            </div>

                            <hr class="mt-5">

                            <div class="d-flex justify-content-between">
                                <a href="{{ route('admin.surat.index') }}" class="btn btn-secondary">
                                    <i class="bi bi-arrow-left"></i> Kembali
                                </a>
                                <button type="submit" class="btn btn-primary">
                                    <i class="bi bi-save"></i> Update Surat
                                </button>
                            </div>
                        </div>
                    </form>
                </div>
            </div>
        </section>
    </div>
@endsection

@section('script')
    <!-- Summernote JS (Lite version for Bootstrap 5) -->
    <script src="https://cdn.jsdelivr.net/npm/summernote@0.8.18/dist/summernote-lite.min.js"></script>
    <script>
        $(document).ready(function () {
            const MAX_LINES = 26;

            function countLines(html) {
                const temp = document.createElement('div');
                temp.innerHTML = html;
                temp.style.cssText = 'position:absolute;visibility:hidden;width:500px;font-family:"Times New Roman",Times,serif;font-size:12pt;line-height:1.5;';
                document.body.appendChild(temp);

                let lineCount = 0;
                const paragraphs = temp.querySelectorAll('p, li');

                if (paragraphs.length > 0) {
                    paragraphs.forEach(p => {
                        const text = p.textContent || '';
                        lineCount += Math.max(1, Math.ceil(text.length / 80));
                    });
                } else {
                    const text = temp.textContent || '';
                    const lines = text.split('\n');
                    lines.forEach(line => {
                        lineCount += Math.max(1, Math.ceil(line.length / 80));
                    });
                }

                document.body.removeChild(temp);
                return lineCount;
            }

            function updateLineCounter() {
                const html = $('#isi_surat').summernote('code');
                const lines = countLines(html);
                const counter = $('#lineCounter');
                const warning = $('#lineWarning');

                counter.text(lines + ' / ' + MAX_LINES + ' baris');

                if (lines > MAX_LINES) {
                    counter.removeClass('bg-secondary bg-success').addClass('bg-danger');
                    warning.removeClass('d-none');
                } else if (lines > MAX_LINES - 3) {
                    counter.removeClass('bg-secondary bg-danger').addClass('bg-warning');
                    warning.addClass('d-none');
                } else {
                    counter.removeClass('bg-danger bg-warning').addClass('bg-success');
                    warning.addClass('d-none');
                }
            }

            $('#isi_surat').summernote({
                height: 300,
                toolbar: [
                    ['style', ['bold', 'italic', 'underline']],
                    ['para', ['ul', 'ol', 'paragraph']],
                    ['view', ['codeview']],
                    ['misc', ['undo', 'redo']]
                ],
                placeholder: 'Tulis isi surat di sini...',
                disableDragAndDrop: true,
                callbacks: {
                    onInit: function () {
                        $('.note-editable').css('font-family', "'Times New Roman', Times, serif");
                        setTimeout(updateLineCounter, 100);
                    },
                    onChange: function (contents) {
                        updateLineCounter();
                    },
                    onKeyup: function () {
                        updateLineCounter();
                    }
                }
            });

            // Logic Check Nomor Surat Live
            let checkTimeout;
            function checkNomorSurat() {
                clearTimeout(checkTimeout);

                // Show loading state
                $('#nomor-preview-container').removeClass('d-none alert-success alert-danger alert-info').addClass('alert-secondary');
                $('#preview-icon').attr('class', 'me-2 spinner-border spinner-border-sm');
                $('#preview-text').text('Mengambil preview format...');
                $('#preview-badge').text('Checking...');

                checkTimeout = setTimeout(() => {
                    let tipe = $('#tipe').val();
                    let tanggal = $('#tanggal_surat').val();
                    let sequence = $('#sequence').val();
                    let customNumber = $('#custom_number').val();
                    let ignoreId = "{{ $surat->id }}";

                    $.post("{{ route('admin.surat.check-nomor') }}", {
                        _token: "{{ csrf_token() }}",
                        tipe: tipe,
                        tanggal_surat: tanggal,
                        sequence: sequence,
                        custom_number: customNumber,
                        ignore_id: ignoreId
                    })
                        .done(function (res) {
                            let containerClass = res.available ? 'alert-success' : 'alert-danger';
                            let iconClass = res.available ? 'bi bi-check-circle-fill text-success' : 'bi bi-x-circle-fill text-danger';
                            let badgeClass = res.available ? 'bg-success' : 'bg-danger';
                            let badgeText = res.available ? 'Tersedia' : 'Sudah Digunakan';

                            // Kalau ini auto preview (tanpa custom number) dan available, kita kasih info aja
                            // Tapi hati-hati: di Edit mode, "available" bisa berarti nomor saat ini.
                            // checkNomor backend sudah handle ignoreId, jadi kalau nomor sama dgn current, status available = true.

                            if (res.is_auto && res.available) {
                                containerClass = 'alert-info';
                                iconClass = 'bi bi-info-circle-fill text-info';
                                badgeClass = 'bg-info text-dark';
                                badgeText = 'Format Saat Ini / Estimasi';
                            }

                            $('#nomor-preview-container').removeClass('alert-secondary alert-success alert-danger alert-info').addClass(containerClass);
                            $('#preview-icon').attr('class', 'me-2 ' + iconClass + ' fs-5');
                            $('#preview-text').text(res.nomor);
                            $('#preview-badge').attr('class', 'badge ms-2 ' + badgeClass).text(badgeText);
                        })
                        .fail(function () {
                            $('#nomor-preview-container').addClass('alert-danger');
                            $('#preview-text').text('Gagal memproses cek nomor.');
                        });
                }, 500);
            }

            // Listen to inputs
            $('#tipe, #tanggal_surat, #sequence, #custom_number').on('change keyup', function () {
                checkNomorSurat();
            });

            // Initial check
            checkNomorSurat();
        });
    </script>
@endsection