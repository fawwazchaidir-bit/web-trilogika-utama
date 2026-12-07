@extends('layouts.admin.main')
@section('style')
    <link href="https://cdn.quilljs.com/1.3.6/quill.snow.css" rel="stylesheet">
    <!-- FilePond CSS -->
    <link href="https://unpkg.com/filepond@^4/dist/filepond.css" rel="stylesheet">
    <link href="https://unpkg.com/filepond-plugin-image-preview/dist/filepond-plugin-image-preview.css" rel="stylesheet">
    <style>
        body.theme-dark p {
            margin-bottom: 0rem;
            margin-top: 0;
        }

        .filepond--root {
            margin-bottom: 0;
        }
    </style>
@endsection

@section('content')
    <section class="section">
        <div class="container-fluid">

            <div class="card shadow-sm mb-4">
                <div class="card-body">

                    <div class="d-flex align-items-center justify-content-between mb-4">
                        <h5 class="mb-0">Edit Program</h5>
                        <a href="{{ route('admin.program.schedules.index', $program->id) }}" class="btn btn-warning">
                            Kelola Jadwal
                        </a>
                    </div>
                    @php
                        $firstSchedule = $program->schedules()->orderBy('start_time')->first();
                        $prefillStart = old('start_date', $program->start_date ? \Carbon\Carbon::parse($program->start_date)->format('Y-m-d') : ($firstSchedule ? \Carbon\Carbon::parse($firstSchedule->start_time)->format('Y-m-d') : ''));
                        // Gambar konten: isian terakhir bila form kembali karena validasi gagal (hanya path program-content/),
                        // kalau tidak yang tersimpan di program.
                        $gambarKontenAwal = session()->hasOldInput()
                            ? collect((array) old('content_images', []))
                                ->filter(fn ($path) => is_string($path) && str_starts_with($path, 'program-content/') && ! str_contains($path, '..'))
                                ->values()
                                ->all()
                            : ($program->content_images ?? []);
                        $prefillEnd = old('end_date', $program->end_date ? \Carbon\Carbon::parse($program->end_date)->format('Y-m-d') : ($firstSchedule ? \Carbon\Carbon::parse($firstSchedule->end_time)->format('Y-m-d') : ''));
                    @endphp
                    <form id="form" action="{{ route('admin.program.update', $program->id) }}" method="post"
                        enctype="multipart/form-data">
                        @csrf
                        @method('PATCH')

                        <div class="row g-3">
                            <div class="col-12">
                                <div class="form-group">
                                    <label for="title">Title</label>
                                    <input type="text" id="title" name="title" class="form-control"
                                        value="{{ old('title', $program->title) }}">
                                </div>
                            </div>

                            <div class="col-4">
                                <label>Status</label>
                                <div class="d-flex">
                                    <input type="radio" class="btn-check" name="status" id="status-active" value="active"
                                        autocomplete="off" {{ old('status', $program->status) === 'active' ? 'checked' : '' }}>
                                    <label class="btn btn-outline-success me-2" for="status-active">Active</label>

                                    <input type="radio" class="btn-check" name="status" id="status-inactive"
                                        value="inactive" autocomplete="off" {{ old('status', $program->status) === 'inactive' ? 'checked' : '' }}>
                                    <label class="btn btn-outline-secondary" for="status-inactive">Inactive</label>
                                </div>
                            </div>

                            <div class="col-4">
                                <div class="form-group">
                                    <label for="tipe_pelaksanaan">Tipe Pelaksanaan</label>
                                    <select name="tipe_pelaksanaan" id="tipe_pelaksanaan" class="form-select">
                                        <option value="online" {{ old('tipe_pelaksanaan', $program->tipe_pelaksanaan) === 'online' ? 'selected' : '' }}>Full Online</option>
                                        <option value="offline" {{ old('tipe_pelaksanaan', $program->tipe_pelaksanaan) === 'offline' ? 'selected' : '' }}>Full Offline
                                        </option>
                                        <option value="hybrid" {{ old('tipe_pelaksanaan', $program->tipe_pelaksanaan) === 'hybrid' ? 'selected' : '' }}>Hybrid (Online &
                                            Offline)</option>
                                    </select>
                                </div>
                            </div>

                            <div class="col-12">
                                <div class="form-group">
                                    <label for="category_id">Kategori & Subkategori</label>
                                    <select name="category_id" id="category_id" class="form-select">
                                        <option value="">Pilih subkategori (opsional)</option>
                                        @foreach(($categories ?? []) as $parent)
                                            <optgroup label="{{ $parent->name }}">
                                                @foreach($parent->children as $child)
                                                    <option value="{{ $child->id }}" {{ (string) old('category_id', $program->category_id) === (string) $child->id ? 'selected' : '' }}>
                                                        {{ $child->name }}</option>
                                                @endforeach
                                            </optgroup>
                                        @endforeach
                                    </select>
                                </div>
                            </div>

                            <div class="col-12">
                                <div class="form-group">
                                    <label for="schema_id">Skema Sertifikasi (Unit Kompetensi)</label>
                                    <select name="schema_id" id="schema_id" class="form-select">
                                        <option value="">Pilih skema (opsional)</option>
                                        @foreach(($schemas ?? []) as $schema)
                                            <option value="{{ $schema->id }}" {{ (string) old('schema_id', $program->schema_id) === (string) $schema->id ? 'selected' : '' }}>
                                                {{ $schema->nomor }} - {{ $schema->judul }}</option>
                                        @endforeach
                                    </select>
                                    <small class="text-muted">Pilih skema untuk menampilkan Unit Kompetensi di halaman
                                        program</small>
                                </div>
                            </div>

                            <div class="col-6">
                                <div class="form-group">
                                    <label for="start_date">Pendaftaran Mulai</label>
                                    <input type="date" name="start_date" id="start_date" class="form-control"
                                        value="{{ $prefillStart }}">
                                </div>
                            </div>
                            <div class="col-6">
                                <div class="form-group">
                                    <label for="end_date">Pendaftaran Selesai</label>
                                    <input type="date" name="end_date" id="end_date" class="form-control"
                                        value="{{ $prefillEnd }}">
                                </div>
                            </div>

                            <div class="col-12">
                                <div class="form-group">
                                    <label for="harga">Harga</label>
                                    <input type="text" name="harga" id="harga" class="form-control"
                                        value="{{ old('harga', $program->harga) }}">
                                    <small class="text-muted d-block mt-1">Isi 0 untuk program gratis: pendaftar langsung terdaftar tanpa pembayaran.</small>
                                </div>
                            </div>

                            <div class="col-12">
                                <div class="form-group">
                                    <label for="image">Image Program (Thumbnail)</label>
                                    <input type="file" class="form-control" name="image" id="image" accept="image/jpeg, image/png, image/jpg, image/webp">
                                    <small class="text-muted d-block mt-1">Ukuran maksimal 2MB, format JPG, JPEG, PNG, atau WebP
                                        dan rekomendasi rasio 1:1</small>
                                    <small id="image-error" class="text-danger d-none mt-1"></small>
                                    <small id="upload-indicator" class="text-primary d-none mt-1 fw-bold">Proses uploading gambar...</small>
                                    @if(!empty($program->image))
                                        <div class="mt-2"><img src="{{ asset('image/program/' . $program->image) }}"
                                                alt="Preview Image" style="max-height:120px"></div>
                                    @endif
                                </div>
                            </div>

                            <!-- FilePond Content Images -->
                            <div class="col-12">
                                <div class="form-group">
                                    <label>Gambar Konten Program</label>
                                    <input type="file" id="content-images" name="content_images[]" multiple>
                                    <small class="text-muted">Upload gambar untuk ditampilkan di halaman detail
                                        program.</small>
                                </div>
                            </div>

                            <div class="col-12">
                                <div class="form-group">
                                    <label>Content (Deskripsi Program)</label>
                                    <div id="editor" style="min-height: 240px;"></div>
                                    <input type="hidden" id="content-old" value="{{ \App\Support\HtmlSanitizer::untukForm('content', $program->content) }}">
                                    <textarea name="content" id="quill-content" hidden></textarea>
                                    <small class="text-muted">Untuk gambar, gunakan fitur "Gambar Konten Program" di
                                        atas.</small>
                                </div>
                            </div>

                            <div class="col-12">
                                <div class="form-group">
                                    <label for="link">Link</label>
                                    <input type="text" name="link" id="link" class="form-control"
                                        value="{{ old('link', $program->link) }}">
                                </div>
                            </div>

                            <div class="col-12">
                                <div class="form-group">
                                    <label for="harga_dp">Harga DP</label>
                                    <input type="text" name="harga_dp" id="harga_dp" class="form-control"
                                        value="{{ old('harga_dp', $program->harga_dp) }}">
                                </div>
                            </div>

                            @include('programs._seo_kurikulum', ['program' => $program])

                            <div class="col-12">
                                <div class="form-group">
                                    <label for="meta_pixel_id">Meta Pixel ID</label>
                                    <input type="text" name="meta_pixel_id" id="meta_pixel_id" class="form-control"
                                        value="{{ old('meta_pixel_id', $program->meta_pixel_id) }}"
                                        placeholder="Masukkan Pixel ID (opsional)">
                                    <small class="text-muted">Pixel ID khusus untuk tracking campaign program ini</small>
                                </div>
                            </div>

                            <div class="col-12">
                                <div class="form-group">
                                    <label for="lms_course_id">Link ke LMS Course <span
                                            class="badge bg-info">Integrasi</span></label>
                                    <select name="lms_course_id" id="lms_course_id" class="form-select">
                                        <option value="">-- Tidak terhubung ke LMS --</option>
                                        @forelse($lmsCourses ?? [] as $course)
                                            <option value="{{ $course['id'] }}" {{ (string) old('lms_course_id', $program->lms_course_id) === (string) $course['id'] ? 'selected' : '' }}>
                                                {{ $course['title'] }} (ID: {{ $course['id'] }})
                                            </option>
                                        @empty
                                            @if($program->lms_course_id)
                                                <option value="{{ $program->lms_course_id }}" selected>Course ID:
                                                    {{ $program->lms_course_id }} (LMS tidak tersedia)</option>
                                            @else
                                                <option value="" disabled>Tidak dapat mengambil data dari LMS</option>
                                            @endif
                                        @endforelse
                                    </select>
                                    <small class="text-primary">Jika dipilih, peserta akan otomatis didaftarkan ke LMS
                                        setelah pembayaran lunas. Jadwal belajar mandiri akan otomatis dibuat.</small>
                                </div>
                            </div>

                            <div class="col-12 d-flex justify-content-between">
                                <a class="btn btn-light" href="{{ route('admin.program.index') }}">Kembali</a>
                                <button class="btn btn-primary" id="submit-button" type="submit">Simpan</button>
                            </div>
                        </div>
                    </form>

                </div>
            </div>

        </div>
    </section>
@endsection

@section('script')
    <script src="https://cdn.quilljs.com/1.3.6/quill.js"></script>
    <!-- FilePond JS -->
    <script src="https://unpkg.com/filepond-plugin-image-preview/dist/filepond-plugin-image-preview.js"></script>
    <script src="https://unpkg.com/filepond@^4/dist/filepond.js"></script>
    <script>
        document.addEventListener('DOMContentLoaded', function() {
            var imageInput = document.getElementById('image');
            var imageError = document.getElementById('image-error');
            
            if (imageInput) {
                imageInput.addEventListener('change', function() {
                    if (imageError) {
                        imageError.classList.add('d-none');
                        imageError.innerText = '';
                    }
                    
                    var file = this.files[0];
                    if (file) {
                        var maxSize = 2 * 1024 * 1024; // 2MB
                        if (file.size > maxSize) {
                            if (imageError) {
                                imageError.innerText = 'Gagal: Ukuran file melebihi batas maksimal 2MB. Silakan pilih file yang lebih kecil.';
                                imageError.classList.remove('d-none');
                            }
                            this.value = ''; // Reset input
                        }               
                    }
                });
            }
        });

        // Quill toolbar WITHOUT image and video (disabled to prevent base64 storage)
        let toolbarOptions = [
            ['bold', 'italic', 'underline', 'strike'],
            ['blockquote', 'link'], // Removed 'image' and 'video'
            [{ 'list': 'ordered' }, { 'list': 'bullet' }],
            [{ 'header': [1, 2, 3, 4, 5, 6, false] }],
            [{ 'align': [] }],
        ];

        var quill = new Quill('#editor', {
            theme: 'snow',
            modules: { toolbar: toolbarOptions }
        });

        // Load existing content
        var oldContent = document.getElementById('content-old').value;
        if (oldContent) {
            quill.root.innerHTML = oldContent;
        }

        // Block paste image - only allow text paste
        document.querySelector('#editor').addEventListener('paste', function (e) {
            var items = (e.clipboardData || e.originalEvent.clipboardData).items;
            for (var i = 0; i < items.length; i++) {
                if (items[i].kind === 'file' && items[i].type.indexOf('image') !== -1) {
                    e.preventDefault();
                    alert('Untuk menambahkan gambar, gunakan fitur "Gambar Konten Program" di atas.');
                    return;
                }
            }
        });

        // Setup FilePond
        FilePond.registerPlugin(FilePondPluginImagePreview);

        // Prepare existing images for FilePond
        var existingImages = @json($gambarKontenAwal);
        var existingFiles = existingImages.map(function (path) {
            return {
                source: path,
                options: {
                    type: 'local',
                    file: {
                        name: path.split('/').pop(),
                        size: 0
                    },
                    metadata: {
                        poster: '{{ asset("storage") }}/' + path
                    }
                }
            };
        });

        var pond = FilePond.create(document.querySelector('#content-images'), {
            allowMultiple: true,
            maxFiles: 20,
            files: existingFiles,
            name: 'content_images', // This sets the field name for upload
            server: {
                process: {
                    url: '{{ route("admin.program.upload-content-image") }}',
                    method: 'POST',
                    headers: {
                        'X-CSRF-TOKEN': '{{ csrf_token() }}'
                    }
                },
                revert: {
                    url: '{{ route("admin.program.delete-content-image") }}',
                    method: 'DELETE',
                    headers: {
                        'X-CSRF-TOKEN': '{{ csrf_token() }}'
                    }
                },
                load: (source, load, error, progress, abort, headers) => {
                    // Load existing images for preview
                    var url = '{{ asset("storage") }}/' + source;
                    fetch(url)
                        .then(response => response.blob())
                        .then(load)
                        .catch(error);
                }
            },
            labelIdle: 'Drag & Drop gambar atau <span class="filepond--label-action">Browse</span>',
            acceptedFileTypes: ['image/jpeg', 'image/png', 'image/jpg', 'image/gif', 'image/webp'],
            maxFileSize: '5MB'
        });

        // Handle form submit
        document.getElementById('form').addEventListener('submit', function (e) {
            // Get Quill content
            document.getElementById('quill-content').value = quill.root.innerHTML;

            // Remove any existing content_images hidden inputs first
            document.querySelectorAll('input[name="content_images[]"]').forEach(el => el.remove());

            // Get FilePond uploaded file paths
            var files = pond.getFiles();
            var uploadedPaths = files
                .filter(file => {
                    var path = file.serverId || file.source;
                    return path && path.includes('program-content/');
                })
                .map(file => file.serverId || file.source);

            // Deduplicate paths using Set
            var uniquePaths = [...new Set(uploadedPaths)];

            console.log('Uploaded paths:', uniquePaths);

            // Create hidden inputs for each image path
            uniquePaths.forEach(function (path) {
                var input = document.createElement('input');
                input.type = 'hidden';
                input.name = 'content_images[]';
                input.value = path;
                document.querySelector('#form').appendChild(input);
            });

            // Show uploading indicator if a file is selected
            var imageInput = document.getElementById('image');
            var uploadIndicator = document.getElementById('upload-indicator');
            var submitButton = document.getElementById('submit-button');

            if (imageInput && imageInput.files.length > 0) {
                if (uploadIndicator) uploadIndicator.classList.remove('d-none');
            }
            if (submitButton) {
                submitButton.innerHTML = 'Menyimpan...';
                submitButton.classList.add('disabled');
                setTimeout(() => submitButton.disabled = true, 50);
            }
        });
    </script>
@endsection