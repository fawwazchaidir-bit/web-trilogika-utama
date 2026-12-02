@extends('layouts.admin.main')
@section('content')
<section class="section">
  <div class="card">
    <div class="card-header d-flex justify-content-between align-items-center">
      <h4 class="card-title">Kelola Jadwal: {{ $program->title }}</h4>
      <a href="{{ route('admin.program.schedules.create', $program->id) }}" class="btn btn-primary">+ Tambah Jadwal</a>
    </div>
    <div class="card-body">
      @if(session('success'))
        <div class="alert alert-success">{{ session('success') }}</div>
      @endif
      <table class="table table-bordered">
        <thead>
          <tr>
            <th>#</th>
            <th>Kelas Mulai</th>
            <th>Kelas Selesai</th>
            <th>Quota</th>
            <th>Status</th>
            <th>Aksi</th>
          </tr>
        </thead>
        <tbody>
          @forelse($schedules as $i => $schedule)
            <tr>
              <td>{{ $i + 1 }}</td>
              <td>{{ optional($schedule->start_time)->format('d M Y H:i') }}</td>
              <td>{{ optional($schedule->end_time)->format('d M Y H:i') }}</td>
              <td>{{ $schedule->quota }}</td>
              <td><span class="badge bg-{{ $schedule->status === 'open' ? 'success' : ($schedule->status === 'closed' ? 'secondary' : ($schedule->status === 'done' ? 'info' : 'warning')) }}">{{ ucfirst($schedule->status) }}</span></td>
              <td class="d-flex gap-2">
                <a href="{{ route('admin.program.schedules.edit', $schedule->id) }}" class="btn btn-sm btn-primary">Edit</a>
                <form action="{{ route('admin.program.schedules.destroy', $schedule->id) }}" method="POST" onsubmit="return confirm('Hapus jadwal ini?')">
                  @csrf
                  @method('DELETE')
                  <button type="submit" class="btn btn-sm btn-danger">Hapus</button>
                </form>
              </td>
            </tr>
          @empty
            <tr>
              <td colspan="6" class="text-center">Belum ada jadwal.</td>
            </tr>
          @endforelse
        </tbody>
      </table>
      <a href="{{ route('admin.program.edit', $program->id) }}" class="btn btn-outline-secondary">Kembali ke Program</a>
    </div>
  </div>
</section>
@endsection
