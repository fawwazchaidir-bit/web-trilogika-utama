<?php

namespace App\Services\Fms;

/**
 * Katalog alasan sebuah baris outbox FMS berhenti di NEEDS_ADMIN / IGNORED: pesan Indonesia untuk admin web, siapa yang
 * dapat memperbaiki (web atau FMS), dan apakah "bangun ulang dari data terkini" membantu. Dibaca halaman admin tahap
 * berikutnya, jadi teksnya ditulis untuk admin yang bukan pengembang.
 *
 * Sumber daftar: kontrak FMS v1.2 §7 ("Daftar kode reason yang masuk kotak masuk": 18 alasan; v1.1 punya 16, v1.0 punya 13).
 * v1.2 menambah FRAUD_NOT_ACCEPTED (keputusan CEO #113: kartu capture hanya sah bila fraudStatus = accept) dan
 * TAX_PROFILE_MISMATCH (#110: profil pajak FMS berstatus PKP). Kontrak dapat bertambah secara aditif; reason yang belum
 * dikenal diperlakukan sebagai penolakan permanen (kontrak §7 "Jaminan baru v1.1") dan ditampilkan apa adanya (sudah
 * dibersihkan menjadi A-Z0-9_) dengan pesan umum, lihat pesan().
 *
 * Isi kolom fms_outbox.alasan HANYA berasal dari katalog ini atau dari kode yang sudah dibersihkan bersihkanKode():
 * teks bebas dari FMS (message) tidak pernah disimpan, karena dapat memuat data pribadi.
 *
 * Arti kolom "perbaikan":
 *  - FMS          : Finance/Administrator memperbaikinya di FMS (lalu menekan "Proses ulang" di sana). Web cukup menunggu:
 *                   fms:periksa-status menandai SENT otomatis, atau admin menekan "Kirim ulang" (kunci baru).
 *  - WEB          : data atau buku pembayaran di web yang perlu diperiksa/diperbaiki, lalu "Bangun ulang" dan "Kirim ulang".
 *  - WEB_ATAU_FMS : keduanya bisa; pilih yang sesuai keadaan (mis. PROGRAM_PERIOD_REQUIRED).
 *  - MANUAL       : bukan perbaikan teknis; Finance menangani di luar jalur otomatis lalu admin menandai "ditangani manual".
 *  - TEKNIS       : kemungkinan bug klien/konfigurasi; laporkan ke pengembang (sertakan X-Request-Id).
 */
final class FmsAlasan
{
    // Delapan belas alasan kotak Pengecualian FMS (kontrak v1.2 §7).
    public const ACCOUNT_NOT_CONFIGURED = 'ACCOUNT_NOT_CONFIGURED';

    public const NUMBERING_NOT_CONFIRMED = 'NUMBERING_NOT_CONFIRMED';

    public const BOOKS_CLOSED = 'BOOKS_CLOSED';

    public const ACCOUNT_OPENING_DATE = 'ACCOUNT_OPENING_DATE';

    public const PRICE_MISMATCH = 'PRICE_MISMATCH';

    public const REGISTRATION_MISMATCH = 'REGISTRATION_MISMATCH';

    public const OVERPAYMENT = 'OVERPAYMENT';

    public const EXTERNAL_ID_REUSED = 'EXTERNAL_ID_REUSED';

    public const KIND_MISMATCH = 'KIND_MISMATCH';

    public const KIND_NOT_SUPPORTED = 'KIND_NOT_SUPPORTED';

    public const PAID_AT_IN_FUTURE = 'PAID_AT_IN_FUTURE';

    public const INVOICE_CANCELLED = 'INVOICE_CANCELLED';

    public const INVOICE_NUMBER_COLLISION = 'INVOICE_NUMBER_COLLISION';

    public const PROGRAM_PERIOD_REQUIRED = 'PROGRAM_PERIOD_REQUIRED';

    public const PROGRAM_PERIOD_INVALID = 'PROGRAM_PERIOD_INVALID';

    public const SETTLED_BY_CREDIT_NOTE = 'SETTLED_BY_CREDIT_NOTE';

    /**
     * [v1.2, #113] Kartu capture yang fraudStatus-nya bukan accept (challenge, deny, atau tidak dikirim web). 422, tidak dapat
     * diperbaiki lewat "Proses ulang". Sejak keputusan CEO 24 Des 2026 (K6 Opsi 2) web menahan kasus itu sendiri
     * (FmsPayloadHasil::FRAUD_BELUM_ACCEPT dan FRAUD_STATUS_TIDAK_DIKETAHUI), jadi jawaban ini tinggal jaring pengaman.
     */
    public const FRAUD_NOT_ACCEPTED = 'FRAUD_NOT_ACCEPTED';

    /** [v1.2, #110] Profil pajak FMS berstatus PKP padahal invoice web diterbitkan tanpa PPN. 422, dapat diperbaiki di FMS lalu "Proses ulang". */
    public const TAX_PROFILE_MISMATCH = 'TAX_PROFILE_MISMATCH';

    /** Kedelapan belas alasan di atas, urut seperti kontrak v1.2 §7 (13 dari v1.0, tiga dari v1.1, dua dari v1.2). */
    public const PENGECUALIAN_FMS = [
        self::ACCOUNT_NOT_CONFIGURED, self::NUMBERING_NOT_CONFIRMED, self::BOOKS_CLOSED, self::ACCOUNT_OPENING_DATE,
        self::PRICE_MISMATCH, self::REGISTRATION_MISMATCH, self::OVERPAYMENT, self::EXTERNAL_ID_REUSED, self::KIND_MISMATCH,
        self::KIND_NOT_SUPPORTED, self::PAID_AT_IN_FUTURE, self::INVOICE_CANCELLED, self::INVOICE_NUMBER_COLLISION,
        self::PROGRAM_PERIOD_REQUIRED, self::PROGRAM_PERIOD_INVALID, self::SETTLED_BY_CREDIT_NOTE,
        self::FRAUD_NOT_ACCEPTED, self::TAX_PROFILE_MISMATCH,
    ];

    // Penolakan FMS yang TIDAK masuk kotak Pengecualian.
    public const BEFORE_GO_LIVE = 'BEFORE_GO_LIVE';

    public const VALIDATION = 'VALIDATION';

    public const IDEMPOTENCY_KEY_REUSED = 'IDEMPOTENCY_KEY_REUSED';

    public const BAD_REQUEST = 'BAD_REQUEST';

    public const PAYLOAD_TOO_LARGE = 'PAYLOAD_TOO_LARGE';

    public const INVOICE_NOT_ISSUED = 'INVOICE_NOT_ISSUED';

    public const CLIENT_INACTIVE = 'CLIENT_INACTIVE';

    // Kode lokal (dibuat web).
    public const RETRY_HABIS = 'RETRY_HABIS';

    public const RESPONS_TIDAK_DIKENAL = 'RESPONS_TIDAK_DIKENAL';

    public const PAYLOAD_RUSAK = 'PAYLOAD_RUSAK';

    public const KUNCI_TIDAK_VALID = 'KUNCI_TIDAK_VALID';

    public const PEMBAYARAN_DIBATALKAN = 'PEMBAYARAN_DIBATALKAN';

    public const PEMBAYARAN_DIREFUND = 'PEMBAYARAN_DIREFUND';

    /**
     * Galat program tak terduga (bug, bukan gangguan FMS atau jaringan) pada SATU baris, sebanyak MAKS_GALAT_PROGRAM kali
     * beruntun: baris menjadi NEEDS_ADMIN dengan alasan ini (keputusan pemilik R-8, F-2). Selama belum mencapai batas, baris
     * FAILED_RETRYABLE membawa alasan GALAT_PROGRAM_<n> (n = galat beruntun yang sudah terjadi), lihat galatProgramKe().
     */
    public const GALAT_PROGRAM = 'GALAT_PROGRAM';

    /** Banyak galat program beruntun pada satu baris sebelum pengiriman otomatis dihentikan (keputusan pemilik R-8). */
    public const MAKS_GALAT_PROGRAM = 3;

    /**
     * Banyak galat program (baris mana pun) dalam SATU putaran command sebelum putaran dihentikan, supaya bug yang mengenai
     * banyak baris sekaligus tidak menjadi badai galat. Baris yang belum disentuh menunggu putaran berikutnya.
     */
    public const MAKS_GALAT_PER_PUTARAN = 5;

    /** Jeda sebelum baris dicoba lagi setelah galat program yang belum mencapai MAKS_GALAT_PROGRAM (menit). */
    public const JEDA_GALAT_PROGRAM_MENIT = 5;

    /**
     * Teks akhir untuk email peserta yang berhenti karena galat program berulang (status_email NEEDS_ADMIN). Tidak ada kolom
     * alasan untuk email, jadi teks ini tersimpan di email_pesan_terakhir dan tampil apa adanya di halaman Sinkron FMS.
     */
    public const PESAN_GALAT_PROGRAM_EMAIL = 'Terjadi galat program berulang saat mengirim email. Hubungi developer; setelah diperbaiki, gunakan Kirim ulang email.';

    public const PERBAIKI_FMS = 'FMS';

    public const PERBAIKI_WEB = 'WEB';

    public const PERBAIKI_WEB_ATAU_FMS = 'WEB_ATAU_FMS';

    public const PERBAIKI_MANUAL = 'MANUAL';

    public const PERBAIKI_TEKNIS = 'TEKNIS';

    /**
     * @return array<string, array{pesan: string, perbaikan: string, bangun_ulang: bool}>
     */
    private static function katalog(): array
    {
        $fms = self::PERBAIKI_FMS;
        $web = self::PERBAIKI_WEB;
        $keduanya = self::PERBAIKI_WEB_ATAU_FMS;
        $manual = self::PERBAIKI_MANUAL;
        $teknis = self::PERBAIKI_TEKNIS;

        return [
            // --- 18 alasan kotak Pengecualian FMS ---
            self::ACCOUNT_NOT_CONFIGURED => ['pesan' => 'Akun penerima pembayaran atau tanggal go-live untuk kredensial web ini belum diatur di FMS. Administrator FMS mengaturnya di Pengaturan > Integrasi, lalu Finance menekan "Proses ulang" di Pengecualian integrasi.', 'perbaikan' => $fms, 'bangun_ulang' => false],
            self::NUMBERING_NOT_CONFIRMED => ['pesan' => 'Penomoran invoice di FMS belum dikonfirmasi Administrator. Setelah dikonfirmasi, Finance menekan "Proses ulang" di Pengecualian integrasi.', 'perbaikan' => $fms, 'bangun_ulang' => false],
            self::BOOKS_CLOSED => ['pesan' => 'Tanggal pembayaran berada di periode buku FMS yang sudah ditutup. Finance membuka periodenya di FMS lalu menekan "Proses ulang".', 'perbaikan' => $fms, 'bangun_ulang' => false],
            self::ACCOUNT_OPENING_DATE => ['pesan' => 'Tanggal pembayaran sama dengan atau sebelum tanggal saldo awal akun penerima di FMS. Finance memeriksa saldo awal akun penerima di FMS, lalu menekan "Proses ulang".', 'perbaikan' => $fms, 'bangun_ulang' => false],
            self::PRICE_MISMATCH => ['pesan' => 'Total tagihan tidak sama dengan harga program dikurangi diskon. Periksa angka harga, diskon, dan total tagihan pesanan ini di web; bila sudah diperbaiki, bangun ulang data lalu kirim ulang.', 'perbaikan' => $web, 'bangun_ulang' => true],
            self::REGISTRATION_MISMATCH => ['pesan' => 'Data pendaftaran (harga, diskon, program, atau email) berbeda dari kiriman pertama untuk pesanan yang sama di FMS. Bandingkan dengan invoice di FMS; bila data web yang keliru, perbaiki lalu kirim ulang, bila tidak, Finance menanganinya manual.', 'perbaikan' => $web, 'bangun_ulang' => false],
            self::OVERPAYMENT => ['pesan' => 'Nominal pembayaran melebihi sisa tagihan invoice di FMS (termasuk invoice yang sudah lunas atau sudah ada nota kredit). Periksa pembayaran lain atas pesanan ini; Finance menanganinya manual.', 'perbaikan' => $manual, 'bangun_ulang' => false],
            self::EXTERNAL_ID_REUSED => ['pesan' => 'FMS sudah punya pembayaran dengan ID yang sama tetapi isinya berbeda. Kemungkinan kesalahan program: laporkan ke pengembang beserta X-Request-Id.', 'perbaikan' => $teknis, 'bangun_ulang' => false],
            self::KIND_MISMATCH => ['pesan' => 'Jenis pembayaran (DP atau penuh) tidak cocok dengan nominal dan sisa tagihan di FMS. Periksa buku pembayaran pesanan di web; bila sudah benar, Finance menanganinya manual.', 'perbaikan' => $web, 'bangun_ulang' => false],
            self::KIND_NOT_SUPPORTED => ['pesan' => 'Jenis pembayaran ini (pelunasan) belum didukung otomatis. Finance mencatatnya manual di FMS lalu admin menandai ditangani manual.', 'perbaikan' => $manual, 'bangun_ulang' => false],
            self::PAID_AT_IN_FUTURE => ['pesan' => 'Waktu pembayaran lebih dari 5 menit di depan jam FMS. Periksa jam server web (NTP); setelah waktunya lewat, kirim ulang.', 'perbaikan' => $web, 'bangun_ulang' => false],
            self::INVOICE_CANCELLED => ['pesan' => 'Invoice pesanan ini sudah dibatalkan Finance di FMS, lalu datang pembayaran baru. Finance menanganinya manual.', 'perbaikan' => $manual, 'bangun_ulang' => false],
            self::INVOICE_NUMBER_COLLISION => ['pesan' => 'Nomor invoice berikutnya di FMS sudah dipakai invoice lain. Administrator FMS menaikkan nomor berikutnya atau memperbaiki format penomoran, lalu Finance menekan "Proses ulang".', 'perbaikan' => $fms, 'bangun_ulang' => false],
            self::PROGRAM_PERIOD_REQUIRED => ['pesan' => 'FMS mewajibkan periode pelaksanaan program, tetapi jadwal yang dikirim tidak lengkap atau tidak dapat dipakai (kosong, satu sisi, atau lebih dari 366 hari). Program berjadwal: perbaiki jadwalnya di web, bangun ulang, lalu kirim ulang. Program tanpa jadwal: Finance menandai produknya "diakui saat terbit" di FMS lalu menekan "Proses ulang".', 'perbaikan' => $keduanya, 'bangun_ulang' => true],
            self::PROGRAM_PERIOD_INVALID => ['pesan' => 'Tanggal selesai jadwal program lebih awal daripada tanggal mulainya. Perbaiki jadwal program di web, bangun ulang, lalu kirim ulang ("Proses ulang" di FMS tidak membantu).', 'perbaikan' => $web, 'bangun_ulang' => true],
            self::SETTLED_BY_CREDIT_NOTE => ['pesan' => 'Invoice pesanan ini sudah punya nota kredit sehingga tidak ada lagi sisa tagihan. Finance Manager membatalkan nota kredit bila keliru lalu menekan "Proses ulang"; bila benar, uang peserta dikembalikan (refund) lalu ditandai ditangani manual.', 'perbaikan' => $fms, 'bangun_ulang' => false],
            // v1.2. FRAUD_NOT_ACCEPTED: bukan perbaikan di FMS ("Proses ulang" atas isi yang sama ditolak lagi); jalannya lewat Midtrans lalu
            // web membangun ulang dan mengirim dengan kunci baru, sehingga dikelompokkan sebagai perbaikan sisi web. Sejak K6 Opsi 2
            // web tidak lagi mengirim capture yang bukan accept; baris ini hanya muncul bila FMS tetap menolaknya (jaring pengaman). TAX_PROFILE_MISMATCH:
            // profil pajak ada di FMS; setelah dikoreksi, "Proses ulang" Finance atau "Kirim ulang" (kunci baru, badan sama) berhasil.
            self::FRAUD_NOT_ACCEPTED => ['pesan' => 'Pembayaran kartu berstatus "capture", tetapi fraud_status dari Midtrans bukan "accept" (challenge, deny, atau tidak dikirim), sehingga FMS tidak menerbitkan invoice dan tidak mencatat pembayarannya. Jangan dicatat manual dulu: periksa transaksinya di dasbor Midtrans. Bila sudah accept atau settlement, super-admin memilih "Bangun ulang & kirim" ("Proses ulang" di FMS tidak membantu). Bila ditolak atau batal, Finance menandai selesai di FMS dan super-admin menandai ditangani manual di web.', 'perbaikan' => $web, 'bangun_ulang' => true],
            self::TAX_PROFILE_MISMATCH => ['pesan' => 'Pengaturan perusahaan di FMS menandai lembaga sebagai PKP, padahal invoice dari web diterbitkan tanpa PPN, sehingga FMS menolak pesanan baru ini dan tidak membuat apa pun. Administrator FMS memeriksa Pajak > Ubah profil pajak; bila lembaga bukan PKP, centang PKP dihapus lalu Finance menekan "Proses ulang" (atau admin web menekan "Kirim ulang"). Bila lembaga memang PKP, hentikan pengiriman, tangani pesanan manual di FMS, tandai ditangani manual, dan minta keputusan baru (PPN).', 'perbaikan' => $fms, 'bangun_ulang' => false],

            // --- Penolakan FMS di luar kotak Pengecualian ---
            self::BEFORE_GO_LIVE => ['pesan' => 'FMS menolak karena pembayaran terjadi sebelum tanggal go-live kredensial di FMS, jadi diabaikan. Pastikan FMS_GO_LIVE_DATE di web sama dengan tanggal go-live di FMS.', 'perbaikan' => $teknis, 'bangun_ulang' => false],
            self::VALIDATION => ['pesan' => 'FMS menolak bentuk data yang dikirim. Kemungkinan kesalahan program atau data pendaftar yang tidak lazim; coba bangun ulang dari data terkini, bila tetap ditolak laporkan ke pengembang beserta X-Request-Id.', 'perbaikan' => $teknis, 'bangun_ulang' => true],
            self::IDEMPOTENCY_KEY_REUSED => ['pesan' => 'FMS menolak karena kunci pengiriman yang sama dipakai untuk isi yang berbeda. Kemungkinan kesalahan program: laporkan ke pengembang; mengirim ulang memakai kunci baru.', 'perbaikan' => $teknis, 'bangun_ulang' => false],
            self::BAD_REQUEST => ['pesan' => 'FMS menolak permintaan karena formatnya salah (kesalahan program). Laporkan ke pengembang beserta X-Request-Id; jangan dicoba berulang.', 'perbaikan' => $teknis, 'bangun_ulang' => false],
            'IDEMPOTENCY_KEY_INVALID' => ['pesan' => 'FMS menolak karena kunci pengiriman tidak sesuai aturan (kesalahan program). Laporkan ke pengembang.', 'perbaikan' => $teknis, 'bangun_ulang' => false],
            'IDEMPOTENCY_KEY_REQUIRED' => ['pesan' => 'FMS menolak karena kunci pengiriman tidak ada (kesalahan program). Laporkan ke pengembang.', 'perbaikan' => $teknis, 'bangun_ulang' => false],
            self::PAYLOAD_TOO_LARGE => ['pesan' => 'FMS menolak karena ukuran data terlalu besar (kesalahan program). Laporkan ke pengembang.', 'perbaikan' => $teknis, 'bangun_ulang' => false],
            self::INVOICE_NOT_ISSUED => ['pesan' => 'Invoice pesanan ini ada di FMS tetapi belum berstatus terbit. Hampir tidak mungkin terjadi: laporkan ke tim FMS beserta X-Request-Id.', 'perbaikan' => $teknis, 'bangun_ulang' => false],
            self::CLIENT_INACTIVE => ['pesan' => 'Kredensial web dinonaktifkan di FMS saat pembayaran diproses. Minta Administrator FMS memeriksa kredensialnya, lalu kirim ulang.', 'perbaikan' => $fms, 'bangun_ulang' => false],

            // --- Kode lokal ---
            self::RETRY_HABIS => ['pesan' => 'Pengiriman otomatis dihentikan karena FMS tidak menjawab dengan benar selama batas waktu percobaan. Pastikan FMS sudah pulih lalu kirim ulang; pembayaran peserta tidak terpengaruh.', 'perbaikan' => $web, 'bangun_ulang' => false],
            self::RESPONS_TIDAK_DIKENAL => ['pesan' => 'FMS menjawab dengan balasan yang tidak dikenali web setelah beberapa kali percobaan. Laporkan ke pengembang beserta X-Request-Id.', 'perbaikan' => $teknis, 'bangun_ulang' => false],
            self::PAYLOAD_RUSAK => ['pesan' => 'Isi data beku untuk pesanan ini tidak lagi cocok dengan sidik jarinya, jadi tidak dikirim. Bangun ulang dari data terkini lalu kirim ulang.', 'perbaikan' => $web, 'bangun_ulang' => true],
            self::KUNCI_TIDAK_VALID => ['pesan' => 'Kunci pengiriman untuk baris ini tidak memenuhi aturan FMS (kesalahan program). Laporkan ke pengembang.', 'perbaikan' => $teknis, 'bangun_ulang' => false],
            self::PEMBAYARAN_DIBATALKAN => ['pesan' => 'Pembayaran sumber sudah dibatalkan (void) di web sebelum sempat dikirim, jadi tidak dilaporkan ke FMS.', 'perbaikan' => $manual, 'bangun_ulang' => false],
            self::PEMBAYARAN_DIREFUND => ['pesan' => 'Pembayaran sumber sudah dikembalikan penuh (refund) di web sebelum sempat dikirim, jadi tidak dilaporkan ke FMS.', 'perbaikan' => $manual, 'bangun_ulang' => false],
            self::GALAT_PROGRAM => ['pesan' => 'Terjadi galat program berulang saat mengirim. Hubungi developer; setelah diperbaiki, gunakan Kirim ulang.', 'perbaikan' => $teknis, 'bangun_ulang' => false],

            // --- Penyebab gangguan sementara (tersimpan pada baris FAILED_RETRYABLE; dicoba lagi otomatis atau menunggu sirkuit) ---
            'JARINGAN' => ['pesan' => 'Tidak ada jawaban dari FMS (timeout atau koneksi gagal); dicoba lagi otomatis dengan kunci yang sama.', 'perbaikan' => $teknis, 'bangun_ulang' => false],
            'IDEMPOTENCY_IN_PROGRESS' => ['pesan' => 'FMS masih memproses permintaan dengan kunci yang sama; dicoba lagi otomatis.', 'perbaikan' => $teknis, 'bangun_ulang' => false],
            'CONCURRENT_DUPLICATE' => ['pesan' => 'FMS menerima dua permintaan bersamaan untuk pesanan ini; dikirim ulang otomatis dengan kunci baru.', 'perbaikan' => $teknis, 'bangun_ulang' => false],
            'RATE_LIMITED' => ['pesan' => 'FMS membatasi laju permintaan; pengiriman ditunda sementara lalu dilanjutkan otomatis.', 'perbaikan' => $teknis, 'bangun_ulang' => false],
            'AUTH_FAILED' => ['pesan' => 'FMS menolak tanda tangan permintaan. Periksa FMS_KEY_ID dan FMS_SECRET di server web; pengiriman ditunda sementara.', 'perbaikan' => $teknis, 'bangun_ulang' => false],
            'TIMESTAMP_SKEW' => ['pesan' => 'Jam server web berbeda lebih dari 5 menit dengan jam FMS. Sinkronkan jam server web (NTP); pengiriman ditunda sementara.', 'perbaikan' => $teknis, 'bangun_ulang' => false],
            'NONCE_REPLAYED' => ['pesan' => 'FMS menolak karena nonce dipakai ulang (kesalahan program). Laporkan ke pengembang; pengiriman ditunda sementara.', 'perbaikan' => $teknis, 'bangun_ulang' => false],
            'FORBIDDEN' => ['pesan' => 'Kredensial web tidak memiliki izin (scope) yang dibutuhkan di FMS. Administrator FMS memperbaikinya; pengiriman ditunda sementara.', 'perbaikan' => $fms, 'bangun_ulang' => false],
            'FORBIDDEN_IP' => ['pesan' => 'FMS menolak alamat IP server web. Administrator FMS menambahkan IP keluar server web ke daftar IP yang diizinkan; pengiriman ditunda sementara.', 'perbaikan' => $fms, 'bangun_ulang' => false],
            'INTEGRATION_DISABLED' => ['pesan' => 'Integrasi dimatikan di server FMS; pengiriman ditunda sementara lalu dilanjutkan otomatis.', 'perbaikan' => $fms, 'bangun_ulang' => false],
            'LAYANAN_TIDAK_TERSEDIA' => ['pesan' => 'FMS tidak tersedia (HTTP 503); pengiriman ditunda sementara lalu dilanjutkan otomatis.', 'perbaikan' => $teknis, 'bangun_ulang' => false],
            'KONFIGURASI_URL' => ['pesan' => 'Alamat pengiriman ke FMS tampaknya salah (FMS_BASE_URL harus origin tanpa path dan tanpa pengalihan). Periksa konfigurasi; pengiriman ditunda sementara.', 'perbaikan' => $teknis, 'bangun_ulang' => false],

            // --- Kode lokal dari FmsPayloadBuilder (data tidak lolos validasi sebelum dikirim) ---
            FmsPayloadHasil::EMAIL_TIDAK_VALID => ['pesan' => 'Email peserta tidak memenuhi aturan FMS (format tidak sah atau lebih dari 200 karakter). Super-admin memperbaiki email peserta, lalu bangun ulang dan kirim.', 'perbaikan' => $web, 'bangun_ulang' => true],
            FmsPayloadHasil::NAMA_TIDAK_VALID => ['pesan' => 'Nama peserta kurang dari 2 karakter. Perbaiki data peserta, lalu bangun ulang dan kirim.', 'perbaikan' => $web, 'bangun_ulang' => true],
            FmsPayloadHasil::DATA_TIDAK_LENGKAP => ['pesan' => 'Data pesanan belum lengkap untuk dikirim (program, judul, atau ID transaksi Midtrans). Lengkapi atau bangun ulang dari data terkini lalu kirim.', 'perbaikan' => $web, 'bangun_ulang' => true],
            FmsPayloadHasil::HARGA_TIDAK_VALID => ['pesan' => 'Angka tagihan pesanan tidak memenuhi aturan FMS (total tagihan, diskon, atau nominal pembayaran). Periksa angka pesanan, bangun ulang, lalu kirim.', 'perbaikan' => $web, 'bangun_ulang' => true],
            FmsPayloadHasil::ID_TIDAK_VALID => ['pesan' => 'ID pesanan atau ID transaksi Midtrans tidak memenuhi aturan FMS (kesalahan data). Laporkan ke pengembang.', 'perbaikan' => $teknis, 'bangun_ulang' => false],
            FmsPayloadHasil::JENIS_TIDAK_DIDUKUNG => ['pesan' => 'Hanya pembayaran Midtrans berjenis DP atau Penuh yang dilaporkan ke FMS. Baris ini tidak dapat dikirim.', 'perbaikan' => $manual, 'bangun_ulang' => false],
            // K6 Opsi 2 (keputusan CEO 24 Des 2026): capture + challenge atau deny ditahan di web. Pesan umum untuk keduanya; pesan
            // khusus (menyebut fraud_status-nya) ada di pesan_terakhir baris, dari FmsPayloadBuilder.
            FmsPayloadHasil::FRAUD_BELUM_ACCEPT => ['pesan' => 'Pembayaran kartu ini berstatus "capture" dengan fraud_status "challenge" atau "deny" di Midtrans, sehingga belum sah untuk diterbitkan invoice (kontrak FMS hanya menerima "accept"). Web menahannya dan tidak mengirim ke FMS. Periksa transaksinya di dasbor Midtrans. Bila sudah accept atau settlement, super-admin memilih "Bangun ulang & kirim". Bila tetap deny atau dibatalkan, pembayaran ini tidak sah: status lunas di web perlu dikoreksi admin (tidak otomatis), lalu tandai ditangani manual.', 'perbaikan' => $web, 'bangun_ulang' => true],
            FmsPayloadHasil::FRAUD_STATUS_TIDAK_DIKETAHUI => ['pesan' => 'Pembayaran kartu ini berstatus "capture", tetapi fraud_status dari Midtrans tidak diketahui. FMS hanya menerima "capture" bila fraud_status "accept", jadi web tidak menebaknya dan tidak mengirim pembayaran ini. Super-admin memilih "Bangun ulang & kirim": web mengambil status terbaru dari Midtrans. Bila status fraud tetap tidak diketahui atau bukan "accept", periksa transaksinya di dasbor Midtrans.', 'perbaikan' => $web, 'bangun_ulang' => true],
        ];
    }

    /** Apakah alasan ini dikenal katalog? */
    public static function dikenal(?string $alasan): bool
    {
        return $alasan !== null && array_key_exists($alasan, self::katalog());
    }

    /** Apakah ini salah satu dari 18 alasan kotak Pengecualian FMS (kontrak v1.2 §7)? */
    public static function pengecualianFms(?string $alasan): bool
    {
        return $alasan !== null && in_array($alasan, self::PENGECUALIAN_FMS, true);
    }

    /**
     * Pesan Indonesia untuk admin. Alasan yang tidak ada di katalog (kode baru dari FMS) mendapat pesan umum yang
     * menyebut kodenya yang sudah dibersihkan; kode kosong mendapat pesan umum tanpa kode.
     */
    public static function pesan(?string $alasan): string
    {
        $kode = self::bersihkanKode($alasan);

        if ($kode === null) {
            return 'Baris ini menunggu tindakan admin; penyebabnya tidak tercatat.';
        }

        if (preg_match('/^HTTP_([1-5][0-9]{2})\z/', $kode, $cocok) === 1) {
            return 'Gangguan sementara di FMS (HTTP '.$cocok[1].'); dicoba lagi otomatis dengan kunci yang sama.';
        }

        $galatKe = self::hitungGalatProgram($kode);

        if ($galatKe > 0) {
            return 'Terjadi galat program saat mengirim (ke-'.$galatKe.' dari '.self::MAKS_GALAT_PROGRAM.' berturut-turut); dicoba lagi otomatis dalam beberapa menit. '
                .'Bila terjadi '.self::MAKS_GALAT_PROGRAM.' kali berturut-turut, pengiriman dihentikan dan baris ini masuk Perlu tindakan.';
        }

        return self::katalog()[$kode]['pesan']
            ?? 'FMS menolak dengan alasan "'.$kode.'" yang belum dikenal web. Perlakukan sebagai penolakan permanen: periksa di Pengecualian integrasi FMS atau hubungi pengembang beserta X-Request-Id.';
    }

    /** Siapa yang dapat memperbaiki (konstanta PERBAIKI_*). Alasan tak dikenal dianggap TEKNIS. */
    public static function perbaikan(?string $alasan): string
    {
        $kode = self::bersihkanKode($alasan);

        return ($kode !== null ? (self::katalog()[$kode]['perbaikan'] ?? null) : null) ?? self::PERBAIKI_TEKNIS;
    }

    /** Dapat diperbaiki dari sisi web (data pesanan, jadwal, buku pembayaran, jam server)? */
    public static function dapatDiperbaikiDiWeb(?string $alasan): bool
    {
        return in_array(self::perbaikan($alasan), [self::PERBAIKI_WEB, self::PERBAIKI_WEB_ATAU_FMS], true);
    }

    /** Dapat diperbaiki dari sisi FMS (pengaturan, periode buku, produk, nota kredit) lalu "Proses ulang" oleh Finance? */
    public static function dapatDiperbaikiDiFms(?string $alasan): bool
    {
        return in_array(self::perbaikan($alasan), [self::PERBAIKI_FMS, self::PERBAIKI_WEB_ATAU_FMS], true);
    }

    /** Apakah "bangun ulang dari data terkini" masuk akal untuk alasan ini (data pesanan yang berubah dapat menolong)? */
    public static function disarankanBangunUlang(?string $alasan): bool
    {
        $kode = self::bersihkanKode($alasan);

        return $kode !== null && (self::katalog()[$kode]['bangun_ulang'] ?? false);
    }

    /**
     * Apakah alasan lokal ini diputuskan oleh Midtrans, bukan oleh data di web (FRAUD_BELUM_ACCEPT, FRAUD_STATUS_TIDAK_DIKETAHUI)?
     * Tidak ada isian pesanan yang dapat diperbaiki admin; yang menentukan adalah fraud_status di Midtrans. Dipakai untuk
     * memilih kalimat saran pada pesan penolakan "Bangun ulang & kirim" dan "Kirim ulang".
     */
    public static function ditentukanMidtrans(?string $alasan): bool
    {
        return in_array($alasan, [FmsPayloadHasil::FRAUD_STATUS_TIDAK_DIKETAHUI, FmsPayloadHasil::FRAUD_BELUM_ACCEPT], true);
    }

    /**
     * Alasan baris yang akan dicoba lagi setelah galat program ke-$ke berturut-turut (1 sampai MAKS_GALAT_PROGRAM - 1).
     * Hitungan galat beruntun sengaja disimpan DI kode alasan ini (kolom yang sudah ada, tanpa migrasi): setiap hasil lain
     * yang ditulis pengirim (balasan sukses, gangguan sementara FMS, kirim ulang manual, bangun ulang) menimpa kolom
     * `alasan`, sehingga rangkaian "beruntun" terputus sendiri tanpa kode pembersih tambahan. Ditulis dalam UPDATE yang
     * sama dengan perpindahan status, jadi tidak bergantung pada riwayat percobaan (yang justru bisa menjadi penyebab galat).
     */
    public static function galatProgramKe(int $ke): string
    {
        return self::GALAT_PROGRAM.'_'.max(1, min($ke, self::MAKS_GALAT_PROGRAM - 1));
    }

    /**
     * Galat program beruntun yang tercermin pada kode alasan: n untuk GALAT_PROGRAM_<n> (1 sampai MAKS_GALAT_PROGRAM - 1),
     * selain itu 0. Alasan akhir GALAT_PROGRAM (baris sudah NEEDS_ADMIN) dan kode lain tidak dihitung.
     */
    public static function hitungGalatProgram(?string $alasan): int
    {
        if ($alasan === null || preg_match('/^GALAT_PROGRAM_([1-9][0-9]?)\z/', $alasan, $cocok) !== 1) {
            return 0;
        }

        $n = (int) $cocok[1];

        return $n < self::MAKS_GALAT_PROGRAM ? $n : 0;
    }

    /**
     * Pesan email_pesan_terakhir untuk email yang akan dicoba lagi setelah galat program ke-$ke berturut-turut (1 sampai
     * MAKS_GALAT_PROGRAM - 1). Email tidak punya kolom alasan, jadi hitungan beruntunnya disimpan sebagai penanda
     * terstruktur di AWAL pesan ("GALAT_PROGRAM_<n>: ...") yang diurai ketat oleh hitungGalatEmail(). Setiap hasil lain yang
     * ditulis pengirim email (sukses, gangguan sementara, dilewati, perlu tindakan) maupun tombol "Kirim ulang email"
     * menimpa email_pesan_terakhir, sehingga rangkaian "beruntun" terputus sendiri. Tanpa migrasi; tanpa pesan galat mentah.
     */
    public static function pesanGalatEmailKe(int $ke): string
    {
        $n = max(1, min($ke, self::MAKS_GALAT_PROGRAM - 1));

        return self::GALAT_PROGRAM.'_'.$n.': Terjadi galat program saat mengirim email (ke-'.$n.' dari '.self::MAKS_GALAT_PROGRAM.' berturut-turut); dicoba lagi otomatis dalam beberapa menit. '
            .'Bila terjadi '.self::MAKS_GALAT_PROGRAM.' kali berturut-turut, pengiriman email dihentikan dan baris ini masuk Perlu tindakan.';
    }

    /**
     * Galat program beruntun yang tercermin pada email_pesan_terakhir: n untuk pesan berawalan "GALAT_PROGRAM_<n>: " (n dari
     * 1 sampai MAKS_GALAT_PROGRAM - 1), selain itu 0. Hanya awal pesan yang dibaca dan harus persis; teks akhir
     * (PESAN_GALAT_PROGRAM_EMAIL), pesan lain, dan kosong tidak dihitung.
     */
    public static function hitungGalatEmail(?string $pesan): int
    {
        if ($pesan === null || preg_match('/^'.self::GALAT_PROGRAM.'_([1-9][0-9]?): /', $pesan, $cocok) !== 1) {
            return 0;
        }

        $n = (int) $cocok[1];

        return $n < self::MAKS_GALAT_PROGRAM ? $n : 0;
    }

    /**
     * Kode dari FMS dijadikan aman untuk disimpan: huruf besar, angka, garis bawah, paling banyak 60 karakter. Teks lain
     * (bebas, ber-spasi, berisi data) menjadi null supaya tidak pernah masuk kolom alasan.
     */
    public static function bersihkanKode(mixed $nilai): ?string
    {
        if (! is_string($nilai)) {
            return null;
        }

        $kode = strtoupper(trim($nilai));

        return preg_match('/^[A-Z0-9_]{1,60}\z/', $kode) === 1 ? $kode : null;
    }
}
