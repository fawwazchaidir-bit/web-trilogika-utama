{{--
    Versi teks biasa email "Pendaftaran Anda terkonfirmasi" (invoice/kwitansi peserta; bagian alternatif untuk pembaca email tanpa
    HTML). Teks mengikuti B1 dan B2 (31 Des 2026) dan memuat nilai yang SAMA dengan HTML. Variabel: $isi.
    Keluaran teks tidak di-escape HTML (dikirim sebagai text/plain), jadi nilai dinamis memakai {!! !!} dan hanya berasal
    dari FmsEmailIsi (satu baris, dipotong). Sisa pembayaran, batas pelunasan, dan tautan WhatsApp dibaca dari FmsEmailIsi
    yang SAMA dengan versi HTML (dihitung sekali), dan URL selalu di akhir baris supaya tanda baca tidak ikut tertaut.
--}}
{{ mb_strtoupper(\App\Services\Fms\FmsEmailIsi::JUDUL_EMAIL) }}

Yth. {!! $isi->namaPeserta !!},

{!! $isi->pembukaSebelumProgram() !!}{!! $isi->judulProgram !!}{!! $isi->pembukaSesudahProgram() !!}

Program            : {!! $isi->judulProgram !!}
@if ($isi->jadwal !== null)
Jadwal             : {!! $isi->jadwal !!}
@endif
Status kepesertaan : {{ $isi->statusKepesertaan() }}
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
@if ($isi->adaKalimatUjiKompetensi())

{{ \App\Services\Fms\FmsEmailIsi::KALIMAT_UJI_KOMPETENSI }}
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

{{ $isi->kalimatLampiran() }}

@if ($isi->adaKontak)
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
@endif
@if ($isi->adaAjakanRekan())

{{ \App\Services\Fms\FmsEmailIsi::AJAKAN_REKAN }}
@endif

Salam,
{!! config('app.name') !!}
