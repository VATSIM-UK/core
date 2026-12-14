<?php

namespace Tests\Feature\TrainingPanel\Exams;

use App\Enums\ExamResultEnum;
use App\Enums\PilotExamType;
use App\Events\Training\Exams\PracticalExamCompleted;
use App\Filament\Training\Pages\Exam\ConductExam;
use App\Models\Cts\ExamBooking;
use App\Models\Cts\Member;
use App\Models\Mship\Account;
use App\Models\Mship\Qualification;
use App\Models\Training\TrainingPlace\TrainingPlace;
use Illuminate\Support\Facades\Event;
use Livewire\Livewire;
use PHPUnit\Framework\Attributes\Test;
use Tests\Feature\TrainingPanel\BaseTrainingPanelTestCase;

class ConductExamPilotTest extends BaseTrainingPanelTestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        Event::fake();
    }

    private function createPilotExamBooking(string $examType = 'P1', ?string $position1 = null): array
    {
        $account = Account::factory()->withQualification()->create();
        $student = Member::factory()->forAccount($account)->create();

        $exam = ExamBooking::factory()->create([
            'taken' => 1,
            'finished' => ExamBooking::NOT_FINISHED_FLAG,
            'exam' => $examType,
            'student_id' => $student->id,
            'position_1' => $position1 ?? PilotExamType::from($examType)->label(),
            'student_rating' => Qualification::ofType('pilot')->where('code', 'P0')->first()?->vatsim ?? 0,
        ]);

        $exam->examiners()->create([
            'examid' => $exam->id,
            'senior' => $this->panelUser->member->id,
        ]);

        return [$account, $student, $exam];
    }

    #[Test]
    public function it_does_not_load_pilot_exam_without_matching_permission()
    {
        [$account, $student, $p1Exam] = $this->createPilotExamBooking('P1');
        [$account, $student, $p2Exam] = $this->createPilotExamBooking('P2');

        // No pilot conduct permission at all
        Livewire::actingAs($this->panelUser)
            ->test(ConductExam::class, ['examId' => $p1Exam->id])
            ->assertForbidden();

        // P1 permission does not grant access to P2 exams
        $this->panelUser->givePermissionTo('training.exams.conduct.p1');

        Livewire::actingAs($this->panelUser)
            ->test(ConductExam::class, ['examId' => $p2Exam->id])
            ->assertForbidden();
    }

    #[Test]
    public function it_shows_pilot_result_options_including_partial_pass()
    {
        [$account, $student, $exam] = $this->createPilotExamBooking('P1');
        $this->panelUser->givePermissionTo('training.exams.conduct.p1');

        $component = Livewire::actingAs($this->panelUser)
            ->test(ConductExam::class, ['examId' => $exam->id])
            ->assertSuccessful();

        // Partial Pass should be available for pilot exams
        $component->assertSee('Partial Pass');
    }

    #[Test]
    public function it_does_not_show_partial_pass_for_atc_exams()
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
        $exam->examiners()->create(['examid' => $exam->id, 'senior' => $this->panelUser->member->id]);
        $this->panelUser->givePermissionTo('training.exams.conduct.twr');

        $component = Livewire::actingAs($this->panelUser)
            ->test(ConductExam::class, ['examId' => $exam->id])
            ->assertSuccessful();

        $component->assertDontSee('Partial Pass');
    }

    #[Test]
    public function it_can_submit_pilot_exam_with_pass_result_and_marks_it_finished()
    {
        [$account, $student, $exam] = $this->createPilotExamBooking('P1');
        $this->panelUser->givePermissionTo('training.exams.conduct.p1');

        Livewire::actingAs($this->panelUser)
            ->test(ConductExam::class, ['examId' => $exam->id])
            ->set('examResultData.exam_result', ExamResultEnum::Pass->value)
            ->set('examResultData.additional_comments', 'Student passed all sections.')
            ->call('completeExam')
            ->assertHasNoFormErrors([], 'examResultForm');

        $this->assertDatabaseHas('practical_results', connection: 'cts', data: [
            'examid' => $exam->id,
            'student_id' => $student->id,
            'result' => ExamResultEnum::Pass->value,
            'notes' => '<p>Student passed all sections.</p>',
            'exam' => 'P1',
        ]);

        $exam->refresh();
        $this->assertEquals(ExamBooking::FINISHED_FLAG, $exam->finished);

        Event::assertDispatched(PracticalExamCompleted::class, fn ($event) => $event->examBooking->id === $exam->id);
    }

    #[Test]
    public function it_can_submit_pilot_exam_with_partial_pass_and_fail_results()
    {
        $this->panelUser->givePermissionTo(['training.exams.conduct.p1', 'training.exams.conduct.p2']);

        $cases = [
            ['P1', ExamResultEnum::PartialPass->value, 'Some sections not completed.'],
            ['P2', ExamResultEnum::Fail->value, 'Did not meet required standard.'],
        ];

        foreach ($cases as [$examType, $result, $comments]) {
            [$account, $student, $exam] = $this->createPilotExamBooking($examType);

            Livewire::actingAs($this->panelUser)
                ->test(ConductExam::class, ['examId' => $exam->id])
                ->set('examResultData.exam_result', $result)
                ->set('examResultData.additional_comments', $comments)
                ->call('completeExam')
                ->assertHasNoFormErrors([], 'examResultForm');

            $this->assertDatabaseHas('practical_results', connection: 'cts', data: [
                'examid' => $exam->id,
                'student_id' => $student->id,
                'result' => $result,
                'exam' => $examType,
            ]);
        }
    }

    #[Test]
    public function it_only_removes_the_pilot_training_place_for_the_passed_exam_position(): void
    {
        [$account, $student, $exam] = $this->createPilotExamBooking('P1', 'P1_PPL(A)');
        $this->panelUser->givePermissionTo('training.exams.conduct.p1');

        $ppl = Qualification::firstWhere('code', 'PPL')
            ?? Qualification::factory()->create(['code' => 'PPL', 'type' => 'pilot']);
        $cmel = Qualification::firstWhere('code', 'CMEL')
            ?? Qualification::factory()->create(['code' => 'CMEL', 'type' => 'pilot']);

        $pplPlace = TrainingPlace::factory()->forQualification($ppl)->create(['account_id' => $account->id]);
        $cmelPlace = TrainingPlace::factory()->forQualification($cmel)->create(['account_id' => $account->id]);

        Livewire::actingAs($this->panelUser)
            ->test(ConductExam::class, ['examId' => $exam->id])
            ->set('examResultData.exam_result', ExamResultEnum::Pass->value)
            ->set('examResultData.additional_comments', '')
            ->call('completeExam')
            ->assertHasNoFormErrors([], 'examResultForm');

        $this->assertSoftDeleted('training_places', ['id' => $pplPlace->id]);
        $this->assertDatabaseHas('training_places', ['id' => $cmelPlace->id, 'deleted_at' => null]);
    }
}
