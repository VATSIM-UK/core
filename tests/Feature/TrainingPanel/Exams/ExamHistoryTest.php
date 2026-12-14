<?php

namespace Tests\Feature\TrainingPanel\Exams;

use App\Filament\Training\Pages\Exam\ExamHistory;
use App\Models\Cts\ExamBooking;
use App\Models\Cts\Member;
use App\Models\Cts\PracticalResult;
use App\Models\Mship\Account;
use App\Models\Mship\Qualification;
use Livewire\Livewire;
use PHPUnit\Framework\Attributes\Test;
use Tests\Feature\TrainingPanel\BaseTrainingPanelTestCase;

class ExamHistoryTest extends BaseTrainingPanelTestCase
{
    protected array $examBookings = [];

    protected array $practicalResults = [];

    protected function setUp(): void
    {
        parent::setUp();

        // Create exam data for all levels
        $this->createExamData();
    }

    private function createExamData(): void
    {
        $studentRating = Qualification::code('S1')->first()->vatsim;

        foreach (['OBS', 'TWR', 'APP', 'CTR'] as $index => $level) {
            // Create a student account and member
            $student = Account::factory()->createQuietly();
            $studentMember = Member::factory()->forAccount($student)->create();

            // Create an exam booking
            $examBooking = ExamBooking::factory()->create([
                'taken' => 1,
                'finished' => ExamBooking::FINISHED_FLAG,
                'exam' => $level,
                'student_id' => $studentMember->id,
                'student_rating' => $studentRating,
                'position_1' => 'EGKK_'.$level,
            ]);

            // Create examiners
            $examBooking->examiners()->create([
                'examid' => $examBooking->id,
                'senior' => $this->panelUser->member->id,
            ]);

            // Create a practical result
            $practicalResult = PracticalResult::factory()->create([
                'examid' => $examBooking->id,
                'student_id' => $studentMember->id,
                'result' => PracticalResult::PASSED,
                'exam' => $level,
                'date' => now()->subDays($index + 1),
            ]);

            $this->examBookings[$level] = $examBooking;
            $this->practicalResults[$level] = $practicalResult;
        }
    }

    #[Test]
    public function it_does_not_load_if_user_lacks_basic_access()
    {
        Livewire::actingAs($this->panelUser)
            ->test(ExamHistory::class)
            ->assertForbidden();
    }

    #[Test]
    public function it_scopes_exams_to_conduct_permissions()
    {
        $steps = [
            [],
            ['obs'],
            ['twr'],
            ['app'],
            ['ctr'],
            ['obs', 'twr'],
            ['obs', 'twr', 'app', 'ctr'],
        ];

        foreach ($steps as $levels) {
            $this->panelUser->syncPermissions([
                'training.access',
                'training.exams.access',
                ...array_map(fn (string $level) => "training.exams.conduct.{$level}", $levels),
            ]);
            $this->panelUser->forgetCachedPermissions();
            $user = $this->panelUser->fresh();

            $component = Livewire::actingAs($user)
                ->test(ExamHistory::class)
                ->assertSuccessful();

            foreach ($this->practicalResults as $level => $result) {
                if (in_array(strtolower($level), $levels, true)) {
                    $component->assertSee($result->student->name);
                    $component->assertSee($level);
                } else {
                    $component->assertDontSee($result->student->name);
                }
            }
        }
    }

    #[Test]
    public function it_displays_exam_information_result_badges_and_view_action()
    {
        // Update some results to different states
        $this->practicalResults['OBS']->update(['result' => PracticalResult::PASSED]);
        $this->practicalResults['TWR']->update(['result' => PracticalResult::FAILED]);
        $this->practicalResults['APP']->update(['result' => PracticalResult::INCOMPLETE]);

        $this->panelUser->givePermissionTo([
            'training.exams.access',
            'training.exams.conduct.obs',
            'training.exams.conduct.twr',
            'training.exams.conduct.app',
        ]);

        $component = Livewire::actingAs($this->panelUser)
            ->test(ExamHistory::class)
            ->assertSuccessful();

        // Should show correct result badges
        $component->assertSee('Passed');
        $component->assertSee('Failed');
        $component->assertSee('Incomplete');

        $twr = $this->practicalResults['TWR'];

        // Should show exam information
        $component->assertSee($twr->student->account->id); // CID
        $component->assertSee($twr->student->name); // Name
        $component->assertSee('TWR'); // Exam type
        $component->assertSee($twr->examBooking->position_1); // Position

        // Should have view action
        $component->assertSee('View');
    }

    #[Test]
    public function it_handles_missing_exam_booking_gracefully()
    {
        // Create a practical result without an exam booking
        $orphanStudent = Account::factory()->createQuietly();
        $orphanStudentMember = Member::factory()->forAccount($orphanStudent)->create();

        // Use a smaller examid that fits in the database column
        PracticalResult::factory()->create([
            'examid' => 9999, // Non-existent exam booking (smaller number)
            'student_id' => $orphanStudentMember->id,
            'result' => PracticalResult::PASSED,
            'exam' => 'TWR',
            'date' => now(),
        ]);

        $this->panelUser->givePermissionTo(['training.exams.access', 'training.exams.conduct.twr']);

        // Should load without errors even with orphaned data
        Livewire::actingAs($this->panelUser)
            ->test(ExamHistory::class)
            ->assertSuccessful();
    }

    #[Test]
    public function it_can_filter_by_exam_date_range()
    {
        $this->panelUser->givePermissionTo([
            'training.exams.access',
            'training.exams.conduct.obs',
            'training.exams.conduct.twr',
        ]);

        // Set specific dates for exams to test filtering
        $this->examBookings['OBS']->update([
            'taken_date' => now()->subDays(5)->format('Y-m-d'),
            'taken_from' => '12:00:00',
            'position_1' => 'OBS',
        ]);
        $this->examBookings['TWR']->update([
            'taken_date' => now()->subDays(20)->format('Y-m-d'),
            'taken_from' => '12:00:00',
            'position_1' => 'TWR',
        ]);

        // Filter for exams in the last 10 days
        $component = Livewire::actingAs($this->panelUser)
            ->test(ExamHistory::class)
            ->assertSuccessful()
            ->filterTable('exam_date', [
                'exam_date_from' => now()->subDays(10)->format('Y-m-d'),
                'exam_date_to' => now()->format('Y-m-d'),
            ]);

        // Should find the OBS exam (within last 10 days)
        $component->assertSee($this->practicalResults['OBS']->student->name);

        // Should not find the TWR exam (older than 10 days)
        $component->assertDontSee($this->practicalResults['TWR']->student->name);
    }

    #[Test]
    public function it_can_filter_by_position()
    {
        $this->panelUser->givePermissionTo([
            'training.exams.access',
            'training.exams.conduct.obs',
            'training.exams.conduct.twr',
            'training.exams.conduct.app',
        ]);

        // Update exam positions to use specific prefixes for filtering
        $this->examBookings['OBS']->update(['position_1' => 'OBS']);
        $this->examBookings['TWR']->update(['position_1' => 'TWR']);
        $this->examBookings['APP']->update(['position_1' => 'APP']);
        $this->examBookings['CTR']->update(['position_1' => 'CTR']);

        // Filter for only TWR positions
        $component = Livewire::actingAs($this->panelUser)
            ->test(ExamHistory::class)
            ->assertSuccessful()
            ->filterTable('position', [
                'atc_positions' => ['TWR'],
            ]);

        // Should find the TWR exam
        $component->assertSee($this->practicalResults['TWR']->student->name);

        // Should not find other exams
        $component->assertDontSee($this->practicalResults['OBS']->student->name);
        $component->assertDontSee($this->practicalResults['APP']->student->name);

        // Reset and filter for multiple positions
        $component->resetTableFilters()
            ->filterTable('position', [
                'atc_positions' => ['OBS', 'APP'],
            ]);

        // Should find OBS and APP exams
        $component->assertSee($this->practicalResults['OBS']->student->name);
        $component->assertSee($this->practicalResults['APP']->student->name);

        // Should not find TWR exam
        $component->assertDontSee($this->practicalResults['TWR']->student->name);
    }
}
