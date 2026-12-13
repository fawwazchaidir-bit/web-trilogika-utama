<?php

namespace App\Http\Controllers;

use App\Models\Program;
use App\Models\ProgramSchedule;
use Illuminate\Http\Request;

class ProgramScheduleController extends Controller
{
    /**
     * List schedules for a program.
     */
    public function index(Program $program)
    {
        $schedules = $program->schedules()->orderByDesc('start_time')->get();
        return view('program_schedules.index', compact('program', 'schedules'));
    }

    /**
     * Show create form for a program's schedule.
     */
    public function create(Program $program)
    {
        return view('program_schedules.create', compact('program'));
    }

    /**
     * Store a new schedule for a program.
     */
    public function store(Request $request, Program $program)
    {
        $validated = $request->validate([
            'start_time' => 'required|date',
            'end_time' => 'required|date|after_or_equal:start_time',
            'quota' => 'required|integer|min:1',
            'status' => 'required|in:draft,open,closed,done',
            'notes' => 'nullable|string',
        ]);

        $program->schedules()->create($validated);

        return redirect()->route('admin.program.schedules.index', $program->id)
            ->with('success', 'Jadwal berhasil ditambahkan');
    }

    /**
     * Show edit form for a schedule.
     */
    public function edit(ProgramSchedule $schedule)
    {
        $program = $schedule->program;
        return view('program_schedules.edit', compact('program', 'schedule'));
    }

    /**
     * Update a schedule.
     */
    public function update(Request $request, ProgramSchedule $schedule)
    {
        $validated = $request->validate([
            'start_time' => 'required|date',
            'end_time' => 'required|date|after_or_equal:start_time',
            'quota' => 'required|integer|min:1',
            'status' => 'required|in:draft,open,closed,done',
            'notes' => 'nullable|string',
        ]);

        $schedule->update($validated);

        return redirect()->route('admin.program.schedules.index', $schedule->program_id)
            ->with('success', 'Jadwal berhasil diperbarui');
    }

    /**
     * Remove a schedule.
     */
    public function destroy(ProgramSchedule $programSchedule)
    {
        $programId = $programSchedule->program_id;
        $programSchedule->delete();
        return redirect()->route('admin.program.schedules.index', $programId)
            ->with('success', 'Jadwal berhasil dihapus');
    }

    /**
     * Get schedules for a program (JSON).
     *
     * Dipakai halaman peserta (semua jadwal bukan draft) dan form "Tambah Pendaftar Manual". Field `tertutup` (jadwal tidak
     * lagi menerima pendaftaran: ditutup, lewat, atau programnya nonaktif; aturan Program::isScheduleOpenForRegistration)
     * dan `label_waktu` (dengan jam) hanya MENAMBAH isi respons. Dengan ?untuk=pendaftaran, jadwal tertutup hanya
     * dikembalikan untuk super-admin (input susulan); admin biasa tidak melihatnya. Server tetap menolak jadwal tertutup
     * dari admin biasa saat menyimpan, jadi penyaringan ini kenyamanan tampilan, bukan satu-satunya pengaman.
     */
    public function getSchedules(Request $request, Program $program)
    {
        $untukPendaftaran = $request->query('untuk') === 'pendaftaran';
        $superAdmin = (bool) $request->user()?->hasRole('super-admin');

        $schedules = $program->schedules()
            ->where('status', '!=', 'draft') // Only active/open schedules? Or all? Let's show all for admin.
            ->orderByDesc('start_time')
            ->get(['id', 'program_id', 'start_time', 'end_time', 'quota', 'status']);

        // Format dates for display
        $data = $schedules
            ->map(fn ($s) => [
                'id' => $s->id,
                'label' => \Carbon\Carbon::parse($s->start_time)->translatedFormat('d F Y') . ' - ' . \Carbon\Carbon::parse($s->end_time)->translatedFormat('d F Y'),
                'label_waktu' => $s->start_time?->copy()->locale('id')->translatedFormat('d M Y H:i') . ' - ' . $s->end_time?->copy()->locale('id')->translatedFormat('d M Y H:i'),
                'start_date' => $s->start_time->format('Y-m-d'),
                'end_date' => $s->end_time->format('Y-m-d'),
                'quota' => $s->quota,
                'tertutup' => ! $program->isScheduleOpenForRegistration($s),
            ])
            ->when($untukPendaftaran && ! $superAdmin, fn ($koleksi) => $koleksi->reject(fn (array $j) => $j['tertutup']))
            ->values();

        return response()->json([
            'success' => true,
            'data' => $data
        ]);
    }
}
