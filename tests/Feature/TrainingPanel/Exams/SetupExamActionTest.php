<?php

namespace Tests\Feature\TrainingPanel\Exams;

use App\Filament\Training\Pages\Exam\Exams;
use App\Models\Atc\Position;
use App\Models\Cts\Member;
use App\Models\Cts\Position as CtsPosition;
use App\Models\Cts\Session;
use App\Models\Mship\Account;
use App\Models\Training\TrainingPosition\TrainingPosition;
use Livewire\Livewire;
use PHPUnit\Framework\Attributes\Test;
use Tests\Feature\TrainingPanel\BaseTrainingPanelTestCase;

class SetupExamActionTest extends BaseTrainingPanelTestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        $this->panelUser->givePermissionTo('training.exams.access');
    }

    #[Test]
    public function it_shows_the_action_if_authorised()
    {
        $this->panelUser->givePermissionTo('training.exams.setup');

        Livewire::actingAs($this->panelUser)
            ->test(Exams::class)
            ->assertSuccessful()
            ->assertActionVisible('setupExam');
    }

    #[Test]
    public function it_hides_the_action_if_unauthorised()
    {
        $this->panelUser->revokePermissionTo('training.exams.setup');

        Livewire::actingAs($this->panelUser)
            ->test(Exams::class)
            ->assertSuccessful()
            ->assertActionHidden('setupExam');
    }

    #[Test]
    public function it_can_setup_exam_for_twr_to_ctr()
    {
        $this->panelUser->givePermissionTo('training.exams.setup');

        $position = Position::factory()->create([
            'callsign' => 'EGKK_TWR',
            'type' => Position::TYPE_TOWER,
        ]);
        TrainingPosition::factory()->create(['position_id' => $position->id]);

        $studentAccount = Account::factory()->withQualification()->create();
        $student = Member::factory()->forAccount($studentAccount)->create();

        Session::factory()->create([
            'position' => $position->callsign,
            'student_id' => $student->id,
            'taken_date' => now()->subDays(30),
            'cancelled_datetime' => null,
            'noShow' => 0,
            'session_done' => 1,
        ]);

        Livewire::actingAs($this->panelUser)
            ->test(Exams::class)
            ->callAction('setupExam', data: [
                'twr_position' => $position->id,
                'twr_student' => $student->id,
            ])
            ->assertHasNoActionErrors()
            ->assertNotified();

        $this->assertDatabaseHas('exam_setup', [
            'student_id' => $student->id,
            'position_1' => $position->callsign,
            'setup_by' => $this->panelUser->id,
        ], 'cts');
    }

    #[Test]
    public function it_can_setup_exam_for_obs_pt3()
    {
        $this->panelUser->givePermissionTo('training.exams.setup');

        $pt3Position = CtsPosition::factory()->create(['callsign' => 'OBS_SC_PT3']);
        $pt2Position = CtsPosition::factory()->create(['callsign' => 'OBS_SC_PT2']);

        $atcPosition = Position::factory()->create(['callsign' => 'SC_GND']);
        $trainingPosition = TrainingPosition::factory()->withCtsPositions([$pt3Position->callsign])->create([
            'position_id' => $atcPosition->id,
            'exam_callsign' => 'OBS_SC_PT2',
        ]);

        $studentAccount = Account::factory()->withQualification()->create();
        $student = Member::factory()->forAccount($studentAccount)->create();

        Session::factory()->create([
            'position' => $pt2Position->callsign,
            'student_id' => $student->id,
            'taken_date' => now()->subDays(30),
            'cancelled_datetime' => null,
            'noShow' => 0,
            'session_done' => 1,
        ]);

        Livewire::actingAs($this->panelUser)
            ->test(Exams::class)
            ->callAction('setupExam', data: [
                'obs_position' => $pt3Position->id,
                'obs_student' => $student->id,
            ])
            ->assertHasNoActionErrors()
            ->assertNotified();

        $this->assertDatabaseHas('exam_setup', [
            'student_id' => $student->id,
            'position_1' => $trainingPosition->exam_callsign,
            'exam' => 'OBS',
        ], 'cts');
    }

    #[Test]
    public function it_can_setup_exam_for_pilot()
    {
        $this->panelUser->givePermissionTo('training.exams.setup');

        $studentAccount = Account::factory()->withQualification()->create();
        $student = Member::factory()->forAccount($studentAccount)->create();

        Livewire::actingAs($this->panelUser)
            ->test(Exams::class)
            ->callAction('setupExam', data: [
                'pilot_exam_type' => 'P1',
                'pilot_student' => $student->id,
            ])
            ->assertHasNoActionErrors()
            ->assertNotified();

        $this->assertDatabaseHas('exam_setup', [
            'student_id' => $student->id,
            'exam' => 'P1',
        ], 'cts');
    }

    #[Test]
    public function it_requires_fields_per_tab()
    {
        $this->panelUser->givePermissionTo('training.exams.setup');

        // Ids only feed the "other" field of each tab; the required checks never resolve them.
        $cases = [
            'twr_position' => ['twr_position' => null, 'twr_student' => 1],
            'twr_student' => ['twr_position' => 1, 'twr_student' => null],
            'obs_position' => ['obs_position' => null, 'obs_student' => 1],
            'obs_student' => ['obs_position' => 1, 'obs_student' => null],
            'pilot_exam_type' => ['pilot_exam_type' => null, 'pilot_student' => 1],
            'pilot_student' => ['pilot_exam_type' => 'P1', 'pilot_student' => null],
        ];

        foreach ($cases as $field => $data) {
            Livewire::actingAs($this->panelUser)
                ->test(Exams::class)
                ->callAction('setupExam', data: $data)
                ->assertHasActionErrors([$field => 'required']);
        }
    }
}
