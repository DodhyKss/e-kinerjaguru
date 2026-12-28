<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        $this->recalculateScores(true);
    }

    public function down(): void
    {
        $this->recalculateScores(false);
    }

    private function recalculateScores(bool $onlyPerformanceDimensions): void
    {
        DB::table('evaluations')->select('id')->chunkById(100, function (Collection $evaluations) use ($onlyPerformanceDimensions) {
            $query = DB::table('evaluation_results')
                ->whereIn('evaluation_id', $evaluations->pluck('id'))
                ->whereNotNull('level_capaian');

            if ($onlyPerformanceDimensions) {
                $query->join('indicators', 'evaluation_results.indicator_id', '=', 'indicators.id')
                    ->whereBetween('indicators.urutan_keseluruhan', [1, 21]);
            }

            $scores = $query->select('evaluation_id')
                ->selectRaw('SUM(level_capaian) as total_skor, AVG(level_capaian) as rata_rata')
                ->groupBy('evaluation_id')
                ->get()
                ->keyBy('evaluation_id');

            foreach ($evaluations as $evaluation) {
                $score = $scores->get($evaluation->id);

                // Perbarui skor lama tanpa mengubah status atau waktu penyuntingan evaluasi.
                DB::table('evaluations')->where('id', $evaluation->id)->update([
                    'total_skor' => $score?->total_skor,
                    'rata_rata' => $score?->rata_rata,
                ]);
            }
        });
    }
};
