<?php

namespace App\Services;

use App\Exceptions\SuratGagalDipublishException;
use App\Models\Surat;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Str;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\DB;
use SimpleSoftwareIO\QrCode\Facades\QrCode;
use Carbon\Carbon;
use Spipu\Html2Pdf\Html2Pdf;

class SuratService
{
    /**
     * Roman numerals for months
     */
    protected $romanMonths = [
        1 => 'I',
        2 => 'II',
        3 => 'III',
        4 => 'IV',
        5 => 'V',
        6 => 'VI',
        7 => 'VII',
        8 => 'VIII',
        9 => 'IX',
        10 => 'X',
        11 => 'XI',
        12 => 'XII'
    ];

    /**
     * Generate nomor surat
     * Format dengan sequence: XXX/TE-EKS/SEQUENCE/BULAN/TAHUN
     * Format tanpa sequence: XXX/TE-EKS/BULAN/TAHUN
     * 
     * @param string $tipe 'external' atau 'internal'
     * @param string|null $customSequence Sequence manual (nullable)
     * @param string|null $customNumber Nomor manual (nullable)
     * @param string|null $date Tanggal surat (Y-m-d) (nullable)
     * @return string
     */
    public function generateNomorSurat($tipe = 'external', $customSequence = null, $customNumber = null, $date = null)
    {
        $dt = $date ? Carbon::parse($date) : Carbon::now();
        $year = $dt->year;
        $month = $dt->month;
        $romanMonth = $this->romanMonths[$month];

        $kode = $tipe === 'external' ? 'TE-EKS' : 'TE-INT';

        // Jika custom number ada, gunakan itu
        if (!empty($customNumber)) {
            $newNumber = str_pad($customNumber, 3, '0', STR_PAD_LEFT);
        } else {
            // Nomor urut terakhir untuk tipe ini pada tahun surat (dengan lock)
            $newNumber = str_pad($this->nomorUrutTerakhir($tipe, $year, true) + 1, 3, '0', STR_PAD_LEFT);
        }

        // Jika tidak ada custom sequence, gunakan format tanpa sequence
        if (empty($customSequence)) {
            return "{$newNumber}/{$kode}/{$romanMonth}/{$year}";
        }

        // Format dengan custom sequence
        return "{$newNumber}/{$kode}/{$customSequence}/{$romanMonth}/{$year}";
    }

    /**
     * Preview nomor surat (Read-only, no lock)
     */
    public function previewNomorSurat($tipe = 'external', $customSequence = null, $customNumber = null, $date = null)
    {
        $dt = $date ? Carbon::parse($date) : Carbon::now();
        $year = $dt->year;
        $month = $dt->month;
        $romanMonth = $this->romanMonths[$month];

        $kode = $tipe === 'external' ? 'TE-EKS' : 'TE-INT';

        // Jika custom number ada, gunakan itu
        if (!empty($customNumber)) {
            $newNumber = str_pad($customNumber, 3, '0', STR_PAD_LEFT);
        } else {
            // Nomor urut terakhir untuk tipe ini pada tahun surat (read only)
            $newNumber = str_pad($this->nomorUrutTerakhir($tipe, $year) + 1, 3, '0', STR_PAD_LEFT);
        }

        // Jika tidak ada custom sequence, gunakan format tanpa sequence
        if (empty($customSequence)) {
            return "{$newNumber}/{$kode}/{$romanMonth}/{$year}";
        }

        // Format dengan custom sequence
        return "{$newNumber}/{$kode}/{$customSequence}/{$romanMonth}/{$year}";
    }

    /**
     * Nomor urut terbesar yang sudah terpakai untuk tipe dan tahun surat tertentu (0 bila belum ada).
     *
     * Tahun mengikuti tanggal_surat, sama dengan tahun yang tercetak pada nomor, BUKAN created_at:
     * draf yang dibuat Desember tetapi bertanggal Januari tetap dihitung sebagai surat tahun baru.
     * Nomor yang berakhiran /{tahun} ikut dihitung sebagai pengaman bila tanggal_surat dan nomor
     * tidak sejalan. Nomor terbesar dicari di PHP (bukan SUBSTRING_INDEX di SQL) supaya hasilnya
     * sama di MySQL dan SQLite.
     */
    protected function nomorUrutTerakhir(string $tipe, int $year, bool $kunci = false): int
    {
        $query = Surat::where('tipe', $tipe)
            ->whereNotNull('nomor_surat')
            ->where(function ($q) use ($year) {
                $q->whereYear('tanggal_surat', $year)
                    ->orWhere('nomor_surat', 'like', '%/' . $year);
            });

        if ($kunci) {
            $query->lockForUpdate();
        }

        return (int) $query->pluck('nomor_surat')
            ->map(fn ($nomor) => preg_match('/^(\d+)\//', $nomor, $matches) ? (int) $matches[1] : 0)
            ->max();
    }

    /**
     * Generate UUID untuk verifikasi
     */
    public function generateUUID()
    {
        return (string) Str::uuid();
    }

    /**
     * Generate QR Code dan simpan sebagai file
     */
    public function generateQRCode($uuid)
    {
        $url = url("/surat/verify/{$uuid}");
        $filename = 'surat_' . $uuid . '.png';
        $path = 'qrcodes/' . $filename;

        Storage::disk('public')->makeDirectory('qrcodes');

        $qrBuilder = QrCode::format('png')
            ->size(200)
            ->margin(1)
            ->errorCorrection('M');

        if (method_exists(QrCode::class, 'writer')) {
            try {
                $qrBuilder = $qrBuilder->writer('gd');
            } catch (\Throwable $e) {
                \Log::info('QrCode writer(gd) not available: ' . $e->getMessage());
            }
        }

        $png = $qrBuilder->generate($url);
        Storage::disk('public')->put($path, $png);

        return $path;
    }

    /**
     * Buat surat baru (Draft)
     */
    public function createSurat(array $data)
    {
        $data['status'] = 'draft';
        $data['created_by'] = auth()->id();

        return Surat::create($data);
    }

    /**
     * Publish surat: Generate Number, UUID, QR Code
     */
    public function publishSurat($id)
    {
        return DB::transaction(function () use ($id) {
            $surat = Surat::lockForUpdate()->findOrFail($id);

            if ($surat->isPublished()) {
                throw new SuratGagalDipublishException('Surat sudah dipublish sebelumnya.');
            }

            // Generate nomor surat dengan sequence dari surat (jika ada) dan custom number (jika ada)
            $nomorSurat = $this->generateNomorSurat($surat->tipe, $surat->sequence, $surat->custom_number, $surat->tanggal_surat);

            // Nomor sudah dipakai surat lain (mis. nomor manual yang bentrok): beri tahu penyebabnya,
            // jangan biarkan unique-violation menjadi pesan umum "Gagal mempublish surat".
            if (Surat::where('nomor_surat', $nomorSurat)->where('id', '!=', $surat->id)->exists()) {
                throw $this->nomorBentrok($nomorSurat, $surat);
            }

            // Generate UUID
            $uuid = $this->generateUUID();

            // Generate QR Code
            $qrCodePath = $this->generateQRCode($uuid);

            // Update surat
            try {
                $surat->update([
                    'nomor_surat' => $nomorSurat,
                    'uuid' => $uuid,
                    'qr_code_path' => $qrCodePath,
                    'status' => 'published',
                ]);
            } catch (UniqueConstraintViolationException $e) {
                // Dua surat dipublish bersamaan dan keduanya mengambil nomor yang sama.
                Storage::disk('public')->delete($qrCodePath);

                throw $this->nomorBentrok($nomorSurat, $surat, $e);
            }

            return $surat->fresh();
        });
    }

    /**
     * Pesan untuk admin saat nomor surat bentrok. Nomor manual bentrok karena pilihan admin sendiri,
     * nomor otomatis hanya bentrok bila dua surat dipublish bersamaan.
     */
    protected function nomorBentrok(string $nomorSurat, Surat $surat, ?\Throwable $sebelumnya = null): SuratGagalDipublishException
    {
        $pesan = ! empty($surat->custom_number)
            ? "Nomor surat {$nomorSurat} sudah dipakai surat lain. Ubah nomor manual atau sequence pada draf ini, lalu publish ulang."
            : "Nomor surat {$nomorSurat} bentrok dengan surat lain (kemungkinan dua surat dipublish bersamaan). Silakan publish ulang.";

        return new SuratGagalDipublishException($pesan, 0, $sebelumnya);
    }

    /**
     * Validasi surat berdasarkan UUID
     */
    public function validateSurat($uuid)
    {
        return Surat::where('uuid', $uuid)
            ->where('status', 'published')
            ->first();
    }

    /**
     * Strip inline font-family styles from HTML content
     * Prevents TCPDF errors when content contains unsupported fonts (e.g. Cambria from Word paste)
     */
    protected function stripFontStyles($html)
    {
        if (empty($html)) {
            return $html;
        }

        // Remove font-family declarations from inline styles
        $html = preg_replace('/font-family\s*:[^;"\']+;?/i', '', $html);

        // Remove font-size declarations from inline styles (let PDF template control sizing)
        $html = preg_replace('/font-size\s*:[^;"\']+;?/i', '', $html);

        // Clean up empty style attributes (style="" or style=" " or style='')
        $html = preg_replace('/\s*style\s*=\s*(["\'])\s*\1/i', '', $html);

        return $html;
    }

    /**
     * Get surat data untuk tampilan
     */
    public function getSuratData($id)
    {
        $surat = Surat::with('creator')->findOrFail($id);

        // Strip font styles from isi_surat to prevent TCPDF font errors
        $surat->isi_surat = $this->stripFontStyles($surat->isi_surat);

        // Limit isi_surat to max 20 lines for PDF (Dihapus karena merusak struktur HTML list dan memotong isi surat)
        // $surat->isi_surat = $this->limitToLines($surat->isi_surat, 22);

        $qrCodeBase64 = null;
        if ($surat->qr_code_path) {
            $qrCodeBase64 = $this->qrToBase64($surat->qr_code_path);
        }

        $logoPath = public_path('assets/img/logo-large.png');
        $logoBase64 = $this->imageToBase64($logoPath);

        return [
            'surat' => $surat,
            'qrCodeBase64' => $qrCodeBase64,
            'logoBase64' => $logoBase64,
        ];
    }

    /**
     * Limit HTML content to maximum number of lines
     * @param string $html HTML content
     * @param int $maxLines Maximum lines allowed
     * @return string Truncated HTML
     */
    protected function limitToLines($html, $maxLines = 22)
    {
        if (empty($html)) {
            return $html;
        }

        // Parse HTML to count lines
        $dom = new \DOMDocument();
        @$dom->loadHTML('<?xml encoding="UTF-8">' . $html, LIBXML_HTML_NOIMPLIED | LIBXML_HTML_NODEFDTD);

        $lineCount = 0;
        $charsPerLine = 80; // Approximate characters per line in PDF
        $truncated = false;

        // Get all block elements (p, li, div)
        $elements = [];
        foreach (['p', 'li', 'div'] as $tag) {
            foreach ($dom->getElementsByTagName($tag) as $el) {
                $elements[] = $el;
            }
        }

        // If no block elements, treat as plain text
        if (empty($elements)) {
            $text = strip_tags($html);
            $lines = explode("\n", wordwrap($text, $charsPerLine, "\n", true));

            if (count($lines) > $maxLines) {
                $lines = array_slice($lines, 0, $maxLines);
                $lines[$maxLines - 1] = rtrim($lines[$maxLines - 1]) . '...';
                return '<p>' . implode('<br>', $lines) . '</p>';
            }
            return $html;
        }

        // Calculate lines from block elements
        $result = [];
        foreach ($elements as $element) {
            $text = $element->textContent;
            $elementLines = max(1, ceil(mb_strlen($text) / $charsPerLine));

            if ($lineCount + $elementLines > $maxLines) {
                // This element would exceed limit
                $remainingLines = $maxLines - $lineCount;
                if ($remainingLines > 0) {
                    // Truncate this element
                    $maxChars = $remainingLines * $charsPerLine;
                    $truncatedText = mb_substr($text, 0, $maxChars);
                    $truncatedText = rtrim($truncatedText) . '...';
                    $element->textContent = $truncatedText;
                    $result[] = $dom->saveHTML($element);
                }
                $truncated = true;
                break;
            }

            $lineCount += $elementLines;
            $result[] = $dom->saveHTML($element);
        }

        if ($truncated || !empty($result)) {
            return implode('', $result);
        }

        return $html;
    }

    /**
     * Convert storage file to base64
     */
    protected function qrToBase64($storagePath)
    {
        if (!Storage::disk('public')->exists($storagePath)) {
            return null;
        }

        $content = Storage::disk('public')->get($storagePath);
        $mime = 'image/png';

        return 'data:' . $mime . ';base64,' . base64_encode($content);
    }

    /**
     * Convert image to base64
     */
    protected function imageToBase64($path)
    {
        if (!file_exists($path)) {
            return null;
        }

        $content = file_get_contents($path);
        $extension = pathinfo($path, PATHINFO_EXTENSION);
        $mime = 'image/' . ($extension === 'jpg' ? 'jpeg' : $extension);

        return 'data:' . $mime . ';base64,' . base64_encode($content);
    }

    /**
     * Generate PDF surat
     */
    public function generatePDF($id)
    {
        $data = $this->getSuratData($id);
        $surat = $data['surat'];

        // Layout lama:
        // $html = view('surat.pdf', $data)->render();

        // Layout baru (sesuai gambar):
        $html = view('surat.pdf_v2', $data)->render();

        $pdf = new Html2Pdf('P', 'A4', 'en', true, 'UTF-8', [15, 10, 15, 10]);
        $pdf->pdf->SetDisplayMode('fullpage');
        $pdf->writeHTML($html);

        $filename = 'Surat_' . ($surat->nomor_surat ? str_replace('/', '-', $surat->nomor_surat) : $surat->id) . '.pdf';

        return response($pdf->output('', 'S'), 200, [
            'Content-Type' => 'application/pdf',
            'Content-Disposition' => 'inline; filename="' . $filename . '"',
        ]);
    }

    /**
     * Preview surat di browser (HTML)
     */
    public function previewSurat($id)
    {
        $data = $this->getSuratData($id);
        // Layout baru (pdf_v2.blade.php) - opsi default sekarang
        return view('surat.pdf_v2', $data);
        // return view('surat.pdf', $data); // Layout lama
    }

    /**
     * Get PDF content as string (for Imagick processing)
     */
    public function getPDFContent($id)
    {
        $data = $this->getSuratData($id);

        // Layout lama:
        // $html = view('surat.pdf', $data)->render();

        // Layout baru (sesuai gambar):
        $html = view('surat.pdf_v2', $data)->render();

        $pdf = new Html2Pdf('P', 'A4', 'en', true, 'UTF-8', [15, 10, 15, 10]);
        $pdf->pdf->SetDisplayMode('fullpage');
        $pdf->writeHTML($html);

        return $pdf->output('', 'S');
    }
}
