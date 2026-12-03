<?php

namespace App\Http\Controllers;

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
            $this->index = 0;
            // $data = FbMessage::orderBy("created_at","desc")->get();
            $data = FbMessage::with("fbads")->orderBy("created_at","desc")->get();
            return datatables()->of($data)
            ->addColumn("DT_RowIndex", function ($data) {
                return ++$this->index;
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
                <a href="https://wa.me/'.$row->no_tlp.'?text=' . urlencode("Halo, Selamat Pagi Bapak/Ibu " . $row->name . ", perkenalkan saya <<Nama CS>> , apakah ada yang bisa kami bantu untuk informasi program " . $row->fbads->title) . '" target="_blank" class="btn icon btn-success" target="_blank"><i class="bi bi-whatsapp"></i></a>';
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
        $data = FbMessage::with("fbads")->get();
        dd($data);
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
        $fbMessage = FbMessage::find($id);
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
