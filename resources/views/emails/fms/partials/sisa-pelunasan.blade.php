{{--
    Blok "Sisa pembayaran" pada email invoice DP (F-3a). Variabel: $isi (App\Services\Fms\FmsEmailIsi); dipanggil hanya bila
    $isi->adaSisaPelunasan() benar. Sisa dan batas dihitung SEKALI di FmsEmailIsi dan dibaca apa adanya oleh versi teks
    (teks-peserta.blade.php), jadi keduanya selalu sama. Nilai dinamis di-escape; tautan WhatsApp sudah ter-encode
    (wa_url meng-encode pesan satu kali) dan tombol hanya ada bila nomor WhatsApp lembaga terisi. Hanya tombol ini yang
    berkelas "button" (tes mencarinya dengan kelas itu).
--}}
<div style="height:22px;line-height:22px;font-size:22px;mso-line-height-rule:exactly;">&nbsp;</div>
<table role="presentation" width="100%" cellpadding="0" cellspacing="0" border="0" style="background-color:#fff6e3;border:1px solid #f1d9a6;border-left:5px solid #d9902f;border-radius:10px;">
<tr>
<td style="padding:18px 20px 20px;font-size:15px;line-height:24px;color:#4a3a1c;">
<p class="sisa-judul" style="margin:0 0 4px;font-size:18px;line-height:26px;color:#6b3a00;"><strong>Sisa pembayaran: {{ \App\Support\Rupiah::format($isi->sisaPelunasan) }}</strong></p>
<p style="margin:0 0 12px;">Mohon dilunasi paling lambat <strong style="color:#6b3a00;">{{ $isi->batasPelunasan }}</strong>@if ($isi->keteranganBatas !== null) ({{ $isi->keteranganBatas }})@endif.</p>
<p style="margin:0;">{{ $isi->caraPelunasan() }}</p>
@if ($isi->urlWaPelunasan !== null)
<table role="presentation" class="tombol-lebar" cellpadding="0" cellspacing="0" border="0" style="margin:16px 0 0;">
<tr>
<td align="center" bgcolor="#8d1b1c" style="background-color:#8d1b1c;border-radius:9px;mso-padding-alt:14px 30px;">
<a href="{{ $isi->urlWaPelunasan }}" class="button button-primary" target="_blank" rel="noopener" style="display:inline-block;padding:14px 30px;font-size:16px;line-height:20px;font-weight:700;color:#ffffff;text-decoration:none;border-radius:9px;background-color:#8d1b1c;">Lunasi via WhatsApp</a>
</td>
</tr>
</table>
@endif
</td>
</tr>
</table>
