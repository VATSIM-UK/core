<?php

namespace Tests\Feature\TrainingPanel\MyTraining;

use App\Filament\Training\Pages\Exam\ViewExamReport;
use App\Filament\Training\Pages\MyTraining\MyExams;
use App\Models\Cts\ExamBooking;
use App\Models\Cts\Member;
use App\Models\Cts\PracticalResult;
use App\Models\Mship\Account;
use App\Models\Mship\Qualification;
use Livewire\Livewire;
use PHPUnit\Framework\Attributes\Test;
use Tests\Feature\TrainingPanel\BaseTrainingPanelTestCase;

class MyTrainingPermissionsTest extends BaseTrainingPanelTestCase
{
    protected Account $studentAccount;

    protected function setUp(): void
    {
        parent::setUp();

        $this->studentAccount = Account::factory()->create();
        Member::factory()->forAccount($this->studentAccount)->create();
    }

    #[Test]
    public function member_with_training_access_can_enter_the_training_panel(): void
    {
        $this->studentAccount->givePermissionTo('training.access');

        Livewire::actingAs($this->studentAccount)
            ->test(MyExams::class)
            ->assertSuccessful();
    }

    #[Test]
    public function member_without_training_access_cannot_enter_the_training_panel(): void
    {
        Livewire::actingAs($this->studentAccount)
            ->test(MyExams::class)
            ->assertForbidden();
    }

    #[Test]
    public function member_cannot_view_another_members_exam_report(): void
    {
        $otherStudentAccount = Account::factory()->create();
        $otherStudentMember = Member::factory()->forAccount($otherStudentAccount)->create();
        $otherStudentExamBooking = ExamBooking::factory()->create([
            'taken' => 1,
            'finished' => ExamBooking::FINISHED_FLAG,
            'exam' => 'TWR',
            'student_id' => $otherStudentMember->id,
            'student_rating' => Qualification::code('S1')->first()->vatsim,
            'position_1' => 'EGKK_TWR',
        ]);
        $otherStudentExamBooking->examiners()->create([
            'examid' => $otherStudentExamBooking->id,
            'senior' => $this->panelUser->member->id,
        ]);
        $otherStudentPracticalResult = PracticalResult::factory()->create([
            'examid' => $otherStudentExamBooking->id,
            'student_id' => $otherStudentMember->id,
            'result' => PracticalResult::FAILED,
            'exam' => 'TWR',
            'date' => now()->subDays(3),
        ]);

        $this->studentAccount->givePermissionTo('training.access');

        Livewire::actingAs($this->studentAccount)
            ->test(ViewExamReport::class, ['examId' => $otherStudentPracticalResult->examid])
            ->assertForbidden();
    }
}
