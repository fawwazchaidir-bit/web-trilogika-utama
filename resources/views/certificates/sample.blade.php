<!DOCTYPE html>
<html lang="id">
<head>
    <meta charset="UTF-8">
    <meta name="robots" content="noindex, nofollow">
    <title>Sertifikat Pelatihan</title>
    <style>
        @page { size: A4; margin: 0; }
        body {
            font-family: Arial, sans-serif;
            margin: 0;
            padding: 0;
            color: #000;
            background: #f5f5f5;
        }
        .page-wrapper {
            width: 210mm;
            height: 297mm;
            position: relative;
            background: #fff;
            margin: 0 auto;
            box-sizing: border-box;
            overflow: hidden; /* prevent spill to second page */
            padding: 0;
        }

        .border-frame {
            width: 100%;
            height: 100%;
            box-sizing: border-box;
            padding: 12mm 18mm 8mm 18mm; /* tightened to fit single page */
            position: relative;
            display: flex;
            flex-direction: column;
        }

        .top-content {
            text-align: center;
            margin-bottom: 20px;
        }

        .logo-container {
            margin-bottom: 15px;
        }

        .main-header {
            font-size: 26px;
            font-weight: bold;
            text-transform: uppercase;
            letter-spacing: 1px;
            color: #000;
            margin: 12px 0 26px 0;
        }

        .divider-x {
            font-size: 12px;
            color: #000;
            margin: 32px 0;
        }

        .intro-text {
            font-size: 14px;
            color: #000;
            margin-bottom: 14px;
        }

        .recipient-name {
            font-size: 20px;
            font-weight: bold;
            color: #000;
            margin: 28px 0 24px;
        }

        .middle-content {
            text-align: center;
            margin: 10px 0 12px;
        }

        .training-text {
            font-size: 14px;
            line-height: 1.45;
            margin-bottom: 14px;
        }

        .training-title {
            font-size: 20px;
            font-weight: bold;
            font-style: italic;
            margin: 16px 0 14px;
            line-height: 1.35;
        }

        .result-text {
            font-size: 14px;
            margin: 10px 0 6px;
        }

        .kompeten {
            font-size: 20px;
            font-weight: bold;
            margin: 8px 0 18px;
        }

        .credential-text {
            font-size: 14px;
            line-height: 1.5;
            margin: 6px auto 8px;
            max-width: 85%;
        }

        .footer {
            text-align: center;
            position: relative;
            margin-top: 80px;
            padding-top: 12px;
        }

        .accreditation-box {
            position: absolute;
            bottom: 25px;
            left: 50px;
            width: 150px;
            text-align: center;
        }

        .accreditation-badge {
            width: 80px;
            margin: 0 auto 5px;
        }


        .qr-code {
            width: 80px;
            height: 80px;
            border: 1px solid #000;
            margin: 5px auto;
            background: #f0f0f0;
        }

        .location-date {
            font-size: 14px;
            margin-bottom: 6px;
        }

        .institute-name {
            font-size: 16px;
            font-weight: bold;
            margin-bottom: 38px;
        }

        .signature-line {
            width: 260px;
            border-top: 2px solid #000;
            margin: 0 auto 8px;
        }

        .director-name {
            font-size: 15px;
            font-weight: bold;
            text-decoration: underline;
            margin-bottom: 4px;
        }

        .director-title {
            font-size: 14px;
        }
        .signature-image-wrapper { width:300px; margin:0 auto 10px; height:90px; display:flex; align-items:center; justify-content:center; }
        .signature-image-wrapper img { max-height:90px; max-width:100%; object-fit:contain; }

        .decorative-line-long {
            margin-top: 12px;
            display: flex;
            align-items: center;
            justify-content: center;
            gap: 12px;
        }
        .decorative-line-long .line { flex:1; height:2px; background:#000; }
        .decorative-line-long .diamond { width:16px; height:16px; border:2px solid #000; transform:rotate(45deg); }

        @media print {
            body { background: #fff; }
            .page-wrapper { box-shadow: none; }
        }
    </style>
</head>
<body>

    <div class="page-wrapper">
        <div class="border-frame">

            <div class="top-content">
                <div class="logo-container">
                    <img src="{{ asset('newfront/assets/img/logo.png') }}" alt="Logo Trilogika" style="max-height:80px;">
                </div>

                <h1 class="main-header">SERTIFIKAT PELATIHAN</h1>
                <div class="divider-x">[Nomor Sertifikat]</div>
                <div class="intro-text">Dengan ini menyatakan bahwa,</div>
                <div class="recipient-name">[Nama Peserta]</div>
            </div>

            <div class="middle-content">
                <div class="training-text">
                    Telah mengikuti Pelatihan Berbasis Kompetensi<br>
                    pada Kejuruan,
                </div>

                <div class="training-title">
                    <em>Training of Trainers</em> Metodologi Pelatihan<br>
                    KKNI Level 4 - "Instruktur"
                </div>

                <div class="result-text">Dengan Hasil,</div>

                <div class="kompeten">KOMPETEN</div>

                <div class="credential-text">
                    Sehingga kepadanya diberikan Gelar Non - Akademik<br>
                    <strong>Certified Professional Trainer (CPT)</strong><br>
                    beserta hak dan kewajiban yang melekat pada Sertifikat Kompetensi tersebut
                </div>
            </div>

            <div class="footer">
                <div class="accreditation-box">
                    <img src="{{ asset('image/certif/lalpk.png') }}" alt="LALPK" class="accreditation-badge" style="width: 100px; height: auto; display: block; margin: 0 auto;">
                    <img src="{{ asset('image/certif/qr.png') }}" alt="QR Code" style="width: 100px; height: auto; display: block; margin: 0 auto;">
                </div>

                <div class="location-date">Yogyakarta, 7 Oktober 2025</div>
                <div class="institute-name">Trilogika Edutama Training Institute</div>

                @php $signatureFile = file_exists(public_path('image/signature-fawwaz.png')) ? 'signature-fawwaz.png' : null; @endphp
                <div class="signature-image-wrapper">
                    @if($signatureFile)
                        <img src="{{ asset('image/'.$signatureFile) }}" alt="Tanda Tangan Direktur">
                    @endif
                </div>
                <div class="signature-line"></div>

                <div class="director-name">Fawwaz Chaidir, S.Psi.</div>
                <div class="director-title">Direktur Utama</div>

                <div class="decorative-line-long">
                    <div class="line"></div>
                    <div class="diamond"></div>
                    <div class="line"></div>
                </div>

        </div>
    </div>

</body>
</html>
