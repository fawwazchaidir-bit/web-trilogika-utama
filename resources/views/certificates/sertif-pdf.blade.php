<!doctype html>
<html>
<head>
<meta charset="utf-8">


<style>



@page { size: A4 portrait; margin: 0; }
html, body {
    margin: 0;
    padding: 0;
    /* width: 794px; */
    height: 100%;
    /* font-family: "DejaVu Serif", serif; */
    /* font-family: 'Merriweather', serif; */
    font-family: "Georgia", serif;
}

/* Halaman A4 penuh */
.page {
    /* width: 595px;
    height: 842px; */
    width: 210mm;
    height: 297mm;
    /* position: absolute; */
    position: relative;
    overflow: hidden;
    /* gunakan path absolut file untuk wkhtmltopdf */
    background: url('{{ pdf_path("image/certif/bg-sertifikat.png") }}') no-repeat center center;
    /* background: url('{{ pdf_path("image/certif/sertif-bg-compressed.png") }}') no-repeat center center; */
    background-size: 100% 100%;
    /* jangan beri padding besar pada page — kita atur ruang lewat konten dan posisi absolut */
    padding: 0;
    box-sizing: border-box;
}

/* Konten utama: atur area yang pasti berada di tengah atas dan tidak terlalu kecil */
.content {
    position: relative;
    width: 180mm;            /* memberikan side gutters 15mm kiri/kanan */
    margin: 24mm auto 0;     /* 24mm dari atas, auto center horisontal */
    text-align: center;
    box-sizing: border-box;
    top: 10mm;
}

/* Tipografi */

p {
    font-weight: 300; /* lighter */
    line-height: 1.6;
    font-size: 18px;
}

.logo { 
    width: 125px; 
    display:block; 
    margin: 0 auto 3mm; 
    margin-bottom: 30px;
}

.title { 
    font-size: 28px; 
    font-weight: 700; 
    margin: 2mm 0;
    margin-bottom: 20px;
}

.sertif-no { 
    font-size: 12px; 
    font-weight: 300; 
    margin-bottom: 30px; 
}

.name { 
    font-size: 28px; 
    font-weight: 900; 
    margin: 6mm 0 4mm; 
    margin-bottom: 30px; 
}

.program { 
    font-size: 24px; 
    font-weight: 700; 
    margin-bottom: 4mm; 
}

.hasil { 
    font-size: 24px; 
    font-weight: 900; 
    margin-bottom: 4mm; 
}

.gelar { 
    font-size: 22px; 
    font-weight: 700; 
    /* margin-bottom: 4mm;  */
}

.tanggal { 
    font-size: 16px; 
    margin-top: 100px; 
}

.lembaga { 
    font-size: 18px; 
    font-weight: 700; 
}

/* FOOTER AREA - gunakan posisi absolut untuk stabilitas */
.footer-wrapper {
    position: absolute;
    left: 15mm;                             /* sama dengan side gutter */
    right: 15mm;
    bottom: 35mm;                           /* jarak dari bawah media */
    height: 50mm;                           /* ruang footer fixed */
    box-sizing: border-box;
    display: block;
}

/* Footer internal as table untuk wkhtmltopdf safety */
.footer-table { width: 100%; border-collapse: collapse; }
.footer-table td { vertical-align: top; text-align: center; }

/* Ukuran gambar footer konsisten dalam mm */
.lalpk-img { 
    width: 150px; 
    display:block; 
    margin: 0 auto; 
    margin-top: 40px;

}
.sign-ttd { 
    width: 45mm; 
    display:block; 
    margin: 0 auto 2mm; 
}

.qr-img { 
    width: 30mm; 
    display:block; 
    margin: 0 auto; 
    margin-bottom: 10px;
}


/* ========== HALAMAN BELAKANG ========== */
.back-page {
    background: url('{{ pdf_path("image/certif/bg-sertifikat-back.png") }}') no-repeat center center;
    background-size: 100% 100%;
    page-break-before: always;
}


/* Wrapper content */
.back-content {
    /* width: 180mm; */
    /* margin: 0 auto; */
    position: relative;
    width: 180mm;            /* memberikan side gutters 15mm kiri/kanan */
    margin: 24mm auto 0;     /* 24mm dari atas, auto center horisontal */
    text-align: center;
    box-sizing: border-box;
    top: 25mm;
}

/* Judul halaman belakang */
.back-title {
    text-align: center;
    font-size: 22px;
    font-weight: 700;
    letter-spacing: 0.3px;
    margin-top: 100px;
    margin-bottom: 30px;
    
}

.acuan {
    font-size: 12px;
    font-weight: 300;
    letter-spacing: 0.3px;
    text-align: left;
   
}

/* safe styling untuk tabel halaman belakang */
.table-kompetensi { 
    width: 180mm; 
    margin: 8mm auto 0; 
    border-collapse: collapse; 
    font-size: 9pt; 
    margin-top: 20px;
}

.table-kompetensi th, 
.table-kompetensi td { 
    border: 1px solid #000; 
    padding: 4px 6px; 
    /* height: 25px; */

}

.table-kompetensi th { 
    background: #efefef; 
    font-weight: 700; 
    height: 25px;
}

.photo-box {
        width: 30mm;
        height: 40mm;
        border: 1px solid #000;
        text-align: center;
        font-size: 11px;
        margin-top: 20px;
        margin-left: 10px;
}

.nama-sertif-blk {
        font-size: 16px;
        font-weight: 700;
        text-decoration: underline;
        margin-top: 100px;
    }


</style>

</head>

<body>

<div class="page">

    <div class="content">
        <img src="{{ pdf_path('image/lpkk.png') }}" class="logo">

        <div class="title">SERTIFIKAT PELATIHAN</div>

        <div class="sertif-no">{{ $esertif->no_sertifikat }}</div>

        <p>Dengan ini menyatakan bahwa,</p>

        <div class="name">{{ $esertif->peserta->nama }}</div>

        <p>Telah mengikuti Pelatihan Berbasis Kompetensi<br>pada Kejuruan,</p>

        <div class="program">{{ $esertif->program->title }}</div>

        <p>Dengan Hasil,</p>

        <div class="hasil">{{ $hasil }}<br>
            <span style="font-size: 14px; font-style: italic; color: #484848;">({{ $hasil_en }})</span>
        </div>

        @if(!empty($gelar_non_akademik))
        <p>Sehingga kepadanya diberikan Gelar Non - Akademik<br>
        <div class="gelar"><strong>{{ $gelar_non_akademik }}</strong></p></div>
        @endif
        <p>beserta hak dan kewajiban yang melekat pada Sertifikat Kompetensi tersebut</p>

        {{-- <div class="tanggal">Yogyakarta, {{ \Carbon\Carbon::parse($esertif->tanggal_terbit)->translatedFormat('d F Y') }}</div>
        <div class="lembaga">{{ $lembaga }}</div> --}}
    </div>


    <!-- footer wrapper -->
    <div class="footer-wrapper">
        <table class="footer-table">
            <tr>
                <td width="33%" style="text-align:left;">
                    <img src="{{ pdf_path('image/certif/lalpk-akre.png') }}" class="lalpk-img">
                </td>

                <td width="34%" style="text-align:center;">
                    {{-- <div class="">Yogyakarta, {{ \Carbon\Carbon::parse($esertif->tanggal_terbit)->translatedFormat('d F Y') }}</div> --}}
                    {{-- <div class="">{{ $lembaga }}</div> --}}

                    <div style="font-size:16px; ">Yogyakarta, {{ \Carbon\Carbon::parse($esertif->tanggal_terbit)->translatedFormat('d F Y') }}</div>
                    <div style="font-weight:700; font-size:18px; margin-bottom:10px;">{{ $lembaga }}</div>

                    <img src="{{ pdf_path('storage/'.$esertif->qr_code_path) }}" class="qr-img">
                    {{-- <img src="{{ pdf_path('image/certif/ttd.png') }}" class="sign-ttd"> --}}
                    <div style="font-weight:700; font-size:16px; text-decoration: underline;">Fawwaz Chaidir, S.Psi.</div>
                    <div style="font-size:16px;">Direktur Utama</div>
                </td>

                <td width="33%" style="text-align:right;">
                    {{-- <img src="{{ pdf_path('storage/'.$esertif->qr_code_path) }}" class="qr-img"> --}}
                </td>
            </tr>
        </table>
    </div>


</div>

{{-- HALAMAN BELAKANG ================================================================================================================== --}}
    <div class="page back-page">

        <div class="back-content">

            <div class="back-title">
                DAFTAR UNIT KOMPETENSI
            </div>

            <div class="acuan">Acuan : {{ $acuan_skkni }}  <br>
                Durasi : {{ format_duration($schedule->start_time, $schedule->end_time) }} ( {{ $total_jpl }} JPL )
            </div>
            <div class="back-table">
                <table class="table-kompetensi">
                    <thead>
                        <tr>
                            <th width="8%">NO</th>
                            <th width="30%">KODE UNIT</th>
                            <th>JUDUL UNIT KOMPETENSI</th>
                            <th width="15%">JPL</th>
                        </tr>
                    </thead>
                    <tbody>
                        @foreach($unit_kompetensis as $index => $unit)
                        <tr>
                            <td style="text-align:center;">{{ $index + 1 }}</td>
                            <td>{{ $unit->kode }}</td>
                            <td>{{ $unit->judul }}</td>
                            <td style="text-align:center;">8</td>
                        </tr>
                        @endforeach
                    </tbody>
                    <tfoot>
                        <tr>
                            <td colspan="3" style="text-align:center; font-weight:700;">TOTAL</td>
                            <td style="text-align:center; font-weight:700;">{{ $total_jpl }}</td>
                        </tr>
                    </tfoot>
                </table>
            </div>


        <div class="back-peserta" style="margin-top: 5px;">
            <table class="2kolom">
                <tr>
                    <td width="20%" style="text-align:left;"> 
                        <div class="photo-box">
                            Pas Foto<br>3x4
                        </div>
                    </td>
                    <td width="30%" style="text-align:left;"> 
                        <div class="nama-sertif-blk">{{ $esertif->peserta->nama }}</div>
                        <div class="">Tanda Tangan Pemilik</div>
                    </td>
                    <td width="50%" style="text-align:left;"> 
                        
                    </td>

                </tr>
            </table>
        </div>

        
            
        </div>

    </div>

</body>
</html>
