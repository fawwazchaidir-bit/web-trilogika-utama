{{--
    Tata letak email "Pendaftaran Anda terkonfirmasi" (invoice DP dan kwitansi lunas). Variabel: $isi (App\Services\Fms\FmsEmailIsi);
    isi pada bagian "isi" diisi oleh invoice-peserta dan kwitansi-peserta.

    HTML email berbasis TABEL dengan gaya INLINE (klien email, terutama Outlook dan Gmail, tidak memakai CSS modern): lebar maksimum
    600 px (lebar 100% dengan batas, jadi tetap menyempit di klien tanpa dukungan media query), satu kolom, tombol dari sel tabel, dan
    blok <style> untuk font (Outlook desktop tidak mewarisi font dari <body>), pemotongan kata panjang, dan layar sempit. Tanpa
    JavaScript dan tanpa gambar selain logo (alt terisi; bila gambar diblokir, header tetap terbaca karena memakai teks). Warna marun
    #8d1b1c = warna logo.

    BUKAN Markdown: nilai dinamis hanya lewat {{ }} (di-escape), jadi nama atau judul bermuatan Markdown atau HTML tampil apa adanya.
    Tata letak ini hanya dipakai email FMS; email Laravel lain (reset password, undangan) memakai tema bawaan dan tidak berubah.

    Logo memakai asset() (APP_URL, wajib alamat publik https di produksi; lihat prasyarat go-live). Logo header berlatar putih buram
    (te-logo-email.png) supaya tetap terbaca di klien yang memaksa mode gelap; logo footer abu-abu (te-logo-2.png) untuk latar gelap.
    Tanpa promosi.
--}}
<!DOCTYPE html>
<html lang="id" xmlns="http://www.w3.org/1999/xhtml" xmlns:v="urn:schemas-microsoft-com:vml" xmlns:o="urn:schemas-microsoft-com:office:office">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<meta http-equiv="X-UA-Compatible" content="IE=edge">
<meta name="x-apple-disable-message-reformatting">
<meta name="format-detection" content="telephone=no, date=no, address=no, email=no">
<meta name="color-scheme" content="light">
<meta name="supported-color-schemes" content="light">
<title>{{ $isi->subjek() }}</title>
<!--[if mso]><xml><o:OfficeDocumentSettings><o:PixelsPerInch>96</o:PixelsPerInch></o:OfficeDocumentSettings></xml><style>table, td, th, p, h1, a, span, strong, div { font-family: 'Segoe UI', Arial, sans-serif !important; }</style><![endif]-->
<style>
body, table, td, a { -webkit-text-size-adjust: 100%; -ms-text-size-adjust: 100%; }
table, td { mso-table-lspace: 0pt; mso-table-rspace: 0pt; }
table, td, th, p, h1, a, span, strong, div { font-family: -apple-system, 'Segoe UI', Roboto, 'Helvetica Neue', Arial, sans-serif; }
td, p, h1 { word-break: break-word; overflow-wrap: anywhere; }
img { -ms-interpolation-mode: bicubic; border: 0; outline: none; text-decoration: none; }
body { margin: 0 !important; padding: 0 !important; width: 100% !important; }
a { color: #8d1b1c; }
a[x-apple-data-detectors] { color: inherit !important; text-decoration: none !important; font-size: inherit !important; font-family: inherit !important; font-weight: inherit !important; line-height: inherit !important; }
@media only screen and (max-width: 620px) {
    .pinggir { padding-left: 20px !important; padding-right: 20px !important; }
    .banner { padding-top: 26px !important; padding-bottom: 28px !important; }
    .judul { font-size: 24px !important; line-height: 30px !important; }
    .kolom { display: block !important; width: 100% !important; box-sizing: border-box !important; }
    .label { padding-top: 12px !important; padding-bottom: 0 !important; padding-left: 18px !important; }
    .nilai { padding-top: 2px !important; padding-left: 18px !important; border-top: 0 !important; }
    .sembunyi-kecil { display: none !important; }
    .sisa-judul { font-size: 16px !important; line-height: 24px !important; }
    .tombol-lebar a { display: block !important; }
}
</style>
</head>
<body style="margin:0;padding:0;background-color:#f3eeeb;font-family:-apple-system,'Segoe UI',Roboto,'Helvetica Neue',Arial,sans-serif;color:#2b2522;">

{{-- Teks pratinjau di daftar kotak masuk (tersembunyi di badan email); karakter pengisi mencegah teks badan ikut tampil. --}}
<div style="display:none;font-size:1px;line-height:1px;max-height:0;max-width:0;opacity:0;overflow:hidden;mso-hide:all;">{{ $isi->preheader() }}{!! str_repeat('&#847;&zwnj;&nbsp;', 90) !!}</div>

<table role="presentation" width="100%" cellpadding="0" cellspacing="0" border="0" bgcolor="#f3eeeb" style="background-color:#f3eeeb;">
<tr>
<td align="center" style="padding:28px 12px 36px;">
<!--[if mso]><table role="presentation" width="600" align="center" cellpadding="0" cellspacing="0" border="0"><tr><td><![endif]-->
<table role="presentation" class="wadah" width="100%" cellpadding="0" cellspacing="0" border="0" style="width:100%;max-width:600px;">

{{-- Garis aksen --}}
<tr>
<td height="6" bgcolor="#8d1b1c" style="height:6px;line-height:6px;font-size:6px;background-color:#8d1b1c;border-radius:14px 14px 0 0;">&nbsp;</td>
</tr>

{{-- Header: logo --}}
<tr>
<td class="pinggir" bgcolor="#ffffff" style="background-color:#ffffff;padding:22px 36px 20px;">
<table role="presentation" width="100%" cellpadding="0" cellspacing="0" border="0">
<tr>
<td align="left" valign="middle">
<a href="{{ config('app.url') }}" style="text-decoration:none;"><img src="{{ asset('image/te-logo-email.png') }}" width="156" height="60" alt="{{ config('app.name') }}" style="display:block;width:156px;height:60px;border:0;font-family:Arial,sans-serif;font-size:18px;font-weight:700;color:#8d1b1c;"></a>
</td>
<td class="sembunyi-kecil" align="right" valign="middle" style="font-size:11px;line-height:16px;letter-spacing:1.4px;text-transform:uppercase;color:#7b706a;font-weight:600;">Konfirmasi kepesertaan</td>
</tr>
</table>
</td>
</tr>

{{-- Judul --}}
<tr>
<td class="pinggir banner" bgcolor="#8d1b1c" style="background-color:#8d1b1c;padding:34px 36px 36px;">
<table role="presentation" cellpadding="0" cellspacing="0" border="0">
<tr>
<td width="52" height="52" align="center" valign="middle" bgcolor="#ffffff" style="width:52px;height:52px;background-color:#ffffff;border-radius:26px;font-size:28px;line-height:52px;font-weight:700;color:#8d1b1c;font-family:'Segoe UI Symbol','Apple Symbols',Arial,sans-serif;">&#10003;</td>
</tr>
</table>
<h1 class="judul" style="margin:18px 0 0;font-size:30px;line-height:38px;font-weight:800;color:#ffffff;letter-spacing:-0.3px;">{{ \App\Services\Fms\FmsEmailIsi::JUDUL_EMAIL }}</h1>
</td>
</tr>

{{-- Badan --}}
<tr>
<td class="pinggir" bgcolor="#ffffff" style="background-color:#ffffff;padding:34px 36px 12px;font-size:16px;line-height:26px;color:#2b2522;">
@yield('isi')
</td>
</tr>

{{-- Footer --}}
<tr>
<td class="pinggir" bgcolor="#2a2220" style="background-color:#2a2220;padding:30px 36px 32px;border-radius:0 0 14px 14px;">
<table role="presentation" width="100%" cellpadding="0" cellspacing="0" border="0">
<tr>
<td align="left">
<img src="{{ asset('image/te-logo-2.png') }}" width="120" height="46" alt="{{ config('app.name') }}" style="display:block;width:120px;height:46px;border:0;font-family:Arial,sans-serif;font-size:15px;font-weight:700;color:#cfc6c1;">
</td>
</tr>
<tr>
<td style="padding-top:16px;font-size:13px;line-height:21px;color:#cfc6c1;">
<strong style="color:#ffffff;">{{ config('app.name') }} Training Institute</strong>
@if (filled(config('contact.address')))
<br>{{ config('contact.address') }}
@endif
</td>
</tr>
<tr>
<td style="padding-top:14px;font-size:13px;line-height:21px;">
<a href="{{ config('app.url') }}" style="color:#ffffff;text-decoration:underline;">{{ preg_replace('#^https?://#', '', rtrim((string) config('app.url'), '/')) }}</a>
&nbsp;&nbsp;<span style="color:#7b706a;">|</span>&nbsp;&nbsp;
<a href="{{ route('page.privacy_policy') }}" style="color:#ffffff;text-decoration:underline;">Kebijakan Privasi</a>
</td>
</tr>
<tr>
<td style="padding-top:18px;">
<table role="presentation" width="100%" cellpadding="0" cellspacing="0" border="0"><tr><td height="1" bgcolor="#443a36" style="height:1px;line-height:1px;font-size:1px;background-color:#443a36;">&nbsp;</td></tr></table>
</td>
</tr>
<tr>
<td style="padding-top:16px;font-size:12px;line-height:19px;color:#a89d97;">
Email ini dikirim otomatis karena Anda mendaftar program di {{ config('app.name') }}. Dokumen resmi ada pada lampiran PDF.
<br>&copy; {{ now()->year }} {{ config('app.name') }}.
</td>
</tr>
</table>
</td>
</tr>

</table>
<!--[if mso]></td></tr></table><![endif]-->
</td>
</tr>
</table>
</body>
</html>
