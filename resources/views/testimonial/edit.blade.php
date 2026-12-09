@extends('layouts.admin.main')

@section('content')

<section class="section">
    <div class="container-fluid">
        <div class="card shadow-sm mb-4">
            <div class="card-body">
                        @if(session('success'))
                            <div style="color: green">{{ session('success') }}</div>
                        @endif
                    <h3>Edit Testimoni Alumni</h3>
                <hr style="border: 2px solid #007bff;">
                    <div class="row g-4">
                        <div class="col-12">
                          <form id="form" action="{{ route('admin.testimonial.update', $testimonial->id) }}"
                                method="POST"
                                enctype="multipart/form-data">
                              @csrf
                              @method('PUT')
                              <div class="row">
                                <div class="col-12">
                                  <div class="form-section">
                                    <label>Nama</label><br>
                                    <input type="text" name="name" class="form-control"
                                          value="{{ old('name', $testimonial->name) }}"  required>
                                  </div><br>
                                </div>

                              <div class="col-12">
                                  <div class="form-section">
                                      <label>Posisi</label><br>
                                      <input type="text" name="position" class="form-control"
                                            value="{{ old('position', $testimonial->position) }}">
                                  </div><br>
                              </div>

                              <div class="col-12">
                                <div class="form-section">
                                    <label>Perusahaan</label><br>
                                    <input type="text" name="company" class="form-control"
                                          value="{{ old('company', $testimonial->company) }}">
                                </div><br>
                              </div>
                              <div class="col-12">
                                @if ($testimonial->photo)
                                    <div class="form-section">
                                        <label>Foto Saat Ini</label><br>
                                        <img src="{{ asset('storage/' . $testimonial->photo) }}"
                                            width="120"
                                            style="border-radius:8px">
                                    </div><br>
                                @endif
                              </div>
                              <div class="col-12">
                                <div class="form-section">
                                    <label>Ganti Foto (opsional)</label><br>
                                    <input type="file" name="photo" accept="image/jpeg,image/png,image/gif,image/webp">
                                </div><br>
                              </div>
                              <div class="col-12">
                                <div class="form-section">
                                    <label>YouTube URL</label><br>
                                    <input type="url" name="youtube_url" class="form-control"
                                          value="{{ old('youtube_url', $testimonial->youtube_url) }}">
                                </div><br>
                              </div>
                              <div class="col-2">
                                <div class="form-section">
                                    <label>Rating</label><br>
                                    <select name="rating">
                                        @for($i=1;$i<=5;$i++)
                                            <option value="{{ $i }}"
                                                {{ old('rating', $testimonial->rating) == $i ? 'selected' : '' }}>
                                                {{ $i }}
                                            </option>
                                        @endfor
                                    </select>
                                </div><br>
                              </div>
                              <div class="col-12">
                                <div class="form-section">
                                    <label>Testimoni</label><br>
                                    <textarea name="testimonial" rows="4" class="form-control" required>{{ old('testimonial', $testimonial->testimonial) }}</textarea>
                                </div><br>
                              </div>
                              <div class="col-12">
                                <div class="form-section">
                                    <input type="checkbox" name="is_active"
                                        {{ (session()->hasOldInput() ? old('is_active') !== null : $testimonial->is_active) ? 'checked' : '' }}>
                                    <label>Aktifkan</label>
                                </div><br>
                              </div>
                              <div class="form-check mb-3">
                                  <input type="checkbox"
                                        class="form-check-input"
                                        name="is_highlight"
                                        value="1"
                                        id="is_highlight"
                                        {{ (session()->hasOldInput() ? old('is_highlight') !== null : $testimonial->is_highlight) ? 'checked' : '' }}>
                                  <label class="form-check-label" for="is_highlight">
                                      Tampilkan sebagai Highlight Alumni
                                  </label>
                              </div><br>
                              </div>

                              {{-- <button type="submit">Update</button>
                              <a href="{{ route('admin.testimonial.index') }}">Batal</a> --}}

                                    <div class="d-flex justify-content-end mt-4 gap-2">
                                        <a href="{{ route('admin.testimonial.index') }}" class="btn btn-outline-secondary">
                                            Batal
                                        </a>
                                        <button type="submit" class="btn btn-primary px-4" id="submit-button">
                                            Update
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