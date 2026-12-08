<?php

namespace App\Exports;

use App\Models\PesanProgram;
use Carbon\Carbon;
use Maatwebsite\Excel\Concerns\FromCollection;
use Maatwebsite\Excel\Concerns\WithHeadings;

class PesanProgramExport implements FromCollection, WithHeadings
{
    /**
    * @return \Illuminate\Support\Collection
    */

    protected $startDate;
    protected $endDate;

    public function __construct($startDate, $endDate){
        $this->startDate = $startDate;
        $this->endDate = $endDate;
    }

    public function collection()
    {
        $startDate = Carbon::parse($this->startDate)->startOfDay();
        $endDate = Carbon::parse($this->endDate)->endOfDay();

        return PesanProgram::with('program')
        ->whereBetween('created_at', [$startDate, $endDate])
        ->get()
        ->map(function ($data) {
            return [
                'nama'=>$data->nama,
                'email'=> $data->email,
                'no_hp'=>$data->no_hp,
                'program'=>$data->program?->title ?? '-',
                'tempat_lahir'=>$data->tempat_lahir,
                'tgl_lahir'=>$data->tgl_lahir,
                'jenis_kelamin'=>$data->jenis_kelamin,
                'profesi'=>$data->profesi,
                'instansi'=>$data->instansi,
                'pendidikan'=>$data->pendidikan,
                'nama_sekolah'=>$data->nama_sekolah,
                'harga'=>$data->harga,
                'tanggal'=>$data->created_at,
                'status'=>$data->status,
                'alamat_ktp'=>$data->alamat_ktp,
                'alamat_domisili'=>$data->alamat_domisili,
                'created_at'=>$data->created_at,
                // Kolom rekonsiliasi dengan laporan settlement Midtrans
                'jenis_pembayaran'=>$data->payment_type ?? '-',
                'biaya_layanan'=>$data->admin_fee ?? 0,
                'total_bayar'=>$data->harga + ($data->admin_fee ?? 0),
                'tanggal_lunas'=>$data->paid_at,
                'order_id'=>$data->order_id,
            ];
    });
    }

    public function headings(): array
    {
        return [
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
        ];
    }
}
