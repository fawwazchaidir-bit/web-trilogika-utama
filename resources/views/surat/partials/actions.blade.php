<div class="aksi-wrapper">
    <div class="btn-group" role="group">
        <a href="{{ route('admin.surat.show', $surat->id) }}" class="btn btn-sm btn-info" title="Detail">
            <i class="bi bi-eye"></i>
        </a>

        <a href="{{ route('admin.surat.download', $surat->id) }}" class="btn btn-sm btn-primary" title="Preview"
            target="_blank">
            <i class="bi bi-file-earmark-text"></i>
        </a>


        {{-- Mode arsip (fitur Surat nonaktif, baca-saja): hanya Detail dan Preview; Edit, Hapus, Publish disembunyikan. --}}
        @unless ($modeArsip ?? false)
        @if ($surat->status === 'draft')
            <a href="{{ route('admin.surat.edit', $surat->id) }}" class="btn btn-sm btn-warning" title="Edit">
                <i class="bi bi-pencil"></i>
            </a>
        @endif

        {{-- Hapus: surat terbit hanya boleh dihapus super-admin --}}
        @if ($surat->status !== 'published' || auth()->user()->hasRole('super-admin'))
            <form action="{{ route('admin.surat.destroy', $surat->id) }}" method="POST" class="d-inline"
                onsubmit="return confirm('Yakin ingin menghapus surat ini?')">
                @csrf
                @method('DELETE')
                <button type="submit" class="btn btn-sm btn-danger" title="Hapus">
                    <i class="bi bi-trash"></i>
                </button>
            </form>
        @endif

        @if ($surat->status == 'draft')
            @role('super-admin')
            <form action="{{ route('admin.surat.publish', $surat->id) }}" method="POST" class="d-inline"
                onsubmit="return confirm('Yakin ingin menerbitkan surat ini?')">
                @csrf
                <button type="submit" class="btn btn-sm btn-success" title="Publish">
                    <i class="bi bi-check-circle"></i> Publish
                </button>
            </form>
            @endrole
        @endif
        @endunless
    </div>
</div>