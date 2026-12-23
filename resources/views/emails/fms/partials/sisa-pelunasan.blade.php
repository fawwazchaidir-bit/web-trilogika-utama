{{--
    Blok "Sisa pembayaran" pada email invoice DP (F-3a). Variabel: $isi (App\Services\Fms\FmsEmailIsi); dipanggil hanya bila
    $isi->adaSisaPelunasan() benar. Sisa dan batas dihitung SEKALI di FmsEmailIsi dan dibaca apa adanya oleh versi teks
    (teks-peserta.blade.php), jadi keduanya selalu sama. Nilai dinamis di-escape; tautan WhatsApp sudah ter-encode
    (wa_url meng-encode pesan satu kali) dan tombol hanya ada bila nomor WhatsApp lembaga terisi.
--}}
<p><strong>Sisa pembayaran: {{ \App\Support\Rupiah::format($isi->sisaPelunasan) }}</strong><br>
Mohon dilunasi paling lambat <strong>{{ $isi->batasPelunasan }}</strong>.</p>

<p>{{ $isi->caraPelunasan() }}</p>
@if ($isi->urlWaPelunasan !== null)
<x-mail::button :url="$isi->urlWaPelunasan">Lunasi via WhatsApp</x-mail::button>
@endif
