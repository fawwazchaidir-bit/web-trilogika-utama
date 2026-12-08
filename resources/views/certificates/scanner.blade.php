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

        // Isi QR berasal dari pihak luar (QR palsu bisa memuat HTML/script), begitu pula respons API
        // yang memuat nama peserta. Semuanya hanya boleh masuk sebagai teks (textContent), tidak pernah sebagai markup.
        const FORMAT_UUID = /^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/i;
        const PENANDA_URL = '/sertifikat/validasi/';

        // UUID dari isi QR: URL validasi (parameter query dan fragmen dibuang) atau UUID polos.
        // Selain UUID berformat valid, hasilnya null dan tidak ada permintaan yang dikirim.
        function ekstrakUuid(teks) {
            let kandidat = String(teks).trim();
            const posisi = kandidat.indexOf(PENANDA_URL);

            if (posisi !== -1) {
                kandidat = kandidat.substring(posisi + PENANDA_URL.length).split(/[?#]/)[0].replace(/\/+$/, '');
            }

            return FORMAT_UUID.test(kandidat) ? kandidat.toLowerCase() : null;
        }

        function buatElemen(tag, kelas, teks) {
            const elemen = document.createElement(tag);
            if (kelas) {
                elemen.className = kelas;
            }
            if (teks !== undefined && teks !== null) {
                elemen.textContent = teks;
            }
            return elemen;
        }

        function tampilkanAlert(kelas, ikon, pesan) {
            resultBox.style.display = 'block';
            resultAlert.className = kelas;
            resultAlert.replaceChildren(buatElemen('i', 'bi ' + ikon), document.createTextNode(' ' + (pesan ?? '')));
            resultContent.replaceChildren();
        }

        function tampilkanDetail(data, uuid) {
            const tabel = buatElemen('table', 'table table-borderless');
            const baris = [
                ['No. Sertifikat', data.no_sertifikat],
                ['Nama Peserta', data.nama_peserta],
                ['Program', data.program],
                ['Tanggal Terbit', data.tanggal_terbit],
            ];

            baris.forEach(function (item) {
                const tr = buatElemen('tr');
                const label = buatElemen('td');
                label.style.width = '150px';
                label.appendChild(buatElemen('strong', null, item[0]));
                tr.appendChild(label);
                tr.appendChild(buatElemen('td', null, ': ' + (item[1] ?? '-')));
                tabel.appendChild(tr);
            });

            const tautan = buatElemen('a', 'btn btn-primary');
            tautan.href = PENANDA_URL + encodeURIComponent(uuid);
            tautan.target = '_blank';
            tautan.rel = 'noopener';
            tautan.appendChild(buatElemen('i', 'bi bi-eye'));
            tautan.appendChild(document.createTextNode(' Lihat Detail Lengkap'));

            const pembungkus = buatElemen('div', 'text-center mt-3');
            pembungkus.appendChild(tautan);

            resultContent.replaceChildren(tabel, pembungkus);
        }

        function onScanSuccess(decodedText, decodedResult) {
            const uuid = ekstrakUuid(decodedText);

            if (uuid === null) {
                tampilkanAlert('alert alert-danger', 'bi-x-circle', 'QR code ini bukan QR sertifikat Trilogika Edutama.');
                stopScanning();
                return;
            }

            // Validate via API
            fetch('/api/sertifikat/validate/' + encodeURIComponent(uuid))
                .then(response => response.json())
                .then(data => {
                    if (data.valid) {
                        tampilkanAlert('alert alert-success', 'bi-check-circle', data.message);
                        tampilkanDetail(data.data, uuid);
                    } else {
                        tampilkanAlert('alert alert-danger', 'bi-x-circle', data.message);
                    }

                    // Stop scanning after successful read
                    stopScanning();
                })
                .catch(error => {
                    console.error('Error validating certificate:', error);
                    tampilkanAlert('alert alert-danger', 'bi-exclamation-triangle', 'Gagal memvalidasi sertifikat.');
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
