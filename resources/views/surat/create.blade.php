@extends('layouts.admin.main')

@section('title', 'Buat Surat Baru')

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
    <style>
        .accordion-button:not(.collapsed) {
            background-color: #e8f4fc;
            color: #0d6efd;
        }

        .accordion-button:focus {
            box-shadow: none;
            border-color: #94bde9;
        }

        .section-icon {
            width: 28px;
            height: 28px;
            border-radius: 50%;
            display: inline-flex;
            align-items: center;
            justify-content: center;
            margin-right: 10px;
            font-size: 14px;
        }

        .section-complete {
            background-color: #198754;
            color: white;
        }

        .section-active {
            background-color: #0d6efd;
            color: white;
        }

        .section-pending {
            background-color: #e9ecef;
            color: #6c757d;
        }

        .sticky-actions {
            position: sticky;
            bottom: 0;
            background: white;
            padding: 15px 20px;
            border-top: 1px solid #dee2e6;
            margin: 0 -20px -20px -20px;
            z-index: 100;
            box-shadow: 0 -2px 10px rgba(0, 0, 0, 0.05);
        }

        .form-section-summary {
            font-size: 12px;
            color: #6c757d;
            margin-top: 5px;
        }

        .accordion-body {
            background-color: #fafbfc;
        }
    </style>

    <div class="page-heading">
        <section class="section">
            <div class="card">
                <div class="card-header">
                    <div class="d-flex justify-content-between align-items-center">
                        <div>
                            <h3 class="mb-1">Buat Surat Baru</h3>
                            <small class="text-muted">Lengkapi semua bagian untuk membuat surat</small>
                        </div>
                        <!-- <a href="{{ route('admin.surat.index') }}" class="btn btn-outline-secondary btn-sm">
                                                                                <i class="bi bi-arrow-left"></i> Kembali
                                                                            </a> -->
                    </div>
                    <hr style="border: 2px solid #94bde9;">
                </div>
                <div class="card-body pb-2">
                    @if(session('error'))
                        <div class="alert alert-danger alert-dismissible fade show" role="alert">
                            {{ session('error') }}
                            <button type="button" class="btn-close" data-bs-dismiss="alert" aria-label="Close"></button>
                        </div>
                    @endif

                    <form action="{{ route('admin.surat.store') }}" method="POST" id="suratForm">
                        @csrf

                        <div class="accordion pb-5" id="suratAccordion">
                            <!-- Section 1: Informasi Surat -->
                            <div class="accordion-item">
                                <h2 class="accordion-header" id="headingInfo">
                                    <button class="accordion-button" type="button" data-bs-toggle="collapse"
                                        data-bs-target="#collapseInfo" aria-expanded="true" aria-controls="collapseInfo">
                                        <span class="section-icon section-active" id="iconInfo">1</span>
                                        <div>
                                            <strong>Informasi Surat</strong>
                                            <div class="form-section-summary" id="summaryInfo">Tipe, tanggal, perihal, dan
                                                lampiran</div>
                                        </div>
                                    </button>
                                </h2>
                                <div id="collapseInfo" class="accordion-collapse collapse show"
                                    aria-labelledby="headingInfo" data-bs-parent="#suratAccordion">
                                    <div class="accordion-body">
                                        <div class="row">
                                            <div class="col-md-4">
                                                <div class="form-group mb-3">
                                                    <label for="tipe" class="form-label text-muted"><small>Tipe Surat <span
                                                                class="text-danger">*</span></small></label>
                                                    <select name="tipe" id="tipe"
                                                        class="form-select @error('tipe') is-invalid @enderror" required>
                                                        <option value="external" {{ old('tipe') == 'external' ? 'selected' : '' }}>📤 External</option>
                                                        <option value="internal" {{ old('tipe') == 'internal' ? 'selected' : '' }}>📥 Internal</option>
                                                    </select>
                                                    @error('tipe')
                                                        <div class="invalid-feedback">{{ $message }}</div>
                                                    @enderror
                                                </div>
                                            </div>
                                            <div class="col-md-4">
                                                <div class="form-group mb-3">
                                                    <label for="tanggal_surat" class="form-label text-muted"><small>Tanggal
                                                            Surat
                                                            <span class="text-danger">*</span></small></label>
                                                    <input type="date" name="tanggal_surat" id="tanggal_surat"
                                                        class="form-control @error('tanggal_surat') is-invalid @enderror"
                                                        value="{{ old('tanggal_surat', date('Y-m-d')) }}" required>
                                                    @error('tanggal_surat')
                                                        <div class="invalid-feedback">{{ $message }}</div>
                                                    @enderror
                                                </div>
                                            </div>
                                            <div class="col-md-4">
                                                <div class="form-group mb-3">
                                                    <label for="lampiran"
                                                        class="form-label text-muted"><small>Lampiran</small></label>
                                                    <input type="text" name="lampiran" id="lampiran"
                                                        class="form-control @error('lampiran') is-invalid @enderror"
                                                        value="{{ old('lampiran') }}" placeholder="Cth: 2 (dua) Halaman">
                                                    @error('lampiran')
                                                        <div class="invalid-feedback">{{ $message }}</div>
                                                    @enderror
                                                </div>
                                            </div>
                                        </div>
                                        <div class="form-group mb-3">
                                            <label for="perihal" class="form-label text-muted"><small>Perihal <span
                                                        class="text-danger">*</span></small></label>
                                            <input type="text" name="perihal" id="perihal"
                                                class="form-control @error('perihal') is-invalid @enderror"
                                                value="{{ old('perihal') }}"
                                                placeholder="Contoh: Penawaran Kegiatan Pelatihan" required>
                                            @error('perihal')
                                                <div class="invalid-feedback">{{ $message }}</div>
                                            @enderror
                                        </div>
                                        <!-- <div class="form-group mb-3">
                                                                            <label for="custom_number" class="form-label text-muted"><small>Nomor Surat
                                                                                    Manual <span class="text-muted">(Opsional)</span></small></label>
                                                                            <input type="number" name="custom_number" id="custom_number"
                                                                                class="form-control @error('custom_number') is-invalid @enderror"
                                                                                value="{{ old('custom_number') }}"
                                                                                placeholder="Contoh: 1, 5, 10 (Format otomatis: 001, 005, 010)">
                                                                            @error('custom_number')
                                                                                <div class="invalid-feedback">{{ $message }}</div>
                                                                            @enderror
                                                                            <small class="text-muted">
                                                                                <i class="bi bi-exclamation-triangle"></i>
                                                                                <strong>Hati-hati:</strong> Isi hanya jika ingin <strong>melewati urutan
                                                                                    otomatis</strong> (misal loncat nomor) atau <strong>sisip nomor</strong>
                                                                                (backdate).<br>
                                                                                Kosongkan untuk menggunakan penomoran otomatis.
                                                                            </small>
                                                                        </div> -->
                                        <div class="form-group mb-3">
                                            <label for="sequence" class="form-label text-muted"><small>Kode Perihal
                                                    <span class="text-muted">(Opsional)</span></small></label>
                                            <input type="text" name="sequence" id="sequence"
                                                class="form-control @error('sequence') is-invalid @enderror"
                                                value="{{ old('sequence') }}"
                                                placeholder="Contoh: 001, PEL-001, atau kosongkan jika tidak diperlukan">
                                            @error('sequence')
                                                <div class="invalid-feedback">{{ $message }}</div>
                                            @enderror
                                            <small class="text-muted"><i class="bi bi-info-circle"></i> Jika diisi, akan
                                                muncul di format nomor surat:
                                                XXX/TE-EKS/<strong>KODE PERIHAL</strong>/BULAN/TAHUN. Kosongkan jika tidak
                                                diperlukan.</small>
                                        </div>
                                        <div class="form-group mb-3">
                                            <label for="custom_number" class="form-label text-muted"><small>Nomor Surat
                                                    Manual <span class="text-muted">(Opsional)</span></small></label>
                                            <input type="number" name="custom_number" id="custom_number"
                                                class="form-control @error('custom_number') is-invalid @enderror"
                                                value="{{ old('custom_number') }}"
                                                placeholder="Contoh: 1, 5, 10 (Format otomatis: 001, 005, 010)">
                                            @error('custom_number')
                                                <div class="invalid-feedback">{{ $message }}</div>
                                            @enderror
                                            <small class="text-muted">
                                                <i class="bi bi-exclamation-triangle"></i>
                                                <strong>Hati-hati:</strong> Isi hanya jika ingin <strong>melewati urutan
                                                    otomatis</strong> (misal loncat nomor) atau <strong>sisip nomor</strong>
                                                (backdate).<br>
                                                Kosongkan untuk menggunakan penomoran otomatis.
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
                                        <div class="text-end">
                                            <button type="button" class="btn btn-primary btn-sm"
                                                onclick="openSection('collapseTujuan')">
                                                Lanjut <i class="bi bi-arrow-right"></i>
                                            </button>
                                        </div>
                                    </div>
                                </div>
                            </div>

                            <!-- Section 2: Tujuan Surat -->
                            <div class="accordion-item">
                                <h2 class="accordion-header" id="headingTujuan">
                                    <button class="accordion-button collapsed" type="button" data-bs-toggle="collapse"
                                        data-bs-target="#collapseTujuan" aria-expanded="false"
                                        aria-controls="collapseTujuan">
                                        <span class="section-icon section-pending" id="iconTujuan">2</span>
                                        <div>
                                            <strong>Tujuan Surat</strong>
                                            <div class="form-section-summary" id="summaryTujuan">Kepada siapa surat
                                                ditujukan</div>
                                        </div>
                                    </button>
                                </h2>
                                <div id="collapseTujuan" class="accordion-collapse collapse" aria-labelledby="headingTujuan"
                                    data-bs-parent="#suratAccordion">
                                    <div class="accordion-body">
                                        <div class="form-group mb-3">
                                            <label for="tujuan_nama" class="form-label text-muted"><small>Kepada Yth.
                                                    <span class="text-danger">*</span></small></label>
                                            <input type="text" name="tujuan_nama" id="tujuan_nama"
                                                class="form-control @error('tujuan_nama') is-invalid @enderror"
                                                value="{{ old('tujuan_nama') }}" placeholder="Contoh: Bapak/Ibu Pimpinan"
                                                required>
                                            @error('tujuan_nama')
                                                <div class="invalid-feedback">{{ $message }}</div>
                                            @enderror
                                        </div>
                                        <div class="row">
                                            <div class="col-md-8">
                                                <div class="form-group mb-3">
                                                    <label for="tujuan_perusahaan" class="form-label text-muted"><small>Nama
                                                            Perusahaan/Instansi</small></label>
                                                    <input type="text" name="tujuan_perusahaan" id="tujuan_perusahaan"
                                                        class="form-control @error('tujuan_perusahaan') is-invalid @enderror"
                                                        value="{{ old('tujuan_perusahaan') }}"
                                                        placeholder="Contoh: PT. United Equipment Indonesia">
                                                    @error('tujuan_perusahaan')
                                                        <div class="invalid-feedback">{{ $message }}</div>
                                                    @enderror
                                                </div>
                                            </div>
                                            <div class="col-md-4">
                                                <div class="form-group mb-3">
                                                    <label for="tujuan_tempat"
                                                        class="form-label text-muted"><small>Di</small></label>
                                                    <input type="text" name="tujuan_tempat" id="tujuan_tempat"
                                                        class="form-control @error('tujuan_tempat') is-invalid @enderror"
                                                        value="{{ old('tujuan_tempat', 'Tempat') }}">
                                                    @error('tujuan_tempat')
                                                        <div class="invalid-feedback">{{ $message }}</div>
                                                    @enderror
                                                </div>
                                            </div>
                                        </div>
                                        <div class="d-flex justify-content-between">
                                            <button type="button" class="btn btn-outline-secondary btn-sm"
                                                onclick="openSection('collapseInfo')">
                                                <i class="bi bi-arrow-left"></i> Sebelumnya
                                            </button>
                                            <button type="button" class="btn btn-primary btn-sm"
                                                onclick="openSection('collapseIsi')">
                                                Lanjut <i class="bi bi-arrow-right"></i>
                                            </button>
                                        </div>
                                    </div>
                                </div>
                            </div>

                            <!-- Section 3: Isi & Penandatangan -->
                            <div class="accordion-item">
                                <h2 class="accordion-header" id="headingIsi">
                                    <button class="accordion-button collapsed" type="button" data-bs-toggle="collapse"
                                        data-bs-target="#collapseIsi" aria-expanded="false" aria-controls="collapseIsi">
                                        <span class="section-icon section-pending" id="iconIsi">3</span>
                                        <div>
                                            <strong>Isi Surat & Penandatangan</strong>
                                            <div class="form-section-summary" id="summaryIsi">Konten surat dan info
                                                penandatangan</div>
                                        </div>
                                    </button>
                                </h2>
                                <div id="collapseIsi" class="accordion-collapse collapse" aria-labelledby="headingIsi"
                                    data-bs-parent="#suratAccordion">
                                    <div class="accordion-body">
                                        <div class="row">
                                            <div class="col-md-4">
                                                <div class="form-group mb-3">
                                                    <label for="salam_pembuka" class="form-label text-muted"><small>Salam
                                                            Pembuka</small></label>
                                                    <input type="text" name="salam_pembuka" id="salam_pembuka"
                                                        class="form-control @error('salam_pembuka') is-invalid @enderror"
                                                        value="{{ old('salam_pembuka', 'Salam Sejahtera,') }}">
                                                    @error('salam_pembuka')
                                                        <div class="invalid-feedback">{{ $message }}</div>
                                                    @enderror
                                                </div>
                                            </div>
                                            <div class="col-md-4">
                                                <div class="form-group mb-3">
                                                    <label for="penandatangan_nama"
                                                        class="form-label text-muted"><small>Nama Penandatangan
                                                            <span class="text-danger">*</span></small></label>
                                                    <input type="text" name="penandatangan_nama" id="penandatangan_nama"
                                                        class="form-control @error('penandatangan_nama') is-invalid @enderror"
                                                        value="{{ old('penandatangan_nama', 'Fawwaz Chaidir, S.Psi.') }}"
                                                        required>
                                                    @error('penandatangan_nama')
                                                        <div class="invalid-feedback">{{ $message }}</div>
                                                    @enderror
                                                </div>
                                            </div>
                                            <div class="col-md-4">
                                                <div class="form-group mb-3">
                                                    <label for="penandatangan_jabatan"
                                                        class="form-label text-muted"><small>Jabatan
                                                            <span class="text-danger">*</span></small></label>
                                                    <input type="text" name="penandatangan_jabatan"
                                                        id="penandatangan_jabatan"
                                                        class="form-control @error('penandatangan_jabatan') is-invalid @enderror"
                                                        value="{{ old('penandatangan_jabatan', 'Direktur Utama') }}"
                                                        required>
                                                    @error('penandatangan_jabatan')
                                                        <div class="invalid-feedback">{{ $message }}</div>
                                                    @enderror
                                                </div>
                                            </div>
                                        </div>

                                        <div class="form-group mb-3">
                                            <label for="isi_surat" class="form-label text-muted fs-6"><small>Isi
                                                    Surat <span class="text-danger">*</span></small></label>
                                            <textarea name="isi_surat" id="isi_surat" rows="8"
                                                class="form-control @error('isi_surat') is-invalid @enderror"
                                                required>{{ old('isi_surat') }}</textarea>
                                            @error('isi_surat')
                                                <div class="invalid-feedback">{{ $message }}</div>
                                            @enderror
                                            <div class="d-flex justify-content-between align-items-center mt-2">
                                                <small class="text-muted"><i class="bi bi-info-circle"></i> Gunakan toolbar
                                                    untuk memformat teks (Bold, Italic, dll). Tekan Enter untuk paragraf
                                                    baru.</small>
                                                <small id="lineCounter" class="badge bg-secondary">0 / 26 baris</small>
                                            </div>
                                            <div id="lineWarning" class="alert alert-warning mt-2 py-2 d-none">
                                                <i class="bi bi-exclamation-triangle"></i> Isi surat melebihi 26 baris.
                                                Konten mungkin terpotong di PDF.
                                            </div>
                                        </div>

                                        <div class="text-start">
                                            <button type="button" class="btn btn-outline-secondary btn-sm"
                                                onclick="openSection('collapseTujuan')">
                                                <i class="bi bi-arrow-left"></i> Sebelumnya
                                            </button>
                                        </div>
                                    </div>
                                </div>
                            </div>
                        </div>

                        <div class="d-flex justify-content-between align-items-center pb-5">
                            <a href="{{ route('admin.surat.index') }}" class="btn btn-secondary">
                                <i class="bi bi-arrow-left"></i> Kembali
                            </a>
                            <div class="text-muted"><small>
                                    <i class="bi bi-info-circle"></i> Surat akan disimpan sebagai <strong>Draft</strong>
                                </small></div>

                            <div class="d-flex gap-2">
                                <button type="button" class="btn btn-outline-primary me-2" onclick="expandAll()">
                                    <i class="bi bi-arrows-expand"></i> Buka Semua
                                </button>
                                <button type="submit" class="btn btn-primary">
                                    <i class="bi bi-save"></i> Simpan Draft
                                </button>
                            </div>
                        </div>


                    </form>
                </div>
            </div>
        </section>
    </div>

    <script>
        function openSection(sectionId) {
            // Close all
            document.querySelectorAll('.accordion-collapse').forEach(el => {
                el.classList.remove('show');
            });
            document.querySelectorAll('.accordion-button').forEach(el => {
                el.classList.add('collapsed');
            });

            // Open target
            document.getElementById(sectionId).classList.add('show');
            document.querySelector('[data-bs-target="#' + sectionId + '"]').classList.remove('collapsed');

            // Update icons
            updateSectionIcons();

            // Scroll to top of card
            document.querySelector('.card').scrollIntoView({ behavior: 'smooth', block: 'start' });
        }

        function expandAll() {
            document.querySelectorAll('.accordion-collapse').forEach(el => {
                el.classList.add('show');
            });
            document.querySelectorAll('.accordion-button').forEach(el => {
                el.classList.remove('collapsed');
            });
        }

        function updateSectionIcons() {
            const sections = ['Info', 'Tujuan', 'Isi'];
            sections.forEach(section => {
                const collapse = document.getElementById('collapse' + section);
                const icon = document.getElementById('icon' + section);

                if (collapse.classList.contains('show')) {
                    icon.className = 'section-icon section-active';
                } else {
                    icon.className = 'section-icon section-pending';
                }
            });
        }

        // Update icons on accordion change
        document.querySelectorAll('.accordion-collapse').forEach(el => {
            el.addEventListener('shown.bs.collapse', updateSectionIcons);
            el.addEventListener('hidden.bs.collapse', updateSectionIcons);
        });
    </script>
@endsection

@section('script')
    <!-- Summernote JS (Lite version for Bootstrap 5) -->
    <script src="https://cdn.jsdelivr.net/npm/summernote@0.8.18/dist/summernote-lite.min.js"></script>
    <script>
        $(document).ready(function () {
            const MAX_LINES = 26;

            function countLines(html) {
                // Create temp element to measure
                const temp = document.createElement('div');
                temp.innerHTML = html;
                temp.style.cssText = 'position:absolute;visibility:hidden;width:500px;font-family:"Times New Roman",Times,serif;font-size:12pt;line-height:1.5;';
                document.body.appendChild(temp);

                // Count paragraphs and list items as lines
                let lineCount = 0;
                const paragraphs = temp.querySelectorAll('p, li');

                if (paragraphs.length > 0) {
                    paragraphs.forEach(p => {
                        // Estimate lines based on text length (approx 80 chars per line)
                        const text = p.textContent || '';
                        lineCount += Math.max(1, Math.ceil(text.length / 80));
                    });
                } else {
                    // Plain text - count by newlines and text wrapping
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

                    $.post("{{ route('admin.surat.check-nomor') }}", {
                        _token: "{{ csrf_token() }}",
                        tipe: tipe,
                        tanggal_surat: tanggal,
                        sequence: sequence,
                        custom_number: customNumber
                    })
                        .done(function (res) {
                            let containerClass = res.available ? 'alert-success' : 'alert-danger';
                            let iconClass = res.available ? 'bi bi-check-circle-fill text-success' : 'bi bi-x-circle-fill text-danger';
                            let badgeClass = res.available ? 'bg-success' : 'bg-danger';
                            let badgeText = res.available ? 'Tersedia' : 'Sudah Digunakan';

                            if (res.is_auto && res.available) {
                                containerClass = 'alert-info';
                                iconClass = 'bi bi-info-circle-fill text-info';
                                badgeClass = 'bg-info text-dark';
                                badgeText = 'Estimasi Otomatis';
                            }

                            $('#nomor-preview-container').removeClass('alert-secondary alert-success alert-danger alert-info').addClass(containerClass);
                            $('#preview-icon').attr('class', 'me-2 ' + iconClass + ' fs-5'); // Remove spinner, add icon
                            $('#preview-text').text(res.nomor);
                            $('#preview-badge').attr('class', 'badge ms-2 ' + badgeClass).text(badgeText);
                        })
                        .fail(function () {
                            $('#nomor-preview-container').addClass('alert-danger');
                            $('#preview-text').text('Gagal memproses cek nomor.');
                        });
                }, 500); // Debounce 500ms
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