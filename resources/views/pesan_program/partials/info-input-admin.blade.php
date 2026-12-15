{{--
    Baris tabel detail pesanan yang diinput admin dari form "Tambah Pendaftar Manual": siapa yang menginput, catatan, dan alasan
    harga khusus. Variabel: $pesanProgram (relasi pembuat sudah dimuat controller). Semua nilai di-escape ({{ }}); baris baru
    pada catatan dipertahankan lewat CSS white-space: pre-line, bukan HTML mentah.
--}}
<tr>
    <td>Diinput oleh</td>
    <td>:</td>
    <td class="text-break">{{ $pesanProgram->pembuat?->name ?? '-' }}</td>
</tr>
@if (filled($pesanProgram->catatan_admin))
    <tr>
        <td>Catatan admin</td>
        <td>:</td>
        <td class="text-break" style="white-space: pre-line">{{ $pesanProgram->catatan_admin }}</td>
    </tr>
@endif
@if (filled($pesanProgram->alasan_harga_khusus))
    <tr>
        <td>Alasan harga khusus</td>
        <td>:</td>
        <td class="text-break">{{ $pesanProgram->alasan_harga_khusus }}</td>
    </tr>
@endif
