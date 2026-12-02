<!DOCTYPE html>
<html lang="id">

<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Verifikasi Surat - Trilogika Edutama</title>
    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.0/dist/css/bootstrap.min.css" rel="stylesheet">
    <link rel="stylesheet" href="https://cdn.jsdelivr.net/npm/bootstrap-icons@1.11.0/font/bootstrap-icons.css">
    <link rel="preconnect" href="https://fonts.googleapis.com">
    <link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
    <link href="https://fonts.googleapis.com/css2?family=Tinos:ital,wght@0,400;0,700;1,400;1,700&display=swap"
        rel="stylesheet">
    <style>
        body {
            background: linear-gradient(135deg, #1a1a2e 0%, #16213e 50%, #0f3460 100%);
            min-height: 100vh;
            display: flex;
            align-items: center;
            justify-content: center;
            padding: 20px;
            font-family: 'Segoe UI', Tahoma, Geneva, Verdana, sans-serif;
        }

        .main-container {
            width: 100%;
            max-width: 800px;
            display: flex;
            flex-direction: column;
            gap: 20px;
        }

        .verify-card {
            background: rgba(255, 255, 255, 0.95);
            border-radius: 20px;
            box-shadow: 0 20px 60px rgba(0, 0, 0, 0.3);
            width: 100%;
            overflow: hidden;
        }

        .verify-header {
            padding: 30px;
            text-align: center;
        }

        .verify-header.valid {
            background: linear-gradient(135deg, #28a745 0%, #20c997 100%);
        }

        .verify-header.invalid {
            background: linear-gradient(135deg, #dc3545 0%, #e74c3c 100%);
        }

        .verify-icon {
            font-size: 64px;
            color: white;
            margin-bottom: 15px;
        }

        .verify-title {
            color: white;
            font-size: 24px;
            font-weight: bold;
            margin: 0;
        }

        .verify-subtitle {
            color: rgba(255, 255, 255, 0.9);
            font-size: 14px;
            margin-top: 5px;
        }

        .verify-body {
            padding: 30px;
        }

        .info-item {
            display: flex;
            border-bottom: 1px solid #eee;
            padding: 12px 0;
        }

        .info-item:last-child {
            border-bottom: none;
        }

        .info-label {
            font-weight: 600;
            color: #666;
            width: 140px;
            flex-shrink: 0;
        }

        .info-value {
            color: #333;
        }

        /* Letter Styling */
        .letter-container {
            background: white;
            padding: 40px;
            box-shadow: 0 10px 30px rgba(0, 0, 0, 0.2);
            font-family: 'Tinos', 'Times New Roman', Times, serif;
            font-size: 12pt;
            line-height: 1.5;
            color: #000;
            position: relative;
        }

        .header {
            text-align: center;
            border-bottom: 3px solid #c00;
            padding-bottom: 10px;
            margin-bottom: 20px;
        }

        .header-table {
            width: 100%;
            border-collapse: collapse;
        }

        .logo-cell {
            width: 80px;
            vertical-align: middle;
            text-align: center;
        }

        .logo {
            width: 80px;
            height: auto;
        }

        .header-text {
            text-align: center;
            vertical-align: middle;
            padding: 0 10px;
        }

        .header-title {
            font-size: 12pt;
            color: #c00;
            font-weight: bold;
            margin: 0;
            text-transform: uppercase;
        }

        .header-name {
            font-size: 18pt;
            color: #c00;
            font-weight: bold;
            font-style: italic;
            margin: 2px 0;
        }

        .header-address {
            font-size: 9pt;
            color: #333;
            margin: 2px 0;
        }

        .header-contact {
            font-size: 8pt;
            color: #333;
        }

        .header-contact a {
            color: #333;
            text-decoration: none;
        }

        .info-section {
            margin-bottom: 15px;
        }

        .info-table {
            width: 100%;
        }

        .info-cell-label {
            width: 80px;
            vertical-align: top;
        }

        .info-cell-sep {
            width: 10px;
            vertical-align: top;
        }

        .tujuan-section {
            margin-bottom: 15px;
        }

        .content-section {
            text-align: justify;
            margin-bottom: 20px;
            min-height: 200px;
        }

        .content-section p {
            text-indent: 40px;
            margin: 8px 0;
        }

        .closing-section {
            margin-top: 30px;
            page-break-inside: avoid;
        }

        .signature-table {
            width: 100%;
        }

        .signature-right {
            text-align: center;
            vertical-align: top;
            float: right;
            width: 200px;
        }

        .qr-code {
            width: 100px;
            height: 100px;
            margin: 10px auto;
        }

        .signature-name {
            font-weight: bold;
            text-decoration: underline;
        }

        .red {
            color: #c00;
        }

        .bold {
            font-weight: bold;
        }

        .back-link {
            text-align: center;
            margin-top: 20px;
        }

        .back-link a {
            color: white;
            text-decoration: none;
        }

        .back-link a:hover {
            text-decoration: underline;
        }

        .letter-watermark {
            position: absolute;
            top: 50%;
            left: 50%;
            transform: translate(-50%, -50%) rotate(-45deg);
            font-size: 6rem;
            color: rgba(0, 0, 0, 0.03);
            font-weight: bold;
            pointer-events: none;
            z-index: 0;
            white-space: nowrap;
        }

        /* Mobile Adjustments */
        @media (max-width: 576px) {
            body {
                padding: 10px;
            }

            .letter-container {
                padding: 20px;
                font-size: 11pt;
            }

            .header-name {
                font-size: 14pt;
            }

            .header-title {
                font-size: 10pt;
            }

            .logo {
                width: 60px;
            }

            .logo-cell {
                width: 60px;
            }
        }

        /* Print Styling */
        @media print {
            body {
                background: none;
                padding: 0;
                display: block;
            }

            .verify-card,
            .back-link,
            .letter-watermark {
                display: none;
            }

            .main-container {
                max-width: 100%;
            }

            .letter-container {
                box-shadow: none;
                padding: 0;
                width: 100%;
            }
        }
    </style>
</head>

<body>
    <div class="main-container">
        <!-- Verification Card -->
        <div class="verify-card">
            <div class="verify-header {{ $valid ? 'valid' : 'invalid' }}">
                @if($valid)
                    <i class="bi bi-check-circle-fill verify-icon"></i>
                    <h1 class="verify-title">SURAT TERVERIFIKASI</h1>
                    <p class="verify-subtitle">Surat ini VALID dan dikeluarkan resmi oleh Trilogika Edutama</p>
                @else
                    <i class="bi bi-x-circle-fill verify-icon"></i>
                    <h1 class="verify-title">SURAT TIDAK VALID</h1>
                    <p class="verify-subtitle">{{ $message }}</p>
                @endif
            </div>

            @if($valid == false && isset($surat))
                {{-- Invalid but showing data if needed, or mostly just error message --}}
            @endif
        </div>

        @if($valid && $surat)
            <!-- Document Display (PDF.js Canvas) -->
            <div class="letter-container text-center p-0 overflow-hidden position-relative" style="border-radius: 20px;">
                {{-- Loading State --}}
                <div id="loading-placeholder" class="d-flex justify-content-center align-items-center"
                    style="height: 600px; background: #f8f9fa;">
                    <div class="text-center">
                        <div class="spinner-border text-primary" role="status">
                            <span class="visually-hidden">Loading...</span>
                        </div>
                        <p class="mt-2 text-muted">Memuat Dokumen Aman...</p>
                    </div>
                </div>

                {{-- PDF.js Canvas Render --}}
                <canvas id="pdf-render" class="mx-auto"
                    style="max-width: 100%; height: auto; box-shadow: 0 4px 15px rgba(0,0,0,0.1); display: none;"></canvas>

                {{-- Watermark Overlay --}}
                <div class="letter-watermark">TERVERIFIKASI</div>
            </div>

            {{-- PDF.js Library --}}
            <script src="https://cdnjs.cloudflare.com/ajax/libs/pdf.js/3.11.174/pdf.min.js"></script>
            <script>
                document.addEventListener('DOMContentLoaded', function () {
                    // Set worker
                    pdfjsLib.GlobalWorkerOptions.workerSrc = 'https://cdnjs.cloudflare.com/ajax/libs/pdf.js/3.11.174/pdf.worker.min.js';

                    const pdfUrl = "{{ route('surat.verify.render', $surat->uuid) }}";
                    const canvas = document.getElementById('pdf-render');
                    const ctx = canvas.getContext('2d');
                    const loadingPlaceholder = document.getElementById('loading-placeholder');

                    // Load PDF
                    pdfjsLib.getDocument(pdfUrl).promise.then(function (pdf) {
                        // Get first page
                        return pdf.getPage(1);
                    }).then(function (page) {
                        // Calculate scale to fit container width
                        const containerWidth = canvas.parentElement.clientWidth - 40; // padding
                        const viewport = page.getViewport({ scale: 1 });
                        const scale = Math.min(containerWidth / viewport.width, 2); // Max 2x scale
                        const scaledViewport = page.getViewport({ scale: scale });

                        // Support HiDPI-displays
                        const outputScale = window.devicePixelRatio || 1;

                        canvas.width = Math.floor(scaledViewport.width * outputScale);
                        canvas.height = Math.floor(scaledViewport.height * outputScale);
                        canvas.style.width = Math.floor(scaledViewport.width) + "px";
                        canvas.style.height = "auto"; // Maintain aspect ratio if scaled by CSS

                        const transform = outputScale !== 1
                            ? [outputScale, 0, 0, outputScale, 0, 0]
                            : null;

                        // Render PDF page
                        const renderContext = {
                            canvasContext: ctx,
                            transform: transform,
                            viewport: scaledViewport
                        };
                        return page.render(renderContext).promise;
                    }).then(function () {
                        // Hide loading, show canvas
                        if (loadingPlaceholder) {
                            loadingPlaceholder.remove(); // Remove completely instead of just hiding
                        }
                        canvas.style.display = 'block';
                    }).catch(function (err) {
                        console.error('Error loading PDF:', err);
                        if (loadingPlaceholder) {
                            loadingPlaceholder.innerHTML = '<div class="text-danger p-4"><i class="bi bi-exclamation-triangle"></i> Gagal memuat dokumen: ' + err.message + '</div>';
                        }
                    });
                });
            </script>

            {{-- Security Protection Scripts --}}
            <script>
                document.addEventListener('contextmenu', event => event.preventDefault());
                document.addEventListener('keydown', function (e) {
                    // Block F12, Ctrl+Shift+I, Ctrl+Shift+J, Ctrl+U, Ctrl+S, Ctrl+P
                    if (
                        e.key === 'F12' ||
                        (e.ctrlKey && e.shiftKey && (e.key === 'I' || e.key === 'J')) ||
                        (e.ctrlKey && (e.key === 'u' || e.key === 'U')) ||
                        (e.ctrlKey && (e.key === 's' || e.key === 'S')) ||
                        (e.ctrlKey && (e.key === 'p' || e.key === 'P'))
                    ) {
                        e.preventDefault();
                        return false;
                    }
                });
            </script>
        @endif

        <div class="back-link">
            <a href="{{ url('/') }}">
                <i class="bi bi-arrow-left"></i> Kembali ke Website
            </a>
        </div>
    </div>
</body>

</html>