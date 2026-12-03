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
        /* Override Bootstrap form-check completely */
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
        .usage-info {
            background: #e7f1ff;
            border-radius: 6px;
            padding: 0.75rem;
        }
    </style>
@endsection

@section('content')
    <div class="row justify-content-center">
        <div class="col-md-8">
            <div class="card">
                <div class="card-header">
                    <h3>Edit Kode Referral</h3>
                    <hr style="border: 2px solid #94bde9;">
                </div>
                <div class="card-body">
                    <form action="{{ route('admin.referral-code.update', $referralCode->id) }}" method="POST" id="referralForm">
                        @csrf
                        @method('PUT')

                        @if ($errors->any())
                            <div class="alert alert-danger">
                                <ul class="mb-0">
                                    @foreach ($errors->all() as $error)
                                        <li>{{ $error }}</li>
                                    @endforeach
                                </ul>
                            </div>
                        @endif

                        <!-- Usage Info -->
                        <div class="usage-info mb-3">
                            <div class="d-flex justify-content-between align-items-center">
                                <div>
                                    <i class="bi bi-graph-up me-1"></i>
                                    <strong>Sudah digunakan:</strong> 
                                    {{ $referralCode->used_count }}{{ $referralCode->max_usage ? '/' . $referralCode->max_usage : '' }} kali
                                </div>
                                <div>
                                    @if($referralCode->expired_at)
                                        @if($referralCode->isExpired())
                                            <span class="badge bg-danger">Sudah Expired</span>
                                        @else
                                            <span class="badge bg-success">Aktif hingga {{ $referralCode->expired_at->format('d M Y H:i') }}</span>
                                        @endif
                                    @else
                                        <span class="badge bg-info">Tidak ada batas waktu</span>
                                    @endif
                                </div>
                            </div>
                        </div>

                        <!-- Section 1: Informasi Dasar -->
                        <div class="section-card">
                            <div class="section-header" data-bs-toggle="collapse" data-bs-target="#sectionBasic">
                                <h6><i class="bi bi-info-circle me-2"></i>Informasi Dasar</h6>
                                <i class="bi bi-chevron-down"></i>
                            </div>
                            <div class="section-body collapse show" id="sectionBasic">
                                <div class="row mb-3">
                                    <div class="col-md-6">
                                        <label for="code" class="form-label">Kode Referral <span class="text-danger">*</span></label>
                                        <input type="text" class="form-control text-uppercase" id="code" name="code" 
                                            value="{{ old('code', $referralCode->code) }}" required>
                                    </div>
                                    <div class="col-md-6">
                                        <label for="name" class="form-label">Nama Referral <span class="text-danger">*</span></label>
                                        <input type="text" class="form-control" id="name" name="name" 
                                            value="{{ old('name', $referralCode->name) }}" required>
                                    </div>
                                </div>

                                <!-- Hidden type field - always cashback -->
                                <input type="hidden" name="type" value="cashback">

                                <div class="row mb-3">
                                    <div class="col-md-6">
                                        <label for="value" class="form-label">Nilai Cashback <span class="text-danger">*</span></label>
                                        <div class="input-group">
                                            <span class="input-group-text" id="valuePrefix">{{ old('is_percentage', $referralCode->is_percentage) ? '%' : 'Rp' }}</span>
                                            <input type="number" class="form-control" id="value" name="value" 
                                                value="{{ old('value', $referralCode->value) }}" required min="0" step="0.01">
                                        </div>
                                        <small class="text-muted">Nilai cashback yang akan diberikan kepada pemilik kode</small>
                                    </div>
                                    <div class="col-md-6">
                                        <label class="form-label">&nbsp;</label>
                                        <div class="form-check mt-2">
                                            <input class="form-check-input" type="checkbox" id="is_percentage" name="is_percentage" 
                                                {{ old('is_percentage', $referralCode->is_percentage) ? 'checked' : '' }}>
                                            <label class="form-check-label" for="is_percentage">
                                                Gunakan Persentase (%)
                                            </label>
                                        </div>
                                    </div>
                                </div>

                                <div class="form-check form-switch">
                                    <input class="form-check-input" type="checkbox" id="is_active" name="is_active" 
                                        {{ old('is_active', $referralCode->is_active) ? 'checked' : '' }}>
                                    <label class="form-check-label" for="is_active">
                                        <strong>Status Aktif</strong>
                                    </label>
                                </div>
                            </div>
                        </div>

                        <!-- Section 2: Pilih Program -->
                        <div class="section-card">
                            <div class="section-header" data-bs-toggle="collapse" data-bs-target="#sectionPrograms">
                                <h6><i class="bi bi-collection me-2"></i>Program yang Berlaku <span class="badge bg-primary badge-count" id="selectedCount">{{ count($selectedPrograms) }}</span></h6>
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
                                                        {{ in_array($program->id, old('programs', $selectedPrograms)) ? 'checked' : '' }}>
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
                                                    {{ in_array($program->id, old('programs', $selectedPrograms)) ? 'checked' : '' }}>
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

                        <!-- Section 3: Pengaturan Lanjutan (Collapsed) -->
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
                                            value="{{ old('expired_at', $referralCode->expired_at ? $referralCode->expired_at->format('Y-m-d\TH:i') : '') }}">
                                        <small class="text-muted">Kosongkan jika tidak ada batas waktu</small>
                                    </div>
                                    <div class="col-md-6">
                                        <label for="max_usage" class="form-label">Batas Penggunaan</label>
                                        <input type="number" class="form-control" id="max_usage" name="max_usage" 
                                            value="{{ old('max_usage', $referralCode->max_usage) }}" min="1" placeholder="Unlimited">
                                        <small class="text-muted">Kosongkan untuk unlimited</small>
                                    </div>
                                </div>

                                <div id="owner-section">
                                    <label for="user_id" class="form-label">Pemilik Kode (Alumni Penerima Cashback)</label>
                                    <select class="form-select" id="user_id" name="user_id">
                                        <option value="">-- Pilih Alumni (Opsional) --</option>
                                        @foreach ($alumniUsers as $alumni)
                                            <option value="{{ $alumni->id }}" {{ old('user_id', $referralCode->user_id) == $alumni->id ? 'selected' : '' }}>
                                                {{ $alumni->name }} ({{ $alumni->email }})
                                            </option>
                                        @endforeach
                                    </select>
                                    <small class="text-muted">Alumni yang akan menerima cashback dari referral ini. Ketik nama atau email untuk mencari.</small>
                                </div>
                            </div>
                        </div>

                        <div class="d-flex gap-2 mt-4">
                            <button type="submit" class="btn btn-primary">
                                <i class="bi bi-save"></i> Update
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
                // Show all groups when searching
                if (query) {
                    $('.program-group-body').addClass('show');
                }
            });
            
            // Update count when checkbox changes
            $(document).on('change', '.program-check', function() {
                updateSelectedCount();
            });
        });
        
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
