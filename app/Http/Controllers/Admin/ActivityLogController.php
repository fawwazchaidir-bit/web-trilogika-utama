<?php

namespace App\Http\Controllers\Admin;

use App\Actions\Checkout\CreateManualRegistration;
use App\Http\Controllers\Controller;
use App\Models\Certificate;
use App\Models\ESertif;
use App\Models\FmsOutbox;
use App\Models\PembayaranPesanan;
use App\Models\PesanProgram;
use App\Models\Program;
use App\Models\PromoCode;
use App\Models\ReferralCode;
use App\Models\SertifikatKompetensi;
use App\Models\Setting;
use App\Models\Surat;
use App\Models\User;
use App\Services\Fms\FmsPenanganan;
use App\Services\Payment\PembayaranService;
use App\Support\AuditLog;
use App\Support\DataTableOrder;
use Carbon\Carbon;
use Illuminate\Database\Eloquent\Relations\MorphTo;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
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
        'login', 'logout', 'login_gagal', 'login_gagal_ditekan', 'login_terkunci', 'login_ditolak_suspend', 'password_direset',
        'created', 'updated', 'deleted', 'restored',
        'user_dibuat', 'user_dihapus', 'role_diubah', 'password_diganti_admin',
        'undangan_dikirim', 'undangan_gagal_dikirim', 'undangan_link_disalin', 'undangan_diterima',
        'akun_disuspend', 'akun_diaktifkan',
        'sertifikat_dipublish', 'surat_dipublish', 'export_data', 'pesanan_batal_massal', 'fitur_modul_diubah',
        'reset_password_dikirim', 'reset_password_gagal_dikirim', 'reset_password_link_disalin',
        'reset_password_alumni', 'reset_password_lms', 'enroll_lms',
        // Riwayat pembayaran (PembayaranService::EVENTS)
        'pembayaran_dicatat', 'pembayaran_dibatalkan', 'pembayaran_refund', 'pembayaran_anggap_lunas',
        'pembayaran_bukan_pelunasan', 'pembayaran_dikoreksi', 'pembayaran_dikonfirmasi', 'pembayaran_backfill',
        'status_pesanan_diturunkan', 'pesanan_dibatalkan', 'pembayaran_midtrans_perlu_ditinjau',
        // Pendaftar manual (CreateManualRegistration::EVENT_DIBUAT)
        'pendaftar_manual_dibuat',
        // Tindakan admin pada sinkron FMS (FmsPenanganan::EVENTS)
        'fms_kirim_ulang', 'fms_payload_dibangun_ulang', 'fms_ditandai_selesai', 'fms_email_dikirim_ulang', 'fms_email_peserta_diperbaiki',
    ];

    /**
     * Label terbaca untuk event riwayat pembayaran dan beberapa event lain (dropdown filter dan kolom Event). Hanya
     * tampilan: nilai event di database, di filter, dan di respons DataTables tetap kunci aslinya; event tanpa label
     * tampil apa adanya. Setiap event PembayaranService::EVENTS wajib punya label (dijaga tes).
     */
    public const EVENT_LABEL = [
        // Tombol ON/OFF modul (FiturModul::atur): properti modul, aktif, alasan. Di awal daftar supaya tidak berbenturan
        // dengan label event baru yang ditambahkan di akhir oleh perubahan lain.
        'fitur_modul_diubah' => 'Fitur modul dinyalakan atau dimatikan',
        PembayaranService::EVENT_DICATAT => 'Pembayaran dicatat',
        PembayaranService::EVENT_DIBATALKAN => 'Pembayaran dibatalkan (void)',
        PembayaranService::EVENT_REFUND => 'Refund dicatat',
        PembayaranService::EVENT_ANGGAP_LUNAS => 'Sisa tagihan dianggap lunas',
        PembayaranService::EVENT_BUKAN_PELUNASAN => 'Pelunasan keliru dibuang (harga program naik)',
        PembayaranService::EVENT_DIKOREKSI => 'Pembayaran dikoreksi',
        PembayaranService::EVENT_DIKONFIRMASI => 'Rekonsiliasi dikonfirmasi',
        PembayaranService::EVENT_BACKFILL => 'Backfill riwayat pembayaran',
        PembayaranService::EVENT_STATUS_DITURUNKAN => 'Status pesanan diturunkan',
        PembayaranService::EVENT_PESANAN_DIBATALKAN => 'Pesanan dibatalkan',
        PembayaranService::EVENT_MIDTRANS_PERLU_DITINJAU => 'Uang Midtrans perlu ditinjau',
        CreateManualRegistration::EVENT_DIBUAT => 'Pendaftar manual dibuat',
        FmsPenanganan::EVENT_KIRIM_ULANG => 'Sinkron FMS dikirim ulang',
        FmsPenanganan::EVENT_PAYLOAD_DIBANGUN_ULANG => 'Data sinkron FMS dibangun ulang',
        FmsPenanganan::EVENT_DITANDAI_SELESAI => 'Sinkron FMS ditandai ditangani manual',
        FmsPenanganan::EVENT_EMAIL_DIKIRIM_ULANG => 'Email invoice FMS dikirim ulang',
        FmsPenanganan::EVENT_EMAIL_PESERTA_DIPERBAIKI => 'Email peserta diperbaiki',
    ];

    /**
     * Satu-satunya kunci yang boleh dikirim ke browser untuk tiap baris (sama dengan kolom tabel di view).
     * Yajra menyerialisasi seluruh baris Activity beserta relasi yang di-eager-load (subject/causer berisi SEMUA kolom
     * modelnya: nilai Setting, alamat KTP, no. HP, snap token, ...), jadi keluaran HARUS dibatasi lewat daftar ini.
     * (DT_RowIndex ditambahkan Yajra sendiri setelah only(), jadi tidak perlu disebut di sini.)
     */
    private const RESPONSE_COLUMNS = ['created_at', 'pelaku', 'jenis', 'event', 'objek', 'ip_address', 'detail'];

    /**
     * Kolom model yang boleh dibaca untuk label objek, per model; hanya kolom ini (plus id) yang di-select, bukan seluruh
     * model. Daftar kosong = tanpa label, hanya "Kelas #id" (PesanProgram memuat data pribadi pendaftar). Setiap model
     * yang bisa menjadi subject log sebaiknya terdaftar di sini; yang tidak terdaftar tetap tidak dikirim ke browser
     * (dijaga only()), tetapi dimuat penuh di server.
     *
     * @var array<class-string, list<string>>
     */
    private const SUBJECT_LABEL_COLUMNS = [
        User::class => ['name', 'email'],
        Program::class => ['title'],
        PromoCode::class => ['name', 'code'],
        ReferralCode::class => ['code'],
        SertifikatKompetensi::class => ['no_sertifikat'],
        ESertif::class => ['no_sertifikat'],
        Certificate::class => ['certificate_number'],
        Setting::class => ['key'],
        PesanProgram::class => [],
        PembayaranPesanan::class => [],
        // Baris outbox FMS memuat payload berisi data pribadi: hanya "FmsOutbox #id", tanpa kolom label.
        FmsOutbox::class => [],
        Surat::class => [],
    ];

    public function index(Request $request)
    {
        if ($request->ajax()) {
            return $this->data($request);
        }

        return view('admin.activity-log.index', [
            'logNames' => self::LOG_NAMES,
            'events' => self::EVENTS,
            'eventLabel' => self::EVENT_LABEL,
        ]);
    }

    private function data(Request $request)
    {
        $query = Activity::query()
            ->with([
                'causer' => fn (MorphTo $relation) => $relation->constrain([User::class => fn ($q) => $q->select(['id', 'name', 'email'])]),
                'subject' => fn (MorphTo $relation) => $relation->constrain($this->subjectConstraints()),
            ])
            ->select('activity_log.*');

        $response = datatables()->eloquent($query)
            // Whitelist (bukan blacklist): hanya kolom yang tampil yang boleh dicari lewat kotak pencarian.
            // 'description' tidak tampil di tabel, jadi tidak boleh bisa dicari (tidak ada jalan mengintip isinya).
            ->whitelist(['event', 'log_name', 'ip_address'])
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
            // Properties disamarkan lagi saat dibaca: baris lama atau pemanggil yang ceroboh tidak boleh membocorkan PII.
            ->addColumn('detail', fn ($row) => json_encode([
                'event' => $row->event,
                'description' => $row->description,
                'properties' => $this->maskedProperties($row),
                'user_agent' => $row->user_agent,
            ], JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT))
            ->rawColumns(['pelaku', 'detail'])
            // Pagar terakhir: apa pun yang tidak ada di daftar ini (subject, causer, properties, id, ...) tidak dikirim.
            ->only(self::RESPONSE_COLUMNS)
            ->make(true);

        // Mode debug Yajra menambah SQL beserta binding dan seluruh input request ke respons; tidak untuk halaman ini.
        if ($response instanceof JsonResponse) {
            $payload = $response->getData(true);
            unset($payload['queries'], $payload['input']);
            $response->setData($payload);
        }

        return $response;
    }

    /**
     * Properties untuk ditampilkan: kunci sensitif disamarkan, dan untuk log Setting, value hanya tampil bila kunci
     * Setting-nya ada di daftar putih (sama dengan sisi tulis). Sisi tulis saja tidak cukup: baris dari versi awal fitur
     * ini (yang mencatat value polos) atau yang disisipkan langsung ke tabel sudah ada di database. Kunci Setting
     * diambil dari subject (hanya kolom id + key yang dimuat) karena log yang hanya mengubah value tidak memuat kunci.
     *
     * @return array<string, mixed>
     */
    private function maskedProperties(Activity $row): array
    {
        $properties = AuditLog::mask($row->properties?->toArray() ?? []);

        if ($row->subject_type === Setting::class) {
            $properties = AuditLog::maskSettingValues($properties, [$row->subject?->key]);
        }

        return $properties;
    }

    /** Subject hanya dimuat dengan id + kolom label (lihat SUBJECT_LABEL_COLUMNS). */
    private function subjectConstraints(): array
    {
        $constraints = [];

        foreach (self::SUBJECT_LABEL_COLUMNS as $class => $columns) {
            $constraints[$class] = fn ($q) => $q->select(array_merge(['id'], $columns));
        }

        return $constraints;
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
        $columns = self::SUBJECT_LABEL_COLUMNS[$row->subject_type] ?? [];

        // Model tanpa kolom label (mis. PesanProgram: data pribadi) sengaja hanya "Kelas #id".
        if ($columns === []) {
            return $name;
        }

        $subject = $row->subject;
        $properties = AuditLog::mask($row->properties?->toArray() ?? []);
        // Aksi seperti user_dihapus menyimpan nama di properties sebagai 'nama' (dicoba sebelum email).
        $fallbackColumns = $row->subject_type === User::class ? ['name', 'nama', 'email'] : $columns;

        $label = null;
        foreach ($columns as $column) {
            $label = $subject?->{$column};
            if (filled($label)) {
                break;
            }
        }

        if (blank($label)) {
            foreach ($fallbackColumns as $column) {
                $label = $properties['attributes'][$column] ?? $properties['old'][$column] ?? $properties[$column] ?? null;
                if (is_string($label) && $label !== '') {
                    break;
                }
            }
        }

        return is_string($label) && $label !== '' ? $name.' · '.Str::limit($label, 80) : $name;
    }
}
