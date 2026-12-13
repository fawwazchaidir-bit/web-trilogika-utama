<?php

namespace App\Exports\Sheets;

use App\Models\PembayaranPesanan;
use App\Models\PesanProgram;
use App\Services\Payment\PanelPembayaran;
use App\Support\AmankanSelExcel;
use Carbon\Carbon;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;
use Maatwebsite\Excel\Concerns\FromQuery;
use Maatwebsite\Excel\Concerns\WithHeadings;
use Maatwebsite\Excel\Concerns\WithMapping;
use Maatwebsite\Excel\Concerns\WithStrictNullComparison;
use Maatwebsite\Excel\Concerns\WithTitle;

/**
 * Sheet "Pendaftar": satu baris per pesanan yang DIBUAT pada rentang tanggal. Kolom lama tetap di urutan dan posisinya
 * semula (rekap keuangan yang merujuk huruf kolom tidak boleh bergeser); kolom riwayat pembayaran hanya DITAMBAHKAN di
 * ujung kanan.
 *
 * Dibaca per potongan (FromQuery, 1000 baris) dengan relasi program di-eager-load: tidak memuat semua baris ke memori dan
 * tidak ada N+1.
 *
 * WithStrictNullComparison: tanpa ini maatwebsite menganggap angka 0 sama dengan kosong dan TIDAK menulis selnya, sehingga
 * "Sisa Tagihan 0" dan "Biaya Layanan 0" tampak sebagai sel kosong; di rekap keuangan nol harus terbaca sebagai nol.
 *
 * Kolom baru:
 *  - total_tagihan / total_dibayar: kolom ringkasan di pesanan; pesanan lama yang belum di-backfill (total_tagihan NULL)
 *    dihitung dari rencana TagihanResolver yang sama dengan backfill (tidak menulis apa pun);
 *  - sisa_tagihan: total_tagihan - total_dibayar; 0 untuk pesanan canceled (tidak ada yang ditagih), sehingga jumlah
 *    kolom ini pada baris berstatus paid_dp sama dengan kartu Piutang DP di dashboard;
 *  - lunas_at: tanggal pembayaran yang membuat pesanan lunas penuh. Berbeda dari "Tanggal Lunas" lama (paid_at) yang
 *    berarti tanggal pembayaran PERTAMA;
 *  - sumber (online/manual), metode_bayar_manual, no_kwitansi, diinput_oleh: pendaftar manual. Metode dan no. kwitansi
 *    diambil dari baris pembayaran manual yang berlaku (bukan kolom pesanan); kosong untuk pesanan tanpa pembayaran manual.
 */
class PendaftarSheet implements FromQuery, WithHeadings, WithMapping, WithStrictNullComparison, WithTitle
{
    /** Judul kolom lama (urutan dan posisi tidak boleh berubah) diikuti kolom riwayat pembayaran. */
    public const HEADINGS = [
        'Nama',
        'Email',
        'No HP',
        'Program',
        'Tempat Lahir',
        'Tanggal Lahir',
        'Jenis Kelamin',
        'Profesi',
        'Instansi',
        'Pendidikan',
        'Nama Sekolah',
        'Harga',
        'Tanggal',
        'Status',
        'Alamat KTP',
        'Alamat Domisili',
        'Created At',
        'Jenis Pembayaran',
        'Biaya Layanan',
        'Total Bayar',
        'Tanggal Lunas',
        'Order ID',
        // Riwayat Pembayaran (kolom baru, ditambahkan di ujung)
        'Total Tagihan',
        'Total Dibayar',
        'Sisa Tagihan',
        'Tanggal Lunas Penuh',
        // Pendaftar manual (kolom baru, ditambahkan di ujung)
        'Sumber',
        'Metode Bayar Manual',
        'No Kwitansi',
        'Diinput Oleh',
    ];

    /**
     * Kunci kolom riwayat pembayaran, dalam urutan nilai di baris(). Dipisah dari nilainya karena berkas ini HANYA MEMBACA:
     * penulisan 'total_dibayar' => ... di kode aplikasi dibaca pemindai satu-pintu-tulis (PembayaranSatuPintuTest) sebagai
     * penulisan ringkasan pembayaran di luar PembayaranService, padahal di sini hanya kunci kolom ekspor.
     */
    private const KUNCI_RIWAYAT = ['total_tagihan', 'total_dibayar', 'sisa_tagihan', 'lunas_at'];

    /** Pemisah bila satu pesanan punya beberapa pembayaran manual (mis. DP tunai lalu pelunasan transfer). */
    private const PEMISAH = ', ';

    public function __construct(protected $startDate, protected $endDate) {}

    public function title(): string
    {
        return 'Pendaftar';
    }

    public function query(): Builder
    {
        return PesanProgram::query()
            // pembayaran manual yang berlaku saja (metode dan no. kwitansi diambil dari sini), tanpa N+1
            ->with(['program', 'pembuat:id,name', 'pembayaran' => fn ($q) => $q->where('sumber', PembayaranPesanan::SUMBER_MANUAL)->berlaku()->orderBy('dibayar_at')->orderBy('id')])
            ->whereBetween('created_at', [
                Carbon::parse($this->startDate)->startOfDay(),
                Carbon::parse($this->endDate)->endOfDay(),
            ])
            // chunk() mensyaratkan urutan tetap; id = urutan buat yang sama dengan sebelum ekspor dipotong-potong
            ->orderBy('id');
    }

    /** Seluruh baris sebagai array berkunci (dipakai tes dan pembaca lama; berkas Excel memakai map()). */
    public function collection(): Collection
    {
        return $this->query()->get()->map(fn (PesanProgram $data) => $this->baris($data));
    }

    public function headings(): array
    {
        return self::HEADINGS;
    }

    /** @return list<mixed> */
    public function map($row): array
    {
        return array_values(AmankanSelExcel::baris($this->baris($row)));
    }

    /** @return array<string, mixed> */
    public function baris(PesanProgram $data): array
    {
        $angka = PanelPembayaran::angkaDaftar($data);

        return [
            'nama' => $data->nama,
            'email' => $data->email,
            'no_hp' => $data->no_hp,
            'program' => $data->program?->title ?? '-',
            'tempat_lahir' => $data->tempat_lahir,
            'tgl_lahir' => $data->tgl_lahir,
            'jenis_kelamin' => $data->jenis_kelamin,
            'profesi' => $data->profesi,
            'instansi' => $data->instansi,
            'pendidikan' => $data->pendidikan,
            'nama_sekolah' => $data->nama_sekolah,
            'harga' => $data->harga,
            'tanggal' => $data->created_at,
            'status' => $data->status,
            'alamat_ktp' => $data->alamat_ktp,
            'alamat_domisili' => $data->alamat_domisili,
            'created_at' => $data->created_at,
            // Kolom rekonsiliasi dengan laporan settlement Midtrans
            'jenis_pembayaran' => $data->payment_type ?? '-',
            'biaya_layanan' => $data->admin_fee ?? 0,
            'total_bayar' => $data->harga + ($data->admin_fee ?? 0),
            'tanggal_lunas' => $data->paid_at,
            'order_id' => $data->order_id,
        ] + array_combine(self::KUNCI_RIWAYAT, [
            $angka['tagihan'],
            $angka['dibayar'],
            $data->status === 'canceled' ? 0 : $angka['sisa'],
            $data->lunas_at,
        ]) + [
            // online = lewat Midtrans (termasuk gratis dan data lama), manual = diinput admin dari panel
            'sumber' => $data->isManual() ? 'manual' : 'online',
            'metode_bayar_manual' => $this->gabung($data->pembayaran->pluck('metode')->map(fn ($m) => PembayaranPesanan::LABEL_METODE_MANUAL[$m] ?? $m)),
            'no_kwitansi' => $this->gabung($data->pembayaran->pluck('no_kwitansi')),
            'diinput_oleh' => $data->pembuat?->name,
        ];
    }

    /** Nilai unik yang terisi, dipisah koma; null bila tidak ada. */
    private function gabung(Collection $nilai): ?string
    {
        $gabungan = $nilai->filter(fn ($n) => filled($n))->unique()->implode(self::PEMISAH);

        return $gabungan === '' ? null : $gabungan;
    }
}
