{{--
    Rincian pembayaran pada email invoice/kwitansi peserta. Variabel: $isi (App\Services\Fms\FmsEmailIsi).
    Setiap nilai dinamis di-escape ({{ }}) dan berada di dalam blok HTML (bukan teks Markdown), supaya nama atau judul yang
    memuat karakter Markdown tidak berubah menjadi tautan atau gaya di email resmi.
--}}
<x-mail::table>
<table>
<tbody>
<tr><td>Program</td><td>{{ $isi->judulProgram }}</td></tr>
@if ($isi->jadwal !== null)
<tr><td>Jadwal</td><td>{{ $isi->jadwal }}</td></tr>
@endif
@if ($isi->nomorDokumen !== null)
<tr><td>Nomor {{ $isi->kwitansi() ? 'kwitansi' : 'invoice' }}</td><td>{{ $isi->nomorDokumen }}</td></tr>
@endif
<tr><td>Jenis pembayaran</td><td>{{ $isi->jenisPembayaran }}</td></tr>
<tr><td>Nominal pembayaran</td><td>{{ \App\Support\Rupiah::format($isi->nominal) }}</td></tr>
@if ($isi->biayaLayanan > 0)
<tr><td>Biaya layanan</td><td>{{ \App\Support\Rupiah::format($isi->biayaLayanan) }}</td></tr>
<tr><td>Total dibayar</td><td>{{ \App\Support\Rupiah::format($isi->totalDibayar()) }}</td></tr>
@endif
@if ($isi->dibayarPada !== null)
<tr><td>Tanggal pembayaran</td><td>{{ $isi->dibayarPada->translatedFormat('d F Y, H:i') }} WIB</td></tr>
@endif
</tbody>
</table>
</x-mail::table>
