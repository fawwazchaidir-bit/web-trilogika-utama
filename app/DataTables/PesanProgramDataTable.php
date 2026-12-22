<?php

namespace App\DataTables;

use App\Models\FmsOutbox;
use App\Models\PesanProgram;
use App\Models\Program;
use App\Services\Fms\FmsTampilan;
use App\Services\Payment\MidtransPaymentService;
use App\Services\Payment\PanelPembayaran;
use App\Support\DataTableOrder;
use App\Support\Rupiah;
use Carbon\Carbon;
use Illuminate\Support\HtmlString;

/**
 * Respons DataTables pendaftaran program, dipisah menjadi PBK (non-webinar) dan
 * Webinar. Seluruh HTML kolom (badge status, jadwal, tombol aksi) dirender di sini,
 * bukan di controller.
 */
class PesanProgramDataTable
{
    /**
     * Category ID for Webinar programs.
     * Used to filter PBK vs Webinar registrations.
     */
    public const WEBINAR_CATEGORY_ID = 13;

    /**
     * Isi kolom "Dibayar / Tagihan": dibayar di baris pertama, "/ tagihan" di baris kedua (mis. "Rp 1.500.000" lalu
     * "/ Rp 4.500.000"), dengan badge "Sisa Rp X" untuk pesanan yang baru membayar sebagian (paid_dp). Satu baris
     * "Rp X / Rp Y" selebar ~210px dan, bersama tombol Aksi, membuat tabel lebih lebar dari kartunya pada layar 1280px
     * sehingga kolom Aksi terpotong; dua baris cukup ~110px. Hanya angka yang dicetak (diformat server), jadi tidak ada
     * isian pengguna di HTML ini. Spasi antar-<div> disengaja supaya teks tanpa tag tetap terbaca "Rp X / Rp Y".
     */
    private static function kolomPembayaran(PesanProgram $row): string
    {
        if ($row->payment_type === MidtransPaymentService::PAYMENT_TYPE_FREE) {
            return '<span class="text-muted">Gratis</span>';
        }

        $angka = PanelPembayaran::angkaDaftar($row);
        $html = '<div class="text-nowrap">'.Rupiah::format($angka['dibayar']).'</div> ';
        $html .= '<div class="text-nowrap text-muted">/ '.Rupiah::format($angka['tagihan']);

        if ($angka['perkiraan']) {
            $html .= ' <span title="Pesanan lama yang belum dimigrasi ke riwayat pembayaran; angka dihitung dari data lama.">*</span>';
        }

        $html .= '</div>';

        if (in_array($row->status, [MidtransPaymentService::STATUS_PAID_DP, 'dp'], true) && $angka['sisa'] > 0) {
            $html .= ' <span class="badge bg-warning text-dark">Sisa '.Rupiah::format($angka['sisa']).'</span>';
        }

        return $html;
    }

    /**
     * Kolom Aksi: Lihat dan Ubah tetap tombol ikon; aksi sekunder (Export ke Peserta, Jadikan Alumni, Hapus) masuk satu
     * dropdown. Lima tombol ikon sebaris memakai ~190px dan, pada layar 1280px (sidebar terbuka), memaksa kontainer tabel
     * bergulir sehingga Hapus/Export/Alumni terpotong. Kelas dan atribut pemicunya (export-to-peserta, promote-to-alumni,
     * deletePost, data-id, data-peringatan-hapus) dipertahankan agar skrip halaman daftar tidak berubah.
     *
     * Strategi popper "fixed" wajib: menu absolut di dalam .table-responsive (overflow) terpotong atau memunculkan
     * gulir vertikal pada baris terakhir, sedangkan menu fixed keluar dari pemotongan itu. Rata-kanan lewat placement
     * bottom-end, BUKAN kelas dropdown-menu-end: kelas itu memberi right:0 sehingga menu fixed yang belum diposisikan
     * membentang selebar layar, Popper mengukur lebar 1280px dan menaruh menu menempel di tepi layar (64px di luar tombol)
     * sampai ada gulir berikutnya; tanpa kelas itu menu langsung rata dengan sisi kanan tombol.
     */
    private static function kolomAksi(PesanProgram $row): HtmlString
    {
        $id = (int) $row->id;
        $menu = '<li><a href="#" class="dropdown-item export-to-peserta" data-id="'.$id.'"><i class="bi bi-person-plus me-2"></i>Export ke Peserta</a></li>';

        if ($row->is_alumni) {
            $menu .= '<li><span class="dropdown-item-text text-success"><i class="bi bi-mortarboard-fill me-2"></i>Sudah Alumni</span></li>';
        } elseif (in_array($row->status, ['paid_full', 'paid_dp'])) {
            // Hanya untuk pesanan yang sudah membayar
            $menu .= '<li><a href="#" class="dropdown-item promote-to-alumni" data-id="'.$id.'"><i class="bi bi-mortarboard me-2"></i>Jadikan Alumni</a></li>';
        }

        // Tombol hapus hanya untuk super-admin
        if (auth()->user()->hasRole('super-admin')) {
            // Pesanan yang sudah menerima uang: peringatan (uang tetap di omzet, refund dulu) ikut ke dialog konfirmasi.
            $peringatanHapus = PanelPembayaran::teksPeringatanHapus((int) $row->total_dibayar);
            // Pesanan tanpa uang: tanpa atribut peringatan, seperti semula.
            $atributPeringatan = $peringatanHapus === null
                ? ''
                : ' data-hapus-id="'.$id.'" data-peringatan-hapus="'.e($peringatanHapus).'"';
            $menu .= '<li><hr class="dropdown-divider"></li>';
            $menu .= '<li><a href="#" class="dropdown-item text-danger"'.$atributPeringatan.' onclick="deletePost('.$id.')"><i class="bi bi-trash me-2"></i>Hapus</a></li>';
        }

        return new HtmlString('
                <div class="btn-group" role="group" aria-label="Actions">
                    <a href="'.route('admin.pesan-program.show', $id).'" class="btn icon btn-primary"><i class="bi bi-eye"></i></a>
                    <a href="'.route('admin.pesan-program.edit', $id).'" class="btn icon btn-warning"><i class="bi bi-pencil"></i></a>
                    <div class="btn-group" role="group">
                        <button type="button" class="btn icon btn-secondary" data-bs-toggle="dropdown" data-bs-popper-config=\'{"strategy":"fixed","placement":"bottom-end"}\' aria-expanded="false" aria-label="Aksi lainnya" title="Aksi lainnya"><i class="bi bi-three-dots-vertical"></i></button>
                        <ul class="dropdown-menu">'.$menu.'</ul>
                    </div>
                </div>');
    }

    /** Penanda pendaftar manual di kolom status (warna tema Mazer: bg-dark di tema ini nyaris putih, tidak terbaca). Teks statis (tidak memuat isian pengguna), jadi aman sebagai HTML mentah. */
    private const BADGE_MANUAL = '<span class="badge bg-light-primary text-primary border border-primary" title="Pendaftar manual: diinput admin, tanpa Midtrans">Manual</span>';

    /** Badge status pesanan (logika lama, tidak berubah). */
    private static function badgeStatus(PesanProgram $data): string
    {
        $dataCreatedAt = $data->created_at;
        if ($data->status == 'canceled') {
            return '<span class="badge bg-danger">canceled</span>';
        } elseif (($dataCreatedAt->diffInDays(Carbon::now()) >= 1 && $data->status == 'process_dp') || ($dataCreatedAt->diffInDays(Carbon::now()) >= 1 && $data->status == 'process_full')) {
            return '<span class="badge text-bg-warning">need action</span>';
        } elseif ($data->status == 'paid_dp' || $data->status == 'dp') {
            return '<span class="badge bg-primary">paid dp</span>';
        } elseif ($data->status == 'paid_full' || $data->status == 'full') {
            return '<span class="badge bg-success">paid full</span>';
        } else {
            return '<span class="badge text-bg-warning">pending</span>';
        }
    }

    /**
     * Build the DataTable response, scoped by webinar/PBK filter.
     */
    public function response(bool $isWebinar)
    {
        $query = PesanProgram::with(['program.schedules', 'schedule'])->select('pesan_programs.*');

        // Kolom dan filter "FMS" (sinkron invoice otomatis) hanya ada bila integrasinya menyala; dengan bawaan (mati) tidak ada
        // query tambahan sama sekali. Relasi di-eager-load dengan kolom seperlunya (lazy loading dilarang, dan satu baris satu
        // query = N+1): satu query untuk seluruh halaman, tanpa payload.
        $fmsTampil = FmsTampilan::terlihat();

        if ($fmsTampil) {
            $query->with(['fmsOutbox' => fn ($q) => $q->select(['id', 'pesan_program_id', 'status_sinkron', 'status_email', 'alasan'])]);
        }

        // Scope by Webinar or PBK category
        $webinarCategoryId = self::WEBINAR_CATEGORY_ID;
        if ($isWebinar) {
            $query->whereHas('program', function ($q) use ($webinarCategoryId) {
                $q->where('category_id', $webinarCategoryId);
            });
        } else {
            // PBK = semua yang BUKAN webinar: program berkategori lain, tanpa kategori,
            // atau programnya sudah tidak ada. (Setara dengan "tidak punya program
            // berkategori webinar", tetapi hanya satu subquery sehingga ringan di tabel besar.)
            $query->whereDoesntHave('program', function ($q) use ($webinarCategoryId) {
                $q->where('category_id', $webinarCategoryId);
            });
        }

        // Filter by LMS type
        if (request()->filled('lms_type')) {
            $lmsType = request()->input('lms_type');
            if ($lmsType === 'lms') {
                $query->whereHas('program', function ($q) {
                    $q->whereNotNull('lms_course_id');
                });
            } elseif ($lmsType === 'non_lms') {
                $query->whereHas('program', function ($q) {
                    $q->whereNull('lms_course_id');
                });
            }
        }

        // Filter "Ada sisa tagihan" (?ada_sisa=1; kartu Piutang DP di dasbor menautkan ke sini). Definisinya satu:
        // PesanProgram::scopeAdaSisaTagihan.
        if (request()->boolean('ada_sisa')) {
            $query->adaSisaTagihan();
        }

        // Filter sumber (?sumber=online|manual): online = Midtrans (termasuk gratis dan data lama), manual = diinput admin.
        // Nilai lain = semua. Kartu "Belum bayar (manual)" di dasbor memakainya bersama ?belum_bayar=1.
        $sumber = request()->input('sumber');
        if ($sumber === 'manual') {
            $query->manual();
        } elseif ($sumber === 'online') {
            $query->online();
        }

        // Filter "Belum bayar" (?belum_bayar=1): status process_*; definisi sama dengan kartu di dasbor.
        if (request()->boolean('belum_bayar')) {
            $query->whereIn('pesan_programs.status', MidtransPaymentService::PENDING_STATUSES);
        }

        // Filter status FMS (?fms=perlu_tindakan|mencoba_lagi|menunggu|terkirim), pola yang sama dengan ?ada_sisa=1. Perlu tindakan
        // = FmsOutbox::scopePerluTindakan (definisi yang sama dengan halaman Sinkron FMS dan badge sidebar). Nilai lain diabaikan.
        $fms = request()->input('fms');
        if ($fmsTampil && is_string($fms) && array_key_exists($fms, FmsTampilan::FILTER)) {
            $query->whereHas('fmsOutbox', function ($q) use ($fms) {
                match ($fms) {
                    'perlu_tindakan' => $q->perluTindakan(),
                    'mencoba_lagi' => $q->where('status_sinkron', FmsOutbox::FAILED_RETRYABLE),
                    'menunggu' => $q->whereIn('status_sinkron', [FmsOutbox::PENDING, FmsOutbox::SENDING]),
                    default => $q->where('status_sinkron', FmsOutbox::SENT),
                };
            });
        }

        // Paging, pencarian, dan sorting dikerjakan di SQL (LIMIT/OFFSET), bukan di PHP.
        return datatables()->eloquent($query)
            ->addIndexColumn()
            // No. bukan kolom tabel: jangan ikut dicari di SQL
            ->blacklist(['DT_RowIndex'])
            // Pencarian program.title lewat relasi (termasuk program yang sudah dihapus/soft delete)
            ->filterColumn('program.title', function ($q, $keyword) {
                $q->whereHas('program', function ($p) use ($keyword) {
                    $p->where('title', 'like', '%'.$keyword.'%');
                });
            })
            ->order(function ($q) {
                DataTableOrder::apply($q, [
                    'nama' => 'pesan_programs.nama $1',
                    'created_at' => 'pesan_programs.created_at $1',
                    'status' => 'pesan_programs.status $1',
                    // Subquery (bukan join) agar program yang di-soft-delete tetap bisa diurutkan
                    'program.title' => function ($q, $dir) {
                        $q->orderBy(
                            Program::withTrashed()->select('title')->whereColumn('programs.id', 'pesan_programs.id_program')->limit(1),
                            $dir
                        );
                    },
                ], 'pesan_programs.created_at desc, pesan_programs.id desc'); // terbaru di atas
            })
            ->editColumn('program.title', function ($data) {
                return $data->program ? e($data->program->title) : '<span class="text-muted">(Program terhapus)</span>';
            })
            ->addColumn('jadwal', function ($data) {
                if ($data->schedule) {
                    $start = \Carbon\Carbon::parse($data->schedule->start_time)->translatedFormat('d M Y');
                    $end = \Carbon\Carbon::parse($data->schedule->end_time)->translatedFormat('d M Y');

                    return '<span class="badge bg-info text-dark">'.$start.' - '.$end.'</span>';
                }

                return '<span class="text-muted">-</span>';
            })
            ->addColumn('tipe_lms', function ($data) {
                if ($data->program && $data->program->lms_course_id) {
                    return '<span class="badge bg-primary">LMS</span>';
                }

                return '<span class="badge bg-secondary">Non-LMS</span>';
            })
            // Dibayar / Tagihan dari kolom total_* (tanpa query per baris); pesanan lama yang belum di-backfill dihitung
            // dari program yang sudah di-eager-load. Bukan kolom tabel: tidak dicari dan tidak diurutkan.
            ->addColumn('pembayaran', fn (PesanProgram $row) => self::kolomPembayaran($row))
            // Lencana FMS dari relasi yang sudah di-eager-load (bukan kolom tabel: tidak dicari dan tidak diurutkan). HTML hanya
            // dari konstanta dan kode alasan yang sudah dibersihkan, tetap di-escape di FmsTampilan.
            ->addColumn('fms', fn (PesanProgram $row) => $fmsTampil ? FmsTampilan::lencanaDaftar($row) : '')
            ->rawColumns(['created_at', 'status', 'program.title', 'jadwal', 'tipe_lms', 'pembayaran', 'fms'])
            ->editColumn('created_at', function ($data) {
                return date('d-m-Y', strtotime($data->created_at));
            })
            ->editColumn('status', function ($data) {
                // Pesanan manual (diinput admin, tanpa Midtrans) diberi penanda "Manual" di samping badge statusnya.
                return self::badgeStatus($data).($data->isManual() ? self::BADGE_MANUAL : '');
            })
            ->addColumn('action', fn (PesanProgram $row) => self::kolomAksi($row))
            ->make(true);
    }
}
