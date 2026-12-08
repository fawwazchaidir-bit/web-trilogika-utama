<?php

namespace App\Http\Controllers;

use App\Models\FbAds;
use App\Models\FbMessage;
use Carbon\Carbon;
use Illuminate\Http\Request;
use Illuminate\Support\HtmlString;

class FbMessageController extends Controller
{
    /**
     * Display a listing of the resource.
     */
    public function index()
    {
        if(request()->ajax()){
            // Paging/pencarian/sorting di SQL; tanpa order dari DataTables, terbaru di atas
            $query = FbMessage::with("fbads")->select('fb_messages.*');
            if (! request()->has('order')) {
                $query->orderBy('fb_messages.created_at', 'desc')->orderBy('fb_messages.id', 'desc');
            }

            return datatables()->eloquent($query)
            ->addIndexColumn()
            // Kolom turunan/aksi bukan kolom tabel: jangan dicari/diurutkan di SQL
            ->blacklist(['DT_RowIndex', 'updated_at', 'action'])
            // Kolom No. mengikuti urutan bawaan (terbaru di atas), seperti sebelumnya
            ->orderColumn('DT_RowIndex', 'fb_messages.created_at desc, fb_messages.id desc')
            ->orderColumn('name', 'fb_messages.name $1, fb_messages.id desc')
            ->orderColumn('created_at', 'fb_messages.created_at $1, fb_messages.id desc')
            ->orderColumn('fbads.title', function ($q, $dir) {
                // Subquery (bukan join) agar tidak bentrok nama kolom
                $q->orderBy(
                    FbAds::select('title')->whereColumn('fb_ads.id', 'fb_messages.fbads_id')->limit(1),
                    $dir
                )->orderBy('fb_messages.id', 'desc');
            })
                ->addColumn('created_at', function ($data) {
                return Carbon::parse($data->created_at)->toDateTimeString()." WIB";
            })
            ->addColumn('updated_at', function ($data) {
                $create = Carbon::parse($data->created_at);
                $update = Carbon::parse($data->updated_at);
                $diffInMinutes = $update->diffInMinutes($create);
                return $diffInMinutes . " minutes"; 

                // return Carbon::parse($data->updated_at)->diffForHumans();
            })
            ->addColumn('action', function ($row) {
                $button = '
                <div class="btn-group">
                <a href="https://wa.me/'.preg_replace('/\D+/', '', (string) $row->no_tlp).'?text=' . urlencode("Halo, Selamat Pagi Bapak/Ibu " . $row->name . ", perkenalkan saya <<Nama CS>> , apakah ada yang bisa kami bantu untuk informasi program " . $row->fbads?->title) . '" target="_blank" class="btn icon btn-success" target="_blank"><i class="bi bi-whatsapp"></i></a>';
                if ($row->status == 'uncheck') {
                    $button .= '<a href="#" class="btn icon btn-secondary btn-status" data-id=' . $row->id . '><i class="bi bi-x-circle"></i></a>';
                } else {
                    $button .= '<a href="#" class="btn icon btn-primary btn-status" data-id=' . $row->id . '><i class="bi bi-check-circle"></i></a>';
                }
                $button .= '<a href="#" class="btn icon btn-danger" onclick="deletePost(' . $row->id . ')"><i class="bi bi-trash"></i></a>
                </div>';
                return new HtmlString($button);
            })
            ->make(true);
        }

        return view("fbMessage.index");
    }

    /**
     * Show the form for creating a new resource.
     */
    public function create()
    {
        //
    }

    /**
     * Store a newly created resource in storage.
     */
    public function store(Request $request)
    {
        //
    }

    /**
     * Display the specified resource.
     */
    public function show(FbMessage $fbMessage)
    {
        // Tidak ada halaman detail (index memakai DataTables). Sebelumnya method ini
        // men-dump seluruh tabel lead ke browser; sekarang selalu 404.
        abort(404);
    }

    /**
     * Show the form for editing the specified resource.
     */
    public function edit(FbMessage $fbMessage)
    {
        
    }

    /**
     * Update the specified resource in storage.
     */
    public function update(Request $request, FbMessage $fbMessage)
    {
        //
    }

    /**
     * Remove the specified resource from storage.
     */
    public function destroy(FbMessage $fbMessage)
    {
        $fbMessage->delete();
        return redirect()->back()->with('success', 'Pesan berhasil di hapus');
    }

    public function updateStatus($id){
        $fbMessage = FbMessage::findOrFail($id);
        // dd($data);
        if ($fbMessage->status == "check") {
            $fbMessage->forceFill([
                "status" => "uncheck"
            ])->save();
            return response()->json([
                'success' => true,
                'message' => 'Pesan berhasil di update'
            ]);
        }else{
            $fbMessage->forceFill([
                "status" => "check"
            ])->save();
            return response()->json([
                'success' => true,
                'message' => 'Pesan berhasil di update'
            ]);
        }
    }
}
