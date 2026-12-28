<?php

namespace Tests\Feature;

use App\Models\Dimension;
use App\Models\Evaluation;
use App\Models\EvaluationPeriod;
use App\Models\EvaluationResult;
use App\Models\Guru;
use App\Models\Indicator;
use App\Models\Penilai;
use App\Models\School;
use App\Models\User;
use Database\Seeders\DimensionSeeder;
use Database\Seeders\IndicatorSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class EvaluationScoreTest extends TestCase
{
    use RefreshDatabase;

    private Evaluation $evaluation;

    protected function setUp(): void
    {
        parent::setUp();

        $this->evaluation = $this->makeEvaluation();
    }

    private function makeEvaluation(): Evaluation
    {
        $school = School::firstOrCreate(['nama' => 'Sekolah Uji'], ['status' => 'aktif']);
        $period = EvaluationPeriod::firstOrCreate(['nama' => 'Periode Uji'], [
            'school_id' => $school->id,
            'tahun_ajaran' => '2026/2027',
            'semester' => 'ganjil',
            'tanggal_mulai' => '2026-07-01',
            'tanggal_selesai' => '2026-12-31',
            'status' => 'aktif',
        ]);
        $guruUser = User::factory()->create(['role' => 'guru', 'school_id' => $school->id]);
        $guru = Guru::create([
            'user_id' => $guruUser->id,
            'school_id' => $school->id,
            'nama' => $guruUser->name,
            'jenis_kelamin' => 'L',
        ]);
        $penilai = Penilai::first();
        if (! $penilai) {
            $penilaiUser = User::factory()->create(['role' => 'penilai', 'school_id' => $school->id]);
            $penilai = Penilai::create([
                'user_id' => $penilaiUser->id,
                'school_id' => $school->id,
                'nama' => $penilaiUser->name,
            ]);
        }

        return Evaluation::create([
            'evaluation_period_id' => $period->id,
            'guru_id' => $guru->id,
            'penilai_id' => $penilai->id,
            'status' => 'in_progress',
        ]);
    }

    private function addResult(?int $number, ?int $score, ?Evaluation $evaluation = null): EvaluationResult
    {
        $dimension = Dimension::firstOrCreate(['kode' => 'UJI'], ['nama' => 'Dimensi Uji', 'urutan' => 3]);
        $order = Indicator::count() + 1;
        $indicator = Indicator::create([
            'dimension_id' => $dimension->id,
            'kode' => 'U'.$order,
            'nama' => 'Butir Uji '.$order,
            'deskripsi' => 'Deskripsi butir uji.',
            'urutan' => $order,
            'urutan_keseluruhan' => $number,
        ]);

        return ($evaluation ?? $this->evaluation)->results()->create([
            'indicator_id' => $indicator->id,
            'level_capaian' => $score,
            'status' => $score === null ? 'belum' : 'selesai',
        ]);
    }

    public function test_skor_memakai_nomor_butir_1_sampai_21_dan_mengecualikan_semua_faktor_eksternal(): void
    {
        foreach ([22, 26, 23, 24, 25] as $number) {
            $this->addResult($number, 4);
        }
        $this->addResult(1, 2);
        $this->addResult(21, 3);

        $this->evaluation->calculateScores();
        $this->evaluation->refresh();

        $this->assertSame('5.00', $this->evaluation->total_skor);
        $this->assertSame('2.50', $this->evaluation->rata_rata);
        $this->assertSame(7, $this->evaluation->results()->count());
        $this->assertSame(100, $this->evaluation->progress);
    }

    public function test_seluruh_dimensi_kinerja_menghasilkan_skor_maksimal_84(): void
    {
        $this->seed([DimensionSeeder::class, IndicatorSeeder::class]);
        foreach (Indicator::all() as $indicator) {
            $this->evaluation->results()->create([
                'indicator_id' => $indicator->id,
                'level_capaian' => 4,
                'status' => 'selesai',
            ]);
        }

        $this->evaluation->calculateScores();

        $this->assertSame('84.00', $this->evaluation->total_skor);
        $this->assertSame('4.00', $this->evaluation->rata_rata);
        $this->assertSame(26, $this->evaluation->results()->count());
    }

    public function test_dimensi_yang_belum_dinilai_dan_tanpa_nomor_tidak_masuk_rata_rata(): void
    {
        $this->addResult(1, 4);
        $this->addResult(2, null);
        $this->addResult(22, 1);
        $this->addResult(null, 1);
        $this->addResult(0, 1);

        $this->evaluation->calculateScores();

        $this->assertSame('4.00', $this->evaluation->total_skor);
        $this->assertSame('4.00', $this->evaluation->rata_rata);
    }

    public function test_skor_lama_dikosongkan_jika_hanya_faktor_eksternal_yang_dinilai(): void
    {
        $this->evaluation->update(['total_skor' => 8, 'rata_rata' => 4]);
        $this->addResult(22, 4);
        $this->addResult(26, 4);

        $this->evaluation->calculateScores();
        $this->evaluation->refresh();

        $this->assertNull($this->evaluation->total_skor);
        $this->assertNull($this->evaluation->rata_rata);
        $this->assertSame(2, $this->evaluation->results()->where('status', 'selesai')->count());
    }

    public function test_migrasi_memperbaiki_skor_lama_tanpa_mengubah_status_dan_data_penilaian(): void
    {
        $this->evaluation->update([
            'status' => 'approved',
            'total_skor' => 10,
            'rata_rata' => 3.33,
            'updated_at' => '2026-12-01 10:00:00',
        ]);
        $updatedAt = $this->evaluation->updated_at->toDateTimeString();
        $this->addResult(1, 2);
        $this->addResult(21, 4);
        $external = $this->addResult(22, 4);
        $external->update(['kesimpulan' => 'Pembuktian faktor eksternal.', 'updated_by_name' => 'Admin Pusat', 'edited_at' => now()]);
        $externalAttributes = $external->fresh()->getAttributes();

        $externalOnly = $this->makeEvaluation();
        $externalOnly->update(['total_skor' => 4, 'rata_rata' => 4]);
        $this->addResult(26, 4, $externalOnly);
        $unscored = $this->makeEvaluation();

        $migration = require database_path('migrations/2026_12_28_090000_recalculate_teacher_performance_scores.php');
        $migration->up();

        $this->evaluation->refresh();
        $this->assertSame('6.00', $this->evaluation->total_skor);
        $this->assertSame('3.00', $this->evaluation->rata_rata);
        $this->assertSame('approved', $this->evaluation->status);
        $this->assertSame($updatedAt, $this->evaluation->updated_at->toDateTimeString());
        $this->assertSame($externalAttributes, $external->fresh()->getAttributes());
        $this->assertNull($externalOnly->fresh()->total_skor);
        $this->assertNull($externalOnly->fresh()->rata_rata);
        $this->assertNull($unscored->fresh()->total_skor);
        $this->assertNull($unscored->fresh()->rata_rata);

        $migration->down();

        $this->assertSame('10.00', $this->evaluation->fresh()->total_skor);
        $this->assertSame('3.33', $this->evaluation->fresh()->rata_rata);
        $this->assertSame('4.00', $externalOnly->fresh()->total_skor);
        $this->assertSame('4.00', $externalOnly->fresh()->rata_rata);
    }
}
