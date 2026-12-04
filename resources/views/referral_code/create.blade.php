@extends('layouts.admin.main')

@section('style')
    <link href="https://cdn.jsdelivr.net/npm/select2@4.1.0-rc.0/dist/css/select2.min.css" rel="stylesheet" />
    <link href="https://cdn.jsdelivr.net/npm/select2-bootstrap-5-theme@1.3.0/dist/select2-bootstrap-5-theme.min.css" rel="stylesheet" />
    <style>
        .select2-container--bootstrap-5 .select2-selection {
            min-height: 38px;
        }
        .section-card {
            border: 1px solid #e0e0e0;
            border-radius: 8px;
            margin-bottom: 1rem;
        }
        .section-header {
            background: #f8f9fa;
            padding: 0.75rem 1rem;
            border-bottom: 1px solid #e0e0e0;
            border-radius: 8px 8px 0 0;
            cursor: pointer;
            display: flex;
            justify-content: space-between;
            align-items: center;
        }
        .section-header:hover {
            background: #e9ecef;
        }
        .section-header h6 {
            margin: 0;
            font-weight: 600;
        }
        .section-body {
            padding: 1rem;
        }
        .section-body.collapse:not(.show) {
            display: none;
        }
        .program-group {
            border: 1px solid #dee2e6;
            border-radius: 6px;
            margin-bottom: 0.5rem;
            overflow: hidden;
        }
        .program-group-header {
            background: #f1f3f5;
            padding: 0.5rem 0.75rem;
            cursor: pointer;
            display: flex;
            justify-content: space-between;
            align-items: center;
            font-weight: 500;
        }
        .program-group-body {
            padding: 0.75rem;
            max-height: 250px;
            overflow-y: auto;
            overflow-x: hidden;
        }
        .program-checkbox.form-check {
            padding-left: 0 !important;
            margin-bottom: 0.25rem;
            min-height: auto;
        }
        .program-checkbox .form-check-input {
            float: none !important;
            margin-left: 0 !important;
            margin-right: 0.5rem;
            position: relative !important;
            vertical-align: middle;
        }
        .program-checkbox .form-check-label {
            display: inline;
            word-break: break-word;
            line-height: 1.5;
        }
        .select-all-btn {
            font-size: 0.75rem;
        }
        .badge-count {
            font-size: 0.7rem;
        }
        .search-programs {
            margin-bottom: 0.75rem;
        }
        .preview-box {
            background: linear-gradient(135deg, #667eea 0%, #764ba2 100%);
            border-radius: 12px;
            padding: 1.5rem;
            color: white;
            text-align: center;
        }
        .preview-code {
            font-size: 2rem;
            font-weight: bold;
            letter-spacing: 3px;
            background: rgba(255,255,255,0.2);
            padding: 0.5rem 1rem;
            border-radius: 8px;
            display: inline-block;
        }
    </style>
@endsection

@section('content')
    <div class="row justify-content-center">
        <div class="col-md-8">
            <div class="card">
                <div class="card-header">
                    <h3>Buat Kode Referral Alumni</h3>
                    <hr style="border: 2px solid #94bde9;">
                </div>
                <div class="card-body">
                    <form action="{{ route('admin.referral-code.store') }}" method="POST" id="referralForm">
                        @csrf

                        @if ($errors->any())
                            <div class="alert alert-danger">
                                <ul class="mb-0">
                                    @foreach ($errors->all() as $error)
                                        <li>{{ $error }}</li>
                                    @endforeach
                                </ul>
                            </div>
                        @endif

                        <!-- Section 1: Pilih User / Affiliate -->
                        <div class="section-card">
                            <div class="section-header" data-bs-toggle="collapse" data-bs-target="#sectionParticipant">
                                <h6><i class="bi bi-person-check me-2"></i>Pilih User / Affiliate</h6>
                                <i class="bi bi-chevron-down"></i>
                            </div>
                            <div class="section-body collapse show" id="sectionParticipant">
                                <div class="mb-3">
                                    <label class="form-label d-block">Metode Pemilihan <span class="text-danger">*</span></label>
                                    <div class="form-check form-check-inline">
                                        <input class="form-check-input" type="radio" name="selection_type" id="type_existing" value="existing" {{ old('selection_type', 'existing') == 'existing' ? 'checked' : '' }}>
                                        <label class="form-check-label" for="type_existing">Pilih Akun yang Ada</label>
                                    </div>
                                    <div class="form-check form-check-inline">
                                        <input class="form-check-input" type="radio" name="selection_type" id="type_new" value="new" {{ old('selection_type') == 'new' ? 'checked' : '' }}>
                                        <label class="form-check-label" for="type_new">Buat Akun Affiliate Baru</label>
                                    </div>
                                </div>

                                <!-- Existing User Select -->
                                <div class="mb-3" id="existingUserSelect">
                                    <label for="user_id" class="form-label">User <span class="text-danger">*</span></label>
                                    <select class="form-select" id="user_id" name="user_id">
                                        <option value="">-- Pilih User --</option>
                                        @foreach ($eligibleUsers as $user)
                                            <option value="{{ $user->id }}" 
                                                data-name="{{ $user->name }}"
                                                data-email="{{ $user->email }}"
                                                {{ old('user_id') == $user->id ? 'selected' : '' }}>
                                                {{ $user->name }} ({{ $user->email }})
                                            </option>
                                        @endforeach
                                    </select>
                                    <small class="text-muted">Hanya menampilkan user yang belum memiliki kode referral</small>
                                </div>

                                <!-- New User Fields -->
                                <div class="row d-none" id="newUserFields">
                                    <div class="col-md-6 mb-3">
                                        <label for="new_name" class="form-label">Nama Lengkap <span class="text-danger">*</span></label>
                                        <input type="text" class="form-control" id="new_name" name="new_name" value="{{ old('new_name') }}" placeholder="Masukkan nama afiliasi...">
                                    </div>
                                    <div class="col-md-6 mb-3">
                                        <label for="new_email" class="form-label">Email <span class="text-danger">*</span></label>
                                        <input type="email" class="form-control" id="new_email" name="new_email" value="{{ old('new_email') }}" placeholder="Masukkan email aktif...">
                                    </div>
                                </div>

                                <!-- Preview Box -->
                                <div id="previewBox" class="preview-box d-none mt-3">
                                    <small class="opacity-75">Kode Referral akan di-generate:</small>
                                    <div class="preview-code" id="codePreview">-</div>
                                    <div class="mt-2">
                                        <small id="participantInfo"></small>
                                    </div>
                                </div>
                            </div>
                        </div>

                        <!-- Section 2: Pengaturan Cashback -->
                        <div class="section-card">
                            <div class="section-header" data-bs-toggle="collapse" data-bs-target="#sectionCashback">
                                <h6><i class="bi bi-cash-coin me-2"></i>Pengaturan Cashback</h6>
                                <i class="bi bi-chevron-down"></i>
                            </div>
                            <div class="section-body collapse show" id="sectionCashback">
                                <!-- Hidden type field - always cashback -->
                                <input type="hidden" name="type" value="cashback">

                                <div class="row mb-3">
                                    <div class="col-md-6">
                                        <label for="value" class="form-label">Nilai Cashback <span class="text-danger">*</span></label>
                                        <div class="input-group">
                                            <span class="input-group-text" id="valuePrefix">%</span>
                                            <input type="number" class="form-control" id="value" name="value" 
                                                value="{{ old('value', 5) }}" required min="0" step="0.01">
                                        </div>
                                        <small class="text-muted">Nilai cashback yang akan diberikan kepada alumni</small>
                                    </div>
                                    <div class="col-md-6">
                                        <label class="form-label">&nbsp;</label>
                                        <div class="form-check mt-2">
                                            <input class="form-check-input" type="checkbox" id="is_percentage" name="is_percentage" 
                                                {{ old('is_percentage', true) ? 'checked' : '' }}>
                                            <label class="form-check-label" for="is_percentage">
                                                Gunakan Persentase (%)
                                            </label>
                                        </div>
                                    </div>
                                </div>

                                <div class="form-check form-switch">
                                    <input class="form-check-input" type="checkbox" id="is_active" name="is_active" 
                                        {{ old('is_active', true) ? 'checked' : '' }}>
                                    <label class="form-check-label" for="is_active">
                                        <strong>Status Aktif</strong>
                                    </label>
                                </div>
                            </div>
                        </div>

                        <!-- Section 3: Pilih Program -->
                        <div class="section-card">
                            <div class="section-header" data-bs-toggle="collapse" data-bs-target="#sectionPrograms">
                                <h6><i class="bi bi-collection me-2"></i>Program yang Berlaku <span class="badge bg-primary badge-count" id="selectedCount">0</span></h6>
                                <i class="bi bi-chevron-down"></i>
                            </div>
                            <div class="section-body collapse show" id="sectionPrograms">
                                <div class="d-flex justify-content-between align-items-center mb-3">
                                    <div class="flex-grow-1 me-2">
                                        <input type="text" class="form-control search-programs" id="searchPrograms" 
                                            placeholder="🔍 Cari program...">
                                    </div>
                                    <div>
                                        <button type="button" class="btn btn-sm btn-outline-primary select-all-btn" onclick="selectAllPrograms()">
                                            <i class="bi bi-check-all"></i> Pilih Semua
                                        </button>
                                        <button type="button" class="btn btn-sm btn-outline-secondary select-all-btn" onclick="deselectAllPrograms()">
                                            <i class="bi bi-x"></i> Hapus Semua
                                        </button>
                                    </div>
                                </div>
                                
                                <div id="programContainer">
                                    @foreach($categories as $category)
                                        @if($category->programs->count() > 0)
                                        <div class="program-group" data-category="{{ $category->id }}">
                                            <div class="program-group-header" onclick="toggleGroup(this)">
                                                <span>
                                                    <i class="bi bi-folder me-1"></i>
                                                    {{ $category->name }} 
                                                    <span class="badge bg-secondary badge-count">{{ $category->programs->count() }}</span>
                                                </span>
                                                <div>
                                                    <button type="button" class="btn btn-xs btn-link p-0 me-2" onclick="event.stopPropagation(); selectCategoryPrograms({{ $category->id }})">
                                                        Pilih semua
                                                    </button>
                                                    <i class="bi bi-chevron-down"></i>
                                                </div>
                                            </div>
                                            <div class="program-group-body collapse show">
                                                @foreach($category->programs as $program)
                                                <div class="form-check program-checkbox program-item" data-title="{{ strtolower($program->title) }}">
                                                    <input class="form-check-input program-check" type="checkbox" 
                                                        name="programs[]" value="{{ $program->id }}" 
                                                        id="program_{{ $program->id }}"
                                                        data-category="{{ $category->id }}"
                                                        {{ in_array($program->id, old('programs', [])) ? 'checked' : '' }}>
                                                    <label class="form-check-label" for="program_{{ $program->id }}">
                                                        {{ $program->title }}
                                                    </label>
                                                </div>
                                                @endforeach
                                            </div>
                                        </div>
                                        @endif
                                    @endforeach

                                    @if($uncategorizedPrograms->count() > 0)
                                    <div class="program-group" data-category="0">
                                        <div class="program-group-header" onclick="toggleGroup(this)">
                                            <span>
                                                <i class="bi bi-folder me-1"></i>
                                                Lainnya 
                                                <span class="badge bg-secondary badge-count">{{ $uncategorizedPrograms->count() }}</span>
                                            </span>
                                            <i class="bi bi-chevron-down"></i>
                                        </div>
                                        <div class="program-group-body collapse show">
                                            @foreach($uncategorizedPrograms as $program)
                                            <div class="form-check program-checkbox program-item" data-title="{{ strtolower($program->title) }}">
                                                <input class="form-check-input program-check" type="checkbox" 
                                                    name="programs[]" value="{{ $program->id }}" 
                                                    id="program_{{ $program->id }}"
                                                    data-category="0"
                                                    {{ in_array($program->id, old('programs', [])) ? 'checked' : '' }}>
                                                <label class="form-check-label" for="program_{{ $program->id }}">
                                                    {{ $program->title }}
                                                </label>
                                            </div>
                                            @endforeach
                                        </div>
                                    </div>
                                    @endif
                                </div>
                                
                                <div class="alert alert-info mt-3 d-flex align-items-center">
                                    <i class="bi bi-info-circle-fill me-2 fs-4"></i>
                                    <div>
                                        <strong>Catatan:</strong> Jika tidak ada program yang dipilih, kode ini akan berlaku untuk <strong>SEMUA PROGRAM (Global)</strong>.
                                    </div>
                                </div>
                            </div>
                        </div>

                        <!-- Section 4: Pengaturan Lanjutan (Collapsed) -->
                        <div class="section-card">
                            <div class="section-header" data-bs-toggle="collapse" data-bs-target="#sectionAdvanced">
                                <h6><i class="bi bi-gear me-2"></i>Pengaturan Lanjutan</h6>
                                <i class="bi bi-chevron-down"></i>
                            </div>
                            <div class="section-body collapse" id="sectionAdvanced">
                                <div class="row mb-3">
                                    <div class="col-md-6">
                                        <label for="expired_at" class="form-label">Tanggal Expired</label>
                                        <input type="datetime-local" class="form-control" id="expired_at" name="expired_at" 
                                            value="{{ old('expired_at') }}">
                                        <small class="text-muted">Kosongkan jika tidak ada batas waktu</small>
                                    </div>
                                    <div class="col-md-6">
                                        <label for="max_usage" class="form-label">Batas Penggunaan</label>
                                        <input type="number" class="form-control" id="max_usage" name="max_usage" 
                                            value="{{ old('max_usage') }}" min="1" placeholder="Unlimited">
                                        <small class="text-muted">Kosongkan untuk unlimited</small>
                                    </div>
                                </div>
                            </div>
                        </div>

                        <div class="d-flex gap-2 mt-4">
                            <button type="submit" class="btn btn-primary">
                                <i class="bi bi-save"></i> Simpan
                            </button>
                            <a href="{{ route('admin.referral-code.index') }}" class="btn btn-secondary">
                                <i class="bi bi-arrow-left"></i> Kembali
                            </a>
                        </div>
                    </form>
                </div>
            </div>
        </div>
    </div>
@endsection

@section('script')
    <script src="https://cdn.jsdelivr.net/npm/select2@4.1.0-rc.0/dist/js/select2.min.js"></script>
    <script>
        $(document).ready(function() {
            $('#user_id').select2({
                theme: 'bootstrap-5',
                placeholder: '-- Ketik nama atau email untuk mencari --',
                allowClear: true,
                width: '100%'
            });
            
            // Toggle input based on selection type
            $('input[name="selection_type"]').change(function() {
                const isNew = $(this).val() === 'new';
                
                if (isNew) {
                    $('#existingUserSelect').addClass('d-none');
                    $('#user_id').removeAttr('required');
                    
                    $('#newUserFields').removeClass('d-none');
                    $('#new_name, #new_email').attr('required', 'required');
                } else {
                    $('#newUserFields').addClass('d-none');
                    $('#new_name, #new_email').removeAttr('required');
                    
                    $('#existingUserSelect').removeClass('d-none');
                    $('#user_id').attr('required', 'required');
                }
                
                updatePreview();
            });
            
            // Initial toggle based on checked radio
            $('input[name="selection_type"]:checked').trigger('change');

            // Update preview when participant selected
            $('#user_id').on('change', updatePreview);
            
            // Update preview when typing new name/email
            $('#new_name, #new_email').on('input', updatePreview);
            
            function updatePreview() {
                const isNew = $('input[name="selection_type"]:checked').val() === 'new';
                let name = '';
                let email = '';
                let infoText = '';
                
                if (isNew) {
                    name = $('#new_name').val().trim();
                    email = $('#new_email').val().trim();
                    infoText = 'Affiliate Baru';
                } else {
                    const selected = $('#user_id').find(':selected');
                    if (selected.val()) {
                        name = selected.data('name');
                        email = selected.data('email');
                        infoText = 'User Terdaftar';
                    }
                }

                if (name) {
                    // Generate code preview
                    const code = generateCodeFromName(name);
                    $('#codePreview').text(code);
                    // Nama/email berasal dari data-* opsi alumni atau input admin: harus lewat .text(), bukan .html()
                    $('#participantInfo').empty().append(
                        $('<strong>').text(name),
                        '<br>',
                        document.createTextNode(email ? email : '-'),
                        '<br>',
                        $('<small class="opacity-75">').text(infoText)
                    );
                    $('#previewBox').removeClass('d-none');
                } else {
                    $('#previewBox').addClass('d-none');
                }
            }
            
            // Update selected count on load
            updateSelectedCount();
            
            // Update value prefix based on percentage checkbox
            $('#is_percentage').change(function() {
                $('#valuePrefix').text(this.checked ? '%' : 'Rp');
            });
            
            // Search programs
            $('#searchPrograms').on('input', function() {
                const query = this.value.toLowerCase();
                $('.program-item').each(function() {
                    const title = $(this).data('title');
                    $(this).toggle(title.includes(query));
                });
                if (query) {
                    $('.program-group-body').addClass('show');
                }
            });
            
            // Update count when checkbox changes
            $(document).on('change', '.program-check', function() {
                updateSelectedCount();
            });
        });
        
        function generateCodeFromName(name) {
            // Clean and uppercase
            let code = name.replace(/[^A-Za-z0-9]/g, '').toUpperCase();
            // Take first 6 chars
            code = code.substring(0, 6);
            // Pad if too short
            while (code.length < 3) code += 'X';
            return code;
        }
        
        function toggleGroup(header) {
            $(header).next('.program-group-body').toggleClass('show');
            $(header).find('.bi-chevron-down, .bi-chevron-up').toggleClass('bi-chevron-down bi-chevron-up');
        }
        
        function selectAllPrograms() {
            $('.program-check:visible').prop('checked', true);
            updateSelectedCount();
        }
        
        function deselectAllPrograms() {
            $('.program-check').prop('checked', false);
            updateSelectedCount();
        }
        
        function selectCategoryPrograms(categoryId) {
            $(`.program-check[data-category="${categoryId}"]`).prop('checked', true);
            updateSelectedCount();
        }
        
        function updateSelectedCount() {
            const count = $('.program-check:checked').length;
            $('#selectedCount').text(count);
        }
    </script>
@endsection
