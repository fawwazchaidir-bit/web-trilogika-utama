<!DOCTYPE html>
<html>

<head>
    <meta charset="UTF-8">
    <title>Surat - {{ $surat->nomor_surat ?? 'Draft' }}</title>
    <style>
        @page {
            margin: 15mm 15mm 15mm 15mm;
        }

        body {
            font-family: times, serif;
            font-size: 11pt;
            line-height: 1.5;
            color: #000;
        }

        table {
            font-family: times, serif;
            border-collapse: collapse;

        }

        .header {
            margin-bottom: 20px;
        }

        .header-table {
            width: 100%;
        }

        .logo-cell {
            width: 150px;
            vertical-align: top;
            text-align: center;
        }

        .logo {
            width: 130px;
            height: auto;
        }

        .header-text {
            text-align: left;
            vertical-align: top;
            padding-left: 15px;
        }

        .header-title {
            font-size: 12pt;
            color: #000;
            font-weight: bold;
            margin: 0 0 5px 0;
            font-family: times, serif;
        }

        .header-name {
            font-size: 14pt;
            color: #000;
            font-weight: bold;
            text-decoration: underline;
            margin: 0 0 5px 0;
            font-family: times, serif;
        }

        .header-address {
            font-size: 10pt;
            color: #000;
            margin: 0;
            font-style: italic;
            line-height: 1.3;
        }

        .header-address a {
            color: #0563C1;
            text-decoration: underline;
        }

        .info-section {
            margin-bottom: 25px;
            margin-top: 20px;
        }

        .info-table {
            width: 100%;
        }

        .info-left {
            width: 60%;
            vertical-align: top;
            line-height: 1.3;
        }

        .info-right {
            width: 40%;
            text-align: right;
            vertical-align: top;
            line-height: 1.3;
        }

        .info-label {
            width: 80px;
            font-weight: bold;
        }

        .info-value {
            font-weight: bold;
        }

        .tujuan-section {
            font-family: times, serif;
            margin-bottom: 15px;
            line-height: 1.3;
        }

        .content-section {
            font-family: times, serif;
            text-align: justify;
            margin-bottom: 20px;
            line-height: 1.5;
            /* border: 1px solid red; */
        }

        .salam-pembuka {
            font-style: italic;
            font-weight: bold;
            margin-bottom: 5px;
        }

        .surat-body p {
            font-family: times, serif;
            text-indent: 40px;
            margin: 0 0 8px 0;
            text-align: justify;

        }

        .surat-body p:first-child {
            margin-top: 0;
            padding-top: -10px;

        }


        .surat-body strong,
        .surat-body b {
            font-weight: bold;
        }

        .surat-body em,
        .surat-body i {
            font-style: italic;

        }

        .surat-body u {
            text-decoration: underline;
        }

        .surat-body ul,
        .surat-body ol {
            /* margin: 0 0 8px 20px; */
            padding-left: 20px;
            /* border: 1px solid greenyellow; */
            font-family: times, serif;
        }

        .surat-body ul {
            list-style-type: disc;
            margin-bottom: -10px;
        }

        .surat-body ol {
            list-style-type: decimal;
            margin-bottom: -10px;

            /* border: 1px solid red; */
        }

        .surat-body li {
            margin-bottom: 5px;
            text-align: justify;
            padding-bottom: 8px;
            /* border: 1px solid blue; */
        }

        .surat-body li p {
            text-indent: 0;
            margin: 0;
        }

        .salam-penutup {
            margin-top: 10px;
            font-style: italic;
            font-weight: bold;
        }

        .closing-section {
            margin-top: 10px;
        }

        .signature-table {
            width: 100%;
        }

        .signature-left {
            width: 60%;
            vertical-align: top;
        }

        .signature-right {
            width: 40%;
            text-align: center;
            /* Center aligning signature text as per image */
            vertical-align: top;
        }

        .qr-code {
            width: 90px;
            height: auto;
            margin: 5px 0;
        }

        .signature-company {
            font-weight: bold;
            margin: 0;
            text-align: center;
        }

        .signature-title {
            font-weight: bold;
            margin: 0;
            text-align: center;
        }

        .signature-name {
            font-weight: bold;
            text-decoration: underline;
            margin: 0;
            text-align: center;
        }

        .footer {
            width: 100%;
            text-align: center;
            font-size: 8pt;
            color: #444;
            padding-top: 5px;
            font-style: italic;
        }
    </style>
</head>

<body>
    <!-- Header / Kop Surat -->
    <div class="header">
        <table class="header-table">
            <tr>
                <td class="logo-cell">
                    <img src="{{ public_path('image/lpkk.png') }}" class="logo" alt="Logo">
                </td>
                <td class="header-text">
                    <p class="header-title">Lembaga Pelatihan Kerja Berbasis Kompetensi</p>
                    <p class="header-name">TRILOGIKA EDUTAMA</p>
                    <div class="header-address">
                        Grha Trilogika, Jl. Ontoseno no. 47, Jambon 01/21, Trihanggo,<br>
                        Gamping, Sleman, DI Yogyakarta 55291<br>
                        Email: <a href="mailto:info@trilogikaedutama.id">info@trilogikaedutama.id</a> | +62
                        857-0124-6319 (Hotline) | <a
                            href="https://www.trilogikaedutama.id">www.trilogikaedutama.id</a><br>
                        Vocational Identity Number: 2211340401
                    </div>
                </td>
            </tr>
        </table>
    </div>

    <!-- Info Surat -->
    <div class="info-section">
        <table class="info-table">
            <tr>
                <td class="info-left">
                    <table>
                        <tr>
                            <td class="info-label">Nomor</td>
                            <td class="info-value">: {{ $surat->nomor_surat ?? '-' }}</td>
                        </tr>
                        @if($surat->lampiran)
                            <tr>
                                <td class="info-label">Lampiran</td>
                                <td class="info-value">: {{ $surat->lampiran }}</td>
                            </tr>
                        @endif
                        <tr>
                            <td class="info-label">Perihal</td>
                            <td class="info-value">: {{ $surat->perihal }}</td>
                        </tr>
                    </table>
                </td>
                <td class="info-right">
                    {{ $surat->kota ?? 'Sleman' }},
                    {{ $surat->tanggal_surat ? $surat->tanggal_surat->translatedFormat('d F Y') : '-' }}
                </td>
            </tr>
        </table>
    </div>

    <!-- Tujuan -->
    <div class="tujuan-section">
        <p style="margin: 0;"><strong>Kepada Yth.</strong></p>
        <p style="margin: 0;"><strong>{{ $surat->tujuan_nama ?? 'Bapak/Ibu Pimpinan' }}</strong></p>
        @if($surat->tujuan_perusahaan)
            <p style="margin: 0;"><strong>{{ $surat->tujuan_perusahaan }}</strong></p>
        @endif
        <p style="margin: 0;">Di</p>
        <p style="margin: 0 0 0 30px;">{{ $surat->tujuan_tempat ?? 'Tempat' }}</p>
    </div>

    <!-- Content -->
    <div class="content-section">
        <p class="salam-pembuka">{{ $surat->salam_pembuka ?? 'Salam Sejahtera,' }}</p>

        <div class="surat-body">
            {!! $surat->isi_surat !!}
        </div>

        <p class="salam-penutup">Salam.</p>
    </div>

    <!-- Signature Section -->
    <div class="closing-section">
        <table class="signature-table">
            <tr>
                <td class="signature-left"></td>
                <td class="signature-right">
                    <p class="signature-company">TRILOGIKA EDUTAMA</p>
                    <p class="signature-title">{{ $surat->penandatangan_jabatan ?? 'Direktur Utama' }}</p>

                    @if($qrCodeBase64)
                        <img src="{{ $qrCodeBase64 }}" class="qr-code" alt="Signature/QR Code">
                    @else
                        <div style="height: 80px;"></div>
                    @endif

                    <p class="signature-name">{{ $surat->penandatangan_nama ?? 'Fawwaz Chaidir, S.Psi.' }}</p>
                </td>
            </tr>
        </table>
    </div>

    <!-- Footer -->
    <page_footer>
        <div class="footer">
            Trilogika Edutama Training Institute Yogyakarta
        </div>
    </page_footer>
</body>

</html>