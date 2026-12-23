{{--
    Versi teks biasa email invoice/kwitansi peserta (bagian alternatif untuk pembaca email tanpa HTML). Variabel: $isi.
    Keluaran teks tidak di-escape HTML (dikirim sebagai text/plain), jadi nilai dinamis memakai {!! !!} dan hanya berasal
    dari FmsEmailIsi (satu baris, dipotong). Sisa pembayaran, batas pelunasan, dan tautan WhatsApp dibaca dari FmsEmailIsi
    yang SAMA dengan versi HTML (dihitung sekali), dan URL selalu di akhir baris supaya tanda baca tidak ikut tertaut.
--}}
{{ $isi->kwitansi() ? 'KWITANSI PEMBAYARAN ANDA' : 'INVOICE PEMBAYARAN ANDA' }}

Yth. {!! $isi->namaPeserta !!},

Terima kasih telah mendaftar di {!! config('app.name') !!}. Kami telah menerima pembayaran Anda untuk program {!! $isi->judulProgram !!}.

{{ $isi->kwitansi() ? 'Kwitansi terlampir pada email ini dalam format PDF. Mohon simpan sebagai bukti pembayaran Anda.' : 'Invoice terlampir pada email ini dalam format PDF. Mohon simpan sebagai arsip Anda.' }}

Program            : {!! $isi->judulProgram !!}
@if ($isi->jadwal !== null)
Jadwal             : {!! $isi->jadwal !!}
@endif
@if ($isi->nomorDokumen !== null)
Nomor {{ $isi->kwitansi() ? 'kwitansi' : 'invoice' }}{{ $isi->kwitansi() ? '    ' : '      ' }}: {!! $isi->nomorDokumen !!}
@endif
Jenis pembayaran   : {!! $isi->jenisPembayaran !!}
Nominal pembayaran : {{ \App\Support\Rupiah::format($isi->nominal) }}
@if ($isi->biayaLayanan > 0)
Biaya layanan      : {{ \App\Support\Rupiah::format($isi->biayaLayanan) }}
Total dibayar      : {{ \App\Support\Rupiah::format($isi->totalDibayar()) }}
@endif
@if ($isi->dibayarPada !== null)
Tanggal pembayaran : {{ $isi->dibayarPada->translatedFormat('d F Y, H:i') }} WIB
@endif
@if ($isi->adaSisaPelunasan())

Sisa pembayaran: {{ \App\Support\Rupiah::format($isi->sisaPelunasan) }}
Mohon dilunasi paling lambat {!! $isi->batasPelunasan !!}.
{{ $isi->caraPelunasan() }}
@if ($isi->urlWaPelunasan !== null)
Lunasi via WhatsApp: {!! $isi->urlWaPelunasan !!}
@endif
@endif
@if ($isi->adaLangkahBerikutnya())

LANGKAH BERIKUTNYA
@if ($isi->langkahAksesLms())
Akses kelas online Anda di {!! $isi->urlLoginLms !!}
Bila belum punya password, cek email 'Atur password' dari LMS atau gunakan 'Lupa password'.
@else
Tim kami akan menghubungi Anda melalui WhatsApp sebelum kelas dimulai untuk informasi teknis.
@if ($isi->urlWaAdmin !== null)
Bila perlu, hubungi admin melalui WhatsApp: {!! $isi->urlWaAdmin !!}
@endif
@endif
@endif

Bila ada data yang tidak sesuai atau Anda membutuhkan informasi lebih lanjut, silakan hubungi kami:
@if (filled(config('contact.email')))
Email    : {!! config('contact.email') !!}
@endif
@if (filled(wa_number()))
WhatsApp : {{ wa_url() }}
@endif
@if (filled(phone_number()))
Telepon  : {{ phone_number() }}
@endif
@if ($isi->adaAjakanRekan())

{{ \App\Services\Fms\FmsEmailIsi::AJAKAN_REKAN }}
@endif

Salam,
{!! config('app.name') !!}
