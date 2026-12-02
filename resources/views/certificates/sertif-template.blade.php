<!doctype html>
<html>
<head>
  <meta charset="utf-8">
  <link href="https://fonts.googleapis.com/css2?family=Merriweather:wght@300;400;700;900&display=swap" rel="stylesheet">

  <title>Sertifikat</title>

  {{--
    LOGIKA PATH GAMBAR:
    Kita membuat fungsi helper kecil di sini untuk menentukan jalur gambar.
    Jika ini PDF, gunakan path file server absolut (public_path).
    Jika ini tampilan browser biasa, gunakan URL (asset).
  --}}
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
    /* --- SETUP HALAMAN A4 (FIXED) --- */
    @page { size: A4 portrait; margin: 0; }
    body {
        margin: 0; padding: 0;
        /* Hapus background gelap untuk PDF agar tidak muncul blok hitam jika ada celah */
        background: {{ $isPdfView ? '#ffffff' : '#1F1F1F' }};
        /* font-family: 'Times New Roman', serif;  */
        font-family: 'Merriweather', serif; /* Gunakan font standar yang aman untuk PDF */
        text-align: center;
        color: #000;
    }

    .page {
        width: 210mm; height: 296mm; /* Sedikit kurangi height untuk menghindari page break kosong */
        margin: 0 auto;
        background: white;
        position: relative;
        overflow: hidden;
        /* Gunakan border tipis untuk PDF daripada shadow */
        border: {{ $isPdfView ? 'none' : '1px solid #ddd' }};
    }

    /* Background image logika untuk CSS */
    @if(!$isPdfView)
        .page { background: url('{{ asset("image/certif/sertif-bg.png") }}') no-repeat center/cover; }
    @else
        /* Untuk PDF, background image harus ditangani berbeda atau dibuat sederhana */
        /* Opsi paling aman untuk PDF: Kosongkan background atau gunakan <img> dengan z-index -1 */
        .page { background: #ffffff; }
    @endif

    /* Jika Anda WAJIB menggunakan background image di PDF, uncomment baris di bawah ini
       DAN pastikan file 'image/certif/sertif-bg.png' ada di folder public.
       DOMPDF butuh path absolut di CSS juga. */
       /* .page { background-image: url("file:///{{ public_path('image/certif/sertif-bg.png') }}"); background-size: cover; } */


    /* --- TYPOGRAPHY & UMUM --- */
    h1, h2, h3 { font-weight: 700; margin: 5px 0; }
    p { font-weight: 300; line-height: 1.3; margin: 5px 0; }

    /* Padding disesuaikan agar muat di satu halaman PDF */
    .content { padding: 30px 40px 10px 40px; position: relative; z-index: 2; }
    .logo { width: 100px; margin-bottom: 5px; }

    .title-main { font-size: 24px; font-weight: 700; text-transform: uppercase; margin-top: 5px; }
    .sertif-no { font-size: 12px; margin-bottom: 15px; }
    .participant-name { font-size: 22px; font-weight: 900; margin: 15px 0; text-transform: uppercase; }
    .program-name { font-size: 20px; font-weight: 700; margin: 10px 0; }
    .result-score { font-size: 20px; font-weight: 900; margin: 10px 0; }
    .gelar { font-size: 16px; font-weight: 900; }
    .date-loc { margin-top: 25px; font-size: 14px; }
    .institution { font-size: 16px; font-weight: 900; margin-bottom: 10px; }

    /* --- LAYOUT TANDA TANGAN (TABLE - AMAN UNTUK PDF) --- */
    table { border-collapse: collapse; }
    .signature-table { width: 100%; margin-top: 10px; vertical-align: bottom; }
    .signature-table td { text-align: center; vertical-align: bottom; padding: 0 5px;}
    .img-sign { width: 160px; }
    .img-qr { width: 80px; }
    .img-lalpk { width: 80px; }

    .sign-name { font-weight: 900; text-decoration: underline; font-size: 14px; margin-top: 2px; }
    .sign-title { font-weight: 900; font-size: 12px; }

    /* --- ORNAMEN BAWAH (DIGANTI KE TABEL UNTUK PDF) --- */
    /* Flexbox sering gagal di PDF, kita ganti pakai tabel */
    .footer-table {
        width: 90%;
        margin: 0 auto;
        position: absolute;
        bottom: 10mm; /* Posisi absolut dari bawah */
        left: 5%;
    }
    .footer-line-td { border-bottom: 3px solid #444; height: 35px; }
    .footer-img-td { text-align: center; width: 100px; }
    .footer-img { height: 50px; margin: 0 10px; vertical-align: middle; }


    /* --- HALAMAN BELAKANG SPECIFIC --- */
    .back-box {
        margin: 15mm; border: 3px solid #444; height: 260mm; padding: 10px; box-sizing: border-box;
    }
    .table-kompetensi { width: 100%; margin: 15px auto; font-size: 11px; }
    .table-kompetensi th, .table-kompetensi td { border: 1px solid #000; padding: 4px; text-align: left; }
    .table-kompetensi th { background: #efefef; text-align: center; font-weight: 700; }
    .photo-placeholder { width: 30mm; height: 40mm; border: 1px solid #000; padding-top: 15mm; box-sizing: border-box; font-size: 11px; margin: auto;}
  
</style>


</head>

<body>

  {{-- HALAMAN DEPAN --}}
  <div class="page">
    <div class="content">
        {{-- GUKANAN HELPER imgPath() --}}
        <img src="{{ imgPath('image/lpkk.png', $isPdfView) }}" class="logo">
        <div class="title-main">SERTIFIKAT PELATIHAN</div>
        <div class="sertif-no">{{ $esertif->no_sertifikat }}</div>

        <p>Dengan ini menyatakan bahwa,</p>
        <div class="participant-name">{{ $esertif->peserta->nama }}</div>

        <p>Telah mengikuti Pelatihan Berbasis Kompetensi<br>pada Kejuruan,</p>
        <div class="program-name">{{ $esertif->program->title }}</div>

        <p>Dengan Hasil,</p>
        <div class="result-score">{{ $hasil }}</div>
        <div style="font-size: 14px; font-style: italic; color: #484848; margin-top: -8px;">({{ $hasil_en }})</div>

        @if(!empty($gelar_non_akademik))
        <p style="font-size: 14px;">
            Sehingga kepadanya diberikan Gelar Non - Akademik<br>
            <span class="gelar">{{ $gelar_non_akademik }}</span><br>
            beserta hak dan kewajiban yang melekat pada Sertifikat Kompetensi tersebut
        </p>
        @else
        <p style="font-size: 14px;">
            beserta hak dan kewajiban yang melekat pada Sertifikat Kompetensi tersebut
        </p>
        @endif

        <div class="date-loc">Yogyakarta, {{ \Carbon\Carbon::parse($esertif->tanggal_terbit)->translatedFormat('d F Y') }}</div>
        <div class="institution">{{ $lembaga }}</div>

        {{-- Layout Tanda Tangan Menggunakan Tabel --}}
        <table class="signature-table">
            <tr>
                <td width="30%"><img src="{{ imgPath('image/certif/lalpk-akre.png', $isPdfView) }}" class="img-lalpk"></td>
                <td width="40%">
                    <img src="{{ imgPath('image/certif/ttd.png', $isPdfView) }}" class="img-sign"><br>
                    <div class="sign-name">{{ $direktur_nama }}</div>
                    <div class="sign-title">Direktur Utama</div>
                </td>
                {{-- QR CODE: gunakan base64 saat PDF untuk menghindari fetch lambat/blocked --}}
                <td width="30%"><img src="{{ imgPath('storage/' . $esertif->qr_code_path, $isPdfView) }}" class="img-qr"></td>
            </tr>
        </table>
    </div>

    {{-- Ornamen Bawah (DIGANTI JADI TABEL AGAR AMAN DI PDF) --}}
    <table class="footer-table">
        <tr>
            <td class="footer-line-td"></td>
            <td class="footer-img-td">
                <img src="{{ imgPath('image/certif/ornamen.png', $isPdfView) }}" class="footer-img">
            </td>
            <td class="footer-line-td"></td>
        </tr>
    </table>
  </div>

  {{-- Page Break manual untuk PDF --}}
  <div style="page-break-after: always;"></div>

  {{-- HALAMAN BELAKANG --}}
  <div class="page">
    <div class="back-box">
        <div style="font-size: 18px; font-weight: 700; margin: 10px 0;">DAFTAR UNIT KOMPETENSI</div>

        <div style="width: 100%; text-align: left; font-size: 12px; margin-bottom: 10px;">
            Acuan : {{ $acuan_skkni }} <br>
            Durasi : {{ format_duration($schedule->start_time, $schedule->end_time) }} ({{ $total_jpl }} JPL)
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

        {{-- Signature Section Belakang (Unified) --}}
        <table class="signature-table" style="margin-top: 30px;">
            <tr>
                <td width="25%" style="vertical-align: middle;">
                    <div class="photo-placeholder">Pas Foto<br>3x4</div>
                </td>
                <td width="35%" style="vertical-align: middle; text-align: left; padding-left: 10px;">
                    <div style="font-weight: 700; text-decoration: underline; font-size: 14px;">{{ $esertif->peserta->nama }}</div>
                    <div style="font-size: 11px;">Tanda Tangan Pemilik</div>
                </td>
                <td width="40%">
                    <div style="font-size: 12px; margin-bottom: 5px;">Yogyakarta, {{ \Carbon\Carbon::parse($esertif->tanggal_terbit)->translatedFormat('d F Y') }}</div>
                    <img src="{{ imgPath('image/certif/ttd.png', $isPdfView) }}" class="img-sign" style="width: 130px;"><br>
                    <div class="sign-name">{{ $direktur_nama }}</div>
                    <div class="sign-title">Direktur Utama</div>
                </td>
            </tr>
        </table>
    </div>
     {{-- Ornamen Bawah Belakang --}}
     <table class="footer-table" style="bottom: 15mm;">
        <tr>
            <td class="footer-line-td"></td>
            <td class="footer-img-td">
                <img src="{{ imgPath('image/certif/ornamen.png', $isPdfView) }}" class="footer-img">
            </td>
            <td class="footer-line-td"></td>
        </tr>
    </table>
  </div>

</body>
</html>
