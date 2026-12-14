<?php

declare(strict_types=1);

namespace Tests\Feature\TrainingPanel\Exams;

use App\Filament\Training\Pages\Exam\UpcomingExams;
use App\Models\Cts\ExamBooking;
use App\Models\Cts\Member;
use App\Models\Mship\Account;
use Carbon\Carbon;
use Livewire\Livewire;
use PHPUnit\Framework\Attributes\Test;
use Tests\Feature\TrainingPanel\BaseTrainingPanelTestCase;

class UpcomingExamsTest extends BaseTrainingPanelTestCase
{
    #[Test]
    public function it_is_forbidden_when_user_has_no_view_upcoming_permission(): void
    {
        Livewire::actingAs($this->panelUser)
            ->test(UpcomingExams::class)
            ->assertForbidden();
    }

    #[Test]
    public function it_is_forbidden_when_user_only_has_exams_access(): void
    {
        $this->panelUser->givePermissionTo('training.exams.access');

        Livewire::actingAs($this->panelUser)
            ->test(UpcomingExams::class)
            ->assertForbidden();
    }

    #[Test]
    public function it_defaults_to_all_when_both_atc_and_pilot_are_visible(): void
    {
        $this->panelUser->givePermissionTo('training.exams.view-upcoming.*');

        Livewire::actingAs($this->panelUser)
            ->test(UpcomingExams::class)
            ->assertSuccessful()
            ->assertSet('category', 'all')
            ->assertSee('Training Department:')
            ->assertSee('All');

        // Invalid category resets to all
        Livewire::actingAs($this->panelUser)
            ->test(UpcomingExams::class, ['category' => 'not-a-real-category'])
            ->assertSet('category', 'all');

        // Switcher label reflects the current selection
        Livewire::actingAs($this->panelUser)
            ->test(UpcomingExams::class, ['category' => 'atc'])
            ->assertSee('Training Department: ATC');
    }

    #[Test]
    public function it_defaults_to_atc_when_only_atc_permission_is_granted(): void
    {
        $this->panelUser->givePermissionTo('training.exams.view-upcoming.atc');

        Livewire::actingAs($this->panelUser)
            ->test(UpcomingExams::class)
            ->assertSuccessful()
            ->assertSet('category', 'atc');

        // A category the user cannot see resets to the visible one
        Livewire::actingAs($this->panelUser)
            ->test(UpcomingExams::class, ['category' => 'pilot'])
            ->assertSet('category', 'atc');
    }

    #[Test]
    public function it_defaults_to_pilot_when_only_pilot_permission_is_granted(): void
    {
        $this->panelUser->givePermissionTo('training.exams.view-upcoming.pilot');

        Livewire::actingAs($this->panelUser)
            ->test(UpcomingExams::class)
            ->assertSuccessful()
            ->assertSet('category', 'pilot');
    }

    #[Test]
    public function it_shows_only_future_accepted_exams_with_examiners(): void
    {
        $this->travelTo(Carbon::parse('2026-01-01 10:00:00'));
        $this->panelUser->givePermissionTo('training.exams.view-upcoming.*');

        $tomorrow = Carbon::tomorrow()->format('Y-m-d');
        $today = now()->format('Y-m-d');

        $futureExam = $this->createExam([
            'student_id' => $this->createStudent()->id,
            'taken_date' => $tomorrow,
        ]);
        $laterTodayExam = $this->createExam([
            'student_id' => $this->createStudent()->id,
            'taken_date' => $today,
            'taken_from' => now()->addHours(2)->format('H:i:s'),
        ]);

        $pastExam = $this->createExam([
            'student_id' => $this->createStudent()->id,
            'taken_date' => Carbon::yesterday()->format('Y-m-d'),
        ]);
        $unacceptedExam = $this->createExam([
            'student_id' => $this->createStudent()->id,
            'taken' => 0,
            'taken_date' => $tomorrow,
        ]);
        $finishedExam = $this->createExam([
            'student_id' => $this->createStudent()->id,
            'finished' => ExamBooking::FINISHED_FLAG,
            'taken_date' => $tomorrow,
        ]);
        $noExaminersExam = $this->createExam([
            'taken_date' => $tomorrow,
        ], withExaminers: false);
        $startedTodayExam = $this->createExam([
            'student_id' => $this->createStudent()->id,
            'taken_date' => $today,
            'taken_from' => now()->subHour()->format('H:i:s'),
        ]);

        Livewire::actingAs($this->panelUser)
            ->test(UpcomingExams::class, ['category' => 'all'])
            ->assertCanSeeTableRecords([$futureExam, $laterTodayExam])
            ->assertCanNotSeeTableRecords([$pastExam])
            ->assertCanNotSeeTableRecords([$unacceptedExam])
            ->assertCanNotSeeTableRecords([$finishedExam])
            ->assertCanNotSeeTableRecords([$noExaminersExam])
            ->assertCanNotSeeTableRecords([$startedTodayExam]);
    }

    #[Test]
    public function it_filters_exams_by_selected_category(): void
    {
        $this->panelUser->givePermissionTo('training.exams.view-upcoming.*');

        $atcExams = array_map(fn (string $level) => $this->createExamWithLevel($level), ['OBS', 'TWR', 'APP', 'CTR']);
        $pilotExams = array_map(fn (string $level) => $this->createExamWithLevel($level), ['P1', 'P2', 'P3']);

        Livewire::actingAs($this->panelUser)
            ->test(UpcomingExams::class, ['category' => 'atc'])
            ->assertCanSeeTableRecords($atcExams)
            ->assertCanNotSeeTableRecords($pilotExams);

        Livewire::actingAs($this->panelUser)
            ->test(UpcomingExams::class, ['category' => 'pilot'])
            ->assertCanSeeTableRecords($pilotExams)
            ->assertCanNotSeeTableRecords($atcExams);

        Livewire::actingAs($this->panelUser)
            ->test(UpcomingExams::class, ['category' => 'all'])
            ->assertCanSeeTableRecords([...$atcExams, ...$pilotExams]);
    }

    private function createStudent(): Member
    {
        $account = Account::factory()->createQuietly();

        return Member::factory()->forAccount($account)->create();
    }

    private function createExam(
        array $overrides = [],
        ?array $examinerOverrides = null,
        bool $withExaminers = true,
    ): ExamBooking {
        $exam = ExamBooking::factory()->create(array_merge([
            'exam' => 'TWR',
            'taken_date' => Carbon::parse('2026-01-01')->format('Y-m-d'),
            'taken_from' => '10:00:00',
            'taken_to' => '11:00:00',
        ], $overrides));

        if ($withExaminers) {
            $exam->examiners()->create(array_merge([
                'examid' => $exam->id,
                'senior' => $this->panelUser->member->id,
            ], $examinerOverrides ?? []));
        }

        return $exam->fresh(['student', 'examiners.primaryExaminer']);
    }

    private function createExamWithLevel(string $level): ExamBooking
    {
        $student = $this->createStudent();

        $exam = ExamBooking::factory()->create([
            'student_id' => $student->id,
            'exam' => $level,
            'position_1' => match ($level) {
                'OBS' => 'OBS_CC_PT2',
                'TWR' => 'EGKK_TWR',
                'APP' => 'EGKK_APP',
                'CTR' => 'EGTT_CTR',
                'P1' => 'P1_PPL(A)',
                'P2' => 'P2_SEIR(A)',
                'P3' => 'P3_CMEL(A)',
                default => 'EGKK_TWR',
            },
            'taken_date' => Carbon::tomorrow()->format('Y-m-d'),
            'taken_from' => '10:00:00',
            'taken_to' => '11:00:00',
        ]);

        $exam->examiners()->create([
            'examid' => $exam->id,
            'senior' => $this->panelUser->member->id,
        ]);

        return $exam->fresh(['student', 'examiners.primaryExaminer']);
    }
}
