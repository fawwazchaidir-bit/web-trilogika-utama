<!doctype html>
<html>
<head>
  <meta charset="utf-8">
  {{-- <link href="https://fonts.googleapis.com/css2?family=Merriweather:wght@300;400;700;900&display=swap" rel="stylesheet"> --}}

  <title>Sertifikat // {{ $esertif->peserta->nama }}</title>

  @php
      $isPdfView = isset($is_pdf) && $is_pdf;

      function imgPath($path, $isPdfView) {
          if ($isPdfView) {
              // --- LOGIKA BARU: CONVERT KE BASE64 ---
              // Pastikan path menggunakan public_path yang benar
              $realPath = public_path($path);

              if (file_exists($realPath)) {
                  $type = pathinfo($realPath, PATHINFO_EXTENSION);
                  $data = file_get_contents($realPath);
                  $base64 = 'data:image/' . $type . ';base64,' . base64_encode($data);
                  return $base64;
              } else {
                  // Jika file tidak ditemukan, return string kosong atau placeholder
                  // Ini mencegah munculnya kotak X besar error
                  return '';
              }
          }
          // Jika tampilan web biasa, pakai URL asset()
          return asset($path);
      }
  @endphp

  <style>
    @page { size: A4 portrait; margin: 0; }
    body {
        margin: 0;
        padding: 40px 0;
        background: #1F1F1F;
        display: flex;
        flex-direction: column;
        align-items: center;
        gap: 40px;
        /* font-family: 'Merriweather', serif; */
        font-family: 'helvetica';
    }

  
    .page {
        width: 210mm;
        height: 297mm;
        background: url('{{ asset("image/certif/sertif-bg.png") }}') no-repeat center/cover;
        /* background: white; */
        /* box-shadow: 0 0 30px rgba(0,0,0,0.4); */
        position: relative;
        overflow: hidden;
        /* utak-atik */
        display: flex;
        flex-direction: column;
        align-items: center;

    }

      .watermark-draft {
    position: fixed;
    top: 45%;
    left: 50%;
    transform: translate(-50%, -50%) rotate(-30deg);

    font-size: 80px;
    font-weight: bold;
    color: #000;
    opacity: 0.08;

    letter-spacing: 10px;
    text-transform: uppercase;
    z-index: 9999;

    pointer-events: none;
    white-space: nowrap;
    }


    .content {
        position: relative;
        z-index: 2;
        padding: 45px;
        text-align: center;
    }

    .logo {
        width: 125px;
        /* margin-bottom: 10px; */
        /* padding-top: 0px;  */
    }

    /* teks */
    .title {
        font-size: 28px;
        font-weight: 700;
        text-transform: uppercase;
       
    }

    .sertif-no {
        font-size: 12px;
        font-weight: 300;
        margin-bottom: 30px;
        
    }

    h1, h2, h3 {
    /* font-family: 'Merriweather', serif; */
    font-weight: 700; /* bold */
    }

    p {
    font-weight: 300; /* lighter */
    line-height: 1.6;
    }

    .text {
        font-size: 16px;
        font-weight: 300;
    }

    .name {
    font-weight: 900; /* black */
    font-size: 28px;
    margin-bottom: 25px;
    margin-top: 25px;
    }

    .program {
      font-size: 24px;
      font-weight: 700;
      margin-bottom: 25px;
    margin-top: 25px;
    }

    .hasil {
      font-size: 24px;
      font-weight: 900;
      margin-bottom: 25px;
    margin-top: 25px;
    }

    .jenis-sertif {
      font-size: 16px;
      font-weight: 900;
      
    }

    .tanggal {
      font-size: 16px;
      font-weight: 300;
      margin-top: 45px;
      padding-bottom: 5px;
      /* line-height: 1.6; */
    }

    .lembaga{
      font-size: 18px;
      font-weight: 900;
      /* padding-bottom: 50px; */
    }

    .sign-ttd {
      width: 200px;
    }

    .sign {
      font-size: 16px;
      font-weight: 900;
      text-decoration: underline;
    }

    .sign-sit {
      font-size: 16px;
      font-weight: 900;
      margin-top: 5px;
    }

    .bottom-side {
      width: 100%;
      /* margin-bottom: 220px; */
      /* display: flex; */
      display: grid;
      grid-template-columns: 1fr 1fr 1fr; /* 3 kolom dengan lebar yang sama */
      /* justify-content: center; */
      /* margin-left: -10px; */
    }

    .lalpk-side {
      margin-top: 12px;
      /* flex: 1;
      width: 20%;
      padding: 15px; */
      
    }

    .lalpk-img {
      width: 150px;
      /* margin-top: 40px; */
    }
    
    .sign-side {
      /* width: 60%; */
      /* padding: 15px; */
    }

    .qr-side {
     
    }

    .qr-draft {
    font-size: 16px;
    font-weight: bold;
    color: #999;
    letter-spacing: 2px;
    text-transform: uppercase;
    }

    .qr-img {
      width: 100px;
      margin-top: 10px;
      margin-bottom: 10px;
    }

    .bot-line {
      height: 65px;
      margin-top: -50px;
    }

    /* HALAMAN BELAKANG CSS =======================================================================================================*/
    /* ====== BORDER PINGGIR ====== */
    .border-box {
        position: absolute;
        top: 10mm;
        left: 10mm;
        right: 10mm;
        bottom: 50px;
        border: 3px solid #444;
        border-bottom: none;
    }

    /* ====== TITLE ====== */
    .title-blk {
        text-align: center;
        font-size: 20px;
        font-weight: 700;
        margin-top: 80px;
        letter-spacing: 0.5px;
        margin-bottom: 30px;
    }

    .subtitle {
        text-align: left;
        font-size: 14px;
        margin-top: 5px;

    }

    /* ===== TABEL ===== */
    table {
        width: 85%;
        border-collapse: collapse;
        margin-top: 5mm;
        font-size: 12px;
    }

    table th, table td {
        border: 1px solid #000;
        padding: 4px 6px;
        vertical-align: top;
        /* height: 25px; */
    }

    table th {
        text-align: center;
        font-weight: 700;
        background: #efefef;
        height: 25px;
    }


    .atas-blk {
      /* display: grid;
      grid-template-columns: 1fr 1fr; */
      width: 85%;
      font-size: 14px;
      line-height: 1.6;
      letter-spacing: 0.5px;

    }
    .col-atas-blk {
       float: left;
      width: 60%;
    }

    .bawah-blk {
      /* display: grid;
      grid-template-columns: 1fr 1fr; */
       width: 85%;

    }
    .col-kiri-blk {
      float: left;
      width: 20%;
      /* margin-left: 60px; */
    }

    .col-tengah-blk {
      float: left;
      width: 30%;
      /* margin-left: 60px; */
      margin-top: 100px;
      
    }
    .nama-sertif-blk {
        font-size: 16px;
        font-weight: 700;
      text-decoration: underline;
    }

    .col-kanan-blk {
      float: right;
      width: 35%;
      text-align: center;
      
    }

    .photo-box {
        width: 30mm;
        height: 40mm;
        border: 1px solid #000;
        text-align: center;
        font-size: 11px;
        margin-top: 10px;
        margin-left: 10px;
    }

    /* border bawah FIX depan */
      .bottom-border-dpn {
        width: 90%;
          position: absolute;
          bottom: 5mm;                /* jarak dari bawah */

          display: flex;
          align-items: center;
          z-index: 5;
      }

      .bottom-border-dpn .line {
          flex: 1;
          height: 3px;
          background: #444;
      }

      .bottom-border-dpn .ornament {
          height: 65px; /* sesuaikan */
          /* margin: 0 5mm; */
      }

    /* bottom border */

      /* border bawah FIX */
      .bottom-border {
        width: 90%;
          position: absolute;
          bottom: 5mm;                /* jarak dari bawah */

          display: flex;
          align-items: center;
          z-index: 5;
      }

      .bottom-border .line {
          flex: 1;
          height: 3px;
          background: #444;
      }

      .bottom-border .ornament {
          height: 65px; /* sesuaikan */
          /* margin: 0 5mm; */
      }
    

    /* END BELAKANG CSS ================== */
    @media print {
        body {
            background: none;
            padding: 0;
        }
        .page {
            box-shadow: none;
            page-break-after: always;
        }
    }

  </style>

</head>

<body>
  
  {{-- HALAMAN DEPAN --}}
  <div class="page">
    @if($esertif->status === 'draft')
      <div class="watermark-draft">DRAFT</div>
    @endif

      <div class="content">

          <img src="{{ asset('image/lpkk.png') }}" class="logo">

          <h2 class="title">SERTIFIKAT PELATIHAN</h2>

          <div class="sertif-no">{{ $esertif->no_sertifikat }}</div>

          <p>Dengan ini menyatakan bahwa,</p>

          <div class="name">{{ $esertif->peserta->nama }}</div>

          <p>
              Telah mengikuti Pelatihan Berbasis Kompetensi<br>
              pada Kejuruan,
          </p>

          <div class="program"><strong>{{ $esertif->program->title }}<br></strong></div>

          <p>Dengan Hasil,</p>

          <div class="hasil">{{ $hasil }}<br>
              <span style="font-size: 14px; font-style: italic; color: #484848;">({{ $hasil_en }})</span>
          </div>

          @if(!empty($gelar_non_akademik))
          <p>
              Sehingga kepadanya diberikan Gelar Non - Akademik<br>
              <strong class="jenis-sertif">{{ $gelar_non_akademik }}</strong><br>
              beserta hak dan kewajiban yang melekat pada Sertifikat Kompetensi tersebut
          </p>
          @else
          <p>
              beserta hak dan kewajiban yang melekat pada Sertifikat Kompetensi tersebut
          </p>
          @endif

          {{-- <div class="tanggal">{{ $cert->issue_date->translatedFormat('d F Y') }}</div> --}}
          <div class="tanggal">Yogyakarta, {{ \Carbon\Carbon::parse($esertif->tanggal_terbit)->translatedFormat('d F Y') }}</div>
          <div class="lembaga">{{ $lembaga }}</div>


          <div class="bottom-side">
            <div class="lalpk-side"><img src="{{ asset('image/certif/lalpk-akre.png') }}" class="lalpk-img"></div>
            <div class="sign-side">
              {{-- <div class="qr-side"><img src="{{ imgPath('storage/' . $esertif->qr_code_path, $isPdfView) }}" class="qr-img"></div> --}}
              <div class="qr-side">
                @if(!empty($esertif->qr_code_path))
                    <img src="{{ imgPath('storage/' . $esertif->qr_code_path, $isPdfView) }}" class="qr-img">
                @else
                    <div class="qr-draft">DRAFT</div>
                @endif
            </div>
              <div class="sign">Fawwaz Chaidir, S.Psi.</div>
              <div class="sign-sit">Direktur Utama</div></div>
            
            {{-- <div class="qr-side"><img src="{{ imgPath('storage/' . $esertif->qr_code_path, $isPdfView) }}" class="qr-img"></div> --}}
          </div>
         
        </div>

            <div class="bottom-border-dpn">
              <div class="line"></div>

              <img src="{{ asset('image/certif/ornamen.png') }}" class="ornament">

              <div class="line"></div>

            </div>
        {{-- <img src="{{ asset('image/certif/bottom-line.png') }}" class="bot-line"></div> --}}

      </div>
  </div>


  {{-- HALAMAN BELAKANG ================================================================================================================== --}}
  <div class="page">

    <div class="border-box"></div>

    <div class="title-blk">DAFTAR UNIT KOMPETENSI</div>

    <div class="atas-blk">
      <div class="col-atas-blk">Acuan : {{ $acuan_skkni }}  <br>
      Durasi : {{ format_duration($schedule->start_time, $schedule->end_time) }} ( {{ $total_jpl }} JPL)
      </div>
      <div class="col-kanan-blk"></div>
    </div>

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

    <br>
    


    <div class="bawah-blk">
      <div class="col-kiri-blk">
          <div class="photo-box">
            Pas Foto<br>3x4
          </div>
        
      </div>
      <div class="col-tengah-blk">
          <div class="nama-sertif-blk">{{ $esertif->peserta->nama }}</div>
        <div class="">Tanda Tangan Pemilik</div>
      </div>
        <div class="col-kanan-blk">
            {{-- <div class="tanggal-blk">Yogyakarta,  {{ \Carbon\Carbon::parse($esertif->tanggal_terbit)->translatedFormat('d F Y') }}</div>
            <img src="{{ asset('image/certif/ttd.png') }}" class="sign-ttd">
                <div class="sign">Fawwaz Chaidir, S.Psi.</div>
                <div class="sign-sit-blk">Direktur Utama</div> --}}
        </div>
      </div>

    <div class="bottom-border">
      <div class="line"></div>

      <img src="{{ asset('image/certif/ornamen.png') }}" class="ornament">

      <div class="line"></div>

    </div>
    
</div>

  </div>
  

</body>
</html>
