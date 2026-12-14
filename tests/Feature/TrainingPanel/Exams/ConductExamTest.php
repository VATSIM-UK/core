<?php

namespace Tests\Feature\TrainingPanel\Exams;

use App\Enums\ExamResultEnum;
use App\Events\Training\Exams\PracticalExamCompleted;
use App\Filament\Training\Pages\Exam\ConductExam;
use App\Models\Atc\Position;
use App\Models\Cts\ExamBooking;
use App\Models\Cts\ExamCriteria;
use App\Models\Cts\Member;
use App\Models\Cts\PracticalResult;
use App\Models\Mship\Account;
use App\Models\Mship\Qualification;
use App\Models\Training\TrainingPlace\TrainingPlace;
use App\Models\Training\TrainingPosition\TrainingPosition;
use App\Models\Training\WaitingList;
use Illuminate\Support\Facades\Event;
use Livewire\Features\SupportLockedProperties\CannotUpdateLockedPropertyException;
use Livewire\Livewire;
use PHPUnit\Framework\Attributes\Test;
use Tests\Feature\TrainingPanel\BaseTrainingPanelTestCase;

class ConductExamTest extends BaseTrainingPanelTestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        Event::fake();
    }

    #[Test]
    public function it_does_not_load_if_unauthorised()
    {
        $exam = ExamBooking::factory()->create(['taken' => 1, 'finished' => ExamBooking::NOT_FINISHED_FLAG, 'exam' => 'TWR']);
        $exam->examiners()->create([
            'examid' => $exam->id,
            'senior' => $this->panelUser->member->id,
        ]);

        Livewire::actingAs($this->panelUser)
            ->test(ConductExam::class, ['examId' => $exam->id])
            ->assertForbidden();
    }

    #[Test]
    public function it_forbids_conducting_ineligible_exams()
    {
        $this->panelUser->givePermissionTo('training.exams.conduct.twr');

        $createExam = function (array $attributes) {
            $exam = ExamBooking::factory()->create($attributes);
            $exam->examiners()->create([
                'examid' => $exam->id,
                'senior' => $this->panelUser->member->id,
            ]);

            return $exam->id;
        };

        $cases = [
            'exam does not exist' => 9999,
            'exam not taken' => $createExam(['taken' => 0, 'finished' => ExamBooking::NOT_FINISHED_FLAG, 'exam' => 'TWR']),
            'exam finished' => $createExam(['taken' => 1, 'finished' => ExamBooking::FINISHED_FLAG, 'exam' => 'TWR']),
            'no access to other type of exam' => $createExam(['taken' => 1, 'finished' => ExamBooking::NOT_FINISHED_FLAG, 'exam' => 'APP']),
        ];

        foreach ($cases as $examId) {
            Livewire::actingAs($this->panelUser)
                ->test(ConductExam::class, ['examId' => $examId])
                ->assertForbidden();
        }
    }

    #[Test]
    public function test_unauthorised_when_not_the_assigned_examiner()
    {
        $account = Account::factory()->create();
        $student = Member::factory()->forAccount($account)->create();
        $exam = ExamBooking::factory()->create([
            'taken' => 1,
            'finished' => ExamBooking::NOT_FINISHED_FLAG,
            'exam' => 'TWR',
            'student_id' => $student->id,
            'student_rating' => Qualification::code('S1')->first()->vatsim,
        ]);
        $exam->examiners()->create([
            'examid' => $exam->id,
            'senior' => Member::factory()->create()->id,
        ]);

        $this->panelUser->givePermissionTo('training.exams.conduct.twr');

        Livewire::actingAs($this->panelUser)
            ->test(ConductExam::class, ['examId' => $exam->id])
            ->assertForbidden();
    }

    #[Test]
    public function test_unauthorised_when_the_student_is_also_the_assigned_examiner()
    {
        $account = Account::factory()->create();
        $student = Member::factory()->forAccount($account)->create();
        $exam = ExamBooking::factory()->create([
            'taken' => 1,
            'finished' => ExamBooking::NOT_FINISHED_FLAG,
            'exam' => 'TWR',
            'student_id' => $student->id,
            'student_rating' => Qualification::code('S1')->first()->vatsim,
        ]);
        $exam->examiners()->create([
            'examid' => $exam->id,
            'senior' => $student->id,
        ]);

        $account->givePermissionTo(['training.access', 'training.exams.conduct.twr']);

        Livewire::actingAs($account)
            ->test(ConductExam::class, ['examId' => $exam->id])
            ->assertForbidden();
    }

    #[Test]
    public function test_exam_id_cannot_be_changed_from_the_client()
    {
        $account = Account::factory()->create();
        $student = Member::factory()->forAccount($account)->create();
        $exam = ExamBooking::factory()->create([
            'taken' => 1,
            'finished' => ExamBooking::NOT_FINISHED_FLAG,
            'exam' => 'TWR',
            'student_id' => $student->id,
            'student_rating' => Qualification::code('S1')->first()->vatsim,
        ]);
        $exam->examiners()->create([
            'examid' => $exam->id,
            'senior' => $this->panelUser->member->id,
        ]);

        $this->panelUser->givePermissionTo('training.exams.conduct.twr');

        $component = Livewire::actingAs($this->panelUser)
            ->test(ConductExam::class, ['examId' => $exam->id])
            ->assertSuccessful();

        $this->expectException(CannotUpdateLockedPropertyException::class);

        $component->set('examId', $exam->id + 1);
    }

    #[Test]
    public function test_can_fill_out_comments_and_change_grade_on_criteria()
    {
        $account = Account::factory()->createQuietly();
        $student = Member::factory()->forAccount($account)->create();
        $exam = ExamBooking::factory()->create([
            'taken' => 1,
            'finished' => ExamBooking::NOT_FINISHED_FLAG,
            'exam' => 'TWR',
            'student_id' => $student->id,
            'student_rating' => Qualification::code('S1')->first()->vatsim,
        ]);
        $exam->examiners()->create([
            'examid' => $exam->id,
            'senior' => $this->panelUser->member->id,
        ]);

        $this->panelUser->givePermissionTo('training.exams.conduct.twr');

        $commentedCriteria = ExamCriteria::create([
            'exam' => 'TWR',
            'criteria' => 'Test Criteria',
            'deleted' => 0,
        ]);

        $gradedCriteria = ExamCriteria::create([
            'exam' => 'TWR',
            'criteria' => 'Other Test Criteria',
            'deleted' => 0,
        ]);

        Livewire::actingAs($this->panelUser)
            ->test(ConductExam::class, ['examId' => $exam->id])
            ->assertSuccessful()
            ->set("data.form.{$commentedCriteria->id}.comments", 'Test comment for test criteria')
            ->set("data.form.{$gradedCriteria->id}.grade", 'P')
            ->call('save')
            ->assertHasNoErrors();

        $this->assertDatabaseHas('practical_criteria_assess', connection: 'cts', data: [
            'examid' => $exam->id,
            'criteria_id' => $commentedCriteria->id,
            'notes' => '<p>Test comment for test criteria</p>',
            'result' => ExamResultEnum::Incomplete->value,
        ]);

        $this->assertDatabaseHas('practical_criteria_assess', connection: 'cts', data: [
            'examid' => $exam->id,
            'criteria_id' => $gradedCriteria->id,
            'notes' => '',
            'result' => 'P',
        ]);
    }

    #[Test]
    public function test_full_end_to_end_completion_of_form_pass_and_cannot_complete_twice()
    {
        $account = Account::factory()->create();
        $student = Member::factory()->forAccount($account)->create();
        $exam = ExamBooking::factory()->create([
            'taken' => 1,
            'finished' => ExamBooking::NOT_FINISHED_FLAG,
            'exam' => 'TWR',
            'student_id' => $student->id,
            'student_rating' => Qualification::code('S1')->first()->vatsim,
        ]);
        $exam->examiners()->create([
            'examid' => $exam->id,
            'senior' => $this->panelUser->member->id,
        ]);

        $this->panelUser->givePermissionTo('training.exams.conduct.twr');

        // create exam criteria in case test database is empty
        ExamCriteria::create([
            'exam' => 'TWR',
            'criteria' => 'Test Criteria',
            'deleted' => 0,
        ]);

        $component = Livewire::actingAs($this->panelUser)
            ->test(ConductExam::class, ['examId' => $exam->id])
            ->assertSuccessful()
            ->fillForm(function () use ($exam) {
                $criteria = ExamCriteria::byType($exam->exam)->get();

                return ['form' => $criteria->mapWithKeys(function ($item) {
                    return [$item->id => ['comments' => 'Test comment for test criteria', 'grade' => 'P']];
                })->toArray()];
            })
            ->set('examResultData.exam_result', PracticalResult::PASSED)
            ->set('examResultData.additional_comments', 'Test notes for test result')
            ->call('completeExam')
            ->assertHasNoFormErrors(form: 'form')
            ->assertHasNoFormErrors(form: 'examResultForm');

        $this->assertDatabaseHas('practical_results', data: [
            'examid' => $exam->id,
            'student_id' => $student->id,
            'result' => 'P',
            'notes' => '<p>Test notes for test result</p>',
            'date' => now(),
            'exam' => 'TWR',
        ], connection: 'cts');

        Event::assertDispatched(PracticalExamCompleted::class, function ($event) use ($exam) {
            return $event->examBooking->id === $exam->id && $event->practicalResult->examid === $exam->id;
        });

        $this->assertSame(1, PracticalResult::where('examid', $exam->id)->count());

        $component->call('completeExam')->assertForbidden();

        $this->assertSame(1, PracticalResult::where('examid', $exam->id)->count());
    }

    #[Test]
    public function it_resubmits_student_for_exam_when_exam_report_is_incomplete()
    {
        // Create user and login
        $account = Account::factory()->withQualification()->create();
        $student = Member::factory()->forAccount($account)->create();

        $position = Position::factory()->create(['callsign' => 'EGKK_TWR']);
        TrainingPosition::factory()->create(['position_id' => $position->id]);

        // Create exam booking
        $exam = ExamBooking::factory()->create([
            'taken' => 1,
            'finished' => ExamBooking::NOT_FINISHED_FLAG,
            'exam' => 'TWR',
            'student_id' => $student->id,
            'position_1' => $position->callsign,
            'student_rating' => Qualification::code('S1')->first()->vatsim,
        ]);
        $exam->examiners()->create([
            'examid' => $exam->id,
            'senior' => $this->panelUser->member->id,
        ]);

        $this->panelUser->givePermissionTo('training.exams.conduct.twr');

        // Create exam criteria
        $criteria = ExamCriteria::create([
            'exam' => 'TWR',
            'criteria' => 'Test Criteria',
            'deleted' => 0,
        ]);

        // Submit exam report as incomplete
        Livewire::actingAs($this->panelUser)
            ->test(ConductExam::class, ['examId' => $exam->id])
            ->fillForm(function () use ($criteria) {
                return ['form' => [$criteria->id => ['grade' => 'N']]];
            })
            ->set('examResultData.exam_result', ExamResultEnum::Incomplete->value)
            ->call('completeExam')
            ->assertHasNoFormErrors();

        // Check the practical_results table
        $this->assertDatabaseHas('practical_results', connection: 'cts', data: [
            'examid' => $exam->id,
            'student_id' => $student->id,
            'result' => ExamResultEnum::Incomplete->value,
            'exam' => 'TWR',
        ]);

        // Check a new exam booking exists for the student & same position
        $this->assertDatabaseHas('exam_book', connection: 'cts', data: [
            'student_id' => $student->id,
            'position_1' => $position->callsign,
            'exam' => 'TWR',
        ]);

        // There should now be at least 2 bookings for this student
        $this->assertEquals(2, ExamBooking::where('student_id', $student->id)
            ->where('position_1', $position->callsign)
            ->where('exam', 'TWR')
            ->count());
    }

    #[Test]
    public function it_resubmits_student_for_obs_exam_when_exam_report_is_incomplete()
    {
        // Create user with ATC qualification and login
        $account = Account::factory()->withQualification()->create();
        $student = Member::factory()->forAccount($account)->create();

        // Create OBS position
        $position = Position::factory()->create(['callsign' => 'OBS_PH_PT3']);
        TrainingPosition::factory()->withCtsPositions(['OBS_PH_PT3'])->create(['position_id' => $position->id]);

        // Create exam booking
        $exam = ExamBooking::factory()->create([
            'taken' => 1,
            'finished' => ExamBooking::NOT_FINISHED_FLAG,
            'exam' => 'OBS',
            'student_id' => $student->id,
            'position_1' => $position->callsign,
            'student_rating' => Qualification::code('OBS')->first()->vatsim,
            'rts_id' => 14,
        ]);
        $exam->examiners()->create([
            'examid' => $exam->id,
            'senior' => $this->panelUser->member->id,
        ]);

        $this->panelUser->givePermissionTo('training.exams.conduct.obs');

        // Create exam criteria for OBS
        $criteria = ExamCriteria::create([
            'exam' => 'OBS',
            'criteria' => 'Test Criteria',
            'deleted' => 0,
        ]);

        // Submit exam report as incomplete
        Livewire::actingAs($this->panelUser)
            ->test(ConductExam::class, ['examId' => $exam->id])
            ->fillForm(function () use ($criteria) {
                return ['form' => [$criteria->id => ['grade' => 'N']]];
            })
            ->set('examResultData.exam_result', ExamResultEnum::Incomplete->value)
            ->call('completeExam')
            ->assertHasNoFormErrors();

        // Check the practical_results table
        $this->assertDatabaseHas('practical_results', connection: 'cts', data: [
            'examid' => $exam->id,
            'student_id' => $student->id,
            'result' => ExamResultEnum::Incomplete->value,
            'exam' => 'OBS',
        ]);

        // Check a new exam booking exists for the student & OBS position
        $this->assertDatabaseHas('exam_book', connection: 'cts', data: [
            'student_id' => $student->id,
            'position_1' => $position->callsign,
            'exam' => 'OBS',
        ]);

        // There should now be at least 2 bookings for this student
        $this->assertEquals(2, ExamBooking::where('student_id', $student->id)
            ->where('position_1', $position->callsign)
            ->where('exam', 'OBS')
            ->count());
    }

    #[Test]
    public function it_only_removes_the_training_place_associated_with_the_passed_exam_position()
    {
        $account = Account::factory()->create();
        $student = Member::factory()->forAccount($account)->create();

        $examPosition = Position::factory()->create(['callsign' => 'EGKK_TWR']);
        $examTrainingPosition = TrainingPosition::factory()->create(['position_id' => $examPosition->id]);

        $examWaitingList = WaitingList::factory()->create();
        $examWla = $examWaitingList->addToWaitingList($account, $this->privacc);
        $examTrainingPlace = TrainingPlace::factory()->create([
            'waiting_list_account_id' => $examWla->id,
            'training_position_id' => $examTrainingPosition->id,
        ]);
        $examWla->delete();

        $otherPosition = Position::factory()->create(['callsign' => 'EGLL_TWR']);
        $otherTrainingPosition = TrainingPosition::factory()->create(['position_id' => $otherPosition->id]);

        $otherWaitingList = WaitingList::factory()->create();
        $otherWla = $otherWaitingList->addToWaitingList($account, $this->privacc);
        $otherTrainingPlace = TrainingPlace::factory()->create([
            'waiting_list_account_id' => $otherWla->id,
            'training_position_id' => $otherTrainingPosition->id,
        ]);
        $otherWla->delete();

        $exam = ExamBooking::factory()->create([
            'taken' => 1,
            'finished' => ExamBooking::NOT_FINISHED_FLAG,
            'exam' => 'TWR',
            'student_id' => $student->id,
            'position_1' => $examPosition->callsign,
            'student_rating' => Qualification::code('S1')->first()->vatsim,
        ]);

        $exam->examiners()->create([
            'examid' => $exam->id,
            'senior' => $this->panelUser->member->id,
        ]);

        $this->panelUser->givePermissionTo('training.exams.conduct.twr');

        $criteria = ExamCriteria::create([
            'exam' => 'TWR',
            'criteria' => 'Test Criteria',
            'deleted' => 0,
        ]);

        Livewire::actingAs($this->panelUser)
            ->test(ConductExam::class, ['examId' => $exam->id])
            ->tap(function ($component) use ($exam) {
                $allCriteria = ExamCriteria::byType($exam->exam)->get();
                foreach ($allCriteria as $criterion) {
                    $component->set("data.form.{$criterion->id}.grade", 'P');
                    $component->set("data.form.{$criterion->id}.comments", '');
                }
            })
            ->set('examResultData.exam_result', PracticalResult::PASSED)
            ->set('examResultData.additional_comments', '')
            ->call('completeExam')
            ->assertHasNoFormErrors();

        $this->assertSoftDeleted('training_places', [
            'id' => $examTrainingPlace->id,
        ]);

        $this->assertDatabaseHas('training_places', [
            'id' => $otherTrainingPlace->id,
            'deleted_at' => null,
        ]);
    }
}
