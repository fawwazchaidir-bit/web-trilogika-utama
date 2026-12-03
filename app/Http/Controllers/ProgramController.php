<?php

namespace App\Http\Controllers;

use App\Models\Program;
use App\Support\DataTableOrder;
use App\Models\ProgramSchedule;
use App\Models\Category;
use App\Models\Schema;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\HtmlString;

class ProgramController extends Controller
{
	private $index = 0;

	/**
	 * Display a listing of the resource.
	 */
	public function index(Request $request)
	{
		if (request()->ajax()) {
			$query = Program::with('schedules')->select('programs.*');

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
					return '<span class="badge bg-info">' . $count . ' Jadwal</span><br><small>' . $nextDate . '</small>';
				})
				->editColumn('status', function ($data) {
					return $data->status === 'active'
						? '<span class="badge bg-success">Active</span>'
						: '<span class="badge bg-secondary">Inactive</span>';
				})
				->addColumn('action', function ($data) {
					$button = '
						<a class="btn btn-sm btn-warning" href="' . route('admin.program.edit', $data->id) . '"><i class="bi bi-pencil"></i></a>
						<a class="btn btn-sm btn-danger" href="#" onclick="deleteProgram(' . $data->id . ')"><i class="bi bi-trash"></i></a>
					';

					return new HtmlString($button);
				})
				->make(true);
		}

		$categories = Category::with('children')->whereNull('parent_id')->get();
		return view('programs.index', compact('categories'));
	}

	/**
	 * Show the form for creating a new resource.
	 */
	public function create()
	{
		$categories = Category::with('children')->whereNull('parent_id')->get();
		$schemas = Schema::where('status', 'active')->orderBy('judul')->get();
		$lmsCourses = $this->fetchLmsCourses();
		return view('programs.add_program', compact('categories', 'schemas', 'lmsCourses'));
	}

	/**
	 * Store a newly created resource in storage.
	 */
	public function store(Request $request)
	{
		$date = str_replace([' ', '-', ':'], '', date('Y-m-d H:i:s', time()));

		$validatedData = $request->validate([
			'title' => 'required',
			'harga' => 'required',
			'content' => 'required',
			'content_images' => 'nullable|array',
			'content_images.*' => 'nullable|string',
			'image' => 'required|image|mimes:jpeg,png,jpg,gif|max:2048',
			'rundown' => 'nullable|image|mimes:jpeg,png,jpg,gif|max:2048',
			'link' => 'nullable|string|max:255',
			'status' => 'required',
			'tipe_pelaksanaan' => 'nullable|in:online,offline,hybrid',
			'harga_dp' => 'required',
			'category_id' => 'nullable|exists:categories,id',
			'schema_id' => 'nullable|exists:schemas,id',
			'curriculum' => 'nullable|json',
			'start_date' => 'nullable|date',
			'end_date' => 'nullable|date|after_or_equal:start_date',
			'meta_title' => 'nullable|string|max:255',
			'meta_description' => 'nullable|string',
			'meta_keywords' => 'nullable|string',
			'meta_pixel_id' => 'nullable|string|max:50',
			'lms_course_id' => 'nullable|integer',
		]);

		if ($request->hasFile('image')) {
			$image = $request->file('image');
			$newImage = $date . '_' . $image->hashName();
			$image->move(public_path('image/program'), $newImage);
			$validatedData['image'] = $newImage;
		}

		if ($request->hasFile('rundown')) {
			$rundown = $request->file('rundown');
			$newRundown = $date . '_RD_' . $rundown->hashName();
			$rundown->move(public_path('image/program'), $newRundown);
			$validatedData['rundown'] = $newRundown;
		}

		$program = Program::create([
			'title' => $validatedData['title'],
			'harga' => $validatedData['harga'],
			'content' => $validatedData['content'],
			'content_images' => $validatedData['content_images'] ?? [],
			'image' => $validatedData['image'] ?? null,
			'rundown' => $validatedData['rundown'] ?? null,
			'link' => $validatedData['link'] ?? null,
			'status' => $validatedData['status'],
			'tipe_pelaksanaan' => $validatedData['tipe_pelaksanaan'] ?? 'online',
			'harga_dp' => $validatedData['harga_dp'],
			'category_id' => $validatedData['category_id'] ?? null,
			'schema_id' => $validatedData['schema_id'] ?? null,
			'kurikulum' => $validatedData['curriculum'] ?? null,
			'start_date' => $validatedData['start_date'] ?? null,
			'end_date' => $validatedData['end_date'] ?? null,
			'meta_title' => $validatedData['meta_title'] ?? null,
			'meta_description' => $validatedData['meta_description'] ?? null,
			'meta_keywords' => $validatedData['meta_keywords'] ?? null,
			'meta_pixel_id' => $validatedData['meta_pixel_id'] ?? null,
			'lms_course_id' => $validatedData['lms_course_id'] ?? null,
		]);

		// Auto-create Self-Paced schedule for LMS-linked programs
		if (!empty($validatedData['lms_course_id'])) {
			$this->createDefaultSchedule($program);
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
		$categories = Category::with('children')->whereNull('parent_id')->get();
		$schemas = Schema::where('status', 'active')->orderBy('judul')->get();
		$lmsCourses = $this->fetchLmsCourses();
		return view('programs.edit_program', compact('program', 'categories', 'schemas', 'lmsCourses'));
	}

	/**
	 * Update the specified resource in storage.
	 */
	public function update(Request $request, Program $program)
	{
		$date = str_replace([' ', '-', ':'], '', date('Y-m-d H:i:s', time()));

		$validatedData = $request->validate([
			'title' => 'required',
			'harga' => 'required',
			'content' => 'required',
			'content_images' => 'nullable|array',
			'content_images.*' => 'nullable|string',
			'image' => 'nullable|image|mimes:jpeg,png,jpg,gif|max:2048',
			'rundown' => 'nullable|image|mimes:jpeg,png,jpg,gif|max:2048',
			'link' => 'nullable|string|max:255',
			'status' => 'required',
			'tipe_pelaksanaan' => 'nullable|in:online,offline,hybrid',
			'harga_dp' => 'required',
			'category_id' => 'nullable|exists:categories,id',
			'schema_id' => 'nullable|exists:schemas,id',
			'curriculum' => 'nullable|json',
			'start_date' => 'nullable|date',
			'end_date' => 'nullable|date|after_or_equal:start_date',
			'meta_title' => 'nullable|string|max:255',
			'meta_description' => 'nullable|string',
			'meta_keywords' => 'nullable|string',
			'meta_pixel_id' => 'nullable|string|max:50',
			'schedule_start_time.*' => 'datetime|nullable',
			'schedule_end_time.*' => 'datetime|nullable',
			'schedule_quota.*' => 'integer|min:1|nullable',
			'schedule_status.*' => 'in:draft,open,closed,done|nullable',
			'lms_course_id' => 'nullable|integer',
		]);

		if ($request->hasFile('image')) {
			$image = $request->file('image');
			if ($program->image && file_exists(public_path('image/program/' . $program->image))) {
				unlink(public_path('image/program/' . $program->image));
			}
			$newImage = $date . '_' . $image->hashName();
			$image->move(public_path('image/program'), $newImage);
			$validatedData['image'] = $newImage;
		} else {
			$validatedData['image'] = $program->image;
		}

		if ($request->hasFile('rundown')) {
			$rundown = $request->file('rundown');
			if ($program->rundown && file_exists(public_path('image/program/' . $program->rundown))) {
				unlink(public_path('image/program/' . $program->rundown));
			}
			$newRundown = $date . '_RD_' . $rundown->hashName();
			$rundown->move(public_path('image/program'), $newRundown);
			$validatedData['rundown'] = $newRundown;
		} else {
			$validatedData['rundown'] = $program->rundown;
		}

		// Update program termasuk kurikulum
		$program->update([
			'title' => $validatedData['title'],
			'harga' => $validatedData['harga'],
			'content' => $validatedData['content'],
			'content_images' => $validatedData['content_images'] ?? [],
			'image' => $validatedData['image'],
			'rundown' => $validatedData['rundown'],
			'link' => $validatedData['link'] ?? null,
			'status' => $validatedData['status'],
			'tipe_pelaksanaan' => $validatedData['tipe_pelaksanaan'] ?? $program->tipe_pelaksanaan,
			'harga_dp' => $validatedData['harga_dp'],
			'category_id' => $validatedData['category_id'] ?? null,
			'schema_id' => $validatedData['schema_id'] ?? null,
			'kurikulum' => $validatedData['curriculum'] ?? null,
			'start_date' => $validatedData['start_date'] ?? null,
			'end_date' => $validatedData['end_date'] ?? null,
			'meta_title' => $validatedData['meta_title'] ?? null,
			'meta_description' => $validatedData['meta_description'] ?? null,
			'meta_keywords' => $validatedData['meta_keywords'] ?? null,
			'meta_pixel_id' => $validatedData['meta_pixel_id'] ?? null,
			'lms_course_id' => $validatedData['lms_course_id'] ?? null,
		]);

		// Auto-create Self-Paced schedule for LMS-linked programs (if not exists)
		if (!empty($validatedData['lms_course_id'])) {
			$this->createDefaultSchedule($program);
		}

		return redirect()->route('admin.program.index')->with('success', 'Program berhasil diperbarui');
	}

	/**
	 * Remove the specified resource from storage.
	 */
	public function destroy(Program $program)
	{
		try {
			\DB::beginTransaction();
			
			// Delete related schedules first
			$program->schedules()->delete();
			
			// Delete image files
			if ($program->image && file_exists(public_path('image/program/' . $program->image))) {
				unlink(public_path('image/program/' . $program->image));
			}
			if ($program->rundown && file_exists(public_path('image/program/' . $program->rundown))) {
				unlink(public_path('image/program/' . $program->rundown));
			}
			
			// Delete content images from storage
			if ($program->content_images && is_array($program->content_images)) {
				foreach ($program->content_images as $imagePath) {
					if (\Storage::disk('public')->exists($imagePath)) {
						\Storage::disk('public')->delete($imagePath);
					}
				}
			}

			$program->delete();
			
			\DB::commit();

			return redirect()->back()->with('success', 'Program berhasil dihapus');
		} catch (\Exception $e) {
			\DB::rollBack();
			\Log::error('Failed to delete program', ['id' => $program->id, 'error' => $e->getMessage()]);
			return redirect()->back()->with('danger', 'Gagal menghapus program: ' . $e->getMessage());
		}
	}

	/**
	 * Fetch courses from LMS API
	 */
	protected function fetchLmsCourses(): array
	{
		try {
			$lmsApiUrl = rtrim((string) config('services.lms.url'), '/');
			$apiKey = (string) config('services.lms.api_key');

			if ($lmsApiUrl === '' || $apiKey === '') {
				return [];
			}

			$response = Http::timeout(5)
				->withHeaders([
					'X-API-KEY' => $apiKey,
				])
				->get($lmsApiUrl . '/courses');

			if ($response->successful()) {
				return $response->json('data') ?? $response->json() ?? [];
			}
		} catch (\Exception $e) {
			Log::warning('Failed to fetch LMS courses: ' . $e->getMessage());
		}

		return [];
	}

	/**
	 * Create a default Self-Paced schedule for LMS-linked programs
	 */
	protected function createDefaultSchedule(Program $program): void
	{
		if ($program->schedules()->exists()) {
			return;
		}

		ProgramSchedule::create([
			'program_id' => $program->id,
			'start_time' => now(),
			'end_time' => now()->addYears(10),
			'quota' => 99999,
			'status' => 'open',
			'notes' => 'Online Self-Paced Learning - Belajar Mandiri',
		]);
	}
}

