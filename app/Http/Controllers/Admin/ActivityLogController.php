<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\User;
use App\Support\DataTableOrder;
use Carbon\Carbon;
use Illuminate\Http\Request;
use Spatie\Activitylog\Models\Activity;

/**
 * Halaman Log Aktivitas (khusus super-admin, hanya-baca).
 * Tidak ada aksi ubah/hapus: log tidak boleh dihapus dari UI. Pembersihan hanya lewat retensi terjadwal.
 */
class ActivityLogController extends Controller
{
    /** Jenis log yang boleh difilter. */
    public const LOG_NAMES = ['auth' => 'Otentikasi', 'admin' => 'Aksi admin', 'data' => 'Perubahan data'];

    /** Event yang dikenal, untuk dropdown filter (event lain tetap tercatat dan tampil). */
    public const EVENTS = [
        'login', 'logout', 'login_gagal', 'login_terkunci', 'login_ditolak_suspend', 'password_direset',
        'created', 'updated', 'deleted', 'restored',
        'user_dibuat', 'user_dihapus', 'role_diubah', 'password_diganti_admin',
        'undangan_dikirim', 'undangan_gagal_dikirim', 'undangan_link_disalin', 'undangan_diterima',
        'akun_disuspend', 'akun_diaktifkan',
        'sertifikat_dipublish', 'surat_dipublish', 'export_data',
        'reset_password_dikirim', 'reset_password_gagal_dikirim', 'reset_password_link_disalin',
        'reset_password_alumni', 'reset_password_lms',
    ];

    public function index(Request $request)
    {
        if ($request->ajax()) {
            return $this->data($request);
        }

        return view('admin.activity-log.index', [
            'logNames' => self::LOG_NAMES,
            'events' => self::EVENTS,
        ]);
    }

    private function data(Request $request)
    {
        $query = Activity::query()->with(['causer', 'subject'])->select('activity_log.*');

        return datatables()->eloquent($query)
            // Whitelist (bukan blacklist): hanya kolom yang tampil yang boleh dicari lewat kotak pencarian.
            ->whitelist(['description', 'event', 'log_name', 'ip_address'])
            ->filter(function ($q) use ($request) {
                $this->applyFilters($q, $request);
            }, true)
            ->order(function ($q) {
                DataTableOrder::apply($q, [
                    'created_at' => 'activity_log.created_at $1',
                    'log_name' => 'activity_log.log_name $1',
                    'event' => 'activity_log.event $1',
                    'ip_address' => 'activity_log.ip_address $1',
                ], 'activity_log.created_at desc, activity_log.id desc');
            })
            ->addIndexColumn()
            ->editColumn('created_at', fn ($row) => $row->created_at?->timezone('Asia/Jakarta')->format('d M Y H:i:s'))
            ->addColumn('pelaku', function ($row) {
                $causer = $row->causer;

                return $causer instanceof User
                    ? e($causer->name).'<br><small class="text-muted">'.e($causer->email).'</small>'
                    : '<span class="text-muted">Sistem / tamu</span>';
            })
            ->addColumn('jenis', fn ($row) => self::LOG_NAMES[$row->log_name] ?? (string) $row->log_name)
            ->addColumn('objek', fn ($row) => $this->subjectLabel($row))
            // 'detail' dipakai skrip halaman sebagai JSON (JSON.parse), lalu ditampilkan lewat .text(); karena itu
            // kolom ini raw (tidak di-escape HTML). 'pelaku' raw karena memuat <br>, dan isinya sudah di-escape manual.
            ->addColumn('detail', fn ($row) => json_encode([
                'event' => $row->event,
                'description' => $row->description,
                'properties' => $row->properties,
                'user_agent' => $row->user_agent,
            ], JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT))
            ->rawColumns(['pelaku', 'detail'])
            ->make(true);
    }

    private function applyFilters($q, Request $request): void
    {
        $from = $this->date($request->input('date_from'));
        $to = $this->date($request->input('date_to'));
        if ($from) {
            $q->where('activity_log.created_at', '>=', $from->startOfDay());
        }
        if ($to) {
            $q->where('activity_log.created_at', '<=', $to->endOfDay());
        }

        $log = (string) $request->input('log_name');
        if (array_key_exists($log, self::LOG_NAMES)) {
            $q->where('activity_log.log_name', $log);
        }

        $event = trim((string) $request->input('event'));
        if ($event !== '' && mb_strlen($event) <= 100) {
            $q->where('activity_log.event', $event);
        }

        $causer = trim((string) $request->input('causer'));
        if ($causer !== '') {
            $like = '%'.addcslashes(mb_substr($causer, 0, 100), '%_\\').'%';
            $ids = User::where('name', 'like', $like)->orWhere('email', 'like', $like)->pluck('id');
            $q->where('activity_log.causer_type', User::class)->whereIn('activity_log.causer_id', $ids);
        }
    }

    private function date(mixed $value): ?Carbon
    {
        if (! is_string($value) || ! preg_match('/^\d{4}-\d{2}-\d{2}$/', $value)) {
            return null;
        }

        try {
            return Carbon::createFromFormat('Y-m-d', $value, 'Asia/Jakarta');
        } catch (\Throwable) {
            return null;
        }
    }

    /** "Program #12 · Pelatihan K3", dengan cadangan dari isi log bila objeknya sudah dihapus. */
    private function subjectLabel(Activity $row): string
    {
        if (! $row->subject_type) {
            return '-';
        }

        $name = class_basename($row->subject_type).' #'.$row->subject_id;
        $subject = $row->subject;
        $attributes = $row->properties['attributes'] ?? $row->properties['old'] ?? [];

        $label = $subject?->title ?? $subject?->name ?? $subject?->email
            ?? $attributes['title'] ?? $attributes['name'] ?? $attributes['email'] ?? $row->properties['email'] ?? null;

        return $label ? $name.' · '.$label : $name;
    }
}
