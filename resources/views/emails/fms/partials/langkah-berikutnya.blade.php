{{--
    Blok "Langkah berikutnya" pada email kwitansi (F-3b). Variabel: $isi (App\Services\Fms\FmsEmailIsi). Program LMS: URL
    login LMS (hanya http/https, sudah diperiksa di FmsEmailIsi); tanpa URL login baris dan judulnya dihilangkan. Program
    lain: kabar bahwa tim akan menghubungi lewat WhatsApp, ditambah tautan WhatsApp admin bila nomornya ada.
--}}
@if ($isi->adaLangkahBerikutnya())
<h2>Langkah berikutnya</h2>
@if ($isi->langkahAksesLms())
<p>Akses kelas online Anda di <a href="{{ $isi->urlLoginLms }}">{{ $isi->urlLoginLms }}</a>. Bila belum punya password, cek email 'Atur password' dari LMS atau gunakan 'Lupa password'.</p>
@else
<p>Tim kami akan menghubungi Anda melalui WhatsApp sebelum kelas dimulai untuk informasi teknis.@if ($isi->urlWaAdmin !== null) Bila perlu, hubungi admin melalui <a href="{{ $isi->urlWaAdmin }}">WhatsApp</a>.@endif</p>
@endif
@endif
