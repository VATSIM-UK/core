<?php

namespace Tests\Unit\Training;

use App\Models\Atc\Position;
use App\Models\Cts\ExamBooking;
use App\Models\Cts\Member;
use App\Models\Cts\Position as CtsPosition;
use App\Models\Cts\PracticalResult;
use App\Models\Cts\Session;
use App\Models\Mship\Account;
use App\Models\Mship\Qualification;
use App\Models\Training\TrainingPosition\TrainingPosition;
use App\Services\Training\ExamSetupService;
use App\Services\Training\PendingExamExistsException;
use Carbon\Carbon;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

class ExamSetupServiceTest extends TestCase
{
    use DatabaseTransactions;

    private ExamSetupService $service;

    protected function setUp(): void
    {
        parent::setUp();
        $this->service = new ExamSetupService;
    }

    #[Test]
    public function it_returns_twr_to_ctr_positions_excluding_atis()
    {
        $twr = Position::factory()->create(['callsign' => 'EGKK_TWR']);
        $app = Position::factory()->create(['callsign' => 'EGLL_APP']);
        $atis = Position::factory()->create(['callsign' => 'EGLL_ATIS']);

        $options = $this->service->twrToCtrPositionOptions();

        $this->assertArrayHasKey($app->id, $options);
        $this->assertSame('EGLL_APP', $options[$app->id]);
        $this->assertArrayHasKey($twr->id, $options);
        $this->assertSame('EGKK_TWR', $options[$twr->id]);
        $this->assertArrayNotHasKey($atis->id, $options);
    }

    #[Test]
    public function it_returns_empty_twr_to_ctr_student_options_without_a_valid_position()
    {
        $this->assertSame([], $this->service->twrToCtrStudentOptions(null));
        $this->assertSame([], $this->service->twrToCtrStudentOptions(999999));
    }

    #[Test]
    public function it_returns_eligible_students_with_recent_completed_sessions_as_twr_to_ctr_options()
    {
        $position = $this->createTwrToCtrPosition();

        $eligible = $this->createStudentWithAccount();
        $this->createCompletedSession($eligible, $position->callsign);

        $pendingExam = $this->createStudentWithAccount();
        $this->createCompletedSession($pendingExam, $position->callsign);
        ExamBooking::factory()->create([
            'student_id' => $pendingExam->id,
            'exam' => $position->examLevel,
            'finished' => ExamBooking::NOT_FINISHED_FLAG,
        ]);

        $recentlyPassed = $this->createStudentWithAccount();
        $this->createCompletedSession($recentlyPassed, $position->callsign);
        PracticalResult::factory()->create([
            'student_id' => $recentlyPassed->id,
            'exam' => $position->examLevel,
            'result' => PracticalResult::PASSED,
            'date' => now()->subDays(10),
        ]);

        $failed = $this->createStudentWithAccount();
        $this->createCompletedSession($failed, $position->callsign);
        PracticalResult::factory()->create([
            'student_id' => $failed->id,
            'exam' => $position->examLevel,
            'result' => PracticalResult::FAILED,
            'date' => now()->subDays(10),
        ]);

        $outsideWindow = $this->createStudentWithAccount();
        $this->createCompletedSession($outsideWindow, $position->callsign, now()->subDays(200));

        $notCompleted = $this->createStudentWithAccount();
        Session::factory()->create([
            'position' => $position->callsign,
            'student_id' => $notCompleted->id,
            'taken_date' => now()->subDays(30),
            'cancelled_datetime' => null,
            'noShow' => 0,
            'session_done' => 0,
        ]);

        $options = $this->service->twrToCtrStudentOptions($position->id);

        $this->assertArrayHasKey($eligible->id, $options);
        $this->assertSame("{$eligible->name} ({$eligible->cid})", $options[$eligible->id]);
        $this->assertArrayHasKey($failed->id, $options);
        $this->assertArrayNotHasKey($pendingExam->id, $options);
        $this->assertArrayNotHasKey($recentlyPassed->id, $options);
        $this->assertArrayNotHasKey($outsideWindow->id, $options);
        $this->assertArrayNotHasKey($notCompleted->id, $options);
    }

    #[Test]
    public function it_forwards_student_for_twr_to_ctr_exam()
    {
        $position = $this->createTwrToCtrPosition();
        $student = $this->createStudentWithAccount();
        $forwardedBy = Account::factory()->create();

        $this->service->setupTwrToCtr($position->id, $student->id, $forwardedBy->id);

        $this->assertDatabaseHas('exam_setup', [
            'student_id' => $student->id,
            'position_1' => $position->callsign,
            'exam' => $position->examLevel,
            'setup_by' => $forwardedBy->id,
        ], 'cts');
        $this->assertDatabaseHas('exam_book', [
            'student_id' => $student->id,
            'position_1' => $position->callsign,
            'exam' => $position->examLevel,
        ], 'cts');
    }

    #[Test]
    public function it_throws_when_student_has_pending_twr_to_ctr_exam()
    {
        $position = $this->createTwrToCtrPosition();
        $student = $this->createStudentWithAccount();

        ExamBooking::factory()->create([
            'student_id' => $student->id,
            'exam' => $position->examLevel,
            'finished' => ExamBooking::NOT_FINISHED_FLAG,
        ]);

        $this->expectException(PendingExamExistsException::class);

        $this->service->setupTwrToCtr($position->id, $student->id, $this->user->id);
    }

    #[Test]
    public function it_throws_when_training_position_or_student_does_not_exist_for_twr_to_ctr()
    {
        $positionWithoutTrainingPosition = Position::factory()->create(['callsign' => 'EGKK_TWR']);
        $student = $this->createStudentWithAccount();

        $this->assertThrows(
            fn () => $this->service->setupTwrToCtr($positionWithoutTrainingPosition->id, $student->id, $this->user->id),
            ModelNotFoundException::class,
        );

        $position = $this->createTwrToCtrPosition('EGLL_TWR');

        $this->assertThrows(
            fn () => $this->service->setupTwrToCtr($position->id, 999999999, $this->user->id),
            ModelNotFoundException::class,
        );
    }

    #[Test]
    public function it_returns_obs_pt3_positions_ordered_by_callsign()
    {
        $pt3sc = CtsPosition::factory()->create(['callsign' => 'OBS_SC_PT3']);
        CtsPosition::factory()->create(['callsign' => 'OBS_SC_PT2']);
        $pt3ld = CtsPosition::factory()->create(['callsign' => 'OBS_LD_PT3']);

        $options = $this->service->obsPositionOptions();

        $this->assertEquals([
            $pt3ld->id => 'OBS_LD_PT3',
            $pt3sc->id => 'OBS_SC_PT3',
        ], $options);
    }

    #[Test]
    public function it_returns_empty_obs_student_options_without_a_valid_position()
    {
        $this->assertSame([], $this->service->obsStudentOptions(null));
        $this->assertSame([], $this->service->obsStudentOptions(999999));

        // PT3 position exists but the matching PT2 position does not.
        $pt3 = CtsPosition::factory()->create(['callsign' => 'OBS_SC_PT3']);

        $this->assertSame([], $this->service->obsStudentOptions($pt3->id));
    }

    #[Test]
    public function it_returns_eligible_students_with_recent_completed_pt2_sessions_as_obs_options()
    {
        $pt3 = CtsPosition::factory()->create(['callsign' => 'OBS_SC_PT3']);
        $pt2 = CtsPosition::factory()->create(['callsign' => 'OBS_SC_PT2']);

        $eligible = $this->createStudentWithAccount();
        $this->createCompletedSession($eligible, $pt2->callsign);

        $pendingExam = $this->createStudentWithAccount();
        $this->createCompletedSession($pendingExam, $pt2->callsign);
        ExamBooking::factory()->create([
            'student_id' => $pendingExam->id,
            'exam' => 'OBS',
            'finished' => ExamBooking::NOT_FINISHED_FLAG,
        ]);

        $recentlyPassed = $this->createStudentWithAccount();
        $this->createCompletedSession($recentlyPassed, $pt2->callsign);
        PracticalResult::factory()->create([
            'student_id' => $recentlyPassed->id,
            'exam' => 'OBS',
            'result' => PracticalResult::PASSED,
            'date' => now()->subDays(10),
        ]);

        $this->assertEquals([
            $eligible->id => "{$eligible->name} ({$eligible->cid})",
        ], $this->service->obsStudentOptions($pt3->id));
    }

    #[Test]
    public function it_forwards_student_for_obs_exam()
    {
        $pt3 = CtsPosition::factory()->create(['callsign' => 'OBS_SC_PT3']);
        $atcPosition = Position::factory()->create(['callsign' => 'SC_GND']);
        $trainingPosition = TrainingPosition::factory()->withCtsPositions([$pt3->callsign])->create([
            'position_id' => $atcPosition->id,
            'exam_callsign' => 'OBS_SC_PT2',
        ]);
        $student = $this->createStudentWithAccount();

        $this->service->setupObs($pt3->id, $student->id);

        $this->assertDatabaseHas('exam_setup', [
            'student_id' => $student->id,
            'position_1' => $trainingPosition->exam_callsign,
            'exam' => 'OBS',
        ], 'cts');
        $this->assertDatabaseHas('exam_book', [
            'student_id' => $student->id,
            'position_1' => $trainingPosition->exam_callsign,
            'exam' => 'OBS',
        ], 'cts');
    }

    #[Test]
    public function it_throws_when_student_has_pending_obs_exam()
    {
        $pt3 = CtsPosition::factory()->create(['callsign' => 'OBS_SC_PT3']);
        $atcPosition = Position::factory()->create(['callsign' => 'SC_GND']);
        TrainingPosition::factory()->withCtsPositions([$pt3->callsign])->create([
            'position_id' => $atcPosition->id,
            'exam_callsign' => 'OBS_SC_PT2',
        ]);
        $student = $this->createStudentWithAccount();

        ExamBooking::factory()->create([
            'student_id' => $student->id,
            'exam' => 'OBS',
            'finished' => ExamBooking::NOT_FINISHED_FLAG,
        ]);

        $this->expectException(PendingExamExistsException::class);

        $this->service->setupObs($pt3->id, $student->id);
    }

    #[Test]
    public function it_throws_when_no_training_position_matches_obs_position()
    {
        $pt3 = CtsPosition::factory()->create(['callsign' => 'OBS_SC_PT3']);
        $student = $this->createStudentWithAccount();

        $this->expectException(ModelNotFoundException::class);

        $this->service->setupObs($pt3->id, $student->id);
    }

    #[Test]
    public function it_returns_pilot_exam_type_options()
    {
        $this->assertEquals([
            'P1' => 'P1_PPL(A)',
            'P2' => 'P2_SEIR(A)',
            'P3' => 'P3_CMEL(A)',
        ], $this->service->pilotExamTypeOptions());
    }

    #[Test]
    public function it_returns_empty_pilot_search_results_without_exam_type_or_matches()
    {
        $this->assertSame([], $this->service->pilotStudentSearchResults('anything', null));
        $this->assertSame([], $this->service->pilotStudentSearchResults('no-such-member', 'P1'));
    }

    #[Test]
    public function it_filters_pilot_search_results_by_prerequisite_qualification()
    {
        $eligible = $this->createPilotStudent('Alice Johnson', 'P0');
        $flightExaminer = $this->createPilotStudent('Fiona Examiner', 'FE');
        $p2Student = $this->createPilotStudent('Bob Baker', 'PPL');

        $account = Account::factory()->withQualification()->create();
        Member::factory()->forAccount($account)->create(['name' => 'Nina Noprereq']);

        $this->assertEquals([
            $eligible->id => "Alice Johnson ({$eligible->cid})",
        ], $this->service->pilotStudentSearchResults('Alice', 'P1'));

        $this->assertArrayHasKey($flightExaminer->id, $this->service->pilotStudentSearchResults('Fiona', 'P1'));

        $this->assertSame([], $this->service->pilotStudentSearchResults('Nina', 'P1'));

        $p2Options = $this->service->pilotStudentSearchResults('Bob', 'P2');
        $this->assertArrayHasKey($p2Student->id, $p2Options);
        $this->assertArrayNotHasKey($eligible->id, $p2Options);
    }

    #[Test]
    public function it_filters_pilot_search_results_by_exam_history_and_matches_cid()
    {
        $passedSince2020 = $this->createPilotStudent('Alice Johnson', 'P0');
        PracticalResult::factory()->create([
            'student_id' => $passedSince2020->id,
            'exam' => 'P1',
            'result' => PracticalResult::PASSED,
            'date' => Carbon::parse('2021-01-01'),
        ]);

        $passedBefore2020 = $this->createPilotStudent('Carol Oldpass', 'P0');
        PracticalResult::factory()->create([
            'student_id' => $passedBefore2020->id,
            'exam' => 'P1',
            'result' => PracticalResult::PASSED,
            'date' => Carbon::parse('2019-06-15'),
        ]);

        $pending = $this->createPilotStudent('Dave Pending', 'P0');
        ExamBooking::factory()->create([
            'student_id' => $pending->id,
            'exam' => 'P1',
            'finished' => ExamBooking::NOT_FINISHED_FLAG,
        ]);

        $byCid = $this->createPilotStudent('Erin Cidsearch', 'P0');

        $this->assertSame([], $this->service->pilotStudentSearchResults('Alice', 'P1'));
        $this->assertArrayHasKey($passedBefore2020->id, $this->service->pilotStudentSearchResults('Carol', 'P1'));
        $this->assertSame([], $this->service->pilotStudentSearchResults('Dave', 'P1'));
        $this->assertArrayHasKey($byCid->id, $this->service->pilotStudentSearchResults((string) $byCid->cid, 'P1'));
    }

    #[Test]
    public function it_returns_student_name_or_null_for_pilot_label()
    {
        $student = $this->createStudentWithAccount();

        $this->assertSame($student->name, $this->service->pilotStudentLabel($student->id));
        $this->assertNull($this->service->pilotStudentLabel(999999999));
    }

    #[Test]
    public function it_forwards_student_for_pilot_exam()
    {
        $student = $this->createStudentWithAccount();
        $forwardedBy = Account::factory()->create();

        $this->service->setupPilot('P1', $student->id, $forwardedBy->id);

        $this->assertDatabaseHas('exam_setup', [
            'student_id' => $student->id,
            'exam' => 'P1',
            'position_1' => 'P1_PPL(A)',
            'setup_by' => $forwardedBy->id,
        ], 'cts');
        $this->assertDatabaseHas('exam_book', [
            'student_id' => $student->id,
            'exam' => 'P1',
            'position_1' => 'P1_PPL(A)',
        ], 'cts');
    }

    #[Test]
    public function it_throws_when_student_has_pending_pilot_exam()
    {
        $student = $this->createStudentWithAccount();

        ExamBooking::factory()->create([
            'student_id' => $student->id,
            'exam' => 'P1',
            'finished' => ExamBooking::NOT_FINISHED_FLAG,
        ]);

        $this->expectException(PendingExamExistsException::class);

        $this->service->setupPilot('P1', $student->id, $this->user->id);
    }

    #[Test]
    public function it_does_not_throw_when_student_has_no_pending_exam_of_that_type()
    {
        $student = $this->createStudentWithAccount();

        $this->service->guardAgainstPendingExam($student, 'TWR');

        ExamBooking::factory()->create([
            'student_id' => $student->id,
            'exam' => 'TWR',
            'finished' => ExamBooking::NOT_FINISHED_FLAG,
        ]);

        $this->service->guardAgainstPendingExam($student, 'APP');

        $this->addToAssertionCount(1);
    }

    private function createTwrToCtrPosition(string $callsign = 'EGKK_TWR'): Position
    {
        $position = Position::factory()->create(['callsign' => $callsign]);
        TrainingPosition::factory()->create(['position_id' => $position->id]);

        return $position;
    }

    private function createStudentWithAccount(): Member
    {
        $account = Account::factory()->withQualification()->create();

        return Member::factory()->forAccount($account)->create();
    }

    private function createPilotStudent(string $name, string $qualificationCode): Member
    {
        $account = Account::factory()->create();
        $account->qualifications()->attach(
            Qualification::firstWhere('code', $qualificationCode)
                ?? Qualification::factory()->create(['code' => $qualificationCode, 'type' => 'pilot'])
        );

        return Member::factory()->forAccount($account)->create(['name' => $name]);
    }

    private function createCompletedSession(Member $student, string $positionCallsign, ?Carbon $takenDate = null): Session
    {
        return Session::factory()->create([
            'position' => $positionCallsign,
            'student_id' => $student->id,
            'taken_date' => $takenDate ?? now()->subDays(30),
            'cancelled_datetime' => null,
            'noShow' => 0,
            'session_done' => 1,
        ]);
    }
}
