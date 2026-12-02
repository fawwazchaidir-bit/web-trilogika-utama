@extends('layouts.admin.main')
@section('content')
<section class="section">
  <div class="card">
    {{-- <div class="card-header d-flex justify-content-between align-items-center">
      <h4 class="card-title mb-0">Kategori</h4>
      <a href="{{ route('admin.categories.create') }}" class="btn btn-primary btn-sm">+ Tambah Kategori</a>
    </div> --}}
    <div class="card-header">
                    <h3>Daftar Kategori</h3>
                    <hr style="border: 2px solid #94bde9;">
                    <a href="{{ route('admin.categories.create') }}" class="btn btn-primary mt-2">
                        + Tambah Kategori
                    </a>
                </div>
    <div class="card-body">
      @if(session('success'))
        <div class="alert alert-success">{{ session('success') }}</div>
      @endif
      @error('delete')
        <div class="alert alert-danger">{{ $message }}</div>
      @enderror

      @forelse($parents as $parent)
        <div class="mb-4">
          <div class="d-flex justify-content-between align-items-center">
            <h5 class="mb-2">{{ $parent->name }}</h5>
            <div>
              <a href="{{ route('admin.categories.edit', $parent->id) }}" class="btn btn-sm btn-outline-primary">Edit</a>
              <form action="{{ route('admin.categories.destroy', $parent->id) }}" method="POST" class="d-inline">
                @csrf
                @method('DELETE')
                <button type="submit" class="btn btn-sm btn-outline-danger">Hapus</button>
              </form>
            </div>
          </div>
          @if($parent->children->count())
            <ul class="list-group">
              @foreach($parent->children as $child)
                <li class="list-group-item d-flex justify-content-between align-items-center">
                  <span>{{ $child->name }}</span>
                  <div>
                    <a href="{{ route('admin.categories.edit', $child->id) }}" class="btn btn-sm btn-outline-primary me-2">Edit</a>
                    <form action="{{ route('admin.categories.destroy', $child->id) }}" method="POST" class="d-inline">
                      @csrf
                      @method('DELETE')
                      <button type="submit" class="btn btn-sm btn-outline-danger">Hapus</button>
                    </form>
                  </div>
                </li>
              @endforeach
            </ul>
          @else
            <p class="text-muted">Belum ada subkategori.</p>
          @endif
        </div>
      @empty
        <p class="text-muted">Belum ada kategori.</p>
      @endforelse
    </div>
  </div>
</section>
@endsection
