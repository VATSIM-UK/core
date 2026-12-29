<?php

namespace App\Jobs\Training;

use App\Jobs\Job;
use Carbon\Carbon;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Dispatches one SyncTheoryExamFromMoodle job per configured theory exam level.
 * Levels with a null quiz ID in services.moodle.theory_exams are skipped.
 */
class SyncTheoryResultsFromMoodle extends Job implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue;

    public function handle(): void
    {
        $startDates = config('services.moodle.theory_exam_start_dates', []);

        foreach (config('services.moodle.theory_exams', []) as $exam => $quizId) {
            if ($quizId === null) {
                continue;
            }

            SyncTheoryExamFromMoodle::dispatch(
                (string) $exam,
                (int) $quizId,
                $this->resolveStartsAt((string) $exam, $startDates[$exam] ?? null),
            );
        }
    }

    private function resolveStartsAt(string $exam, ?string $startDate): ?int
    {
        if (blank($startDate)) {
            return null;
        }

        try {
            return Carbon::parse($startDate)->timestamp;
        } catch (Throwable $e) {
            Log::warning('Invalid Moodle theory exam start date configured', [
                'exam' => $exam,
                'start_date' => $startDate,
                'exception' => $e,
            ]);

            return null;
        }
    }
}
