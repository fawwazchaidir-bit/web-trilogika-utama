<div class="aksi-wrapper">
    <div class="btn-group" role="group">
        <a href="{{ route('admin.sertifikat-kompetensi.show', $sertifikat->id) }}" class="btn btn-sm btn-info" title="Detail">
            <i class="bi bi-eye"></i>
        </a>
        <a href="{{ route('admin.sertifikat-kompetensi.preview', $sertifikat->id) }}" class="btn btn-sm btn-success"
            title="Preview" target="_blank">
            <i class="bi bi-file-earmark-text"></i>
        </a>

        {{-- Download PDF --}}
        @if ($sertifikat->status === 'published')
            <a href="{{ route('admin.sertifikat-kompetensi.download', $sertifikat->id) }}" class="btn btn-sm btn-primary"
                title="Download PDF">
                <i class="bi bi-download"></i>
            </a>
        @else
            <button class="btn btn-sm btn-primary btn-disabled" title="Sertifikat masih draft, belum bisa diunduh">
                <i class="bi bi-download"></i>
            </button>
        @endif

        {{-- Edit --}}
        @if ($sertifikat->status === 'published' && auth()->user()->hasRole('super-admin'))
            <a href="{{ route('admin.sertifikat-kompetensi.edit', $sertifikat->id) }}" class="btn btn-sm btn-warning"
                title="Edit Sertifikat">
                <i class="bi bi-pencil"></i>
            </a>
        @elseif ($sertifikat->status === 'published')
            <button class="btn btn-sm btn-warning btn-disabled" title="Sertifikat terbit hanya dapat diubah super-admin">
                <i class="bi bi-pencil"></i>
            </button>
        @else
            <button class="btn btn-sm btn-warning btn-disabled" title="Sertifikat masih draft, tidak bisa diedit">
                <i class="bi bi-pencil"></i>
            </button>
        @endif
        {{-- Hapus: sertifikat terbit hanya boleh dihapus super-admin --}}
        @if ($sertifikat->status !== 'published' || auth()->user()->hasRole('super-admin'))
            <form action="{{ route('admin.sertifikat-kompetensi.destroy', $sertifikat->id) }}" method="POST" class="d-inline"
                onsubmit="return confirm('Yakin ingin menghapus sertifikat ini?')">
                @csrf
                @method('DELETE')
                <button type="submit" class="btn btn-sm btn-danger" title="Hapus">
                    <i class="bi bi-trash"></i>
                </button>
            </form>
        @endif

        @if ($sertifikat->status == 'draft')
            @role('super-admin')
            <form action="{{ route('admin.sertifikat-kompetensi.publish', $sertifikat->id) }}" method="POST" class="d-inline"
                onsubmit="return confirm('Yakin ingin menerbitkan (ACC) sertifikat ini?')">
                @csrf
                <button type="submit" class="btn btn-sm btn-success" title="ACC / Publish">
                    <i class="bi bi-check-circle"></i> ACC
                </button>
            </form>
        @else
            <span class="badge bg-secondary" title="Hanya Super Admin yang dapat ACC">Pending ACC</span>
            @endrole
        @endif
    </div>
</div>