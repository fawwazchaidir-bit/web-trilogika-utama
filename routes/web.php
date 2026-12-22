<?php

use App\Http\Controllers\ArticleController;
use App\Http\Controllers\ArticlePageController;
use App\Http\Controllers\CatalogController;
use App\Http\Controllers\MetaLeadController;
use App\Http\Controllers\Auth\SocialiteController;
use App\Http\Controllers\CardController;
use App\Http\Controllers\CheckoutController;
use App\Http\Controllers\DashboardController;
use App\Http\Controllers\DataSertifikasiController;
use App\Http\Controllers\FbMessageController;
use App\Http\Controllers\GuestController;
use App\Http\Controllers\IndoRegionController;
use App\Http\Controllers\PageController;
use App\Http\Controllers\PartnerController;
use App\Http\Controllers\RobotsController;
use App\Http\Controllers\SitemapController;
use App\Http\Controllers\Admin\PembayaranPesananController;
use App\Http\Controllers\Admin\FmsSinkronController;
use App\Http\Controllers\Admin\RekonsiliasiPembayaranController;
use App\Http\Controllers\PesanProgramController;
use App\Http\Controllers\PesertaController;
use App\Http\Controllers\PortofolioController;
use App\Http\Controllers\ProfileController;
use App\Http\Controllers\ProgramController;
use App\Http\Controllers\ProgramImageController;
use App\Http\Controllers\ProgramScheduleController;
use App\Http\Controllers\CategoryController;
use App\Http\Controllers\FbAdsController;

use App\Http\Controllers\SchemaController;
use App\Http\Controllers\UnitKompetensiController;
use App\Http\Controllers\UserController;
use App\Http\Controllers\TestimonialController;
use App\Http\Controllers\PromoCodeValidationController;
use App\Http\Controllers\ReferralCodeController;
use App\Http\Controllers\PromoCodeController;
use App\Http\Controllers\CashbackReportController;
use App\Http\Controllers\Admin\ActivityLogController;
use App\Http\Controllers\Admin\EnrollmentController;
use App\Http\Controllers\Admin\ModulController;
use App\Http\Controllers\Alumni\AlumniController;
use App\Http\Controllers\SuratController;
use App\Http\Controllers\SuratPublicController;


use App\Http\Controllers\ESertifController;
use App\Http\Controllers\SertifikatKompetensiController;
use App\Http\Controllers\SertifikatPublicController;

use Illuminate\Support\Facades\Route;



/*
|--------------------------------------------------------------------------
| Web Routes
|--------------------------------------------------------------------------
|
| Here is where you can register web routes for your application. These
| routes are loaded by the RouteServiceProvider and all of them will
| be assigned to the "web" middleware group. Make something great!
|
*/

Route::get('/', [PageController::class, 'home'])->name('page.home');
Route::get('/sitemap.xml', [SitemapController::class, 'index'])->name('seo.sitemap');
Route::get('/robots.txt', RobotsController::class)->name('seo.robots');
Route::view('/contact', 'guest.contact')->name('page.contact');
Route::get('/list_portofolio', [ArticlePageController::class, 'portofolios'])->name('page.list.portofolio');
Route::view('/privacy-policy', 'guest.privacy-policy')->name('page.privacy_policy');

Route::get('/programs', [CatalogController::class, 'index'])->name('page.programs');
Route::get('/category-program/{category}', [CatalogController::class, 'category'])->name('page.category.program');
Route::get('/articles', [ArticlePageController::class, 'articles'])->name('page.articles');
Route::view('/visi-misi', 'guest.visi-misi')->name('page.visi-misi');
Route::view('/history', 'guest.history')->name('page.history');
Route::view('/cara-daftar', 'guest.how-to-register')->name('page.how.to.register');
Route::view('/cara-bayar', 'guest.how-to-pay')->name('page.how.to.pay');
Route::view('/contoh-sertifikat', 'certificates.sample')->middleware('noindex')->name('certificate.sample');
Route::view('/profil-pimpinan', 'guest.profil-pimpinan')->name('page.profil-pimpinan');
Route::view('/kerja-sama', 'guest.kerja-sama')->name('page.kerja-sama');
Route::get('/kelas-alumni', [PageController::class, 'kelasAlumni'])->name('page.kelas-alumni');
Route::view('/profil-lembaga', 'guest.profil-lembaga')->name('page.profil-lembaga');

// route meta
Route::get('/meta/{link}', [MetaLeadController::class, 'show'])->middleware('noindex')->name('page.meta');
Route::post('/meta/sukses', [MetaLeadController::class, 'store'])->middleware(['noindex', 'throttle:public-form'])->name('meta.store');
// end

Route::get('/daftar/{link}', [CheckoutController::class, 'form'])->middleware('noindex')->name('mendaftar.program');
Route::post('/pesan-program/store', [CheckoutController::class, 'store'])->middleware(['noindex', 'throttle:public-form'])->name('pesan.program.store');
// Halaman bayar memuat nama dan nominal peserta: wajib noindex (privasi), bukan hanya SEO.
Route::get('/pay-program/{uuid}', [CheckoutController::class, 'pay'])->middleware('noindex')->name('pay.program');
// Dipanggil browser setelah popup Midtrans selesai. Endpoint ini TIDAK lagi
// mempercayai browser: server mengecek status langsung ke API Midtrans.
Route::post('/pay-success/{pesanProgram:uuid}', [CheckoutController::class, 'success'])
    ->middleware(['noindex', 'throttle:20,1'])
    ->name('pay.success');
Route::view('/payment-method', 'guest.payment_method')->middleware('noindex')->name('payment.method');
Route::get('/gallery', [ArticlePageController::class, 'gallery'])->name('page.gallery');
// API untuk validasi kode promo (publik, tanpa auth)
Route::post('/api/promo-code/validate', PromoCodeValidationController::class)->middleware('throttle:promo-check')->name('promo-code.validate');

// socialite auth
Route::get('auth/{provider}', [SocialiteController::class, 'redirectToProvider'])->middleware('noindex')->whereIn('provider', ['google']);
Route::get('auth/{provider}/callback', [SocialiteController::class, 'handleProvideCallback'])->middleware('noindex')->whereIn('provider', ['google']);

Route::get('/dashboard', [DashboardController::class, 'index'])->middleware(['noindex', 'auth', 'auth.session', 'verified'])->name('dashboard');

Route::middleware(['noindex', 'auth', 'auth.session'])->group(function () {
    Route::get('/profile', [ProfileController::class, 'edit'])->name('profile.edit');
    Route::patch('/profile', [ProfileController::class, 'update'])->name('profile.update');
    Route::delete('/profile', [ProfileController::class, 'destroy'])->name('profile.destroy');

    Route::get('/apl-01', [GuestController::class, 'index'])->name('apl-01.index');
    Route::get('/from-app', [GuestController::class, 'formApp'])->name('form.app');
    Route::post('/form-app', [GuestController::class, 'formAppStore'])->name('form.app.store');
    Route::patch('/form-app', [GuestController::class, 'formAppUpdate'])->name('form.app.update');

    Route::get('/bukti-persyaratan', [GuestController::class, 'buktiPersyaratan'])->name('bukti.persyaratan');
    Route::post('/bukti-persyaratan', [GuestController::class, 'buktiPersyaratanStore'])->name('bukti.persyaratan.store');
    Route::patch('/bukti-persyaratan', [GuestController::class, 'buktiPersyaratanUpdate'])->name('bukti.persyaratan.update');

    Route::get('/daftar-sertifikasi', [GuestController::class, 'allSertifikasi'])->name('all.sertifikasi');
    Route::get('/show-sertifikasi/{id}', [GuestController::class, 'showSertifikasi'])->name('show.sertifikasi');
    Route::post('/daftar-sertifikasi', [GuestController::class, 'daftarSertifikasi'])->name('daftar.sertifikasi');

    Route::post('/regence', [IndoRegionController::class, 'getRegencies'])->name('get_regencies');
    Route::post('/district', [IndoRegionController::class, 'getDistricts'])->name('get_districts');
    Route::post('/village', [IndoRegionController::class, 'getVillages'])->name('get_villages');
});

/*
|--------------------------------------------------------------------------
| Admin (/admin/*) — nama route: admin.<modul>.<aksi>
|--------------------------------------------------------------------------
| Satu grup: prefix /admin, middleware auth + role admin|super-admin.
| Urutan pendaftaran dipertahankan: route statis harus lebih dulu dari
| resource yang punya segmen {param} di posisi yang sama.
*/
Route::prefix('admin')->name('admin.')->middleware(['noindex', 'auth', 'auth.session', 'role:admin|super-admin'])->group(function () {
    Route::resource('card', CardController::class);

    // FilePond image upload for program content.
    // Harus didaftarkan SEBELUM resource program, kalau tidak
    // DELETE /admin/program/delete-content-image tertangkap destroy({program}).
    Route::post('program/upload-content-image', [ProgramImageController::class, 'upload'])->name('program.upload-content-image');
    Route::delete('program/delete-content-image', [ProgramImageController::class, 'delete'])->name('program.delete-content-image');

    Route::resource('program', ProgramController::class);

    // Categories Management
    Route::resource('categories', CategoryController::class)->except(['show']);

    // Program Schedules Management (separated UI)
    Route::get('program/{program}/schedules', [ProgramScheduleController::class, 'index'])->name('program.schedules.index');
    Route::get('program/{program}/schedules/create', [ProgramScheduleController::class, 'create'])->name('program.schedules.create');
    Route::post('program/{program}/schedules', [ProgramScheduleController::class, 'store'])->name('program.schedules.store');
    Route::get('program-schedules/{schedule}/edit', [ProgramScheduleController::class, 'edit'])->name('program.schedules.edit');
    Route::patch('program-schedules/{schedule}', [ProgramScheduleController::class, 'update'])->name('program.schedules.update');
    Route::delete('program-schedules/{programSchedule}', [ProgramScheduleController::class, 'destroy'])->name('program.schedules.destroy');
    Route::get('program/{program}/json-schedules', [ProgramScheduleController::class, 'getSchedules'])->name('program.schedules.json');

    Route::resource('article', ArticleController::class);
    Route::resource('portofolio', PortofolioController::class);

    // Pendaftar program (resource ini sebelumnya terdaftar dua kali)
    Route::post('pesan-program/export', [PesanProgramController::class, 'export'])->name('pesan-program.export');
    Route::resource('pesan-program', PesanProgramController::class);
    Route::post('pesan-program/export-to-peserta/{pesanProgram}', [PesanProgramController::class, 'exportToPeserta'])->name('pesan-program.export-to-peserta');
    Route::post('pesan-program/promote-to-alumni/{pesanProgram}', [PesanProgramController::class, 'promoteToAlumni'])->name('pesan-program.promote-to-alumni');

    // Riwayat pembayaran pesanan (panel "Pembayaran" di detail pesanan). Semua penulisan lewat PembayaranService.
    // Catat pembayaran dan unduh bukti: admin + super-admin. Void, refund, anggap lunas: grup super-admin di bawah.
    Route::post('pesan-program/{pesanProgram}/pembayaran', [PembayaranPesananController::class, 'store'])->name('pesan-program.pembayaran.store');
    Route::get('pesan-program/{pesanProgram}/pembayaran/{pembayaran}/bukti', [PembayaranPesananController::class, 'bukti'])->name('pesan-program.pembayaran.bukti');

    // Sinkron FMS (invoice otomatis dari pembayaran Midtrans), menu Pembayaran > Sinkron FMS. Daftar "perlu tindakan", Kirim
    // ulang, dan Kirim ulang email: admin + super-admin. Bangun ulang, Tandai ditangani manual, dan Perbaiki email peserta:
    // grup super-admin di bawah. Semua penulisan lewat FmsPenanganan (wewenang diperiksa lagi di sana).
    Route::get('pembayaran/sinkron-fms', [FmsSinkronController::class, 'index'])->name('fms.index');
    Route::post('pembayaran/sinkron-fms/{fmsOutbox}/kirim-ulang', [FmsSinkronController::class, 'kirimUlang'])->name('fms.kirim-ulang');
    Route::post('pembayaran/sinkron-fms/{fmsOutbox}/email-ulang', [FmsSinkronController::class, 'emailUlang'])->name('fms.email-ulang');

    // Pendaftaran Webinar (halaman terpisah)
    Route::get('pesan-webinar', [PesanProgramController::class, 'webinarIndex'])->name('pesan-webinar.index');
    Route::post('pesan-webinar/export', [PesanProgramController::class, 'export'])->name('pesan-webinar.export');

    Route::resource('fbAds', FbAdsController::class);
    Route::resource('fbMessage', FbMessageController::class);
    Route::post('fbMessage/update-status/{id}', [FbMessageController::class, 'updateStatus'])->name('fbMessage.update-status');

    // SCHEMA
    Route::patch('schema-status/{schema}', [SchemaController::class, 'status'])->name('schema.status');
    Route::get('schema/get-schema', [SchemaController::class, 'getSchema'])->name('schema.get-schema');
    Route::resource('schema', SchemaController::class);
    // END SCHEMA

    Route::resource('data-sertifikasi', DataSertifikasiController::class);
    Route::patch('update_status_sertifikasi', [DataSertifikasiController::class, 'updateStatus'])->name('data-sertifikasi.update-status');
    Route::get('downloadPdf/{id}', [DataSertifikasiController::class, 'downloadPdf'])->name('data-sertifikasi.pdf');

    Route::get('unit-kompetensi/{schemaId}', [UnitKompetensiController::class, 'index'])->name('unit-kompetensi.index');
    Route::resource('unit-kompetensi', UnitKompetensiController::class)->except('index');

    Route::get('get-user', [UserController::class, 'getUsers'])->name('user.data');
    // Reset password oleh admin: super-admin untuk semua akun, admin biasa hanya alumni/guest (UserPolicy@resetPassword).
    Route::post('user/{user}/send-reset-link', [UserController::class, 'sendResetLink'])->middleware('throttle:10,1,user-reset-link')->name('user.send-reset-link');
    Route::post('user/{user}/copy-reset-link', [UserController::class, 'copyResetLink'])->middleware('throttle:10,1,user-reset-copy')->name('user.copy-reset-link');
    Route::resource('user', UserController::class);

    Route::resource('partner', PartnerController::class)->except(['show']);
    Route::resource('testimonial', TestimonialController::class)->except(['show']);

    // Peserta Management
    Route::resource('peserta', PesertaController::class)->except(['show']);

    // Kode Promo/Referral Management
    Route::resource('referral-code', ReferralCodeController::class)->except(['show']);
    Route::post('referral-code-config', [ReferralCodeController::class, 'updateConfiguration'])->name('referral-code.update-config');
    Route::get('referral-code-cashback-report', [CashbackReportController::class, 'legacyIndex'])->name('referral-code.cashback-report');
    Route::post('referral-code-toggle-transfer/{id}', [CashbackReportController::class, 'toggleTransferred'])->name('referral-code.toggle-transfer');
    Route::post('alumni-reset-password/{userId}', [ReferralCodeController::class, 'resetAlumniPassword'])->name('alumni.reset-password');

    // Kode Promo Management (Diskon)
    Route::resource('promo-code', PromoCodeController::class)->except(['show']);
    Route::post('promo-code/validate', [PromoCodeController::class, 'validateCode'])->name('promo-code.validate');

    // Laporan Cashback
    Route::get('cashback-report', [CashbackReportController::class, 'index'])->name('cashback-report.index');
    Route::get('cashback-report/summary-data', [CashbackReportController::class, 'summaryData'])->name('cashback-report.summary-data');
    Route::get('cashback-report/{referralCode}', [CashbackReportController::class, 'detail'])->name('cashback-report.detail');
    Route::get('cashback-report/{referralCode}/transactions-data', [CashbackReportController::class, 'transactionsData'])->name('cashback-report.transactions-data');
    Route::post('cashback-report/mark-transferred/{pesanProgram}', [CashbackReportController::class, 'markTransferred'])->name('cashback-report.mark-transferred');
    Route::post('cashback-report/{referralCode}/mark-all-transferred', [CashbackReportController::class, 'markAllTransferred'])->name('cashback-report.mark-all-transferred');

    // E-Sertifikat Management (CRUD - accessible by admin)
    Route::resource('esertif', ESertifController::class);
    Route::get('esertif/{id}/preview', [ESertifController::class, 'preview'])->name('esertif.preview');
    Route::get('esertif/{id}/download', [ESertifController::class, 'download'])->name('esertif.download');
    // Form bulk (GET esertif/bulk/create) tidak pernah dibuat view-nya dan tidak ada tautannya, jadi route-nya dihapus.
    Route::post('esertif/bulk/store', [ESertifController::class, 'bulkStore'])->name('esertif.bulk.store');

    // Sertifikat Kompetensi Management
    Route::get('sertifikat-kompetensi/settings', [SertifikatKompetensiController::class, 'getSettings'])->name('sertifikat-kompetensi.settings.get');
    Route::post('sertifikat-kompetensi/settings', [SertifikatKompetensiController::class, 'saveSettings'])->name('sertifikat-kompetensi.settings.save');
    Route::resource('sertifikat-kompetensi', SertifikatKompetensiController::class);
    Route::get('sertifikat-kompetensi/{id}/preview', [SertifikatKompetensiController::class, 'preview'])->name('sertifikat-kompetensi.preview');
    Route::get('sertifikat-kompetensi/{id}/download', [SertifikatKompetensiController::class, 'download'])->name('sertifikat-kompetensi.download');

    // LMS Enrollment Management
    Route::get('enrollment', [EnrollmentController::class, 'index'])->name('enrollment.index');
    Route::post('enrollment', [EnrollmentController::class, 'store'])->name('enrollment.store');
    Route::post('enrollment/reset-password', [EnrollmentController::class, 'resetPassword'])->name('enrollment.reset-password');

    // Surat Management (Admin & Super Admin can CRUD, but only Super Admin can Publish)
    // Tombol ON/OFF modul (FiturModul): nama dan URI route tidak berubah, hanya middleware fitur:surat.
    // Grup ubah lebih dulu: surat/create dan surat/check-nomor HARUS terdaftar sebelum surat/{surat} (grup arsip).
    // Ubah: ditolak untuk semua role saat nonaktif. (surat/{id}/publish ada di grup super-admin di bawah.)
    Route::middleware('fitur:surat')->group(function () {
        Route::post('surat/check-nomor', [SuratController::class, 'checkNomor'])->name('surat.check-nomor');
        Route::resource('surat', SuratController::class)->except(['index', 'show']);
    });
    // Arsip: saat nonaktif hanya super-admin yang lolos, baca-saja (request ditandai mode_arsip).
    Route::middleware('fitur:surat,arsip')->group(function () {
        Route::get('surat', [SuratController::class, 'index'])->name('surat.index');
        Route::get('surat/{surat}', [SuratController::class, 'show'])->name('surat.show');
        Route::get('surat/{id}/preview', [SuratController::class, 'preview'])->name('surat.preview');
        Route::get('surat/{id}/download', [SuratController::class, 'download'])->name('surat.download');
    });

    // Super Admin Only - ACC/Publish Sertifikat, publish surat, kelola role/suspend/undangan user
    Route::middleware('role:super-admin')->group(function () {
        Route::post('pesan-program/{pesanProgram}/pembayaran/refund', [PembayaranPesananController::class, 'refund'])->name('pesan-program.pembayaran.refund');
        Route::post('pesan-program/{pesanProgram}/pembayaran/anggap-lunas', [PembayaranPesananController::class, 'anggapLunas'])->name('pesan-program.pembayaran.anggap-lunas');
        Route::post('pesan-program/{pesanProgram}/pembayaran/{pembayaran}/batalkan', [PembayaranPesananController::class, 'batalkan'])->name('pesan-program.pembayaran.batalkan');
        // Rekonsiliasi hasil backfill (menu Pembayaran > Perlu Rekonsiliasi): konfirmasi atau koreksi tanggal/nominal
        Route::get('pembayaran/rekonsiliasi', [RekonsiliasiPembayaranController::class, 'index'])->name('pembayaran.rekonsiliasi.index');
        Route::post('pembayaran/rekonsiliasi/{pembayaran}/konfirmasi', [RekonsiliasiPembayaranController::class, 'konfirmasi'])->name('pembayaran.rekonsiliasi.konfirmasi');
        Route::post('pembayaran/rekonsiliasi/{pembayaran}/koreksi', [RekonsiliasiPembayaranController::class, 'koreksi'])->name('pembayaran.rekonsiliasi.koreksi');
        Route::post('pembayaran/rekonsiliasi/{pembayaran}/bukan-pelunasan', [RekonsiliasiPembayaranController::class, 'bukanPelunasan'])->name('pembayaran.rekonsiliasi.bukan-pelunasan');
        // Sinkron FMS: tindakan yang mengubah data atau menutup baris (lihat grup admin + super-admin di atas untuk yang lain)
        Route::post('pembayaran/sinkron-fms/{fmsOutbox}/bangun-ulang', [FmsSinkronController::class, 'bangunUlang'])->name('fms.bangun-ulang');
        Route::post('pembayaran/sinkron-fms/{fmsOutbox}/selesai', [FmsSinkronController::class, 'selesai'])->name('fms.selesai');
        Route::post('pembayaran/sinkron-fms/{fmsOutbox}/perbaiki-email', [FmsSinkronController::class, 'perbaikiEmail'])->name('fms.perbaiki-email');
        Route::post('esertif/{id}/publish', [ESertifController::class, 'publish'])->name('esertif.publish');
        Route::post('sertifikat-kompetensi/{id}/publish', [SertifikatKompetensiController::class, 'publish'])->name('sertifikat-kompetensi.publish');
        Route::post('surat/{id}/publish', [SuratController::class, 'publish'])->middleware('fitur:surat')->name('surat.publish');
        Route::patch('user/{id}/update-role', [UserController::class, 'updateRole'])->name('user.update-role');
        Route::post('user/{user}/suspend', [UserController::class, 'suspend'])->name('user.suspend');
        Route::post('user/{user}/activate', [UserController::class, 'activate'])->name('user.activate');
        Route::post('user/{user}/resend-invitation', [UserController::class, 'resendInvitation'])->middleware('throttle:6,1')->name('user.resend-invitation');
        Route::post('user/{user}/invitation-link', [UserController::class, 'invitationLink'])->middleware('throttle:6,1')->name('user.invitation-link');

        // Log aktivitas (hanya-baca, super-admin)
        Route::get('activity-log', [ActivityLogController::class, 'index'])->name('activity-log.index');

        // Modul & Fitur: tombol ON/OFF fitur (FiturModul). Modul di luar daftar dijawab 404 oleh controller.
        Route::get('modul', [ModulController::class, 'index'])->name('modul.index');
        Route::post('modul/{modul}', [ModulController::class, 'update'])->name('modul.update');

        // Dashboard: tandai batal massal pesanan menggantung (dicek ke Midtrans dulu)
        Route::post('dashboard/tandai-batal-menggantung', [DashboardController::class, 'tandaiBatalMenggantung'])->name('dashboard.tandai-batal-menggantung');
    });
});

// Public Certificate Routes (no auth required)
Route::get('/sertifikat/search', [SertifikatPublicController::class, 'search'])->middleware(['noindex', 'throttle:sertifikat-search'])->name('sertifikat.search');
Route::get('/sertifikat/validasi/{uuid}', [SertifikatPublicController::class, 'validasi'])->middleware('noindex')->name('sertifikat.validasi');
Route::get('/sertifikat/scanner', [SertifikatPublicController::class, 'scanner'])->middleware('noindex')->name('sertifikat.scanner');
Route::get('/api/sertifikat/validate/{uuid}', [SertifikatPublicController::class, 'validateApi'])->middleware('noindex')->name('sertifikat.validate.api');

// Public Surat Verification (no auth required)
Route::get('/surat/verify/{uuid}', [SuratPublicController::class, 'verify'])->middleware('noindex')->name('surat.verify');
Route::get('/surat/verify/{uuid}/render', [SuratPublicController::class, 'renderPDF'])->middleware('noindex')->name('surat.verify.render');
Route::get('/api/surat/verify/{uuid}', [SuratPublicController::class, 'verifyApi'])->middleware('noindex')->name('surat.verify.api');

Route::get('/program/{slug}', [CatalogController::class, 'show'])->name('program.slug');
Route::get('/article/{slug}', [ArticlePageController::class, 'article'])->name('article.slug');
Route::get('/portofolio/{slug}', [ArticlePageController::class, 'portofolio'])->name('portofolio.slug');

// Login, registrasi, reset/verifikasi password: tidak untuk diindeks.
Route::middleware('noindex')->group(__DIR__ . '/auth.php');

// Local debug route to inspect program data quickly
if (app()->environment('local')) {
    Route::get('/debug/program/{program}', function (\App\Models\Program $program) {
        $program->load('schedules');
        return response()->json([
            'id' => $program->id,
            'title' => $program->title,
            'start_date_attr' => $program->getAttributes()['start_date'] ?? null,
            'end_date_attr' => $program->getAttributes()['end_date'] ?? null,
            'start_date_accessor' => optional($program->start_date) instanceof \Carbon\Carbon ? $program->start_date->toDateTimeString() : (string) $program->start_date,
            'end_date_accessor' => optional($program->end_date) instanceof \Carbon\Carbon ? $program->end_date->toDateTimeString() : (string) $program->end_date,
            'kurikulum' => $program->kurikulum,
            'schedules' => $program->schedules->map(function ($s) {
                return [
                    'id' => $s->id,
                    'start_time' => optional($s->start_time)->toDateTimeString(),
                    'end_time' => optional($s->end_time)->toDateTimeString(),
                    'status' => $s->status,
                ];
            })->values(),
        ]);
    })->name('debug.program');
}

// Alumni Dashboard Routes
Route::prefix('alumni')->middleware(['noindex', 'auth', 'auth.session', 'role:alumni'])->name('alumni.')->group(function () {
    Route::get('/', [AlumniController::class, 'dashboard'])->name('dashboard');
    Route::get('/settings', [AlumniController::class, 'settings'])->name('settings');
    Route::put('/update-password', [AlumniController::class, 'updatePassword'])->name('update-password');
});

