{{--
    Blok "Langkah berikutnya" pada email kwitansi (F-3b). Variabel: $isi (App\Services\Fms\FmsEmailIsi). Program LMS: URL
    login LMS (hanya http/https, sudah diperiksa di FmsEmailIsi); tanpa URL login baris dan judulnya dihilangkan. Program
    lain: kabar bahwa tim akan menghubungi lewat WhatsApp, ditambah tautan WhatsApp admin bila nomornya ada.
--}}
@if ($isi->adaLangkahBerikutnya())
<div style="height:22px;line-height:22px;font-size:22px;mso-line-height-rule:exactly;">&nbsp;</div>
<table role="presentation" width="100%" cellpadding="0" cellspacing="0" border="0" style="background-color:#eef7f0;border:1px solid #cde6d4;border-left:5px solid #2f8f4e;border-radius:10px;">
<tr>
<td style="padding:18px 20px 20px;font-size:15px;line-height:24px;color:#1f3d2a;">
<p style="margin:0 0 8px;font-size:12px;line-height:16px;letter-spacing:1.3px;text-transform:uppercase;font-weight:700;color:#14532d;">Langkah berikutnya</p>
@if ($isi->langkahAksesLms())
<p style="margin:0;">Akses kelas online Anda di <a href="{{ $isi->urlLoginLms }}" style="color:#14532d;font-weight:700;">{{ $isi->urlLoginLms }}</a>. Bila belum punya password, cek email 'Atur password' dari LMS atau gunakan 'Lupa password'.</p>
@else
<p style="margin:0;">Tim kami akan menghubungi Anda melalui WhatsApp sebelum kelas dimulai untuk informasi teknis.@if ($isi->urlWaAdmin !== null) Bila perlu, hubungi admin melalui <a href="{{ $isi->urlWaAdmin }}" style="color:#14532d;font-weight:700;">WhatsApp</a>.@endif</p>
@endif
</td>
</tr>
</table>
@endif
