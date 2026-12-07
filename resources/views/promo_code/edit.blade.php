@extends('layouts.admin.main')

@section('style')
    <style>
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
        }
        .program-checkbox.form-check {
            padding-left: 0 !important;
            margin-bottom: 0.25rem;
        }
        .program-checkbox .form-check-input {
            float: none !important;
            margin-left: 0 !important;
            margin-right: 0.5rem;
        }
        .select-all-btn {
            font-size: 0.75rem;
        }
        .badge-count {
            font-size: 0.7rem;
        }
    </style>
@endsection

@section('content')
    <div class="row justify-content-center">
        <div class="col-md-8">
            <div class="card">
                <div class="card-header">
                    <h3>Edit Kode Promo</h3>
                    <hr style="border: 2px solid #94bde9;">
                </div>
                <div class="card-body">
                    <form action="{{ route('admin.promo-code.update', $promoCode->id) }}" method="POST" id="promoForm">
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

                        <!-- Section 1: Informasi Dasar -->
                        <div class="section-card">
                            <div class="section-header" data-bs-toggle="collapse" data-bs-target="#sectionBasic">
                                <h6><i class="bi bi-info-circle me-2"></i>Informasi Dasar</h6>
                                <i class="bi bi-chevron-down"></i>
                            </div>
                            <div class="section-body collapse show" id="sectionBasic">
                                <div class="row mb-3">
                                    <div class="col-md-6">
                                        <label for="code" class="form-label">Kode Promo <span class="text-danger">*</span></label>
                                        <input type="text" class="form-control text-uppercase" id="code" name="code" 
                                            value="{{ old('code', $promoCode->code) }}" required placeholder="Contoh: DISKON20">
                                        <small class="text-muted">Kode akan otomatis di-uppercase</small>
                                    </div>
                                    <div class="col-md-6">
                                        <label for="name" class="form-label">Nama Promo <span class="text-danger">*</span></label>
                                        <input type="text" class="form-control" id="name" name="name" 
                                            value="{{ old('name', $promoCode->name) }}" required placeholder="Contoh: Promo Akhir Tahun">
                                    </div>
                                </div>

                                <div class="row mb-3">
                                    <div class="col-md-6">
                                        <label for="value" class="form-label">Nilai Diskon <span class="text-danger">*</span></label>
                                        <div class="input-group">
                                            <span class="input-group-text" id="valuePrefix">{{ $promoCode->is_percentage ? '%' : 'Rp' }}</span>
                                            <input type="number" class="form-control" id="value" name="value" 
                                                value="{{ old('value', $promoCode->value) }}" required min="0" step="0.01">
                                        </div>
                                    </div>
                                    <div class="col-md-6">
                                        <label class="form-label">&nbsp;</label>
                                        <div class="form-check mt-2">
                                            <input class="form-check-input" type="checkbox" id="is_percentage" name="is_percentage" 
                                                {{ old('is_percentage', $promoCode->is_percentage) ? 'checked' : '' }}>
                                            <label class="form-check-label" for="is_percentage">
                                                Gunakan Persentase (%)
                                            </label>
                                        </div>
                                    </div>
                                </div>

                                <div class="row mb-3">
                                    <div class="col-md-6">
                                        <div class="alert alert-secondary mb-0">
                                            <small><strong>Dipakai:</strong> {{ $promoCode->used_count }} kali</small>
                                        </div>
                                    </div>
                                </div>

                                <div class="form-check form-switch">
                                    <input class="form-check-input" type="checkbox" id="is_active" name="is_active" 
                                        {{ old('is_active', $promoCode->is_active) ? 'checked' : '' }}>
                                    <label class="form-check-label" for="is_active">
                                        <strong>Status Aktif</strong>
                                    </label>
                                </div>
                            </div>
                        </div>

                        <!-- Section 2: Pilih Program -->
                        <div class="section-card">
                            <div class="section-header" data-bs-toggle="collapse" data-bs-target="#sectionPrograms">
                                <h6><i class="bi bi-collection me-2"></i>Program yang Berlaku <span class="badge bg-primary badge-count" id="selectedCount">0</span></h6>
                                <i class="bi bi-chevron-down"></i>
                            </div>
                            <div class="section-body collapse show" id="sectionPrograms">
                                <div class="d-flex justify-content-between align-items-center mb-3">
                                    <div class="flex-grow-1 me-2">
                                        <input type="text" class="form-control" id="searchPrograms" 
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
                                                <i class="bi bi-chevron-down"></i>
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

                        <!-- Section 3: Pengaturan Lanjutan -->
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
                                            value="{{ old('expired_at', $promoCode->expired_at ? $promoCode->expired_at->format('Y-m-d\TH:i') : '') }}">
                                        <small class="text-muted">Kosongkan jika tidak ada batas waktu</small>
                                    </div>
                                    <div class="col-md-6">
                                        <label for="max_usage" class="form-label">Batas Penggunaan</label>
                                        <input type="number" class="form-control" id="max_usage" name="max_usage" 
                                            value="{{ old('max_usage', $promoCode->max_usage) }}" min="1" placeholder="Unlimited">
                                        <small class="text-muted">Kosongkan untuk unlimited</small>
                                    </div>
                                </div>
                            </div>
                        </div>

                        <div class="d-flex gap-2 mt-4">
                            <button type="submit" class="btn btn-primary">
                                <i class="bi bi-save"></i> Update
                            </button>
                            <a href="{{ route('admin.promo-code.index') }}" class="btn btn-secondary">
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
    <script>
        $(document).ready(function() {
            updateSelectedCount();
            
            $('#is_percentage').change(function() {
                $('#valuePrefix').text(this.checked ? '%' : 'Rp');
            });
            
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
            
            $(document).on('change', '.program-check', function() {
                updateSelectedCount();
            });
        });
        
        function toggleGroup(header) {
            $(header).next('.program-group-body').toggleClass('show');
        }
        
        function selectAllPrograms() {
            $('.program-check:visible').prop('checked', true);
            updateSelectedCount();
        }
        
        function deselectAllPrograms() {
            $('.program-check').prop('checked', false);
            updateSelectedCount();
        }
        
        function updateSelectedCount() {
            const count = $('.program-check:checked').length;
            $('#selectedCount').text(count);
        }
    </script>
@endsection
