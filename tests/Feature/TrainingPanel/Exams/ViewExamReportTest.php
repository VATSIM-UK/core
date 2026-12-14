<?php

namespace Tests\Feature\TrainingPanel\Exams;

use App\Enums\ExamResultEnum;
use App\Filament\Training\Pages\Exam\ViewExamReport;
use App\Models\Atc\Position;
use App\Models\Cts\ExamBooking;
use App\Models\Cts\ExamCriteria;
use App\Models\Cts\ExamCriteriaAssessment;
use App\Models\Cts\Member;
use App\Models\Cts\PracticalResult;
use App\Models\Mship\Account;
use App\Models\Mship\Qualification;
use App\Models\Training\TrainingPosition\TrainingPosition;
use Livewire\Livewire;
use PHPUnit\Framework\Attributes\Test;
use Tests\Feature\TrainingPanel\BaseTrainingPanelTestCase;

class ViewExamReportTest extends BaseTrainingPanelTestCase
{
    protected Account $student;

    protected Member $studentMember;

    protected ExamBooking $examBooking;

    protected PracticalResult $practicalResult;

    protected function setUp(): void
    {
        parent::setUp();

        // Create a student account and member
        $this->student = Account::factory()->withQualification()->create();
        $this->studentMember = Member::factory()->forAccount($this->student)->create();

        // Create an exam booking
        $this->examBooking = ExamBooking::factory()->create([
            'taken' => 1,
            'finished' => ExamBooking::FINISHED_FLAG,
            'exam' => 'TWR',
            'student_id' => $this->studentMember->id,
            'student_rating' => Qualification::code('S1')->first()->vatsim,
            'position_1' => 'EGKK_TWR',
        ]);

        // Create examiners
        $this->examBooking->examiners()->create([
            'examid' => $this->examBooking->id,
            'senior' => $this->panelUser->member->id,
        ]);

        // Create a practical result
        $this->practicalResult = PracticalResult::factory()->create([
            'examid' => $this->examBooking->id,
            'student_id' => $this->studentMember->id,
            'result' => PracticalResult::PASSED,
            'notes' => 'Excellent performance throughout the exam.',
            'exam' => 'TWR',
        ]);
    }

    #[Test]
    public function it_does_not_load_if_unauthorised()
    {
        Livewire::actingAs($this->panelUser)
            ->test(ViewExamReport::class, ['examId' => $this->examBooking->id])
            ->assertForbidden();
    }

    #[Test]
    public function it_does_not_load_if_missing_basic_access_permission()
    {
        // Only give conduct permission but not basic access
        $this->panelUser->givePermissionTo('training.exams.conduct.twr');

        Livewire::actingAs($this->panelUser)
            ->test(ViewExamReport::class, ['examId' => $this->examBooking->id])
            ->assertForbidden();
    }

    #[Test]
    public function it_does_not_load_if_missing_conduct_permission_for_exam_level()
    {
        // Give basic access but wrong conduct permission (OBS instead of TWR)
        $this->panelUser->givePermissionTo(['training.exams.access', 'training.exams.conduct.obs']);

        Livewire::actingAs($this->panelUser)
            ->test(ViewExamReport::class, ['examId' => $this->examBooking->id])
            ->assertStatus(403);
    }

    #[Test]
    public function test_unauthorized_when_exam_doesnt_exist()
    {
        $examId = 9999; // Assuming this ID does not exist
        $this->panelUser->givePermissionTo(['training.exams.access', 'training.exams.conduct.twr']);

        Livewire::actingAs($this->panelUser)
            ->test(ViewExamReport::class, ['examId' => $examId])
            ->assertNotFound();
    }

    #[Test]
    public function test_unauthorized_when_practical_result_doesnt_exist()
    {
        // Create an exam without a practical result
        $examWithoutResult = ExamBooking::factory()->create([
            'taken' => 1,
            'finished' => ExamBooking::FINISHED_FLAG,
            'exam' => 'TWR',
            'student_id' => $this->studentMember->id,
        ]);

        $this->panelUser->givePermissionTo(['training.exams.access', 'training.exams.conduct.twr']);

        Livewire::actingAs($this->panelUser)
            ->test(ViewExamReport::class, ['examId' => $examWithoutResult->id])
            ->assertNotFound();
    }

    #[Test]
    public function it_displays_report_details()
    {
        $this->practicalResult->update([
            'result' => PracticalResult::PASSED,
            'notes' => 'Additional comments about the exam performance.',
        ]);

        // Criteria assessments
        $criteria1 = ExamCriteria::create([
            'exam' => 'TWR',
            'criteria' => 'Radio Communication',
            'deleted' => 0,
        ]);

        $criteria2 = ExamCriteria::create([
            'exam' => 'TWR',
            'criteria' => 'Traffic Management',
            'deleted' => 0,
        ]);

        ExamCriteriaAssessment::create([
            'examid' => $this->examBooking->id,
            'criteria_id' => $criteria1->id,
            'result' => ExamCriteriaAssessment::FULLY_COMPETENT,
            'notes' => 'Excellent radio work',
        ]);

        ExamCriteriaAssessment::create([
            'examid' => $this->examBooking->id,
            'criteria_id' => $criteria2->id,
            'result' => ExamCriteriaAssessment::MOSTLY_COMPETENT,
            'notes' => 'Good traffic management with minor issues',
        ]);

        // Secondary and trainee examiners
        $secondaryExaminer = Account::factory()->createQuietly();
        $traineeExaminer = Account::factory()->createQuietly();

        $secondaryExaminerMember = Member::factory()->forAccount($secondaryExaminer)->create();
        $traineeExaminerMember = Member::factory()->forAccount($traineeExaminer)->create();

        $this->examBooking->examiners()->update([
            'other' => $secondaryExaminerMember->id,
            'trainee' => $traineeExaminerMember->id,
        ]);

        // Exam date
        $examDate = now()->subDays(5);
        $this->examBooking->update([
            'taken_date' => $examDate->format('Y-m-d'),
            'taken_from' => $examDate->format('H:i'),
        ]);

        $this->panelUser->givePermissionTo(['training.exams.access', 'training.exams.conduct.twr']);

        Livewire::actingAs($this->panelUser)
            ->test(ViewExamReport::class, ['examId' => $this->examBooking->id])
            ->assertSuccessful()
            // Student information
            ->assertSee($this->student->name)
            ->assertSee($this->student->id)
            ->assertSee($this->examBooking->studentQualification->name ?? 'S1')
            // Exam information
            ->assertSee($this->examBooking->exam)
            ->assertSee($this->examBooking->position_1)
            // Result and comments
            ->assertSee('Passed')
            ->assertSee('Additional comments about the exam performance.')
            // Criteria and assessments
            ->assertSee('Radio Communication')
            ->assertSee('Traffic Management')
            ->assertSee('Excellent radio work')
            ->assertSee('Good traffic management with minor issues')
            ->assertSee('Fully Competent')
            ->assertSee('Mostly Competent')
            // Examiners
            ->assertSee($this->panelUser->name) // Primary examiner
            ->assertSee($secondaryExaminer->name) // Secondary examiner
            ->assertSee($traineeExaminer->name) // Trainee examiner
            // Exam date (uses startDate accessor)
            ->assertSee($examDate->format('Y-m-d'));
    }

    #[Test]
    public function test_displays_exam_result_badge_correctly_for_failed_and_incomplete()
    {
        $this->panelUser->givePermissionTo(['training.exams.access', 'training.exams.conduct.twr']);

        foreach ([PracticalResult::FAILED => 'Failed', PracticalResult::INCOMPLETE => 'Incomplete'] as $result => $label) {
            $this->practicalResult->update(['result' => $result]);

            Livewire::actingAs($this->panelUser)
                ->test(ViewExamReport::class, ['examId' => $this->examBooking->id])
                ->assertSuccessful()
                ->assertSee($label);
        }
    }

    #[Test]
    public function test_page_handles_different_exam_types()
    {
        // Test with APP exam type
        $this->examBooking->update(['exam' => 'APP']);
        $this->practicalResult->update(['exam' => 'APP']);

        $this->panelUser->givePermissionTo(['training.exams.access', 'training.exams.conduct.app']);

        Livewire::actingAs($this->panelUser)
            ->test(ViewExamReport::class, ['examId' => $this->examBooking->id])
            ->assertSuccessful()
            ->assertSee('APP');
    }

    #[Test]
    public function test_user_with_correct_permissions_can_override_exam_result()
    {
        $this->panelUser->givePermissionTo([
            'training.exams.access',
            'training.exams.conduct.twr',
            'training.exams.override-result',
        ]);

        $newResult = PracticalResult::FAILED;
        $reason = 'Test reason';

        Livewire::actingAs($this->panelUser)
            ->test(ViewExamReport::class, ['examId' => $this->examBooking->id])
            ->assertSeeHtml('override_result')
            ->call('overrideResult', [
                'exam_result' => $newResult,
                'reason' => $reason,
            ])
            ->assertHasNoErrors();

        $this->practicalResult->refresh();
        $this->assertSame($newResult, $this->practicalResult->result);
    }

    #[Test]
    public function test_examiner_without_override_permission_cannot_override_exam_result()
    {
        $this->panelUser->givePermissionTo([
            'training.exams.access',
            'training.exams.conduct.twr',
        ]);

        $this->practicalResult->update(['result' => PracticalResult::FAILED]);

        Livewire::actingAs($this->panelUser)
            ->test(ViewExamReport::class, ['examId' => $this->examBooking->id])
            ->assertDontSeeHtml('override_result')
            ->call('overrideResult', [
                'exam_result' => PracticalResult::PASSED,
                'reason' => 'Bypassing the hidden action',
            ])
            ->assertForbidden();

        $this->assertSame(PracticalResult::FAILED, $this->practicalResult->fresh()->result);
    }

    #[Test]
    public function test_student_cannot_override_their_own_exam_result()
    {
        $this->student->givePermissionTo('training.access');
        $this->practicalResult->update(['result' => PracticalResult::FAILED]);

        Livewire::actingAs($this->student)
            ->test(ViewExamReport::class, ['examId' => $this->examBooking->id])
            ->assertSuccessful()
            ->assertDontSeeHtml('override_result')
            ->call('overrideResult', [
                'exam_result' => PracticalResult::PASSED,
                'reason' => 'Self issued pass',
            ])
            ->assertForbidden();

        $this->assertSame(PracticalResult::FAILED, $this->practicalResult->fresh()->result);
    }

    #[Test]
    public function test_student_with_override_permission_cannot_override_their_own_exam_result()
    {
        $this->student->givePermissionTo([
            'training.access',
            'training.exams.access',
            'training.exams.conduct.twr',
            'training.exams.override-result',
        ]);
        $this->practicalResult->update(['result' => PracticalResult::FAILED]);

        Livewire::actingAs($this->student)
            ->test(ViewExamReport::class, ['examId' => $this->examBooking->id])
            ->assertSuccessful()
            ->assertDontSeeHtml('override_result')
            ->call('overrideResult', [
                'exam_result' => PracticalResult::PASSED,
                'reason' => 'Self issued pass',
            ])
            ->assertForbidden();

        $this->assertSame(PracticalResult::FAILED, $this->practicalResult->fresh()->result);
    }

    #[Test]
    public function test_override_result_updates_criteria()
    {
        $this->panelUser->givePermissionTo([
            'training.exams.access',
            'training.exams.conduct.twr',
            'training.exams.override-result',
        ]);

        $criteria = ExamCriteria::create([
            'exam' => 'TWR',
            'criteria' => 'Test Criteria',
            'deleted' => 0,
        ]);

        $assessment = ExamCriteriaAssessment::create([
            'examid' => $this->examBooking->id,
            'criteria_id' => $criteria->id,
            'result' => ExamCriteriaAssessment::MOSTLY_COMPETENT,
            'notes' => 'Some notes',
        ]);

        $newGrade = ExamCriteriaAssessment::FULLY_COMPETENT;
        $reason = 'Test reason';

        Livewire::actingAs($this->panelUser)
            ->test(ViewExamReport::class, ['examId' => $this->examBooking->id])
            ->call('overrideResult', [
                'exam_result' => $this->practicalResult->result,
                'reason' => 'Overall performance checked',
                'criteria_updates' => [
                    $criteria->id => [
                        'grade' => $newGrade,
                        'change_comments' => $reason,
                    ],
                ],
            ])
            ->assertHasNoErrors();

        $assessment->refresh();
        $this->assertSame($newGrade, $assessment->result);
    }

    #[Test]
    public function it_resubmits_student_for_exam_when_result_is_overridden_to_incomplete()
    {
        $position = Position::factory()->create([
            'callsign' => 'EGKK_TWR',
        ]);
        TrainingPosition::factory()->create(['position_id' => $position->id]);

        $this->panelUser->givePermissionTo([
            'training.exams.access',
            'training.exams.conduct.twr',
            'training.exams.override-result',
        ]);

        Livewire::actingAs($this->panelUser)
            ->test(ViewExamReport::class, ['examId' => $this->examBooking->id])
            ->assertSeeHtml('override_result')
            ->call('overrideResult', [
                'exam_result' => ExamResultEnum::Incomplete->value,
                'reason' => 'Test reason',
            ])
            ->assertHasNoErrors();

        $this->practicalResult->refresh();
        $this->assertSame(ExamResultEnum::Incomplete->value, $this->practicalResult->result);

        $this->assertDatabaseHas('exam_book', connection: 'cts', data: [
            'student_id' => $this->studentMember->id,
            'position_1' => $this->examBooking->position_1,
            'exam' => $this->examBooking->exam,
        ]);

        $this->assertEquals(2, ExamBooking::where('student_id', $this->studentMember->id)
            ->where('position_1', $this->examBooking->position_1)
            ->where('exam', $this->examBooking->exam)
            ->count()
        );
    }
}
