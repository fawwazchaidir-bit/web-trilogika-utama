<?php

namespace App\Services\Fms;

use App\Models\PembayaranPesanan;
use App\Models\PesanProgram;
use App\Models\Program;
use App\Services\LmsService;
use App\Services\Payment\MidtransPaymentService;
use App\Services\Payment\PanelPembayaran;
use Carbon\CarbonInterface;
use Illuminate\Support\Carbon;
use Illuminate\Support\Str;

/**
 * Bahan isi email invoice/kwitansi ke peserta: hanya teks dan angka yang sudah dirapikan (satu baris, dipotong), tanpa
 * model dan tanpa PDF. Dibangun dari pesanan, baris buku pembayaran, dan PDF yang SUDAH diverifikasi (FmsPdf). Templat
 * Blade membaca objek ini saja, jadi templat tidak pernah menyentuh database (lazy loading dilarang di non-produksi) dan
 * tidak pernah menerima nilai mentah dari pendaftar.
 *
 * Isi yang berasal dari pendaftar (nama) dan admin (judul program) tetap dianggap TIDAK tepercaya: templat menaruhnya di
 * dalam blok HTML yang di-escape Blade (bukan teks Markdown), supaya nama seperti "[klik](https://...)" tidak menjadi
 * tautan di email resmi (lihat resources/views/emails/fms).
 *
 * Teks "Pendaftaran Anda terkonfirmasi" (keputusan pemilik 31 Des 2026, instruksi Developer Web utama B1 dan B2): judul, kalimat
 * pembuka, baris "Status kepesertaan", dan subjek dihitung di sini (JUDUL_EMAIL, pembukaSebelumProgram, pembukaSesudahProgram,
 * statusKepesertaan, subjek), jadi versi HTML dan teks tidak pernah berbeda. Kalimat Uji Kompetensi hanya untuk program berujian
 * dan SAAT INI tidak pernah tampil karena belum ada penanda yang andal (lihat programBerujian()).
 *
 * Isi tambahan menurut tipe dokumen (keputusan pemilik 22 Des 2026, F-3), SEMUANYA dihitung sekali di sini dan dibaca
 * apa adanya oleh versi HTML dan versi teks, supaya kedua versi tidak pernah berbeda angka atau tanggal:
 *  - invoice DP: sisa tagihan (dari PanelPembayaran::angkaDaftar, bukan rumus baru), batas pelunasan (tanggal mulai
 *    jadwal dikurangi FMS_EMAIL_PELUNASAN_HARI hari, WIB), dan tautan WhatsApp admin dengan pesan terisi;
 *  - kwitansi: langkah berikutnya (URL login LMS untuk program LMS, atau kabar WhatsApp untuk program lain) dan satu baris
 *    ajakan di bawah. Tanpa promosi, diskon, atau banner.
 */
final class FmsEmailIsi
{
    /** Panjang maksimum judul program di baris subjek email. */
    private const MAKS_JUDUL_SUBJEK = 70;

    /** Panjang maksimum judul program di teks pratinjau (preheader) agar kalimatnya muat di daftar kotak masuk. */
    private const MAKS_JUDUL_PRAHEADER = 60;

    /** Batas panjang (karakter, bukan byte) nilai dinamis di pesan WhatsApp pelunasan, supaya tautan tidak membengkak. */
    private const MAKS_NAMA_WA = 60;

    private const MAKS_JUDUL_WA = 80;

    private const MAKS_NOMOR_WA = 40;

    /** Panjang maksimum nomor dokumen (invoice/kwitansi) di subjek dan rincian; nomor FMS yang wajar jauh lebih pendek. */
    private const MAKS_NOMOR = 60;

    /** Panjang maksimum URL login LMS yang ditampilkan (URL sah yang lebih panjang dari ini dianggap tidak wajar). */
    private const MAKS_URL = 2000;

    /** Pengganti tanggal batas bila jadwal tidak ada, belajar mandiri, atau batas H-N sudah terlewati saat email dibuat. */
    public const TEKS_SEBELUM_KELAS = 'sebelum kelas dimulai';

    /** Satu-satunya kalimat ajakan yang diizinkan di bawah kwitansi (F-3c). */
    public const AJAKAN_REKAN = 'Punya rekan yang butuh pelatihan serupa? Hubungi kami.';

    /** Judul email (invoice DP maupun kwitansi lunas), teks B1 dan B2 yang disetujui pemilik 31 Des 2026. */
    public const JUDUL_EMAIL = 'Pendaftaran Anda terkonfirmasi';

    /** Nilai baris "Status kepesertaan" (instruksi Developer Web utama, W-4). */
    public const STATUS_MENUNGGU_PELUNASAN = 'Terdaftar – menunggu pelunasan';

    public const STATUS_TERDAFTAR = 'Terdaftar';

    public const STATUS_LUNAS = 'Terkonfirmasi – lunas';

    /** Kalimat tambahan email DP untuk program berujian (B1). Satu sumber untuk HTML dan teks. */
    public const KALIMAT_UJI_KOMPETENSI = 'Anda tetap dapat mengikuti kelas meskipun pembayaran belum lunas. Uji Kompetensi baru bisa dilaksanakan setelah pelunasan.';

    public function __construct(
        public readonly string $namaPeserta,
        public readonly string $judulProgram,
        /** Rentang tanggal pelaksanaan, atau null (tidak berjadwal, atau belajar mandiri). */
        public readonly ?string $jadwal,
        public readonly string $jenisDokumen,
        public readonly ?string $nomorDokumen,
        /** "Pembayaran DP" atau "Pembayaran Penuh" (dari buku pembayaran, bukan dari jenis dokumen). */
        public readonly string $jenisPembayaran,
        public readonly int $nominal,
        public readonly int $biayaLayanan,
        public readonly ?CarbonInterface $dibayarPada,
        /** Pembayaran sumber berjenis DP (dari buku pembayaran, bukan dari jenis dokumen). */
        public readonly bool $pembayaranDp = false,
        /** Sisa tagihan pesanan (rupiah) saat email disusun; 0 = lunas, gratis, dibatalkan, atau bukan invoice DP. */
        public readonly int $sisaPelunasan = 0,
        /** Tanggal batas pelunasan ("03 Desember 2026") atau TEKS_SEBELUM_KELAS. */
        public readonly string $batasPelunasan = self::TEKS_SEBELUM_KELAS,
        /** Tautan WhatsApp admin dengan pesan pelunasan terisi, atau null (nomor WhatsApp lembaga kosong). */
        public readonly ?string $urlWaPelunasan = null,
        /** Program terhubung LMS (programs.lms_course_id terisi). */
        public readonly bool $programLms = false,
        /** URL login LMS yang lolos pemeriksaan skema http/https, atau null (bukan kwitansi LMS, atau URL tidak tersedia). */
        public readonly ?string $urlLoginLms = null,
        /** Tautan WhatsApp admin polos (tanpa pesan), atau null bila nomor WhatsApp lembaga kosong. */
        public readonly ?string $urlWaAdmin = null,
        /** Ada setidaknya satu kontak lembaga (email, WhatsApp, atau telepon) yang akan tampil di bagian kontak. */
        public readonly bool $adaKontak = false,
        /** Program berujian (ada Uji Kompetensi BNSP): hanya memengaruhi kalimat tambahan email DP. Lihat programBerujian(). */
        public readonly bool $programBerujian = false,
    ) {}

    /**
     * @param  PesanProgram  $pesanan  relasi program dan schedule harus sudah dimuat (pembaca memuatnya dengan query eksplisit)
     * @param  CarbonInterface|null  $sekarang  "hari ini" untuk menilai batas pelunasan sudah lewat atau belum (bawaan: saat ini, WIB)
     */
    public static function dari(PesanProgram $pesanan, PembayaranPesanan $buku, FmsPdf $pdf, ?string $nomorCadangan = null, ?CarbonInterface $sekarang = null): self
    {
        $nama = self::satuBaris((string) $pesanan->nama, 150);
        $judul = self::satuBaris((string) $pesanan->program?->title, 300);
        // Nomor dokumen datang dari FMS (atau baris outbox) dan masuk ke subjek, rincian, teks, dan pesan WhatsApp: seperti nama
        // dan judul, melewati satuBaris() supaya pengatur arah tulisan, pemisah baris Unicode, dan karakter kontrol tidak lolos.
        $nomor = self::satuBaris((string) ($pdf->nomorInvoice ?? $nomorCadangan), self::MAKS_NOMOR);
        $nomor = $nomor !== '' ? $nomor : null;

        $kwitansi = $pdf->jenisDokumen === 'KWITANSI';
        $dp = $buku->jenis === PembayaranPesanan::JENIS_DP;
        $programLms = filled($pesanan->program?->lms_course_id);

        // Blok sisa pelunasan hanya untuk invoice DP; bahan lainnya hanya dihitung bila dipakai.
        $sisa = ! $kwitansi && $dp ? self::sisaTagihan($pesanan) : 0;
        $adaWa = wa_number() !== '';

        return new self(
            namaPeserta: $nama !== '' ? $nama : 'Peserta',
            judulProgram: $judul !== '' ? $judul : 'pelatihan Anda',
            jadwal: self::jadwal($pesanan),
            jenisDokumen: $pdf->jenisDokumen,
            nomorDokumen: $nomor,
            jenisPembayaran: $buku->frasaPembayaran(),
            nominal: (int) $buku->nominal,
            biayaLayanan: (int) ($buku->admin_fee ?? 0),
            dibayarPada: $buku->dibayar_at?->copy()->setTimezone(FmsKonfigurasi::ZONA),
            pembayaranDp: $dp,
            sisaPelunasan: $sisa,
            batasPelunasan: $sisa > 0 ? self::batasPelunasan($pesanan, $sekarang) : self::TEKS_SEBELUM_KELAS,
            urlWaPelunasan: $sisa > 0 && $adaWa ? self::urlWaPelunasan($nama !== '' ? $nama : 'Peserta', $judul, $nomor) : null,
            programLms: $programLms,
            urlLoginLms: $kwitansi && $programLms ? self::urlLoginLms() : null,
            urlWaAdmin: $adaWa ? wa_url() : null,
            adaKontak: filled(config('contact.email')) || $adaWa || phone_number() !== '',
            programBerujian: self::programBerujian($pesanan->program),
        );
    }

    /**
     * Program berujian (ada Uji Kompetensi BNSP)? SAAT INI SELALU false: instruksi mewajibkan penanda yang andal dan melarang
     * menebak dari judul. Kandidat yang ada di data sudah ditelusuri dan tidak dipakai:
     *  - programs.setifikasi ("pelatihan" atau "bnsp"): maknanya paling tepat dan tampil sebagai lencana di halaman publik, tetapi
     *    tidak ada form admin atau kode lain yang menulisnya (ProgramRequest tidak memuatnya), jadi nilainya tetap bawaan
     *    "pelatihan" kecuali diubah langsung di database (isi data produksi tidak dapat dipastikan dari repo);
     *  - programs.schema_id ("Skema Sertifikasi (Unit Kompetensi)"): diisi admin, tetapi schemas.jenis berupa teks bebas dan
     *    nilainya beragam (kkni, klaster, okupasi di form; "Pelatihan" di seeder; "LMS" untuk skema bawaan webhook sertifikat),
     *    tidak dibaca logika mana pun, sehingga skema terisi belum berarti ada uji kompetensi;
     *  - programs.category_id: ada induk kategori "Sertifikasi BNSP" (seeder) yang dipilih admin per program, tetapi kategori dipakai
     *    untuk pengelompokan katalog dan wajib dipastikan pemilik apakah semua program di bawahnya berujian.
     * Pemilik memutuskan sumber penandanya (docs/CHECKLIST-DEPLOY-INTEGRASI-FMS.md bagian 6 memuat opsi dan kueri periksa); setelah
     * diputuskan, ubah metode ini (relasi yang dibutuhkan harus ikut dimuat di FmsPengirimEmail) dan sesuaikan tes penandanya.
     */
    private static function programBerujian(?Program $program): bool
    {
        return false;
    }

    public function kwitansi(): bool
    {
        return $this->jenisDokumen === 'KWITANSI';
    }

    public function totalDibayar(): int
    {
        return $this->nominal + $this->biayaLayanan;
    }

    /** Blok "Sisa pembayaran" tampil? Hanya pada invoice DP yang pesanannya masih punya sisa tagihan. */
    public function adaSisaPelunasan(): bool
    {
        return ! $this->kwitansi() && $this->pembayaranDp && $this->sisaPelunasan > 0;
    }

    /**
     * Kalimat pengantar tombol WhatsApp pelunasan. Tanpa tautan WhatsApp (nomor lembaga kosong) kalimatnya menyesuaikan,
     * supaya tidak menyebut tombol atau kontak yang tidak ada.
     */
    public function caraPelunasan(): string
    {
        if ($this->urlWaPelunasan !== null) {
            return 'Untuk pelunasan, hubungi admin melalui WhatsApp:';
        }

        return $this->adaKontak
            ? 'Untuk pelunasan, silakan hubungi admin kami melalui kontak di bawah ini.'
            : 'Untuk pelunasan, silakan hubungi admin kami.';
    }

    /** Kwitansi program LMS dengan URL login yang sah: baris "Akses kelas online Anda di ...". */
    public function langkahAksesLms(): bool
    {
        return $this->kwitansi() && $this->programLms && $this->urlLoginLms !== null;
    }

    /** Kwitansi program non-LMS: kabar bahwa tim akan menghubungi lewat WhatsApp. */
    public function langkahHubungiWhatsApp(): bool
    {
        return $this->kwitansi() && ! $this->programLms;
    }

    /** Blok "Langkah berikutnya" punya isi? Program LMS tanpa URL login tidak punya langkah, jadi judulnya ikut hilang. */
    public function adaLangkahBerikutnya(): bool
    {
        return $this->langkahAksesLms() || $this->langkahHubungiWhatsApp();
    }

    /** Baris ajakan di bawah kwitansi hanya tampil bila ada kontak yang bisa dihubungi (tidak menggantung). */
    public function adaAjakanRekan(): bool
    {
        return $this->kwitansi() && $this->adaKontak;
    }

    /**
     * "Pendaftaran terkonfirmasi – Judul program (Invoice 00457)" / "(Kwitansi 00457)"; satu baris, judul dipotong 70 karakter.
     * Tanpa nomor dokumen yang terbaca: "Pendaftaran terkonfirmasi – Judul program".
     */
    public function subjek(): string
    {
        $judul = Str::limit($this->judulProgram, self::MAKS_JUDUL_SUBJEK, '...');
        $subjek = 'Pendaftaran terkonfirmasi – '.$judul;

        if ($this->nomorDokumen === null) {
            return $subjek;
        }

        return $subjek.' ('.($this->kwitansi() ? 'Kwitansi' : 'Invoice').' '.$this->nomorDokumen.')';
    }

    /**
     * Nilai baris "Status kepesertaan". Kwitansi: lunas. Invoice DP yang masih punya sisa tagihan: menunggu pelunasan (konsisten
     * dengan blok sisa pembayaran). Invoice lain (mis. FMS menerbitkan invoice untuk pembayaran penuh, atau sisa sudah 0):
     * "Terdaftar" saja, supaya baris ini tidak bertentangan dengan angka di email.
     */
    public function statusKepesertaan(): string
    {
        if ($this->kwitansi()) {
            return self::STATUS_LUNAS;
        }

        return $this->adaSisaPelunasan() ? self::STATUS_MENUNGGU_PELUNASAN : self::STATUS_TERDAFTAR;
    }

    /** Status kepesertaan sudah final (lunas)? */
    public function statusLunas(): bool
    {
        return $this->kwitansi();
    }

    /**
     * Warna tanda status di email: "lunas" (hijau) untuk kwitansi, "menunggu" (kuning) hanya bila memang menunggu pelunasan,
     * "netral" untuk "Terdaftar" (invoice tanpa sisa tagihan): warna kuning pada status yang tidak menunggu apa pun menyesatkan.
     */
    public function statusWarna(): string
    {
        return match (true) {
            $this->kwitansi() => 'lunas',
            $this->adaSisaPelunasan() => 'menunggu',
            default => 'netral',
        };
    }

    /**
     * Kalimat pembuka dipecah di sekitar judul program supaya HTML dapat menebalkan judul (B1 dan B2) sementara teks biasa
     * memakai kalimat yang sama persis. Invoice DP: "Pembayaran DP Anda"; invoice lain: "Pembayaran Anda" (jangan menyebut DP
     * untuk pembayaran penuh); kwitansi: lunas dan terkonfirmasi.
     */
    public function pembukaSebelumProgram(): string
    {
        if ($this->kwitansi()) {
            return 'Terima kasih. Pembayaran Anda sudah lunas dan kepesertaan Anda di program ';
        }

        return 'Terima kasih. '.($this->pembayaranDp ? 'Pembayaran DP Anda' : 'Pembayaran Anda').' sudah kami terima dan tempat Anda di program ';
    }

    public function pembukaSesudahProgram(): string
    {
        return $this->kwitansi() ? ' sudah terkonfirmasi.' : ' sudah kami catat.';
    }

    /** Kalimat tambahan Uji Kompetensi: hanya email DP yang masih menunggu pelunasan, untuk program berujian; tidak pernah di kwitansi. */
    public function adaKalimatUjiKompetensi(): bool
    {
        return $this->programBerujian && $this->adaSisaPelunasan();
    }

    /** Kalimat lampiran di bawah rincian: invoice sebagai arsip, kwitansi sebagai bukti pembayaran. */
    public function kalimatLampiran(): string
    {
        return $this->kwitansi()
            ? 'Kwitansi terlampir pada email ini dalam format PDF. Mohon simpan sebagai bukti pembayaran Anda.'
            : 'Invoice terlampir pada email ini dalam format PDF. Mohon simpan sebagai arsip Anda.';
    }

    /** Teks pratinjau (preheader) yang tampil di daftar kotak masuk setelah subjek; judul dipotong supaya kalimatnya tetap utuh. */
    public function preheader(): string
    {
        $judul = Str::limit($this->judulProgram, self::MAKS_JUDUL_PRAHEADER, '...');

        return $this->kwitansi()
            ? 'Pembayaran Anda sudah lunas dan kepesertaan Anda di program '.$judul.' sudah terkonfirmasi.'
            : 'Tempat Anda di program '.$judul.' sudah kami catat. Rincian pembayaran ada di bawah.';
    }

    /**
     * Teks satu baris: spasi dan baris baru berurutan dilipat, karakter kontrol dibuang, dipotong. Karakter pengatur arah
     * tulisan (embedding, override, dan isolate, U+202A-202E dan U+2066-2069) juga dibuang: nama yang mengandung
     * "RLO" dapat membalik teks di sekitarnya pada email resmi. Huruf RTL biasa (Arab, Ibrani) tidak terpengaruh.
     */
    private static function satuBaris(string $teks, int $maks): string
    {
        $teks = (string) preg_replace('/[\x{202A}-\x{202E}\x{2066}-\x{2069}]+/u', '', mb_scrub($teks));
        $teks = trim((string) preg_replace('/[\x00-\x1F\x7F\s]+/u', ' ', $teks));

        return trim(mb_substr($teks, 0, $maks));
    }

    /** Potong ke paling banyak $maks karakter (bukan byte; tidak memotong di tengah karakter multibyte), "..." bila terpotong. */
    private static function potong(string $teks, int $maks): string
    {
        if (mb_strlen($teks) <= $maks) {
            return $teks;
        }

        return rtrim(mb_substr($teks, 0, max(1, $maks - 3))).'...';
    }

    /**
     * Sisa tagihan pesanan dari angka resmi yang sama dengan daftar pendaftar dan ekspor (PanelPembayaran::angkaDaftar:
     * total_tagihan dan total_dibayar yang dijaga PembayaranService, bukan rumus baru). Pesanan dibatalkan atau gratis
     * tidak pernah ditagih.
     */
    private static function sisaTagihan(PesanProgram $pesanan): int
    {
        if ($pesanan->status === MidtransPaymentService::STATUS_CANCELED || $pesanan->payment_type === MidtransPaymentService::PAYMENT_TYPE_FREE) {
            return 0;
        }

        return max(0, (int) PanelPembayaran::angkaDaftar($pesanan)['sisa']);
    }

    /**
     * Batas pelunasan: tanggal mulai jadwal (tanggal kalender WIB) dikurangi FMS_EMAIL_PELUNASAN_HARI hari. "Sudah lewat"
     * dibandingkan dengan HARI INI (WIB) saat email disusun, bukan saat pembayaran; batas yang jatuh hari ini masih
     * berlaku ("paling lambat" hari ini). Tanpa jadwal, jadwal belajar mandiri, atau batas yang sudah lewat: teks umum.
     *
     * start_time dibaca dengan zona aplikasi (app.timezone = Asia/Jakarta, nilainya tersimpan sebagai waktu WIB), lalu
     * dipastikan ke WIB sebelum diambil tanggalnya, sehingga kelas yang mulai 00:30 atau 23:30 WIB tetap memakai tanggal
     * kalender WIB yang sama (aturan yang sama dengan jadwal()).
     */
    private static function batasPelunasan(PesanProgram $pesanan, ?CarbonInterface $sekarang): string
    {
        $jadwal = $pesanan->schedule;

        if ($jadwal === null || $jadwal->start_time === null || $jadwal->isSelfPaced()) {
            return self::TEKS_SEBELUM_KELAS;
        }

        $batas = $jadwal->start_time->copy()->setTimezone(FmsKonfigurasi::ZONA)->startOfDay()
            ->subDays(app(FmsKonfigurasi::class)->emailPelunasanHari());
        $hariIni = Carbon::instance($sekarang ?? Carbon::now())->setTimezone(FmsKonfigurasi::ZONA)->startOfDay();

        return $batas->lessThan($hariIni) ? self::TEKS_SEBELUM_KELAS : $batas->translatedFormat('d F Y');
    }

    /**
     * Tautan WhatsApp admin dengan pesan pelunasan terisi. Pesan diberikan MENTAH ke wa_url() (yang meng-encode sekali
     * dengan rawurlencode), nilai dinamis dibatasi panjangnya, dan "(No. ...)" dihilangkan bila nomor kosong.
     */
    private static function urlWaPelunasan(string $nama, string $judul, ?string $nomor): ?string
    {
        if (wa_number() === '') {
            return null;
        }

        $nomor = self::satuBaris((string) $nomor, self::MAKS_NOMOR_WA);

        $pesan = 'Halo Admin, saya '.self::potong($nama, self::MAKS_NAMA_WA)
            .' ingin melunasi pembayaran program '.($judul !== '' ? self::potong($judul, self::MAKS_JUDUL_WA) : 'pelatihan')
            .($nomor !== '' ? ' (No. '.$nomor.')' : '').'.';

        return wa_url($pesan);
    }

    /** URL login LMS untuk peserta, hanya bila berskema http/https (LmsService::loginUrl sudah memeriksa; diperiksa lagi di sini). */
    private static function urlLoginLms(): ?string
    {
        $url = app(LmsService::class)->loginUrl();

        if (! is_string($url)) {
            return null;
        }

        $url = trim($url);

        if ($url === '' || strlen($url) > self::MAKS_URL || preg_match('/[\s\p{C}"\'<>\\\\`]/u', $url) === 1) {
            return null;
        }

        $bagian = parse_url($url);

        if (! is_array($bagian) || isset($bagian['user']) || isset($bagian['pass']) || empty($bagian['host'])) {
            return null;
        }

        return in_array(strtolower((string) ($bagian['scheme'] ?? '')), ['http', 'https'], true) ? $url : null;
    }

    /**
     * Tanggal pelaksanaan dalam zona WIB. Jadwal belajar mandiri (rentang puluhan tahun) tidak ditampilkan: "20 Des 2026
     * sampai 20 Des 2036" menyesatkan (sama dengan aturan payload ke FMS, keputusan D14).
     */
    private static function jadwal(PesanProgram $pesanan): ?string
    {
        $jadwal = $pesanan->schedule;

        if ($jadwal === null || $jadwal->start_time === null || $jadwal->end_time === null || $jadwal->isSelfPaced()) {
            return null;
        }

        $mulai = $jadwal->start_time->copy()->setTimezone(FmsKonfigurasi::ZONA);
        $selesai = $jadwal->end_time->copy()->setTimezone(FmsKonfigurasi::ZONA);

        if ($selesai->lessThan($mulai)) {
            return null;
        }

        if ($mulai->isSameDay($selesai)) {
            return $mulai->translatedFormat('d F Y');
        }

        return $mulai->translatedFormat('d F Y').' sampai '.$selesai->translatedFormat('d F Y');
    }
}
