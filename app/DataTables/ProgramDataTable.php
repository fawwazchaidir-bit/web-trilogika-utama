<?php

namespace App\DataTables;

use App\Models\Program;
use App\Support\DataTableOrder;
use Illuminate\Http\Request;
use Illuminate\Support\HtmlString;

/**
 * Respons DataTables daftar program di admin. Seluruh HTML kolom (badge status,
 * ringkasan jadwal, tombol aksi) dirender di sini, bukan di controller.
 */
class ProgramDataTable
{
    /**
     * Filter opsional dari request: status dan category_id.
     */
    public function response(Request $request)
    {
        // Hanya kolom yang dipakai tabel (judul, tanggal, status, gambar, id untuk aksi)
        // dan kolom jadwal yang dibaca jadwal_info; konten, kurikulum, harga, meta SEO,
        // dsb. tidak ikut ke respons JSON.
        $query = Program::with('schedules:id,program_id,status,start_time')
            ->select('programs.id', 'programs.title', 'programs.image', 'programs.status', 'programs.created_at');

        // Filter by status
        if ($request->filled('status')) {
            $query->where('status', $request->input('status'));
        }

        // Filter by category
        if ($request->filled('category_id')) {
            $query->where('category_id', $request->input('category_id'));
        }

        // Paging, pencarian, dan sorting dikerjakan di SQL, bukan di PHP
        return datatables()->eloquent($query)
            ->rawColumns(['status', 'jadwal_info'])
            ->addIndexColumn()
            ->blacklist(['DT_RowIndex'])
            ->removeColumn('schedules') // hanya bahan jadwal_info; daftar jadwal tidak perlu ikut ke JSON
            ->order(function ($q) {
                DataTableOrder::apply($q, [
                    'title' => 'programs.title $1',
                    'created_at' => 'programs.created_at $1',
                    'status' => 'programs.status $1',
                ], 'programs.created_at desc, programs.id desc'); // terbaru di atas
            })
            ->editColumn('created_at', function ($data) {
                return date('d-m-Y', strtotime($data->created_at));
            })
            ->addColumn('jadwal_info', function ($data) {
                $count = $data->schedules->count();
                $nextSchedule = $data->schedules->where('status', 'open')->sortBy('start_time')->first();
                $nextDate = $nextSchedule ? optional($nextSchedule->start_time)->format('d M Y') : 'Belum ada';

                return '<span class="badge bg-info">'.$count.' Jadwal</span><br><small>'.$nextDate.'</small>';
            })
            ->editColumn('status', function ($data) {
                return $data->status === 'active'
                    ? '<span class="badge bg-success">Active</span>'
                    : '<span class="badge bg-secondary">Inactive</span>';
            })
            ->addColumn('action', function ($data) {
                $button = '
						<a class="btn btn-sm btn-warning" href="'.route('admin.program.edit', $data->id).'"><i class="bi bi-pencil"></i></a>
						<a class="btn btn-sm btn-danger" href="#" onclick="deleteProgram('.$data->id.')"><i class="bi bi-trash"></i></a>
					';

                return new HtmlString($button);
            })
            ->make(true);
    }
}
