@extends('layouts.admin.main')
@section('content')
<section class="section">
  <div class="card">
    <div class="card-header d-flex justify-content-between align-items-center">
      <h4 class="card-title mb-0">Tambah Kategori</h4>
      <a href="{{ route('admin.categories.index') }}" class="btn btn-light btn-sm">Kembali</a>
    </div>
    <div class="card-body">
      @if ($errors->any())
        <div class="alert alert-danger">
          <ul class="mb-0">
            @foreach ($errors->all() as $error)
              <li>{{ $error }}</li>
            @endforeach
          </ul>
        </div>
      @endif
      <form action="{{ route('admin.categories.store') }}" method="POST" enctype="multipart/form-data">
        @csrf
        <div class="mb-3">
          <label class="form-label">Nama</label>
          <input type="text" name="name" class="form-control" placeholder="Nama kategori">
        </div>
        <div class="mb-3">
          <label class="form-label">Parent (opsional)</label>
          <select name="parent_id" class="form-select">
            <option value="">-- Tanpa Parent --</option>
            @foreach($parents as $p)
              <option value="{{ $p->id }}">{{ $p->name }}</option>
            @endforeach
          </select>
        </div>
        <div class="mb-3">
          <label class="form-label">Gambar (opsional)</label>
          <input type="file" name="image" class="form-control" accept="image/*" onchange="previewImage(this)">
          <div class="form-text">Format: JPEG, PNG, JPG, GIF, WEBP. Maksimal 2MB.</div>
          <div id="imagePreview" class="mt-2" style="display: none;">
            <img src="" alt="Preview" class="img-thumbnail" style="max-height: 150px;">
          </div>
        </div>
        <div class="row mb-3">
          @include('partials.seo-fields', ['model' => null, 'altField' => false, 'seoPrefix' => 'category'])
        </div>
        <button type="submit" class="btn btn-primary">Simpan</button>
      </form>
    </div>
  </div>
</section>
@endsection

@section('script')
<script>
function previewImage(input) {
  const preview = document.getElementById('imagePreview');
  const img = preview.querySelector('img');
  
  if (input.files && input.files[0]) {
    const reader = new FileReader();
    reader.onload = function(e) {
      img.src = e.target.result;
      preview.style.display = 'block';
    }
    reader.readAsDataURL(input.files[0]);
  } else {
    preview.style.display = 'none';
  }
}
</script>
@endsection

