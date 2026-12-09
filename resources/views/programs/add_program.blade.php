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

        /* Konsisten jarak label */
        .form-label {
            font-weight: 500;
            margin-bottom: 6px;
        }

        /* Jarak antar input */
        .form-control,
        .form-select {
            min-height: 42px;
        }

        /* Section spacing */
        .form-section {
            margin-bottom: 1.5rem;
        }

        /* Quill spacing */
        .ql-container {
            min-height: 220px;
        }

        /* FilePond styling */
        .filepond--root {
            margin-bottom: 0;
        }
    </style>
@endsection
@section('content')
    @php
        // Hanya path berkas hasil unggahan FilePond (program-content/...) yang dipulihkan dari old input.
        $gambarKontenLama = collect((array) old('content_images', []))
            ->filter(fn ($path) => is_string($path) && str_starts_with($path, 'program-content/') && ! str_contains($path, '..'))
            ->values()
            ->all();
    @endphp
    <section class="section">

        <div class="container-fluid">
            <div class="card shadow-sm mb-4">
                <div class="card-body">
                    <h3>Add Program</h3>
                    <div class="row g-4">
                        <div class="col-12">
                            <form id="form" action="{{ route('admin.program.store') }}" method="post"
                                enctype="multipart/form-data">
                                @csrf
                                @method('POST')
                                <div class="row">

                                    <div class="col-12">
                                        <div class="form-section">
                                            <label class="form-label">Title</label>
                                            <input type="text" name="title" class="form-control" value="{{ old('title') }}">
                                        </div>
                                    </div>

                                    <div class="col-md-4">
                                        <div class="form-section">
                                            <label class="form-label">Status</label>
                                            <div class="d-flex gap-2">
                                                <input type="radio" class="btn-check" name="status" id="status-active"
                                                    value="active" {{ old('status', 'active') === 'active' ? 'checked' : '' }}>
                                                <label class="btn btn-outline-success" for="status-active">Active</label>

                                                <input type="radio" class="btn-check" name="status" id="status-inactive"
                                                    value="inactive" {{ old('status') === 'inactive' ? 'checked' : '' }}>
                                                <label class="btn btn-outline-secondary"
                                                    for="status-inactive">Inactive</label>
                                            </div>
                                        </div>
                                    </div>

                                    <div class="col-md-4">
                                        <div class="form-section">
                                            <label class="form-label">Tipe Pelaksanaan</label>
                                            <select name="tipe_pelaksanaan" class="form-select">
                                                <option value="online" {{ old('tipe_pelaksanaan', 'online') === 'online' ? 'selected' : '' }}>Full Online</option>
                                                <option value="offline" {{ old('tipe_pelaksanaan') === 'offline' ? 'selected' : '' }}>Full Offline</option>
                                                <option value="hybrid" {{ old('tipe_pelaksanaan') === 'hybrid' ? 'selected' : '' }}>Hybrid (Online & Offline)</option>
                                            </select>
                                        </div>
                                    </div>

                                    <div class="col-12">
                                        <div class="form-section">
                                            <label class="form-label">Kategori & Subkategori</label>
                                            <select name="category_id" class="form-select">
                                                <option value="">Pilih subkategori (opsional)</option>
                                                @foreach($categories as $parent)
                                                    <optgroup label="{{ $parent->name }}">
                                                        @foreach($parent->children as $child)
                                                            <option value="{{ $child->id }}" {{ (string) old('category_id') === (string) $child->id ? 'selected' : '' }}>{{ $child->name }}</option>
                                                        @endforeach
                                                    </optgroup>
                                                @endforeach
                                            </select>
                                        </div>
                                    </div>

                                    <div class="col-12">
                                        <div class="form-section">
                                            <label class="form-label">Skema Sertifikasi (Unit Kompetensi)</label>
                                            <select name="schema_id" class="form-select">
                                                <option value="">Pilih skema (opsional)</option>
                                                @foreach(($schemas ?? []) as $schema)
                                                    <option value="{{ $schema->id }}" {{ (string) old('schema_id') === (string) $schema->id ? 'selected' : '' }}>{{ $schema->nomor }} -
                                                        {{ $schema->judul }}</option>
                                                @endforeach
                                            </select>
                                            <small class="text-muted">Pilih skema untuk menampilkan Unit Kompetensi di
                                                halaman program</small>
                                        </div>
                                    </div>

                                    <div class="col-md-6">
                                        <div class="form-section">
                                            <label class="form-label">Pendaftaran Mulai</label>
                                            <input type="date" name="start_date" class="form-control" value="{{ old('start_date') }}">
                                        </div>
                                    </div>

                                    <div class="col-md-6">
                                        <div class="form-section">
                                            <label class="form-label">Pendaftaran Selesai</label>
                                            <input type="date" name="end_date" class="form-control" value="{{ old('end_date') }}">
                                        </div>
                                    </div>

                                    <div class="col-12">
                                        <div class="form-section">
                                            <label class="form-label">Harga</label>
                                            <input type="text" name="harga" class="form-control" value="{{ old('harga') }}">
                                            <small class="text-muted d-block mt-1">Isi 0 untuk program gratis: pendaftar langsung terdaftar tanpa pembayaran.</small>
                                        </div>
                                    </div>

                                    <div class="col-12">
                                        <div class="form-section">
                                            <label class="form-label" for="basicInput">Harga DP</label>
                                            <input type="text" name="harga_dp" class="form-control" value="{{ old('harga_dp') }}">
                                        </div>
                                    </div>

                                    <div class="col-12">
                                        <div class="form-section">
                                            <label class="form-label">Image (Thumbnail Program)</label>
                                            <input type="file" name="image" id="image-thumbnail" class="form-control" accept="image/jpeg, image/png, image/jpg, image/webp">
                                            <small class="text-muted d-block mt-1">Ukuran maksimal 2MB, format JPG, JPEG, PNG, atau WebP
                                                dan rekomendasi rasio 1:1</small>
                                            <small id="image-error" class="text-danger d-none mt-1"></small>
                                            <small id="upload-indicator" class="text-primary d-none mt-1 fw-bold">Proses uploading gambar...</small>
                                        </div>
                                    </div>

                                    <!-- FilePond Content Images -->
                                    <div class="col-12">
                                        <div class="form-section">
                                            <label class="form-label">Gambar Konten Program</label>
                                            <input type="file" id="content-images" name="content_images[]" multiple>
                                            <small class="text-muted">Upload gambar untuk ditampilkan di halaman detail
                                                program. Bisa upload multiple gambar.</small>
                                        </div>
                                    </div>

                                    <div class="col-12">
                                        <div class="form-section">
                                            <label class="form-label">Content (Deskripsi Program)</label>
                                            <div id="editor"></div>
                                            <input type="hidden" id="content-old" value="{{ \App\Support\HtmlSanitizer::untukForm('content') }}">
                                            <textarea name="content" id="quill-content" hidden></textarea>
                                            <small class="text-muted">Tulis deskripsi program. Untuk gambar, gunakan input
                                                "Gambar Konten Program" di atas.</small>
                                        </div>
                                    </div>

                                    <div class="col-12">
                                        <div class="form-section">
                                            <label class="form-label" for="basicInput">Link</label>
                                            <input type="text" name="link" class="form-control" value="{{ old('link') }}">
                                        </div>
                                    </div>


                                    @include('programs._seo_kurikulum', ['program' => null])

                                    <div class="col-12">
                                        <div class="form-section">
                                            <label class="form-label" for="meta_pixel_id">Meta Pixel ID</label>
                                            <input type="text" name="meta_pixel_id" id="meta_pixel_id" class="form-control"
                                                value="{{ old('meta_pixel_id') }}" placeholder="Masukkan Pixel ID (opsional)">
                                            <small class="text-muted">Pixel ID khusus untuk tracking campaign program
                                                ini</small>
                                        </div>
                                    </div>

                                    <div class="col-12">
                                        <div class="form-section">
                                            <label class="form-label" for="lms_course_id">Link ke LMS Course <span
                                                    class="badge bg-info">Integrasi</span></label>
                                            <select name="lms_course_id" id="lms_course_id" class="form-select">
                                                <option value="">-- Tidak terhubung ke LMS --</option>
                                                @forelse($lmsCourses ?? [] as $course)
                                                    <option value="{{ $course['id'] }}" {{ (string) old('lms_course_id') === (string) $course['id'] ? 'selected' : '' }}>{{ $course['title'] }} (ID:
                                                        {{ $course['id'] }})</option>
                                                @empty
                                                    <option value="" disabled>Tidak dapat mengambil data dari LMS</option>
                                                @endforelse
                                            </select>
                                            <small class="text-primary">Jika dipilih, peserta akan otomatis didaftarkan ke
                                                LMS setelah pembayaran lunas. Jadwal belajar mandiri akan otomatis
                                                dibuat.</small>
                                        </div>
                                    </div>
                                </div>
                                <div class="row">


                                    <div class="d-flex justify-content-end mt-4 gap-2">
                                        <a href="{{ route('admin.program.index') }}" class="btn btn-outline-secondary">
                                            Batal
                                        </a>
                                        <button type="submit" class="btn btn-primary px-4" id="submit-button">
                                            Simpan
                                        </button>
                                    </div>

                                </div>
                            </form>
                        </div>
                    </div>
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
        document.addEventListener('DOMContentLoaded', function elementLoader() {
            var imageInput = document.getElementById('image-thumbnail');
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

        // Quill toolbar WITHOUT image and video buttons (disabled to prevent base64 storage)
        var toolbarOptions = [
            ['bold', 'italic', 'underline', 'strike'],
            ['blockquote', 'link'], // Removed 'image' and 'video'
            [{
                'list': 'ordered'
            }, {
                'list': 'bullet'
            }],

            [{
                'header': [1, 2, 3, 4, 5, 6, false]
            }],

            [{
                'align': []
            }],

        ];

        var quill = new Quill('#editor', {
            theme: 'snow',
            modules: {
                toolbar: toolbarOptions
            }
        });

        // Isian terakhir bila form kembali karena validasi gagal (sudah dibersihkan di server)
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

        // Gambar konten yang sudah terunggah sebelum form kembali karena validasi gagal
        var existingImages = @json($gambarKontenLama);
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
            maxFiles: 10,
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
                    // Muat gambar yang sudah terunggah untuk pratinjau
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
        document.querySelector('#form').addEventListener('submit', function (e) {
            // Get Quill content
            var quillContent = document.querySelector('#editor .ql-editor').innerHTML;
            document.querySelector('#quill-content').value = quillContent;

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

            // Create hidden inputs for each uploaded image path
            uniquePaths.forEach(function (path) {
                var input = document.createElement('input');
                input.type = 'hidden';
                input.name = 'content_images[]';
                input.value = path;
                document.querySelector('#form').appendChild(input);
            });

            // Show uploading indicator if a file is selected
            var imageInput = document.getElementById('image-thumbnail');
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