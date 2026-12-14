<?php

namespace Tests\Feature\TrainingPanel\MyTraining;

use App\Filament\Training\Pages\Exam\ViewExamReport;
use App\Livewire\Training\MyPracticalExamHistoryTable;
use App\Livewire\Training\MyTheoryExamHistoryTable;
use App\Models\Cts\ExamBooking;
use App\Models\Cts\Member;
use App\Models\Cts\PracticalResult;
use App\Models\Cts\TheoryAnswer;
use App\Models\Cts\TheoryQuestion;
use App\Models\Cts\TheoryResult;
use App\Models\Mship\Account;
use App\Models\Mship\Qualification;
use Livewire\Livewire;
use PHPUnit\Framework\Attributes\Test;
use Tests\Feature\TrainingPanel\BaseTrainingPanelTestCase;

class MyExamHistoryTest extends BaseTrainingPanelTestCase
{
    protected Account $studentAccount;

    protected Member $studentMember;

    protected function setUp(): void
    {
        parent::setUp();

        $this->studentAccount = Account::factory()->create();
        $this->studentMember = Member::factory()->recycle($this->studentAccount)->create([
            'cid' => $this->studentAccount->id,
        ]);

        $this->studentAccount->givePermissionTo('training.access');
    }

    private function createPracticalResult(Member $student, string $exam, string $result, $date): PracticalResult
    {
        $booking = ExamBooking::factory()->create([
            'taken' => 1,
            'finished' => ExamBooking::FINISHED_FLAG,
            'exam' => $exam,
            'student_id' => $student->id,
            'student_rating' => Qualification::code('S1')->first()->vatsim,
            'position_1' => "EGKK_{$exam}",
        ]);
        $booking->examiners()->create([
            'examid' => $booking->id,
            'senior' => $this->panelUser->member->id,
        ]);

        return PracticalResult::factory()->create([
            'examid' => $booking->id,
            'student_id' => $student->id,
            'result' => $result,
            'exam' => $exam,
            'date' => $date,
        ]);
    }

    private function createTheoryResult(): TheoryResult
    {
        $theoryResult = TheoryResult::factory()->create([
            'student_id' => $this->studentMember->id,
            'exam' => 'S2',
            'correct' => 2,
            'questions' => 2,
            'pass' => 1,
            'submitted' => 1,
            'submitted_time' => now()->subDays(10),
        ]);

        $question = TheoryQuestion::factory()->create([
            'level' => 'S2',
        ]);

        TheoryAnswer::factory()->create([
            'theory_id' => $theoryResult->id,
            'question_id' => $question->id,
            'answer_given' => $question->answer,
        ]);

        return $theoryResult;
    }

    #[Test]
    public function it_has_a_view_report_action_linking_to_the_exam_report_on_practical_exams_widget(): void
    {
        $practicalResult = $this->createPracticalResult($this->studentMember, 'TWR', PracticalResult::PASSED, now()->subDays(5));

        Livewire::actingAs($this->studentAccount)
            ->test(MyPracticalExamHistoryTable::class)
            ->assertSuccessful()
            ->assertSee('View Report')
            ->assertSee(ViewExamReport::getUrl(['examId' => $practicalResult->examid]));
    }

    #[Test]
    public function it_only_shows_all_results_belonging_to_the_authenticated_member_on_practical_exams_widget(): void
    {
        $practicalResult = $this->createPracticalResult($this->studentMember, 'TWR', PracticalResult::PASSED, now()->subDays(5));
        $secondResult = $this->createPracticalResult($this->studentMember, 'APP', PracticalResult::PASSED, now()->subDays(2));

        $otherAccount = Account::factory()->create();
        $otherMember = Member::factory()->recycle($otherAccount)->create([
            'cid' => $otherAccount->id,
        ]);
        $otherResult = $this->createPracticalResult($otherMember, 'APP', PracticalResult::FAILED, now());

        $component = Livewire::actingAs($this->studentAccount)
            ->test(MyPracticalExamHistoryTable::class)
            ->assertSuccessful();

        $recordIds = $component->instance()->getTable()->getRecords()->pluck('id');

        $this->assertCount(2, $recordIds);
        $this->assertContains($practicalResult->id, $recordIds);
        $this->assertContains($secondResult->id, $recordIds);
        $this->assertNotContains($otherResult->id, $recordIds);
    }

    #[Test]
    public function it_shows_empty_tables_when_member_has_no_results(): void
    {
        $emptyAccount = Account::factory()->create();
        Member::factory()->recycle($emptyAccount)->create(['cid' => $emptyAccount->id]);
        $emptyAccount->givePermissionTo('training.access');

        // The authenticated member's results must not appear for another member.
        $this->createPracticalResult($this->studentMember, 'TWR', PracticalResult::PASSED, now()->subDays(5));
        $this->createTheoryResult();

        $practical = Livewire::actingAs($emptyAccount)
            ->test(MyPracticalExamHistoryTable::class)
            ->assertSuccessful();

        $this->assertCount(0, $practical->instance()->getTable()->getRecords());

        $theory = Livewire::actingAs($emptyAccount)
            ->test(MyTheoryExamHistoryTable::class)
            ->assertSuccessful();

        $this->assertCount(0, $theory->instance()->getTable()->getRecords());
    }

    #[Test]
    public function it_only_shows_all_results_belonging_to_the_authenticated_member_on_theory_exams_widget(): void
    {
        $theoryResult = $this->createTheoryResult();

        $secondTheory = TheoryResult::factory()->create([
            'student_id' => $this->studentMember->id,
            'exam' => 'S1',
            'correct' => 2,
            'questions' => 2,
            'pass' => 1,
            'submitted' => 1,
        ]);

        $otherAccount = Account::factory()->create();
        $otherMember = Member::factory()->recycle($otherAccount)->create([
            'cid' => $otherAccount->id,
        ]);

        $otherTheory = TheoryResult::factory()->create([
            'student_id' => $otherMember->id,
            'exam' => 'S2',
            'correct' => 1,
            'questions' => 2,
            'pass' => 0,
            'submitted' => 1,
        ]);

        $component = Livewire::actingAs($this->studentAccount)
            ->test(MyTheoryExamHistoryTable::class)
            ->assertSuccessful()
            ->assertSee('View');

        $recordIds = $component->instance()->getTable()->getRecords()->pluck('id');

        $this->assertCount(2, $recordIds);
        $this->assertContains($theoryResult->id, $recordIds);
        $this->assertContains($secondTheory->id, $recordIds);
        $this->assertNotContains($otherTheory->id, $recordIds);
    }
}
