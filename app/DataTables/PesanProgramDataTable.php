<?php

namespace App\DataTables;

use App\Models\PesanProgram;
use App\Models\Program;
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
     * Isi kolom "Dibayar / Tagihan", mis. "Rp 1.500.000 / Rp 4.500.000", dengan badge "Sisa Rp X" untuk pesanan yang baru
     * membayar sebagian (paid_dp). Hanya angka yang dicetak (diformat server), jadi tidak ada isian pengguna di HTML ini.
     */
    private static function kolomPembayaran(PesanProgram $row): string
    {
        if ($row->payment_type === MidtransPaymentService::PAYMENT_TYPE_FREE) {
            return '<span class="text-muted">Gratis</span>';
        }

        $angka = PanelPembayaran::angkaDaftar($row);
        $html = '<div class="text-nowrap">'.Rupiah::format($angka['dibayar']).' / '.Rupiah::format($angka['tagihan']);

        if ($angka['perkiraan']) {
            $html .= ' <span class="text-muted" title="Pesanan lama yang belum dimigrasi ke riwayat pembayaran; angka dihitung dari data lama.">*</span>';
        }

        $html .= '</div>';

        if (in_array($row->status, [MidtransPaymentService::STATUS_PAID_DP, 'dp'], true) && $angka['sisa'] > 0) {
            $html .= '<span class="badge bg-warning text-dark">Sisa '.Rupiah::format($angka['sisa']).'</span>';
        }

        return $html;
    }

    /**
     * Build the DataTable response, scoped by webinar/PBK filter.
     */
    public function response(bool $isWebinar)
    {
        $query = PesanProgram::with(['program.schedules', 'schedule'])->select('pesan_programs.*');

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
            ->rawColumns(['created_at', 'status', 'program.title', 'jadwal', 'tipe_lms', 'pembayaran'])
            ->editColumn('created_at', function ($data) {
                return date('d-m-Y', strtotime($data->created_at));
            })
            ->editColumn('status', function ($data) {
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
            })
            ->addColumn('action', function ($row) {
                $button = '
                <div class="btn-group" role="group" aria-label="Actions">
                    <a href="'.route('admin.pesan-program.show', $row->id).'" class="btn icon btn-primary"><i class="bi bi-eye"></i></a>
                    <a href="'.route('admin.pesan-program.edit', $row->id).'" class="btn icon btn-warning"><i class="bi bi-pencil"></i></a>';

                // Tombol delete hanya untuk super-admin
                if (auth()->user()->hasRole('super-admin')) {
                    // Pesanan yang sudah menerima uang: peringatan (uang tetap di omzet, refund dulu) ikut ke dialog konfirmasi.
                    $peringatanHapus = PanelPembayaran::teksPeringatanHapus((int) $row->total_dibayar);
                    // Pesanan tanpa uang: HTML tombol tetap persis seperti semula.
                    $atributPeringatan = $peringatanHapus === null
                        ? ''
                        : ' data-hapus-id="'.$row->id.'" data-peringatan-hapus="'.e($peringatanHapus).'"';
                    $button .= '<a href="#" class="btn icon btn-danger"'.$atributPeringatan.' onclick="deletePost('.$row->id.')"><i class="bi bi-trash"></i></a>';
                }

                $button .= '<a href="#" class="btn icon btn-info export-to-peserta" data-id="'.$row->id.'" title="Export to Peserta"><i class="bi bi-person-plus"></i></a>';

                // Alumni promotion button
                if ($row->is_alumni) {
                    $button .= '<span class="btn icon btn-success" title="Sudah Alumni"><i class="bi bi-mortarboard-fill"></i></span>';
                } else {
                    // Only show for paid users
                    if (in_array($row->status, ['paid_full', 'paid_dp'])) {
                        $button .= '<a href="#" class="btn icon btn-outline-success promote-to-alumni" data-id="'.$row->id.'" title="Jadikan Alumni"><i class="bi bi-mortarboard"></i></a>';
                    }
                }

                $button .= '</div>';

                return new HtmlString($button);
            })
            ->make(true);
    }
}
