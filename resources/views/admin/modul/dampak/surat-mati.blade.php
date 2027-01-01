{{--
    Dampak mematikan fitur Surat Digital dalam bahasa awam (tabel bagian 1 docs/TUGAS-DEVELOPER-TOGGLE-FITUR-SURAT.md),
    isi dialog konfirmasi. Variabel: $dampak (['jumlah_draft' => int], dihitung di server). Semua nilai lewat {{ }}.
--}}
@php($jumlahDraft = (int) ($dampak['jumlah_draft'] ?? 0))
<ul class="mb-3 ps-3">
    <li>Menu Surat Digital disembunyikan dari admin. Super-admin tetap melihatnya sebagai arsip yang hanya bisa dibaca.</li>
    <li>Tidak ada yang bisa membuat, mengubah, menghapus, atau menerbitkan surat, termasuk super-admin.</li>
    <li>Daftar, detail, pratinjau, dan unduh PDF surat hanya bisa dibuka super-admin. Admin tidak bisa.</li>
    <li><strong>Link verifikasi QR pada surat yang sudah terbit tetap berfungsi.</strong></li>
    <li>Data surat dan penomoran tidak dihapus atau diubah. Saat dinyalakan lagi, semuanya kembali.</li>
</ul>
@if ($jumlahDraft > 0)
    <div class="alert alert-warning py-2" data-dampak-draft="{{ $jumlahDraft }}">Ada {{ $jumlahDraft }} draft surat belum terbit; draft tetap tersimpan tetapi tidak bisa diterbitkan selama fitur nonaktif.</div>
@else
    <p class="text-muted" data-dampak-draft="0">Tidak ada draft surat yang menunggu diterbitkan.</p>
@endif
