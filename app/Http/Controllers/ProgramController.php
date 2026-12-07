<?php

namespace App\Http\Controllers;

use App\Actions\Program\CreateDefaultSchedule;
use App\DataTables\ProgramDataTable;
use App\Http\Requests\StoreProgramRequest;
use App\Http\Requests\UpdateProgramRequest;
use App\Models\Category;
use App\Models\Program;
use App\Models\Schema;
use App\Services\Lms\LmsCourseCatalog;
use App\Services\ProgramImageStorage;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

class ProgramController extends Controller
{
    public function __construct(
        private LmsCourseCatalog $lmsCourses,
        private ProgramImageStorage $images,
        private CreateDefaultSchedule $defaultSchedule,
    ) {}

    /**
     * Display a listing of the resource.
     */
    public function index(Request $request)
    {
        if ($request->ajax()) {
            return (new ProgramDataTable)->response($request);
        }

        $categories = Category::with('children')->whereNull('parent_id')->get();

        return view('programs.index', compact('categories'));
    }

    /**
     * Show the form for creating a new resource.
     */
    public function create()
    {
        return view('programs.add_program', $this->formData());
    }

    /**
     * Store a newly created resource in storage.
     */
    public function store(StoreProgramRequest $request)
    {
        $files = $this->images->store(null, $request->uploadedImage(), $request->uploadedRundown());

        try {
            $program = Program::create($request->programAttributes('online') + $files);
        } catch (\Throwable $e) {
            $this->images->discardNew(['image' => null, 'rundown' => null], $files);

            throw $e;
        }

        // Auto-create Self-Paced schedule for LMS-linked programs
        if ($request->hasLmsCourse()) {
            $this->defaultSchedule->handle($program);
        }

        return redirect()->route('admin.program.index')->with('success', 'Program berhasil ditambahkan');
    }

    /**
     * Display the specified resource.
     */
    public function show(Program $program)
    {
        // Not used
    }

    /**
     * Show the form for editing the specified resource.
     */
    public function edit(Program $program)
    {
        return view('programs.edit_program', ['program' => $program] + $this->formData());
    }

    /**
     * Update the specified resource in storage.
     */
    public function update(UpdateProgramRequest $request, Program $program)
    {
        $before = ['image' => $program->image, 'rundown' => $program->rundown];
        $files = $this->images->store($program, $request->uploadedImage(), $request->uploadedRundown());

        // Urutan aman: berkas baru tersimpan -> database diperbarui -> baru berkas lama dihapus.
        // Bila pembaruan gagal, berkas baru dibuang dan sampul lama tetap dirujuk.
        try {
            // Update program termasuk kurikulum
            $program->update($request->programAttributes($program->tipe_pelaksanaan) + $files);
        } catch (\Throwable $e) {
            $this->images->discardNew($before, $files);

            throw $e;
        }

        $this->images->deleteReplaced($before, $files);

        // Auto-create Self-Paced schedule for LMS-linked programs (if not exists)
        if ($request->hasLmsCourse()) {
            $this->defaultSchedule->handle($program);
        }

        return redirect()->route('admin.program.index')->with('success', 'Program berhasil diperbarui');
    }

    /**
     * Remove the specified resource from storage.
     */
    public function destroy(Program $program)
    {
        try {
            DB::beginTransaction();

            // Delete related schedules first
            $program->schedules()->delete();

            // Delete image files (sampul, rundown, dan gambar isi editor)
            $this->images->deleteAllFor($program);

            $program->delete();

            DB::commit();

            return redirect()->back()->with('success', 'Program berhasil dihapus');
        } catch (\Exception $e) {
            DB::rollBack();
            Log::error('Failed to delete program', ['id' => $program->id, 'error' => $e->getMessage()]);

            return redirect()->back()->with('danger', 'Gagal menghapus program. Silakan coba lagi.');
        }
    }

    /**
     * Data pilihan untuk form tambah dan ubah: kategori induk, skema aktif, kursus LMS.
     */
    private function formData(): array
    {
        return [
            'categories' => Category::with('children')->whereNull('parent_id')->get(),
            'schemas' => Schema::where('status', 'active')->orderBy('judul')->get(),
            'lmsCourses' => $this->lmsCourses->courses(),
        ];
    }
}
