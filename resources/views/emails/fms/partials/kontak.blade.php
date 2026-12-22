{{-- Kontak lembaga dari config/contact.php (satu sumber; jangan menulis nomor langsung di sini). --}}
<p>Bila ada data yang tidak sesuai atau Anda membutuhkan informasi lebih lanjut, silakan hubungi kami melalui:</p>

<p>
@if (filled(config('contact.email')))
Email: {{ config('contact.email') }}<br>
@endif
@if (filled(wa_number()))
WhatsApp: <a href="{{ wa_url() }}">{{ wa_number() }}</a><br>
@endif
@if (filled(phone_number()))
Telepon: {{ phone_number() }}
@endif
</p>
