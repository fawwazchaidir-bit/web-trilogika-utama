@extends('layouts.admin.main')


@section('content')
    
<section class="section">
    <div class="container-fluid">
        <div class="card shadow-sm mb-4">
            <div class="card-body">
                        @if(session('success'))
                            <div style="color: green">{{ session('success') }}</div>
                        @endif
                    <h3>Add Testimoni Alumni</h3>
                <hr style="border: 2px solid #007bff;">
                    <div class="row g-4">
                        <div class="col-12">
                                <form id="form" action="{{ route('admin.testimonial.store') }}"
                                    method="POST"
                                    enctype="multipart/form-data">
                                    @csrf
                                     <div class="row">
                                        <div class="col-12">
                                            <div class="form-section">
                                                <label class="form-label">Nama</label><br>
                                                <input type="text" name="name" class="form-control" value="{{ old('name') }}" required>
                                            </div><br>
                                        </div>
                                        <div class="col-12">
                                            <div class="form-section">
                                                <label>Posisi</label><br>
                                                <input type="text" name="position" class="form-control" value="{{ old('position') }}">
                                            </div><br>
                                        </div>
                                        <div class="col-12">
                                            <div class="form-section">
                                                <label>Perusahaan</label><br>
                                                <input type="text" name="company" class="form-control" value="{{ old('company') }}">
                                            </div><br>
                                        </div>
                                        <div class="col-6">
                                            <div class="form-section">
                                                <label>Foto Alumni</label><br>
                                                <input type="file" name="photo" accept="image/jpeg,image/png,image/gif,image/webp" class="form-control">
                                            </div><br>
                                        </div>
                                        
                                        <div class="col-12">
                                            <div class="form-section">
                                                <label>YouTube URL</label><br>
                                                <input type="url" name="youtube_url" class="form-control" value="{{ old('youtube_url') }}">
                                            </div><br>
                                        </div>
                                        <div class="col-2">
                                            <div class="form-section">
                                                <label>Rating</label><br>
                                                <select name="rating" class="form-control">
                                                    @for($i=1;$i<=5;$i++)
                                                        <option value="{{ $i }}" {{ (string) old('rating') === (string) $i ? 'selected' : '' }}>{{ $i }}</option>
                                                    @endfor
                                                </select>
                                            </div><br>
                                        </div>
                                        <div class="col-12">
                                            <div class="form-section">
                                                <label>Testimoni</label><br>
                                                <textarea name="testimonial" rows="4" required class="form-control">{{ old('testimonial') }}</textarea>
                                            </div><br>
                                        </div>
                                        <div class="col-12">
                                            <div class="form-section">
                                                {{-- Awalnya aktif; setelah validasi gagal ikuti pilihan terakhir (checkbox tak dicentang tidak dikirim) --}}
                                                <input type="checkbox" name="is_active" {{ ! session()->hasOldInput() || old('is_active') !== null ? 'checked' : '' }}>
                                                <label>Aktifkan</label>
                                            </div><br>
                                        </div>
                                        <div class="form-check mb-3">
                                            <input type="checkbox"
                                                class="form-check-input"
                                                name="is_highlight"
                                                value="1"
                                                id="is_highlight"
                                                {{ old('is_highlight') ? 'checked' : '' }}>
                                            <label class="form-check-label" for="is_highlight">
                                                Tampilkan sebagai Highlight Alumni
                                            </label>
                                        </div>
                                     </div>


                                     <div class="d-flex justify-content-end mt-4 gap-2">
                                        <a href="{{ route('admin.testimonial.index') }}" class="btn btn-outline-secondary">
                                            Batal
                                        </a>
                                        <button type="submit" class="btn btn-primary px-4" id="submit-button">
                                            Simpan
                                        </button>
                                    </div>
                                </form>

                            </div>
                        </div>
                    </div>
                </div>
            </div>
    </section>




@endsection