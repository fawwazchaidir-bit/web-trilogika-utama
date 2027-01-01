{{--
    Rincian pembayaran pada email invoice/kwitansi peserta. Variabel: $isi (App\Services\Fms\FmsEmailIsi).
    Setiap nilai dinamis di-escape ({{ }}); email ini HTML biasa (bukan Markdown), jadi nama atau judul yang memuat karakter
    Markdown atau HTML tampil sebagai teks apa adanya. Urutan baris mengikuti teks B1 dan B2: Program, Jadwal, Status kepesertaan,
    Nomor dokumen, Jenis pembayaran, Nominal, (Biaya layanan dan Total bila ada), Tanggal pembayaran. Nilai status dihitung di
    FmsEmailIsi::statusKepesertaan() (bukan di templat).
--}}
@php
    $labelGaya = 'padding:11px 16px 11px 18px;font-size:14px;line-height:21px;color:#6b625d;width:38%;vertical-align:top;border-top:1px solid #eadfda;';
    $nilaiGaya = 'padding:11px 18px 11px 8px;font-size:15px;line-height:22px;color:#2b2522;font-weight:600;vertical-align:top;border-top:1px solid #eadfda;';
@endphp
<div style="height:22px;line-height:22px;font-size:22px;mso-line-height-rule:exactly;">&nbsp;</div>
<table role="presentation" width="100%" cellpadding="0" cellspacing="0" border="0" style="border:1px solid #eadfda;border-radius:12px;background-color:#fbf8f6;">
<tr>
<td colspan="2" style="padding:13px 18px;font-size:12px;line-height:16px;letter-spacing:1.3px;text-transform:uppercase;color:#8d1b1c;font-weight:700;">Rincian pendaftaran</td>
</tr>
<tr>
<td class="kolom label" style="{{ $labelGaya }}">Program</td>
<td class="kolom nilai" style="{{ $nilaiGaya }}">{{ $isi->judulProgram }}</td>
</tr>
@if ($isi->jadwal !== null)
<tr>
<td class="kolom label" style="{{ $labelGaya }}">Jadwal</td>
<td class="kolom nilai" style="{{ $nilaiGaya }}">{{ $isi->jadwal }}</td>
</tr>
@endif
<tr>
<td class="kolom label" style="{{ $labelGaya }}">Status kepesertaan</td>
<td class="kolom nilai" style="{{ $nilaiGaya }}"><span style="display:inline-block;padding:3px 12px;border-radius:999px;font-size:13px;line-height:20px;font-weight:700;{{ ['lunas' => 'background-color:#dcf3e3;color:#14532d;', 'menunggu' => 'background-color:#fdeccd;color:#7a4300;', 'netral' => 'background-color:#e6ecf4;color:#2d3f5a;'][$isi->statusWarna()] }}">{{ $isi->statusKepesertaan() }}</span></td>
</tr>
@if ($isi->nomorDokumen !== null)
<tr>
<td class="kolom label" style="{{ $labelGaya }}">Nomor {{ $isi->kwitansi() ? 'kwitansi' : 'invoice' }}</td>
<td class="kolom nilai" style="{{ $nilaiGaya }}">{{ $isi->nomorDokumen }}</td>
</tr>
@endif
<tr>
<td class="kolom label" style="{{ $labelGaya }}">Jenis pembayaran</td>
<td class="kolom nilai" style="{{ $nilaiGaya }}">{{ $isi->jenisPembayaran }}</td>
</tr>
<tr>
<td class="kolom label" style="{{ $labelGaya }}">Nominal pembayaran</td>
<td class="kolom nilai" style="{{ $nilaiGaya }}">{{ \App\Support\Rupiah::format($isi->nominal) }}</td>
</tr>
@if ($isi->biayaLayanan > 0)
<tr>
<td class="kolom label" style="{{ $labelGaya }}">Biaya layanan</td>
<td class="kolom nilai" style="{{ $nilaiGaya }}">{{ \App\Support\Rupiah::format($isi->biayaLayanan) }}</td>
</tr>
<tr>
<td class="kolom label" style="{{ $labelGaya }}color:#2b2522;font-weight:700;">Total dibayar</td>
<td class="kolom nilai" style="{{ $nilaiGaya }}font-size:17px;font-weight:800;color:#8d1b1c;">{{ \App\Support\Rupiah::format($isi->totalDibayar()) }}</td>
</tr>
@endif
@if ($isi->dibayarPada !== null)
<tr>
<td class="kolom label" style="{{ $labelGaya }}">Tanggal pembayaran</td>
<td class="kolom nilai" style="{{ $nilaiGaya }}">{{ $isi->dibayarPada->translatedFormat('d F Y, H:i') }} WIB</td>
</tr>
@endif
</table>
