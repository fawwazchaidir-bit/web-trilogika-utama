{{--
    Kontak lembaga dari config/contact.php (satu sumber; jangan menulis nomor langsung di sini). Dipanggil hanya bila ada setidaknya satu
    kontak ($isi->adaKontak): tanpa kontak, kalimat "hubungi kami melalui:" tidak digantung. Email dan telepon berupa tautan mailto dan
    tel supaya dapat diketuk (meta format-detection mematikan penautan otomatis); teks yang tampil tidak berubah.
--}}
<div style="height:22px;line-height:22px;font-size:22px;mso-line-height-rule:exactly;">&nbsp;</div>
<table role="presentation" width="100%" cellpadding="0" cellspacing="0" border="0" style="border-top:1px solid #eadfda;">
<tr>
<td style="padding:20px 0 0;font-size:15px;line-height:24px;color:#2b2522;">
<p style="margin:0 0 8px;">Bila ada data yang tidak sesuai atau Anda membutuhkan informasi lebih lanjut, silakan hubungi kami melalui:</p>
<p style="margin:0;color:#2b2522;">
@if (filled(config('contact.email')))
<span style="color:#6b625d;">Email:</span> <a href="mailto:{{ config('contact.email') }}" style="color:#2b2522;font-weight:700;text-decoration:none;">{{ config('contact.email') }}</a><br>
@endif
@if (filled(wa_number()))
<span style="color:#6b625d;">WhatsApp:</span> <a href="{{ wa_url() }}" style="color:#8d1b1c;font-weight:700;">{{ wa_number() }}</a><br>
@endif
@if (filled(phone_number()))
<span style="color:#6b625d;">Telepon:</span> <a href="tel:+{{ phone_number() }}" style="color:#2b2522;font-weight:700;text-decoration:none;">{{ phone_number() }}</a>
@endif
</p>
</td>
</tr>
</table>
