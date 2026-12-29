<?php

namespace Tests\Unit\Training;

use App\Jobs\Training\SyncTheoryExamFromMoodle;
use App\Jobs\Training\SyncTheoryResultsFromMoodle;
use Carbon\Carbon;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

class SyncTheoryResultsFromMoodleTest extends TestCase
{
    public function test_dispatches_one_sync_per_configured_exam_and_skips_null_levels(): void
    {
        Queue::fake();

        config([
            'services.moodle.theory_exams' => ['S1' => null, 'S2' => null, 'S3' => null, 'C1' => null],
            'services.moodle.theory_exam_start_dates' => [],
        ]);

        (new SyncTheoryResultsFromMoodle)->handle();

        Queue::assertNothingPushed();

        config([
            'services.moodle.theory_exams' => [
                'S1' => 101,
                'S2' => null,
                'S3' => 303,
                'C1' => null,
            ],
            'services.moodle.theory_exam_start_dates' => [
                'S1' => '2026-12-01 00:00:00',
                'S3' => '',
            ],
        ]);

        (new SyncTheoryResultsFromMoodle)->handle();

        Queue::assertPushed(SyncTheoryExamFromMoodle::class, 2);
        Queue::assertPushed(SyncTheoryExamFromMoodle::class, fn (SyncTheoryExamFromMoodle $job) => $this->jobHas($job, 'S1', 101, Carbon::parse('2026-12-01 00:00:00')->timestamp));
        Queue::assertPushed(SyncTheoryExamFromMoodle::class, fn (SyncTheoryExamFromMoodle $job) => $this->jobHas($job, 'S3', 303, null));
    }

    public function test_configures_new_theory_exam_course_ids(): void
    {
        $this->assertSame(3153, config('services.moodle.theory_exams.S1'));
        $this->assertSame(3152, config('services.moodle.theory_exams.S2'));
        $this->assertSame(3148, config('services.moodle.theory_exams.S3'));
        $this->assertSame(3154, config('services.moodle.theory_exams.C1'));
    }

    public function test_configures_start_dates_for_new_theory_exam_levels(): void
    {
        $this->assertSame('2026-12-29 00:00:00', config('services.moodle.theory_exam_start_dates.S1'));
        $this->assertSame('2026-12-29 00:00:00', config('services.moodle.theory_exam_start_dates.S2'));
        $this->assertSame('2026-12-29 00:00:00', config('services.moodle.theory_exam_start_dates.S3'));
        $this->assertSame('2026-12-29 00:00:00', config('services.moodle.theory_exam_start_dates.C1'));
    }

    public function test_only_syncs_moodle_attempts_on_or_after_the_configured_start_date(): void
    {
        $originalConnection = config('database.default');
        $originalMoodleDatabase = config('services.moodle.database');

        config([
            'database.connections.moodle_testing' => [
                'driver' => 'sqlite',
                'database' => ':memory:',
                'prefix' => '',
            ],
            'services.moodle.database' => 'main',
        ]);
        DB::setDefaultConnection('moodle_testing');

        try {
            $this->createMoodleTestingSchema();

            $cutoff = Carbon::parse('2026-12-01 00:00:00')->timestamp;
            $this->insertMoodleAttempt(1001, $cutoff - 1);
            $this->insertMoodleAttempt(1002, $cutoff);
            $this->insertMoodleAttempt(1003, $cutoff + 1);

            (new SyncTheoryExamFromMoodle('S1', 3153, $cutoff))->handle();

            $rows = DB::table('training_theory_results')->orderBy('account_id')->get(['account_id', 'exam', 'exam_datetime', 'result']);

            $this->assertCount(2, $rows);
            $this->assertSame([1002, 1003], $rows->pluck('account_id')->map(fn ($id) => (int) $id)->all());
            $this->assertSame(['S1', 'S1'], $rows->pluck('exam')->all());
            $this->assertSame([
                date('Y-m-d H:i:s', $cutoff),
                date('Y-m-d H:i:s', $cutoff + 1),
            ], $rows->pluck('exam_datetime')->all());
            $this->assertSame(['P', 'P'], $rows->pluck('result')->all());

            DB::table('training_theory_results')->delete();

            (new SyncTheoryExamFromMoodle('S1', 3153))->handle();

            $this->assertSame(3, DB::table('training_theory_results')->count());
        } finally {
            DB::setDefaultConnection($originalConnection);
            config(['services.moodle.database' => $originalMoodleDatabase]);
            DB::purge('moodle_testing');
        }
    }

    private function createMoodleTestingSchema(): void
    {
        Schema::connection('moodle_testing')->create('mdl_user', function (Blueprint $table) {
            $table->unsignedBigInteger('id')->primary();
            $table->string('username');
        });

        Schema::connection('moodle_testing')->create('mdl_quiz', function (Blueprint $table) {
            $table->unsignedBigInteger('id')->primary();
            $table->decimal('grade', 10, 5);
            $table->decimal('sumgrades', 10, 5);
        });

        Schema::connection('moodle_testing')->create('mdl_quiz_attempts', function (Blueprint $table) {
            $table->unsignedBigInteger('id')->primary();
            $table->unsignedBigInteger('quiz');
            $table->unsignedBigInteger('userid');
            $table->string('state');
            $table->unsignedBigInteger('timefinish');
            $table->decimal('sumgrades', 10, 5)->nullable();
        });

        Schema::connection('moodle_testing')->create('mdl_grade_items', function (Blueprint $table) {
            $table->unsignedBigInteger('id')->primary();
            $table->string('itemtype');
            $table->string('itemmodule');
            $table->unsignedBigInteger('iteminstance');
            $table->unsignedInteger('itemnumber');
            $table->decimal('gradepass', 10, 5);
        });

        Schema::connection('moodle_testing')->create('mship_account', function (Blueprint $table) {
            $table->unsignedBigInteger('id')->primary();
        });

        Schema::connection('moodle_testing')->create('training_theory_results', function (Blueprint $table) {
            $table->id();
            $table->unsignedInteger('account_id');
            $table->string('exam', 10);
            $table->dateTime('exam_datetime');
            $table->char('result', 1);
            $table->timestamps();
            $table->unique(['account_id', 'exam', 'exam_datetime']);
        });

        DB::connection('moodle_testing')->table('mdl_quiz')->insert([
            'id' => 3153,
            'grade' => 10,
            'sumgrades' => 10,
        ]);

        DB::connection('moodle_testing')->table('mdl_grade_items')->insert([
            'id' => 1,
            'itemtype' => 'mod',
            'itemmodule' => 'quiz',
            'iteminstance' => 3153,
            'itemnumber' => 0,
            'gradepass' => 5,
        ]);
    }

    private function insertMoodleAttempt(int $accountId, int $timefinish): void
    {
        DB::connection('moodle_testing')->table('mship_account')->insert(['id' => $accountId]);

        DB::connection('moodle_testing')->table('mdl_user')->insert([
            'id' => $accountId,
            'username' => (string) $accountId,
        ]);

        DB::connection('moodle_testing')->table('mdl_quiz_attempts')->insert([
            'id' => $accountId,
            'quiz' => 3153,
            'userid' => $accountId,
            'state' => 'finished',
            'timefinish' => $timefinish,
            'sumgrades' => 7,
        ]);
    }

    private function jobHas(SyncTheoryExamFromMoodle $job, string $exam, int $quizId, ?int $startsAt): bool
    {
        $reflection = new \ReflectionClass($job);

        return $reflection->getProperty('exam')->getValue($job) === $exam
            && $reflection->getProperty('quizId')->getValue($job) === $quizId
            && $reflection->getProperty('startsAt')->getValue($job) === $startsAt;
    }
}
