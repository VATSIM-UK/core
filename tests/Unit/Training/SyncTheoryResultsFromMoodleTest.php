<?php

namespace Tests\Unit\Training;

use App\Jobs\Training\SyncTheoryExamFromMoodle;
use App\Jobs\Training\SyncTheoryResultsFromMoodle;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Tests\TestCase;

class SyncTheoryResultsFromMoodleTest extends TestCase
{
    public function test_dispatches_one_sync_per_configured_exam_and_skips_null_levels(): void
    {
        Queue::fake();

        config(['services.moodle.theory_exams' => ['S1' => null, 'S2' => null, 'S3' => null, 'C1' => null]]);

        (new SyncTheoryResultsFromMoodle)->handle();

        Queue::assertNothingPushed();

        config(['services.moodle.theory_exams' => [
            'S1' => 101,
            'S2' => null,
            'S3' => 303,
            'C1' => null,
        ]]);

        (new SyncTheoryResultsFromMoodle)->handle();

        Queue::assertPushed(SyncTheoryExamFromMoodle::class, 2);
        Queue::assertPushed(SyncTheoryExamFromMoodle::class, fn (SyncTheoryExamFromMoodle $job) => $this->jobHas($job, 'S1', 101));
        Queue::assertPushed(SyncTheoryExamFromMoodle::class, fn (SyncTheoryExamFromMoodle $job) => $this->jobHas($job, 'S3', 303));
    }

    public function test_s1_only_imports_attempts_started_from_the_official_cutoff(): void
    {
        config(['services.moodle.database' => DB::getDatabaseName()]);

        DB::statement('CREATE TEMPORARY TABLE mdl_user AS SELECT 1 AS id, ? AS username', [$this->user->id]);
        DB::statement('CREATE TEMPORARY TABLE mdl_quiz AS SELECT 3153 AS id, 100 AS grade, 100 AS sumgrades');
        DB::statement("CREATE TEMPORARY TABLE mdl_grade_items AS SELECT 3153 AS iteminstance, 'mod' AS itemtype, 'quiz' AS itemmodule, 0 AS itemnumber, 80 AS gradepass");
        DB::statement('CREATE TEMPORARY TABLE mdl_quiz_attempts (userid INT, quiz INT, state VARCHAR(20), timestart INT, timefinish INT, sumgrades INT)');

        $cutoff = strtotime('2027-01-01 12:00:00 UTC');
        DB::table('mdl_quiz_attempts')->insert([
            ['userid' => 1, 'quiz' => 3153, 'state' => 'finished', 'timestart' => $cutoff - 1, 'timefinish' => $cutoff + 60, 'sumgrades' => 100],
            ['userid' => 1, 'quiz' => 3153, 'state' => 'finished', 'timestart' => $cutoff, 'timefinish' => $cutoff + 120, 'sumgrades' => 70],
        ]);

        $job = new SyncTheoryExamFromMoodle('S1', 3153);
        foreach ([null, '', 'invalid'] as $from) {
            config(['services.moodle.s1_official_from' => $from]);
            $job->handle();
            $this->assertFalse($this->user->theoryExamResults()->exists());
        }

        config(['services.moodle.s1_official_from' => '2027-01-01 12:00:00']);
        $job->handle();

        $this->assertSame(['F'], $this->user->theoryExamResults()->where('exam', 'S1')->pluck('result')->all());
    }

    private function jobHas(SyncTheoryExamFromMoodle $job, string $exam, int $quizId): bool
    {
        $reflection = new \ReflectionClass($job);

        return $reflection->getProperty('exam')->getValue($job) === $exam
            && $reflection->getProperty('quizId')->getValue($job) === $quizId;
    }
}
