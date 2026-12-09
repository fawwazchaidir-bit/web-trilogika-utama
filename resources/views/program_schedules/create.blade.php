@extends('layouts.admin.main')
@section('content')
<section class="section">
  <div class="card">
    <div class="card-header">
      <h4 class="card-title">Tambah Jadwal untuk: {{ $program->title }}</h4>
    </div>
    <div class="card-body">
      <form action="{{ route('admin.program.schedules.store', $program->id) }}" method="POST">
        @csrf
        <div class="row g-3">
          <div class="col-md-6">
            <label class="form-label">Kelas Mulai</label>
            <input type="datetime-local" name="start_time" class="form-control" value="{{ old('start_time') }}" required>
          </div>
          <div class="col-md-6">
            <label class="form-label">Kelas Selesai</label>
            <input type="datetime-local" name="end_time" class="form-control" value="{{ old('end_time') }}" required>
          </div>
          <div class="col-md-6">
            <label class="form-label">Quota</label>
            <input type="number" name="quota" min="1" value="{{ old('quota', 1) }}" class="form-control" required>
          </div>
          <div class="col-md-6">
            <label class="form-label">Status</label>
            <select name="status" class="form-select" required>
              <option value="open" {{ old('status', 'open') === 'open' ? 'selected' : '' }}>Open</option>
              <option value="draft" {{ old('status') === 'draft' ? 'selected' : '' }}>Draft</option>
              <option value="closed" {{ old('status') === 'closed' ? 'selected' : '' }}>Closed</option>
              <option value="done" {{ old('status') === 'done' ? 'selected' : '' }}>Done</option>
            </select>
          </div>
          <div class="col-12">
            <label class="form-label">Catatan</label>
            <textarea name="notes" class="form-control" rows="3">{{ old('notes') }}</textarea>
          </div>
          <div class="col-12 d-flex justify-content-end gap-2">
            <a href="{{ route('admin.program.schedules.index', $program->id) }}" class="btn btn-outline-secondary">Batal</a>
            <button type="submit" class="btn btn-primary">Simpan</button>
          </div>
        </div>
      </form>
    </div>
  </div>
</section>
@endsection
