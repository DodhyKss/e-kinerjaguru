<?php

namespace App\Http\Controllers;

use App\Models\AssessmentAspect;
use App\Models\Dimension;
use App\Models\DocumentReviewData;
use App\Models\DocumentReviewNote;
use App\Models\Evaluation;
use App\Models\EvaluationPeriod;
use App\Models\EvaluationResult;
use App\Models\Guru;
use App\Models\Indicator;
use App\Models\InterviewData;
use App\Models\InterviewNote;
use App\Models\JenisDokumen;
use App\Models\ObservationData;
use App\Models\ObservationNote;
use App\Models\Penilai;
use App\Models\School;
use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;

class EvaluationController extends Controller
{
    public function index(Request $request)
    {
        $user = Auth::user();

        $query = Evaluation::with(['guru', 'penilai', 'evaluationPeriod'])->latest();

        if ($user->isAdmin() || $user->isKepalaSekolah() || $user->isAdminInternal()) {
            // Admin internal sekolah: read-only, hanya evaluasi gurunya sendiri.
            $lockedSchoolId = $user->isAdmin() ? null : $user->school_id;

            $query->when($lockedSchoolId !== null, function ($q) use ($lockedSchoolId) {
                $q->whereHas('guru', fn ($g) => $g->where('school_id', $lockedSchoolId));
            });
        } elseif ($user->isPenilai()) {
            $assignedGuruIds = $user->penilai->gurus()->pluck('gurus.id');

            if ($user->guru) {
                $query->where(function ($q) use ($user, $assignedGuruIds) {
                    $q->where(function ($q2) use ($user, $assignedGuruIds) {
                        $q2->where('penilai_id', $user->penilai->id)
                            ->whereIn('guru_id', $assignedGuruIds);
                    })->orWhere('guru_id', $user->guru->id);
                });
            } else {
                $query->where('penilai_id', $user->penilai->id)
                    ->whereIn('guru_id', $assignedGuruIds);
            }
        } elseif ($user->isGuru()) {
            $query->where('guru_id', $user->guru->id);
        } else {
            abort(403);
        }

        if ($request->filled('period_id')) {
            $query->where('evaluation_period_id', $request->period_id);
        }
        if ($request->filled('guru_id')) {
            $query->where('guru_id', $request->guru_id);
        }
        if ($request->filled('penilai_id')) {
            $query->where('penilai_id', $request->penilai_id);
        }
        if ($request->filled('status')) {
            $query->where('status', $request->status);
        }
        // Filter pembuktian kosong: Banyak indikator yang belum diisi sama sekali
        // oleh asesor sehingga perlu diperbaiki Admin Pusat.
        if ($request->boolean('pembuktian_kosong')) {
            $query->whereHas('results', function ($q) {
                $q->where(function ($q) {
                    $q->where('status', 'belum')
                        ->orWhereNull('level_capaian')
                        ->orWhereNull('kesimpulan');
                });
            });
        }

        if ($request->filled('school_id') && ! $user->isAdminInternal()) {
            $query->whereHas('guru', function ($q) use ($request) {
                $q->where('school_id', $request->school_id);
            });
        }

        $evaluations = $query->paginate(15)->withQueryString();

        // Periode, guru, dan asesor dibatasi ke sekolah sendiri bila aktor
        // school-scoped (kepala sekolah & admin internal sekolah).
        $lockedPeriodSchoolId = $user->isSchoolScoped() ? $user->school_id : null;

        $periods = EvaluationPeriod::when($lockedPeriodSchoolId !== null, function ($q) use ($lockedPeriodSchoolId) {
            $q->where('school_id', $lockedPeriodSchoolId);
        })->orderBy('nama', 'desc')->get();

        // Fetch relevant gurus for the dropdown
        if ($user->isAdmin() || $user->isKepalaSekolah() || $user->isAdminInternal()) {
            $gurus = Guru::when($user->isSchoolScoped(), function ($q) use ($user) {
                $q->where('school_id', $user->school_id);
            })->orderBy('nama')->get();
        } elseif ($user->isPenilai()) {
            $gurus = $user->penilai->gurus()->orderBy('nama')->get();
        } else {
            $gurus = collect([]); // Guru doesn't need to filter by Guru
        }

        // Fetch relevant penilais
        if ($user->isAdmin() || $user->isKepalaSekolah() || $user->isAdminInternal()) {
            $penilais = Penilai::when($user->isSchoolScoped(), function ($q) use ($user) {
                $q->where('school_id', $user->school_id);
            })->orderBy('nama')->get();
        } else {
            $penilais = collect([]);
        }

        // Fetch schools (Only Admin can filter by school)
        if ($user->isAdmin()) {
            $schools = School::orderBy('nama')->get();
        } else {
            $schools = collect([]);
        }

        return view('evaluations.index', compact('evaluations', 'periods', 'gurus', 'penilais', 'schools'));
    }

    /**
     * Aktor yang boleh membuat penugasan evaluasi baru.
     * Admin Pusat bebas, sedangkan Kepala Sekolah & Admin Internal Sekolah
     * selalu terkunci ke sekolahnya sendiri.
     */
    private function canCreatePenugasan(): bool
    {
        $user = Auth::user();

        return $user->isAdmin() || $user->isKepalaSekolah() || $user->isAdminInternal();
    }

    /**
     * Pastikan periode, guru, dan penilai berada di sekolah yang boleh dikelola aktor.
     */
    private function authorizePenugasanSchool(?EvaluationPeriod $period, ?Guru $guru, ?Penilai $penilai): void
    {
        $user = Auth::user();

        if (! $user->isSchoolScoped()) {
            return;
        }

        $schoolId = $user->school_id;
        $allowed = ($period === null || $period->school_id === $schoolId)
            && ($guru === null || $guru->school_id === $schoolId)
            && ($penilai === null || $penilai->school_id === $schoolId);

        if (! $allowed) {
            abort(403, 'Anda hanya dapat menugaskan evaluasi untuk sekolah Anda sendiri.');
        }
    }

    /**
     * Aktor yang boleh melihat detail & laporan evaluasi (read-only).
     *
     * Admin Pusat bebas, Kepala Sekolah & Admin Internal Sekolah hanya untuk
     * evaluasi guru di sekolahnya, selain itu sesuai penugasan masing-masing.
     */
    private function canViewEvaluation(Evaluation $evaluation): bool
    {
        $user = Auth::user();

        if ($user->isAdmin()) {
            return true;
        }

        if ($user->isSchoolScoped() && $evaluation->guru->school_id === $user->school_id) {
            return true;
        }

        return ($user->penilai && $evaluation->penilai_id === $user->penilai->id)
            || ($user->guru && $evaluation->guru_id === $user->guru->id);
    }

    public function create()
    {
        $user = Auth::user();
        if (! $this->canCreatePenugasan()) {
            abort(403);
        }

        // Pastikan setiap User dengan role kepala_sekolah memiliki record di tabel penilais
        $kepalaSekolahUsers = User::with('kepalaSekolah')->where('role', 'kepala_sekolah')->get();
        foreach ($kepalaSekolahUsers as $kepsekUser) {
            Penilai::updateOrCreate(
                ['user_id' => $kepsekUser->id],
                [
                    'school_id' => $kepsekUser->school_id,
                    'nama' => $kepsekUser->name,
                    'nip' => $kepsekUser->kepalaSekolah ? $kepsekUser->kepalaSekolah->nip : null,
                    'pangkat_golongan_id' => $kepsekUser->kepalaSekolah ? $kepsekUser->kepalaSekolah->pangkat_golongan_id : null,
                    'jabatan' => 'Kepala Sekolah',
                    'instansi' => $kepsekUser->school ? $kepsekUser->school->nama : null,
                    'no_telepon' => $kepsekUser->kepalaSekolah ? $kepsekUser->kepalaSekolah->no_telepon : null,
                    'status' => $kepsekUser->is_active ? 'aktif' : 'nonaktif',
                ]
            );
        }

        // Ambil periode aktif. Admin internal sekolah hanya boleh memakai
        // periode milik sekolahnya sendiri, sama seperti daftar evaluasinya.
        $periods = EvaluationPeriod::when($user->isAdminInternal(), function ($q) use ($user) {
            $q->where('school_id', $user->school_id);
        })->where('status', 'aktif')->get();

        // Ambil guru dan penilai (termasuk Kepala Sekolah yang disinkronisasi) sesuai scope
        if ($user->isSchoolScoped()) {
            $gurus = Guru::where('school_id', $user->school_id)->orderBy('nama')->get();
            $penilais = Penilai::with(['user', 'gurus', 'school'])
                ->where('school_id', $user->school_id)
                ->where('status', 'aktif')
                ->orderBy('user_id', 'desc')
                ->orderBy('nama')
                ->get()
                ->unique('nama');
        } else {
            $gurus = Guru::with('school')->orderBy('nama')->get();
            $penilais = Penilai::with(['user', 'gurus', 'school'])
                ->where('status', 'aktif')
                ->orderBy('user_id', 'desc')
                ->orderBy('nama')
                ->get()
                ->unique('nama');
        }

        return view('evaluations.create', compact('periods', 'gurus', 'penilais'));
    }

    public function store(Request $request)
    {
        $user = Auth::user();
        if (! $this->canCreatePenugasan()) {
            abort(403);
        }

        // Pastikan sinkronisasi terbaru sebelum validasi store
        $kepalaSekolahUsers = User::with('kepalaSekolah')->where('role', 'kepala_sekolah')->get();
        foreach ($kepalaSekolahUsers as $kepsekUser) {
            Penilai::updateOrCreate(
                ['user_id' => $kepsekUser->id],
                [
                    'school_id' => $kepsekUser->school_id,
                    'nama' => $kepsekUser->name,
                    'nip' => $kepsekUser->kepalaSekolah ? $kepsekUser->kepalaSekolah->nip : null,
                    'pangkat_golongan_id' => $kepsekUser->kepalaSekolah ? $kepsekUser->kepalaSekolah->pangkat_golongan_id : null,
                    'jabatan' => 'Kepala Sekolah',
                    'instansi' => $kepsekUser->school ? $kepsekUser->school->nama : null,
                    'no_telepon' => $kepsekUser->kepalaSekolah ? $kepsekUser->kepalaSekolah->no_telepon : null,
                    'status' => $kepsekUser->is_active ? 'aktif' : 'nonaktif',
                ]
            );
        }

        // Mode ALL: tugaskan sekaligus ke semua guru yang ditugaskan pada asesor terpilih
        if ($request->boolean('assign_all')) {
            $validated = $request->validate([
                'evaluation_period_id' => 'required|exists:evaluation_periods,id',
                'penilai_id' => 'required|exists:penilais,id',
            ]);

            $periodId = $validated['evaluation_period_id'];
            $period = EvaluationPeriod::findOrFail($periodId);
            $penilai = Penilai::findOrFail($validated['penilai_id']);

            // Kepala Sekolah & Admin Internal Sekolah: periode dan asesor harus milik sekolahnya
            $this->authorizePenugasanSchool($period, null, $penilai);

            // Guru milik asesor ini (jika Kepala Sekolah: seluruh guru di sekolahnya)
            if ($penilai->jabatan === 'Kepala Sekolah') {
                $gurus = Guru::where('school_id', $penilai->school_id)->orderBy('nama')->get();
            } else {
                $gurus = $penilai->gurus()->orderBy('nama')->get();
            }

            $existingGuruIds = Evaluation::where('evaluation_period_id', $periodId)->pluck('guru_id');

            $created = 0;
            $skipped = 0;
            foreach ($gurus as $guru) {
                // Admin internal sekolah tidak boleh menugaskan guru sekolah lain
                if ($user->isSchoolScoped() && $guru->school_id !== $user->school_id) {
                    continue;
                }

                // Lewati guru yang sudah memiliki penugasan evaluasi pada periode ini
                if ($existingGuruIds->contains($guru->id)) {
                    $skipped++;

                    continue;
                }

                // Lewati agar asesor tidak menilai dirinya sendiri
                if ($penilai->user_id && $guru->user_id && $penilai->user_id === $guru->user_id) {
                    $skipped++;

                    continue;
                }

                Evaluation::create([
                    'evaluation_period_id' => $periodId,
                    'guru_id' => $guru->id,
                    'penilai_id' => $penilai->id,
                    'status' => 'draft',
                ]);
                $created++;
            }

            if ($created === 0) {
                return redirect()->route('evaluations.index')
                    ->with('error', "Tidak ada penugasan baru yang dibuat. {$skipped} guru sudah memiliki penugasan evaluasi pada periode ini.");
            }

            $message = "{$created} penugasan evaluasi berhasil dibuat sekaligus untuk Asesor {$penilai->nama}.";
            if ($skipped > 0) {
                $message .= " {$skipped} guru dilewati karena sudah memiliki penugasan pada periode ini.";
            }

            return redirect()->route('evaluations.index')->with('success', $message);
        }

        $validated = $request->validate([
            'evaluation_period_id' => 'required|exists:evaluation_periods,id',
            'guru_id' => 'required|exists:gurus,id',
            'penilai_id' => 'required|exists:penilais,id',
        ]);

        $period = EvaluationPeriod::findOrFail($validated['evaluation_period_id']);
        $guru = Guru::findOrFail($validated['guru_id']);
        $penilai = Penilai::findOrFail($validated['penilai_id']);

        // Kepala Sekolah & Admin Internal Sekolah: periode, guru, dan penilai
        // harus berasal dari sekolahnya masing-masing.
        $this->authorizePenugasanSchool($period, $guru, $penilai);

        if ($penilai->user_id && $guru->user_id && $penilai->user_id === $guru->user_id) {
            return back()->with('error', 'Seorang Asesor tidak dapat menilai dirinya sendiri.')->withInput();
        }

        // Cek apakah sudah ada evaluasi untuk guru ini di periode ini
        $exists = Evaluation::where('evaluation_period_id', $validated['evaluation_period_id'])
            ->where('guru_id', $validated['guru_id'])
            ->exists();

        if ($exists) {
            return back()->with('error', 'Guru tersebut sudah memiliki penugasan evaluasi pada periode ini.')->withInput();
        }

        Evaluation::create([
            'evaluation_period_id' => $validated['evaluation_period_id'],
            'guru_id' => $validated['guru_id'],
            'penilai_id' => $validated['penilai_id'],
            'status' => 'draft',
        ]);

        return redirect()->route('evaluations.index')->with('success', 'Penugasan evaluasi berhasil dibuat.');
    }

    public function edit(Evaluation $evaluation)
    {
        $user = Auth::user();
        if (! $user->isAdmin() && ! $user->isKepalaSekolah()) {
            abort(403);
        }

        if ($user->isKepalaSekolah() && $evaluation->guru->school_id !== $user->school_id) {
            abort(403);
        }

        // Ambil periode aktif
        $periods = EvaluationPeriod::where('status', 'aktif')->get();

        if ($user->isKepalaSekolah()) {
            $gurus = Guru::where('school_id', $user->school_id)->orderBy('nama')->get();
            $penilais = Penilai::with(['user', 'gurus', 'school'])
                ->where('school_id', $user->school_id)
                ->where('status', 'aktif')
                ->orderBy('user_id', 'desc')
                ->orderBy('nama')
                ->get()
                ->unique('nama');
        } else {
            $gurus = Guru::with('school')->orderBy('nama')->get();
            $penilais = Penilai::with(['user', 'gurus', 'school'])
                ->where('status', 'aktif')
                ->orderBy('user_id', 'desc')
                ->orderBy('nama')
                ->get()
                ->unique('nama');
        }

        return view('evaluations.edit', compact('evaluation', 'periods', 'gurus', 'penilais'));
    }

    public function update(Request $request, Evaluation $evaluation)
    {
        $user = Auth::user();
        if (! $user->isAdmin() && ! $user->isKepalaSekolah()) {
            abort(403);
        }

        $validated = $request->validate([
            'evaluation_period_id' => 'required|exists:evaluation_periods,id',
            'guru_id' => 'required|exists:gurus,id',
            'penilai_id' => 'required|exists:penilais,id',
        ]);

        $guru = Guru::findOrFail($validated['guru_id']);
        $penilai = Penilai::findOrFail($validated['penilai_id']);

        if ($penilai->user_id && $guru->user_id && $penilai->user_id === $guru->user_id) {
            return back()->with('error', 'Seorang Asesor tidak dapat menilai dirinya sendiri.')->withInput();
        }

        if ($user->isKepalaSekolah()) {
            if ($guru->school_id !== $user->school_id || $penilai->school_id !== $user->school_id) {
                abort(403, 'Anda hanya dapat menugaskan evaluasi untuk sekolah Anda sendiri.');
            }
        }

        $exists = Evaluation::where('evaluation_period_id', $validated['evaluation_period_id'])
            ->where('guru_id', $validated['guru_id'])
            ->where('id', '!=', $evaluation->id)
            ->exists();

        if ($exists) {
            return back()->with('error', 'Guru tersebut sudah memiliki penugasan evaluasi pada periode ini.')->withInput();
        }

        $evaluation->update([
            'evaluation_period_id' => $validated['evaluation_period_id'],
            'guru_id' => $validated['guru_id'],
            'penilai_id' => $validated['penilai_id'],
        ]);

        return redirect()->route('evaluations.index')->with('success', 'Data penugasan evaluasi berhasil diperbarui.');
    }

    public function destroy(Evaluation $evaluation)
    {
        $user = Auth::user();
        if (! $user->isAdmin() && ! $user->isKepalaSekolah()) {
            abort(403);
        }

        if ($user->isKepalaSekolah() && $evaluation->guru->school_id !== $user->school_id) {
            abort(403);
        }

        $evaluation->delete();

        return redirect()->route('evaluations.index')->with('success', 'Data penugasan evaluasi berhasil dihapus/dibatalkan.');
    }

    public function show(Evaluation $evaluation)
    {
        $user = Auth::user();

        if (! $this->canViewEvaluation($evaluation)) {
            abort(403);
        }

        $evaluation->load(['guru', 'penilai', 'evaluationPeriod', 'results.indicator.dimension']);

        // Initialize results if empty
        if ($evaluation->results->isEmpty() && $user->isPenilai() && in_array($evaluation->status, ['draft', 'in_progress'])) {
            $this->initializeResults($evaluation);
            $evaluation->load('results.indicator.dimension');
        }

        $dimensions = Dimension::with(['indicators' => function ($q) {
            $q->with(['achievementLevels', 'assessmentAspects']);
        }])->orderBy('urutan')->get();

        // Group results by indicator ID for easy access in view
        $resultsMap = $evaluation->results->keyBy('indicator_id');

        return view('evaluations.show', compact('evaluation', 'dimensions', 'resultsMap'));
    }

    public function report(Evaluation $evaluation)
    {
        if (! $this->canViewEvaluation($evaluation)) {
            abort(403);
        }

        $evaluation->load(['guru', 'penilai', 'evaluationPeriod', 'rekomendasi', 'results.indicator.dimension']);

        $dimensions = Dimension::with(['indicators' => function ($q) {
            $q->with(['achievementLevels', 'assessmentAspects']);
        }])->orderBy('urutan')->get();

        // Group results by indicator ID for easy access in view
        $resultsMap = $evaluation->results->keyBy('indicator_id');

        return view('evaluations.report', compact('evaluation', 'dimensions', 'resultsMap'));
    }

    private function initializeResults(Evaluation $evaluation)
    {
        $indicators = Indicator::all();
        $results = [];
        foreach ($indicators as $ind) {
            $results[] = [
                'evaluation_id' => $evaluation->id,
                'indicator_id' => $ind->id,
                'status' => 'belum',
                'created_at' => now(),
                'updated_at' => now(),
            ];
        }
        EvaluationResult::insert($results);

        if ($evaluation->status === 'draft') {
            $evaluation->update(['status' => 'in_progress']);
        }
    }

    public function indicatorForm(Evaluation $evaluation, Indicator $indicator)
    {
        $user = Auth::user();
        $isAssignedPenilai = $user->penilai && $evaluation->penilai_id === $user->penilai->id;
        $isKepsekOfSchool = $user->isKepalaSekolah() && $evaluation->guru->school_id === $user->school_id;

        // Admin Pusat boleh menyunting pembuktian kapan saja, termasuk yang sudah selesai.
        if (! $isAssignedPenilai && ! $isKepsekOfSchool && ! $user->isAdmin()) {
            abort(403);
        }

        $result = EvaluationResult::firstOrCreate([
            'evaluation_id' => $evaluation->id,
            'indicator_id' => $indicator->id,
        ]);

        $indicator->load(['achievementLevels', 'observationAspects', 'documentReviewAspects', 'interviewAspects']);
        $result->load(['observationData', 'observationNote', 'documentReviewData', 'documentReviewNote', 'interviewData', 'interviewNote']);

        $isAdminEdit = $user->isAdmin();

        return view('evaluations.indicator-form', compact('evaluation', 'indicator', 'result', 'isAdminEdit'));
    }

    public function saveIndicatorForm(Request $request, Evaluation $evaluation, Indicator $indicator)
    {
        $user = Auth::user();
        $isAssignedPenilai = $user->penilai && $evaluation->penilai_id === $user->penilai->id;
        $isKepsekOfSchool = $user->isKepalaSekolah() && $evaluation->guru->school_id === $user->school_id;

        if (! $isAssignedPenilai && ! $isKepsekOfSchool && ! $user->isAdmin()) {
            abort(403);
        }

        $request->validate([
            'level_capaian' => 'required|integer|min:1|max:4',
            'kesimpulan' => 'required|string',
        ]);

        $isAdminEdit = $user->isAdmin();

        DB::transaction(function () use ($request, $evaluation, $indicator, $user, $isAdminEdit) {
            $result = EvaluationResult::firstOrCreate([
                'evaluation_id' => $evaluation->id,
                'indicator_id' => $indicator->id,
            ]);

            $result->update([
                'level_capaian' => $request->level_capaian,
                'kesimpulan' => $request->kesimpulan,
                'status' => 'selesai',
            ]);

            // Jejak audit hanya diisi bila penyunting adalah Admin Pusat, sehingga
            // "diisi oleh admin" tetap terbedakan dari "diisi oleh penilai".
            if ($isAdminEdit) {
                $result->update([
                    'updated_by_user_id' => $user->id,
                    'updated_by_name' => $user->name,
                    'edited_at' => now(),
                ]);
            }

            // Save Observation Data
            if ($request->has('observation')) {
                foreach ($request->observation as $aspectId => $hasil) {
                    ObservationData::updateOrCreate(
                        ['evaluation_result_id' => $result->id, 'assessment_aspect_id' => $aspectId],
                        ['hasil' => $hasil]
                    );
                }
            }
            if ($request->has('observation_note')) {
                ObservationNote::updateOrCreate(
                    ['evaluation_result_id' => $result->id],
                    ['catatan' => $request->observation_note]
                );
            }

            // Save Document Review Data
            if ($request->has('document_review')) {
                foreach ($request->document_review as $aspectId => $hasil) {
                    DocumentReviewData::updateOrCreate(
                        ['evaluation_result_id' => $result->id, 'assessment_aspect_id' => $aspectId],
                        ['hasil' => $hasil]
                    );
                }
            }
            if ($request->has('document_review_note')) {
                DocumentReviewNote::updateOrCreate(
                    ['evaluation_result_id' => $result->id],
                    ['catatan' => $request->document_review_note]
                );
            }

            // Save Interview Data
            if ($request->has('interview')) {
                foreach ($request->interview as $aspectId => $respondenData) {
                    foreach ($respondenData as $responden => $hasil) {
                        InterviewData::updateOrCreate(
                            [
                                'evaluation_result_id' => $result->id,
                                'assessment_aspect_id' => $aspectId,
                                'responden' => $responden,
                            ],
                            ['hasil' => $hasil ?? '']
                        );
                    }
                }
            }
            if ($request->has('interview_note')) {
                InterviewNote::updateOrCreate(
                    ['evaluation_result_id' => $result->id],
                    ['catatan' => $request->interview_note]
                );
            }

            // Update evaluation score
            $evaluation->calculateScores();
        });

        return redirect()->route('evaluations.show', $evaluation)->with('success', 'Data evaluasi indikator berhasil disimpan.');
    }

    public function uploadDokumenForm(Evaluation $evaluation, Indicator $indicator)
    {
        $user = Auth::user();
        // Hanya Guru yang dinilai yang boleh akses
        if (! $user->guru || $evaluation->guru_id !== $user->guru->id) {
            abort(403);
        }

        if ($evaluation->status !== 'in_progress' && $evaluation->status !== 'draft') {
            return back()->with('error', 'Evaluasi sudah tidak bisa diubah.');
        }

        $result = EvaluationResult::firstOrCreate([
            'evaluation_id' => $evaluation->id,
            'indicator_id' => $indicator->id,
        ]);

        $indicator->load('documentReviewAspects');
        $result->load('documentReviewData');

        return view('evaluations.upload-dokumen', compact('evaluation', 'indicator', 'result'));
    }

    public function storeDokumen(Request $request, Evaluation $evaluation, Indicator $indicator)
    {
        $user = Auth::user();
        if (! $user->guru || $evaluation->guru_id !== $user->guru->id) {
            abort(403);
        }

        $request->validate([
            'dokumen.*' => 'nullable|file|mimes:pdf,jpg,jpeg,png|max:5120',
        ]);

        $result = EvaluationResult::firstOrCreate([
            'evaluation_id' => $evaluation->id,
            'indicator_id' => $indicator->id,
        ]);

        if ($request->hasFile('dokumen')) {
            foreach ($request->file('dokumen') as $aspectId => $file) {
                if ($file->isValid()) {
                    // Cek data lama
                    $existingData = DocumentReviewData::where('evaluation_result_id', $result->id)
                        ->where('assessment_aspect_id', $aspectId)
                        ->first();

                    // Hapus file lama jika ada di folder public/
                    if ($existingData && $existingData->file_path) {
                        $oldFilePath = public_path($existingData->file_path);
                        if (file_exists($oldFilePath) && is_file($oldFilePath)) {
                            unlink($oldFilePath);
                        }
                    }

                    // Simpan file baru langsung ke folder public/dokumen_guru
                    $filename = time().'_'.uniqid().'.'.$file->getClientOriginalExtension();
                    $file->move(public_path('dokumen_guru'), $filename);
                    $path = 'dokumen_guru/'.$filename;
                    $originalName = $file->getClientOriginalName();

                    DocumentReviewData::updateOrCreate(
                        ['evaluation_result_id' => $result->id, 'assessment_aspect_id' => $aspectId],
                        ['file_path' => $path, 'original_filename' => $originalName]
                    );
                }
            }
        }

        return redirect()->route('evaluations.show', $evaluation)->with('success', 'Dokumen bukti berhasil diunggah.');
    }

    public function generalUploadForm(Evaluation $evaluation)
    {
        $user = Auth::user();
        if (! $user->guru || $evaluation->guru_id !== $user->guru->id) {
            abort(403);
        }

        if ($evaluation->status !== 'in_progress' && $evaluation->status !== 'draft') {
            return back()->with('error', 'Evaluasi sudah tidak bisa diubah.');
        }

        // Ambil indikator yang memiliki observasi dokumen (has_telaah_dokumen = true)
        // beserta aspek penilaiannya (metode telaah_dokumen)
        $indicators = Indicator::where('indicators.has_telaah_dokumen', true)
            ->with(['documentReviewAspects'])
            ->join('dimensions', 'indicators.dimension_id', '=', 'dimensions.id')
            ->orderBy('dimensions.urutan')
            ->orderBy('indicators.urutan_keseluruhan')
            ->select('indicators.*')
            ->get();

        $jenisDokumens = JenisDokumen::with(['assessmentAspects' => function ($q) {
            $q->select('id', 'jenis_dokumen_id');
        }])->get();

        return view('evaluations.upload-general', compact('evaluation', 'indicators', 'jenisDokumens'));
    }

    public function storeGeneralUpload(Request $request, Evaluation $evaluation)
    {
        $user = Auth::user();
        if (! $user->guru || $evaluation->guru_id !== $user->guru->id) {
            abort(403);
        }

        if ($evaluation->status !== 'in_progress' && $evaluation->status !== 'draft') {
            return back()->with('error', 'Evaluasi sudah tidak bisa diubah.');
        }

        $request->validate([
            'dokumen' => 'required|file|mimes:pdf,jpg,jpeg,png|max:5120',
            'aspect_ids' => 'required|array',
            'aspect_ids.*' => 'exists:assessment_aspects,id',
        ]);

        if ($request->hasFile('dokumen')) {
            $file = $request->file('dokumen');
            if ($file->isValid()) {
                $filename = time().'_'.uniqid().'.'.$file->getClientOriginalExtension();
                $file->move(public_path('dokumen_guru'), $filename);
                $path = 'dokumen_guru/'.$filename;
                $originalName = $file->getClientOriginalName();

                // Dapatkan indicator_id dari masing-masing aspect_id
                $aspects = AssessmentAspect::whereIn('id', $request->aspect_ids)->get();

                foreach ($aspects as $aspect) {
                    $result = EvaluationResult::firstOrCreate([
                        'evaluation_id' => $evaluation->id,
                        'indicator_id' => $aspect->indicator_id,
                    ]);

                    // Cek data lama untuk ditimpa file barunya
                    $existingData = DocumentReviewData::where('evaluation_result_id', $result->id)
                        ->where('assessment_aspect_id', $aspect->id)
                        ->first();

                    if ($existingData && $existingData->file_path) {
                        $oldFilePath = public_path($existingData->file_path);
                        // Hapus file lama jika ada yang sama (opsional, tapi karena di-upload general, satu file bisa dipakai barengan
                        // Jadi kita biarkan saja file fisiknya, atau hanya unlink jika ini referensi terakhir.
                        // Namun lebih amannya, biarkan file lamanya tetap ada di storage, hanya update recordnya saja.
                    }

                    DocumentReviewData::updateOrCreate(
                        ['evaluation_result_id' => $result->id, 'assessment_aspect_id' => $aspect->id],
                        ['file_path' => $path, 'original_filename' => $originalName]
                    );
                }
            }
        }

        return redirect()->route('evaluations.show', $evaluation)->with('success', 'Dokumen bukti general berhasil diunggah dan ditautkan ke aspek terpilih.');
    }

    public function submit(Evaluation $evaluation)
    {
        $user = Auth::user();
        $isAssignedPenilai = $user->penilai && $evaluation->penilai_id === $user->penilai->id;
        $isKepsekOfSchool = $user->isKepalaSekolah() && $evaluation->guru->school_id === $user->school_id;

        if (! $isAssignedPenilai && ! $isKepsekOfSchool) {
            abort(403);
        }

        // Check if all indicators are completed
        $totalIndicators = Indicator::count();
        $completedResults = $evaluation->results()->where('status', 'selesai')->count();

        if ($completedResults < $totalIndicators) {
            return back()->with('error', "Evaluasi belum selesai. Baru $completedResults dari $totalIndicators indikator yang dinilai.");
        }

        $evaluation->update([
            'status' => 'completed',
            'tanggal_selesai' => now(),
        ]);

        return redirect()->route('evaluations.show', $evaluation)->with('success', 'Evaluasi berhasil disubmit ke Kepala Sekolah.');
    }

    public function approve(Request $request, Evaluation $evaluation)
    {
        if (! Auth::user()->isKepalaSekolah() || $evaluation->guru->school_id !== Auth::user()->school_id) {
            abort(403);
        }

        $request->validate([
            'catatan_kepala_sekolah' => 'nullable|string',
        ]);

        $evaluation->update([
            'status' => 'approved',
            'catatan_kepala_sekolah' => $request->catatan_kepala_sekolah,
        ]);

        return back()->with('success', 'Hasil evaluasi berhasil disetujui.');
    }

    public function showIndicator(Evaluation $evaluation, Indicator $indicator)
    {
        if (! $this->canViewEvaluation($evaluation)) {
            abort(403);
        }

        $result = EvaluationResult::firstOrCreate([
            'evaluation_id' => $evaluation->id,
            'indicator_id' => $indicator->id,
        ]);

        $indicator->load(['achievementLevels', 'observationAspects', 'documentReviewAspects', 'interviewAspects']);
        $result->load(['observationData', 'observationNote', 'documentReviewData', 'documentReviewNote', 'interviewData', 'interviewNote']);

        $isReadOnly = true;

        return view('evaluations.indicator-form', compact('evaluation', 'indicator', 'result', 'isReadOnly'));
    }
}
