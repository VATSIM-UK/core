<?php

namespace Tests\Feature\TrainingPanel\Exams;

use App\Filament\Training\Pages\TheoryExam\TheoryExamHistory;
use App\Models\Cts\Member;
use App\Models\Cts\TheoryAnswer;
use App\Models\Cts\TheoryQuestion;
use App\Models\Cts\TheoryResult;
use App\Models\Mship\Account;
use Livewire\Livewire;
use PHPUnit\Framework\Attributes\Test;
use Tests\Feature\TrainingPanel\BaseTrainingPanelTestCase;

class TheoryExamHistoryTest extends BaseTrainingPanelTestCase
{
    protected array $theoryResults = [];

    protected function setUp(): void
    {
        parent::setUp();

        // Create theory exam data for all levels
        $this->createTheoryExamData();
    }

    private function createTheoryExamData(): void
    {
        foreach (['S1', 'S2', 'S3', 'C1'] as $index => $level) {
            // Create a student account and member
            $student = Account::factory()->createQuietly();
            $studentMember = Member::factory()->create([
                // emulate different internal CID ID to check relationship mapping
                'id' => $student->generateCTSInternalID($student->id),
                'cid' => $student->id,
            ]);

            // Create a theory result
            $theoryResult = TheoryResult::factory()->create([
                'student_id' => $studentMember->id,
                'exam' => $level,
                'pass' => 1,
                'submitted_time' => now()->subDays($index + 1),
                'submitted' => 1,
            ]);

            $this->theoryResults[$level] = $theoryResult;
        }
    }

    #[Test]
    public function it_does_not_load_if_user_lacks_basic_access()
    {
        Livewire::actingAs($this->panelUser)
            ->test(TheoryExamHistory::class)
            ->assertForbidden();
    }

    #[Test]
    public function it_scopes_exams_to_view_permissions()
    {
        $levelPermissions = ['S1' => 'obs', 'S2' => 'twr', 'S3' => 'app', 'C1' => 'ctr'];

        $steps = [
            [],
            ['obs'],
            ['twr'],
            ['app'],
            ['ctr'],
            ['obs', 'twr'],
            ['obs', 'twr', 'app', 'ctr'],
        ];

        foreach ($steps as $permissions) {
            $this->panelUser->syncPermissions([
                'training.access',
                'training.theory.access',
                ...array_map(fn (string $permission) => "training.theory.view.{$permission}", $permissions),
            ]);
            $this->panelUser->forgetCachedPermissions();
            $user = $this->panelUser->fresh();

            $component = Livewire::actingAs($user)
                ->test(TheoryExamHistory::class)
                ->assertSuccessful();

            foreach ($this->theoryResults as $level => $result) {
                if (in_array($levelPermissions[$level], $permissions, true)) {
                    $component->assertSee($result->student->account->name);
                    $component->assertSee($level);
                } else {
                    $component->assertDontSee($result->student->account->name);
                }
            }
        }
    }

    #[Test]
    public function it_displays_exam_information_result_badges_and_view_action()
    {
        // Update some results to different states
        $this->theoryResults['S1']->update(['pass' => 1]);
        $this->theoryResults['S2']->update(['pass' => 0]);

        $this->panelUser->givePermissionTo([
            'training.theory.access',
            'training.theory.view.obs',
            'training.theory.view.twr',
        ]);

        $component = Livewire::actingAs($this->panelUser)
            ->test(TheoryExamHistory::class)
            ->assertSuccessful();

        // Should show correct result badges
        $component->assertSee('Passed');
        $component->assertSee('Failed');

        $twr = $this->theoryResults['S2'];

        // Should show exam information
        $component->assertSee($twr->student->account->id); // CID
        $component->assertSee($twr->student->account->name); // Name
        $component->assertSee('S2'); // Exam type
        $component->assertSee($twr->submitted_time->toPanelDateTime()); // Submitted Time

        // Should have view action
        $component->assertSee('View');
    }

    #[Test]
    public function it_can_filter_by_exam_date_range()
    {
        $this->panelUser->givePermissionTo([
            'training.theory.access',
            'training.theory.view.obs',
            'training.theory.view.twr',
        ]);

        // Set specific dates for exams to test filtering
        $this->theoryResults['S1']->update([
            'submitted_time' => now()->subDays(5)->format('Y-m-d'),
            'exam' => 'S1',
        ]);
        $this->theoryResults['S2']->update([
            'submitted_time' => now()->subDays(20)->format('Y-m-d'),
            'exam' => 'S2',
        ]);

        // Filter for exams in the last 10 days
        $component = Livewire::actingAs($this->panelUser)
            ->test(TheoryExamHistory::class)
            ->assertSuccessful()
            ->filterTable('exam_date', [
                'exam_date_from' => now()->subDays(10)->format('Y-m-d'),
                'exam_date_to' => now()->format('Y-m-d'),
            ]);

        // Should find the S1 exam (within last 10 days)
        $component->assertSee($this->theoryResults['S1']->student->account->name);

        // Should not find the TWR exam (older than 10 days)
        $component->assertDontSee($this->theoryResults['S2']->student->account->name);
    }

    #[Test]
    public function it_can_filter_by_position()
    {
        $this->panelUser->givePermissionTo([
            'training.theory.access',
            'training.theory.view.obs',
            'training.theory.view.twr',
            'training.theory.view.app',
        ]);

        // Update exam positions to use specific prefixes for filtering
        $this->theoryResults['S1']->update(['exam' => 'S1']);
        $this->theoryResults['S2']->update(['exam' => 'S2']);
        $this->theoryResults['S3']->update(['exam' => 'S3']);
        $this->theoryResults['C1']->update(['exam' => 'C1']);

        // Filter for only TWR positions
        $component = Livewire::actingAs($this->panelUser)
            ->test(TheoryExamHistory::class)
            ->assertSuccessful()
            ->filterTable('exam_rating', [
                'exam_rating' => ['S2'],
            ]);

        // Should find the TWR exam
        $component->assertSee($this->theoryResults['S2']->student->account->name);

        // Should not find other exams
        $component->assertDontSee($this->theoryResults['S1']->student->account->name);
        $component->assertDontSee($this->theoryResults['S3']->student->account->name);

        // Reset and filter for multiple positions
        $component->resetTableFilters()
            ->filterTable('exam_rating', [
                'exam_rating' => ['S1', 'S3'],
            ]);

        // Should find S1 and APP exams
        $component->assertSee($this->theoryResults['S1']->student->account->name);
        $component->assertSee($this->theoryResults['S3']->student->account->name);

        // Should not find TWR exam
        $component->assertDontSee($this->theoryResults['S2']->student->account->name);
    }

    #[Test]
    public function it_shows_questions_and_answers_for_a_theory_result()
    {
        $this->panelUser->givePermissionTo(['training.theory.access', 'training.theory.view.app']);

        $result = $this->theoryResults['S3'];

        $question = TheoryQuestion::factory()->create([
            'question' => 'What is the correct ATC phrase for climb?',
            'option_1' => 'Climb flight level 130',
            'option_2' => 'Go up',
            'option_3' => 'Increase altitude',
            'option_4' => 'Ascend please',
        ]);

        TheoryAnswer::factory()->create([
            'theory_id' => $result->id,
            'question_id' => $question->id,
            'answer_given' => 1,
        ]);

        $component = Livewire::actingAs($this->panelUser)
            ->test(TheoryExamHistory::class)
            ->mountTableAction('view', $result)
            ->assertMountedActionModalSee('What is the correct ATC phrase for climb?')
            ->assertMountedActionModalSee('Climb flight level 130');
    }
}
