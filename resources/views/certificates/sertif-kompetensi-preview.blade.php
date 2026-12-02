<!doctype html>
<html>

<head>
    <meta charset="utf-8">
    <title>{{ $esertif->peserta->nama }} - Sertifikat // DRAFT </title>
    @php
        $isPdfView = isset($is_pdf) && $is_pdf;

        function imgPath($path, $isPdfView)
        {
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

    <style type="text/css">
        /* coba start */
        @page {
            size: A4 portrait;
            margin: 0;
        }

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


        .page1 {
            width: 210mm;
            height: 297mm;
            background: url('{{ asset("image/certif/bg-sertifikat.png") }}') no-repeat center/cover;
            /* background: white; */
            /* box-shadow: 0 0 30px rgba(0,0,0,0.4); */
            position: relative;
            overflow: hidden;
            /* utak-atik */
            display: flex;
            flex-direction: column;
            align-items: center;

        }

        .qr-draft {
            font-size: 16px;
            font-weight: bold;
            color: #8e0606;
            letter-spacing: 2px;
            text-transform: uppercase;
            transform: rotate(-30deg);
        }

        .page2 {
            width: 210mm;
            height: 297mm;
            background: url('{{ asset("image/certif/bg-sertifikat-back.png") }}') no-repeat center/cover;
            /* background: white; */
            /* box-shadow: 0 0 30px rgba(0,0,0,0.4); */
            position: relative;
            overflow: hidden;
            /* utak-atik */
            display: flex;
            flex-direction: column;
            align-items: center;

        }

        .page-break {
            page-break-after: always;
        }


        /* coba end */
    </style>
</head>

<body>
    @if($esertif->status === 'draft')
        <div class="watermark-draft">DRAFT</div>
    @endif
    {{-- HALAMAN DEPAN --}}
    <div class="page1">

        <table style="text-align: center; width: 90%;" align="center">
            <tr>
                <td style="width:100%"> <img src="{{ asset('image/lpkk.png') }}" class="logo"
                        style="width:120px; margin-top:30px; margin-bottom:10px;"></td>
            </tr>
            <tr>
                <td style="font-size:26px; font-weight:bold; text-transform:uppercase; margin-top:30px; width:100%;">
                    SERTIFIKAT KOMPETENSI</td>

            </tr>
            <tr>
                <td
                    style="color:#484848; font-size:20px; font-style:italic; font-weight:bold; text-transform:uppercase; padding-bottom:10px; margin-top:1px; width:100%;">
                    CERTIFICATE OF COMPETENCY</td>
            </tr>

            <tr>
                <td style="font-size:14px; height:22px; width:100%; font-weight:bold; padding-bottom:10px;">
                    @if($esertif->status === 'draft')
                        <span style="color:#999; font-style:italic;">
                            NOMOR SERTIFIKAT BELUM TERBIT
                        </span>
                    @else
                        {{ $esertif->no_sertifikat }}
                    @endif
                </td>
            </tr>
            <tr>
                <td style="font-size: 14px; width:100%;">Dengan ini menyatakan bahwa,</td>
            </tr>
            <tr>
                <td style="color:#484848; font-size:14px; font-style:italic; width:100%;">this is to certify that,</td>
            </tr>
            <tr>
                <td style="font-size:26px; font-weight:bold; height:80px; width:100%;">
                    {{ $esertif->peserta->nama }}
                </td>
            </tr>
            <tr>
                <td style="font-size: 14px; width:100%;">Telah mengikuti Pelatihan Berbasis Kompetensi<br>pada Kejuruan,
                </td>
            </tr>
            <tr>
                <td style="color:#484848; font-style:italic; padding-bottom:10px; font-size: 14px; width:100%;">has
                    attended Competency-Based Training in the field of,</td>
            </tr>
            <tr>
                <td style="font-size:22px; font-weight:bold; height:60px; padding-bottom:10px; width:100%;">
                    {!! nl2br(e($esertif->schema->judul)) !!}
                </td>
            </tr>
            <tr>
                <td style="font-size: 14px; width:100%;">Dengan Hasil,</td>
            </tr>
            <tr>
                <td style="color:#484848; font-style:italic; padding-bottom:10px; font-size: 14px; width:100%;">With
                    Results,</td>
            </tr>
            <tr>
                <td style="font-size:20px; padding-bottom:10px; font-weight:bold; width:100%;">
                    {{ $hasil }}<br>
                    <span style="color:#484848; font-style:italic; font-size: 14px;">({{ $hasil_en }})</span>
                </td>
            </tr>

            @if(!empty($gelar_non_akademik))
                <tr>
                    <td style="font-size: 14px; width:100%;">
                        Sehingga kepadanya diberikan Gelar Non - Akademik
                    </td>
                </tr>
                <tr>
                    <td style="color:#484848; font-style:italic; padding-bottom:10px; font-size: 14px; width:100%;">
                        So he was given a Non-Academic Degree
                    </td>
                </tr>
                <tr>
                    <td style="font-size:16px; padding-bottom:10px; font-weight:bold; width:100%;">
                        {{ $gelar_non_akademik }}
                    </td>
                </tr>
                <tr>
                    <td style="font-size: 14px; width:100%;">
                        beserta hak dan kewajiban yang melekat pada Sertifikat Kompetensi tersebut
                    </td>
                </tr>
                <tr>
                    <td style="color:#484848; font-style:italic; padding-bottom:10px; font-size: 14px; width:100%;">
                        along with the rights and obligations attached to the Competency Certificate
                    </td>
                </tr>
            @endif


        </table>

        <table align="center" style="margin-top: 30px; width: 90%;">

            <tr>
                <td align="center" style="width:25%;">
                    <img src="{{ asset('image/certif/lalpk-akre.png') }}" class="lalpk-img"
                        style="width: 120px; height:120px; margin-left: 20px;">
                </td>

                <td align="center" style="font-size:16px; font-weight:bold; width:40%; vertical-align:bottom;">
                    Yogyakarta, {{ \Carbon\Carbon::parse($esertif->tanggal_terbit)->translatedFormat('d F Y') }}
                    <br>
                    {{ $lembaga }}
                </td>
                <td style="width:25%;">
                </td>
            </tr>

            <tr>
                <td align="center" style="width:25%;">
                    {{-- <img src="{{ asset('image/certif/lalpk-akre.png') }}" class="lalpk-img"
                        style="width: 120px; height:120px; margin-left: 20px;"> --}}
                    <img src="{{ asset('image/certif/qr-3logika.png') }}" class="lalpk-img"
                        style="width: 120px; height:120px; margin-left: 20px;">
                </td>

                <td align="center" style="width:40%;">

                    @if(!empty($esertif->qr_code_path))
                        <img src="{{ imgPath('storage/' . $esertif->qr_code_path, $isPdfView) }}" class="qr-img"
                            style="width:90px; height:90px;">
                    @else
                        <div class="qr-draft">DRAFT</div>
                    @endif
                </td>
                <td style="width:25%;">
                </td>
            </tr>
            <tr>
                <td>
                    {{-- <img src="{{ asset('image/certif/qr-3logika.png') }}" class="lalpk-img"
                        style="width: 120px; height:120px; margin-left: 20px;"> --}}
                </td>
                <td align="center" style="font-size:16px; font-weight:bold; text-decoration: underline;">
                    Fawwaz Chaidir, S.Psi.</td>
                <td></td>
            </tr>
            <tr>
                <td></td>
                <td align="center" style="font-size:16px;"><a>Direktur Utama / </a><a
                        style="color:#484848; font-style:italic;">President Director</a></td>
                <td></td>
            </tr>
        </table>

    </div>

    <div class="page-break"></div>
    <div class="page2">
        {{-- HALAMAN BELAKANG --}}

        <table align="center" style="margin-top: 15mm; width: 90%;">
            <tr>
                <td style="text-align:center; font-size:20px; font-weight:bold; width:100%;">
                    Daftar Unit Kompetensi</td>
            </tr>
            <tr>
                <td
                    style="color:#484848; font-style:italic; text-align:center; font-size:16px; font-weight:bold; width:100%;">
                    List of Unit(s) of Competency</td>
            </tr>
        </table>
        <br>

        <table style="font-size:12px; width: 85%" align="center">
            <tr>
                <td align="left" style="width: 60%"><a>Acuan / </a><a
                        style="color:#484848; font-style:italic;">Reference</a> : {{ $acuan_skkni }}</td>
                <td style="width: 40%"></td>
            </tr>
        </table>

        <table style="font-size:12px; width: 85%" align="center">
            @if($esertif->schema?->use_jpl)
                <tr>
                    <td align="left" style="width: 60%"><a>Durasi / </a><a
                            style="color:#484848; font-style:italic;">Duration</a> :
                        {{ format_duration($schedule->start_time, $schedule->end_time) }}
                        ({{ $total_jpl }} JPL)
                    </td>
                    <td align="right" style="width: 40%"></td>
                </tr>
            @endif
        </table>
        <br>

        <table style="text-align: center; width: 85%; border: solid 1px #0e0e0e; border-collapse: collapse"
            align="center">
            <thead>
                <tr>
                    <th style="font-size:12px; width: 5%; height: 30px; border: solid 1px #0e0e0e; background: #ededed">
                        <strong>No</strong>
                    </th>
                    <th style="font-size:12px; width: 25%; border: solid 1px #0e0e0e; background: #ededed"><strong>Kode
                            Unit</strong><br><a style="color:#484848; font-style:italic;">Unit Code</a></th>
                    <th style="font-size:12px; width: 60%; border: solid 1px #0e0e0e; background: #ededed"><strong>Judul
                            Unit Kompetensi</strong><br><a style="color:#484848; font-style:italic;">Title of Competency
                            Unit</a></th>
                    @if($esertif->schema?->use_jpl)
                        <th style="font-size:12px; width: 10%; border: solid 1px #0e0e0e; background: #ededed">
                            <strong>JPL</strong>
                        </th>
                    @endif
                </tr>
            </thead>
            <tbody>

                @foreach ($unit_kompetensis as $i => $unit)
                    <tr>
                        <td align="center" style="font-size:10px; width: 5%; border: solid 1px #0e0e0e">{{ $i + 1 }}</td>
                        <td width="20mm" style="font-size:10px; width: 25%; border: solid 1px #0e0e0e">{{ $unit->kode }}
                        </td>
                        <td align="left"
                            style="font-size:10px; width: 60%; border: solid 1px #0e0e0e; padding-left: 5px;padding-right: 5px">
                            {{ $unit->judul }}<br><a style="color:#484848; font-style:italic;">{{ $unit->judul_en }}</a>
                        </td>
                        @if($esertif->schema?->use_jpl)
                            <td align="center" style="font-size:10px; width: 10%; border: solid 1px #0e0e0e">{{ $unit->jpl }}
                            </td>
                        @endif
                    </tr>
                @endforeach
            </tbody>
            @if($esertif->schema?->use_jpl)
                <tfoot>
                    <tr>
                        <th colspan="3" align="center"
                            style="font-size:12px; height: 20px; border: solid 1px #0e0e0e; background: #ededed">
                            <strong>TOTAL</strong>
                        </th>
                        <th align="center" style="font-size:12px; border: solid 1px #0e0e0e; background: #ededed">
                            <strong>{{ $total_jpl }}</strong>
                        </th>
                    </tr>
                </tfoot>
            @endif

        </table>
        <br>
        <table style="font-size:14px; width: 85%; margin-top:10mm;" align="center">
            <tr>
                <td align="left" style="width: 20%"></td>
                <td align="left" style="width: 40%;"></td>
                <td align="left" style="width: 40%;">Yogyakarta,
                    {{ \Carbon\Carbon::parse($esertif->tanggal_terbit)->translatedFormat('d F Y') }}
                </td>
            </tr>
            <tr>
                <td align="left" style="width: 20%">
                    <div
                        style="text-align: center; vertical-align: middle; width:28mm; height:38mm;  border:1px solid #000; font-size:11px;">
                        Pas Foto<br>3x4
                    </div>
                </td>
                <td align="left"
                    style="width:40%; font-weight:bold; text-decoration:underline; vertical-align: bottom;">
                    {{ $esertif->peserta->nama }} <br>
                </td>
                <td align="left"
                    style="width:40%; font-weight:bold; text-decoration:underline; vertical-align: bottom;">
                    {{ $pejabat_nama ?? 'Nur Hasanah R, S.Ag., M.M.' }}<br>
                </td>
            </tr>
            <tr>
                <td align="left" style="width: 20%"></td>
                <td align="left" style="width: 40%;">Tanda Tangan Pemilik<br><a
                        style="color:#484848; font-style:italic; text-decoration:none;">Signature of Holder</a></td>
                <td align="left" style="width: 40%;">{{ $pejabat_instansi ?? 'Kepala MAN 2 Bantul' }}<br></td>
            </tr>
        </table>

    </div>
</body>

</html>