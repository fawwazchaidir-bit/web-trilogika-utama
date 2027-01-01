<!DOCTYPE html>
<html>

<head>
    <meta charset="UTF-8">
    <title>Surat - {{ $surat->nomor_surat ?? 'Draft' }}</title>
    <style>
        @page {
            margin: 15mm 15mm 25mm 15mm;
        }

        body {
            /* font-family: 'Times New Roman', Times, serif; */
            font-family: times, serif;
            font-size: 12pt;
            line-height: 1.5;
            color: #000;
        }

        table {
            font-family: times, serif;
        }

        .header {
            text-align: center;
            /* border-bottom: 3px solid #333; */
            padding-bottom: 10px;
            margin-bottom: 20px;
        }

        .header-table {
            width: 100%;
        }

        .logo-cell {
            width: 10px;
            vertical-align: middle;
        }

        .logo {
            width: 130px;
            height: auto;
        }

        .header-text {
            text-align: left;
            vertical-align: middle;
            font-family: Arial, Helvetica, sans-serif;
            /* font-family: times, serif; */
            padding-left: 20px;
            padding-top: 5px;
        }

        .header-title {
            font-size: 11pt;
            color: #333;
            font-weight: bold;
            margin: 0;

        }

        .header-name {
            font-size: 16pt;
            color: #000;
            font-weight: bold;
            /* text-decoration: underline; */
            margin: 8px 0 8px;

        }

        .header-address {
            font-size: 9pt;
            color: #333;
            margin: 2px 0;
            font-style: italic;
        }

        .header-contact {
            font-size: 9pt;
            color: #333;

        }

        .info-section {
            margin-bottom: 15px;


        }

        .info-table {
            width: 100%;

        }

        .info-left {
            width: 60%;
            vertical-align: top;
            line-height: 1.5;
        }

        .info-right {
            width: 40%;
            text-align: right;
            vertical-align: top;
        }

        .info-label {
            width: 80px;
        }

        .tujuan-section {
            margin-bottom: 15px;
            line-height: 1.5;
            font-family: times, serif;
        }

        .content-section {
            text-align: justify;
            margin-bottom: 20px;
            line-height: 1.5;
            font-family: times, serif;

        }

        .content-section p {
            text-indent: 40px;
            text-spacing-trim: 5px;
            margin: 8px 0;
            /* line-height: 1.5; */
        }

        .surat-body p {
            text-indent: 40px;
            margin: 8px 0;
        }

        .surat-body p:first-child {
            margin-top: 0;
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
            margin: 8px 0 8px 30px;
        }

        .salam-penutup {
            margin-top: 15px;
        }

        .closing-section {
            margin-top: 10px;
        }

        .signature-table {
            width: 100%;

        }

        .signature-left {
            width: 70%;
            vertical-align: top;
            margin-top: 10px;


        }

        .signature-right {
            width: 30%;
            text-align: left;
            vertical-align: top;
        }

        .qr-code {
            width: 80px;
            height: 80px;
            /* margin: 10px; */
        }

        .signature-name {
            font-weight: bold;
            text-decoration: underline;
        }

        .footer {
            width: 100%;
            text-align: center;
            font-size: 9pt;
            color: #333;
            /* border-top: 1px solid #333; */
            padding-top: 5px;
            font-style: italic;
        }

        .bold {
            font-weight: bold;
        }

        .red {
            color: #c00;
        }

        .underline {
            text-decoration: underline;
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

                    <!-- @if($logoBase64)
                        <img src="{{ public_path('image/lpkk.png') }}" class="logo" alt="Logo">
                    @endif -->
                </td>
                <td class="header-text">
                    <p class="header-title">Lembaga Pelatihan Kerja Berbasis Kompetensi</p>
                    <p class="header-name">TRILOGIKA EDUTAMA</p>
                    <p class="header-address">
                        Grha Trilogika, Jl. Ontoseno no. 47, Jambon 01/21, Trihanggo,<br>
                        Gamping, Sleman, DI Yogyakarta 55291<br>
                        Email: <a href="mailto:info@trilogikaedutama.id">info@trilogikaedutama.id</a> | +62
                        857-0124-6319 (Hotline) | <a
                            href="https://www.trilogikaedutama.id">www.trilogikaedutama.id</a><br>
                        <em>Vocational Identity Number: 2211340401</em>

                    </p>
                    <!-- <p class="header-contact">
                        Email: <a href="mailto:info@trilogikaedutama.id">info@trilogikaedutama.id</a> | +62
                        857-0124-6319 (Hotline) | <a
                            href="https://www.trilogikaedutama.id">www.trilogikaedutama.id</a><br>
                        <em>Vocational Identity Number: 2211340401</em>
                    </p> -->
                </td>
                <td class="logo-cell"></td>
            </tr>
        </table>

    </div>

    <!-- Info Surat -->
    <div class="info-section">
        <table class="info-table">
            <tr>
                <td class="info-left">
                    <table><strong>
                            <tr>
                                <td class="info-label">Nomor</td>
                                <td>: {{ $surat->nomor_surat ?? '-' }}</td>
                            </tr>
                            @if($surat->lampiran)
                                <tr>
                                    <td class="info-label">Lampiran</td>
                                    <td>: {{ $surat->lampiran }}</td>
                                </tr>
                            @endif
                            <tr>
                                <td class="info-label">Perihal</td>
                                <td>: <span class="bold">{{ $surat->perihal }}</span></td>
                            </tr>
                        </strong></table>
                </td>
                <td class="info-right">Yogyakarta,
                    {{ $surat->tanggal_surat ? $surat->tanggal_surat->translatedFormat('d F Y') : '-' }}
                </td>
            </tr>
        </table>
    </div>

    <!-- Tujuan -->
    <div class="tujuan-section">
        <table>
            <tr>
                <td>
                    <p><strong>Kepada Yth.<br>
                            {{ $surat->tujuan_nama }}<br>
                            @if($surat->tujuan_perusahaan)
                                {{ $surat->tujuan_perusahaan }}<br>
                            @endif
                        </strong>Di<br>
                        <span style="margin-left: 25px;">{{ $surat->tujuan_tempat ?? 'Tempat' }}</span>
                    </p>
                </td>
            </tr>
        </table>
    </div>

    <!-- Content -->
    <div class="content-section" style="height: 20vh;">
        <p><em><strong>{{ $surat->salam_pembuka ?? 'Salam Sejahtera,' }}</strong></em></p>

        <div class="surat-body">
            {!! $surat->isi_surat !!}
        </div>
        <div class="salam-penutup">
            <p><em><strong>Salam hormat.</strong></em></p>
        </div>

    </div>

    <!-- Signature Section -->
    <div class="closing-section">
        <table class="signature-table">
            <tr>
                <td class="signature-left"><strong>
                        <!-- <p><em class="">Salam hormat.</em></p> -->
                    </strong></td>
                <td class="signature-right">
                    <p><strong>{{ $surat->penandatangan_jabatan }}</strong></p>

                    @if($qrCodeBase64)
                        <img src="{{ $qrCodeBase64 }}" class="qr-code" alt="QR Code Verifikasi">
                    @else
                        <div style="height: 50px;"></div>
                    @endif
                    <br>
                    <p class="signature-name">{{ $surat->penandatangan_nama }}</p>
                </td>
            </tr>
        </table>
    </div>

    <!-- Footer - Using Html2Pdf page_footer tag -->
    <page_footer>
        <div class="footer">
            Trilogika Edutama Training Institute Yogyakarta
        </div>
    </page_footer>
</body>

</html>