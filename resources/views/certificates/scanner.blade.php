<!DOCTYPE html>
<html lang="id">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Scanner QR Sertifikat - Trilogika Edutama</title>
    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.0/dist/css/bootstrap.min.css" rel="stylesheet">
    <link rel="stylesheet" href="https://cdn.jsdelivr.net/npm/bootstrap-icons@1.10.0/font/bootstrap-icons.css">
    <style>
        body {
            background: linear-gradient(135deg, #667eea 0%, #764ba2 100%);
            min-height: 100vh;
            padding: 30px 0;
        }
        .scanner-card {
            background: white;
            border-radius: 15px;
            box-shadow: 0 10px 40px rgba(0,0,0,0.1);
        }
        #reader {
            border: 2px solid #667eea;
            border-radius: 10px;
            overflow: hidden;
        }
        .result-box {
            display: none;
            animation: slideIn 0.3s ease-in-out;
        }
        @keyframes slideIn {
            from {
                opacity: 0;
                transform: translateY(-10px);
            }
            to {
                opacity: 1;
                transform: translateY(0);
            }
        }
    </style>
</head>
<body>
    <div class="container">
        <div class="row justify-content-center">
            <div class="col-md-8">
                <div class="scanner-card p-5">
                    <div class="text-center mb-4">
                        <h2 class="fw-bold">Scanner QR Sertifikat</h2>
                        <p class="text-muted">Arahkan kamera ke QR code pada sertifikat</p>
                    </div>

                    <div id="reader" class="mb-4"></div>

                    <div id="result-box" class="result-box">
                        <div class="alert" id="result-alert" role="alert"></div>
                        <div id="result-content"></div>
                    </div>

                    <div class="text-center">
                        <button id="start-button" class="btn btn-success btn-lg me-2">
                            <i class="bi bi-play-fill"></i> Mulai Scan
                        </button>
                        <button id="stop-button" class="btn btn-danger btn-lg" style="display: none;">
                            <i class="bi bi-stop-fill"></i> Berhenti
                        </button>
                        <a href="{{ route('sertifikat.search') }}" class="btn btn-outline-primary btn-lg">
                            <i class="bi bi-search"></i> Cari Manual
                        </a>
                    </div>
                </div>

                <div class="text-center mt-4">
                    <p class="text-white">
                        <small>&copy; {{ date('Y') }} Trilogika Edutama. All rights reserved.</small>
                    </p>
                </div>
            </div>
        </div>
    </div>

    <script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.0/dist/js/bootstrap.bundle.min.js"></script>
    <script src="https://unpkg.com/html5-qrcode@2.3.8/html5-qrcode.min.js"></script>
    <script>
        let html5QrCode = null;
        const startButton = document.getElementById('start-button');
        const stopButton = document.getElementById('stop-button');
        const resultBox = document.getElementById('result-box');
        const resultAlert = document.getElementById('result-alert');
        const resultContent = document.getElementById('result-content');

        function onScanSuccess(decodedText, decodedResult) {
            // Extract UUID from URL or use as is
            let uuid = decodedText;

            // If it's a full URL, extract the UUID
            if (decodedText.includes('/sertifikat/validasi/')) {
                const parts = decodedText.split('/');
                uuid = parts[parts.length - 1];
            }

            // Validate via API
            fetch(`/api/sertifikat/validate/${uuid}`)
                .then(response => response.json())
                .then(data => {
                    resultBox.style.display = 'block';

                    if (data.valid) {
                        resultAlert.className = 'alert alert-success';
                        resultAlert.innerHTML = '<i class="bi bi-check-circle"></i> ' + data.message;

                        resultContent.innerHTML = `
                            <table class="table table-borderless">
                                <tr>
                                    <td width="150"><strong>No. Sertifikat</strong></td>
                                    <td>: ${data.data.no_sertifikat}</td>
                                </tr>
                                <tr>
                                    <td><strong>Nama Peserta</strong></td>
                                    <td>: ${data.data.nama_peserta}</td>
                                </tr>
                                <tr>
                                    <td><strong>Program</strong></td>
                                    <td>: ${data.data.program}</td>
                                </tr>
                                <tr>
                                    <td><strong>Tanggal Terbit</strong></td>
                                    <td>: ${data.data.tanggal_terbit}</td>
                                </tr>
                            </table>
                            <div class="text-center mt-3">
                                <a href="/sertifikat/validasi/${uuid}"
                                   class="btn btn-primary"
                                   target="_blank">
                                    <i class="bi bi-eye"></i> Lihat Detail Lengkap
                                </a>
                            </div>
                        `;
                    } else {
                        resultAlert.className = 'alert alert-danger';
                        resultAlert.innerHTML = '<i class="bi bi-x-circle"></i> ' + data.message;
                        resultContent.innerHTML = '';
                    }

                    // Stop scanning after successful read
                    stopScanning();
                })
                .catch(error => {
                    console.error('Error validating certificate:', error);
                    resultBox.style.display = 'block';
                    resultAlert.className = 'alert alert-danger';
                    resultAlert.innerHTML = '<i class="bi bi-exclamation-triangle"></i> Gagal memvalidasi sertifikat.';
                    resultContent.innerHTML = '';
                });
        }

        function onScanError(errorMessage) {
            // Ignore scan errors (they happen continuously while scanning)
            console.log(errorMessage);
        }

        function startScanning() {
            html5QrCode = new Html5Qrcode("reader");

            html5QrCode.start(
                { facingMode: "environment" }, // Use back camera
                {
                    fps: 10,
                    qrbox: { width: 250, height: 250 }
                },
                onScanSuccess,
                onScanError
            ).then(() => {
                startButton.style.display = 'none';
                stopButton.style.display = 'inline-block';
                resultBox.style.display = 'none';
            }).catch(err => {
                alert('Gagal mengakses kamera: ' + err);
            });
        }

        function stopScanning() {
            if (html5QrCode) {
                html5QrCode.stop().then(() => {
                    startButton.style.display = 'inline-block';
                    stopButton.style.display = 'none';
                }).catch(err => {
                    console.error('Error stopping scanner:', err);
                });
            }
        }

        startButton.addEventListener('click', startScanning);
        stopButton.addEventListener('click', stopScanning);
    </script>
</body>
</html>
