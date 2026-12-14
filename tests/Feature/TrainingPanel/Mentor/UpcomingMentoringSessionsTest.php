<?php

declare(strict_types=1);

namespace Tests\Feature\TrainingPanel\Mentor;

use App\Filament\Training\Pages\Mentor\Mentoring;
use App\Filament\Training\Pages\Mentor\UpcomingMentoringSessions;
use App\Livewire\Training\PendingMentoringReportsTable;
use App\Models\Cts\Member;
use App\Models\Cts\Position as CtsPosition;
use App\Models\Cts\Session;
use App\Models\Mship\Account;
use App\Models\Training\TrainingPosition\TrainingPosition;
use App\Services\Training\MentorPermissionService;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;
use Livewire\Features\SupportLockedProperties\CannotUpdateLockedPropertyException;
use Livewire\Livewire;
use PHPUnit\Framework\Attributes\Test;
use Spatie\CalendarLinks\Link;
use Tests\Feature\TrainingPanel\BaseTrainingPanelTestCase;

class UpcomingMentoringSessionsTest extends BaseTrainingPanelTestCase
{
    #[Test]
    public function it_is_forbidden_when_user_has_no_view_permission(): void
    {
        Livewire::actingAs($this->panelUser)
            ->test(UpcomingMentoringSessions::class)
            ->assertForbidden();
    }

    #[Test]
    public function it_defaults_to_all_when_category_is_empty_or_invalid_and_multiple_groups_are_visible(): void
    {
        $this->panelUser->givePermissionTo('training.mentors.view.atc');

        $category = MentorPermissionService::atcCategories()[0];
        $this->createTrainingPosition($category, 'EGLL_GND');

        Livewire::actingAs($this->panelUser)
            ->test(UpcomingMentoringSessions::class)
            ->assertSuccessful()
            ->assertSet('category', MentorPermissionService::ALL_CATEGORIES);

        // Forget the remembered category so the fallback is resolved from scratch.
        session()->forget('training.mentoring.last_category');

        Livewire::actingAs($this->panelUser)
            ->test(UpcomingMentoringSessions::class, ['category' => 'Not A Real Category'])
            ->assertSet('category', MentorPermissionService::ALL_CATEGORIES);
    }

    #[Test]
    public function it_selects_the_category_from_the_url_even_though_the_property_is_locked(): void
    {
        $this->panelUser->givePermissionTo('training.mentors.view.atc');

        $category = MentorPermissionService::atcCategories()[0];
        $this->createTrainingPosition($category, 'EGLL_GND');

        Livewire::actingAs($this->panelUser)
            ->withQueryParams(['category' => $category])
            ->test(UpcomingMentoringSessions::class)
            ->assertSuccessful()
            ->assertSet('category', $category);
    }

    #[Test]
    public function category_cannot_be_changed_client_side_to_another_training_group(): void
    {
        $this->panelUser->givePermissionTo('training.mentors.view.atc');

        $visibleCategory = MentorPermissionService::atcCategories()[0];
        $this->createTrainingPosition($visibleCategory, 'EGLL_GND');

        $this->expectException(CannotUpdateLockedPropertyException::class);

        Livewire::actingAs($this->panelUser)
            ->test(UpcomingMentoringSessions::class, ['category' => $visibleCategory])
            ->set('category', MentorPermissionService::pilotCategories()[0]);
    }

    #[Test]
    public function upcoming_table_filters_sessions(): void
    {
        $this->panelUser->givePermissionTo('training.mentors.view.atc');

        $category = MentorPermissionService::atcCategories()[0];
        $this->createTrainingPosition($category, 'EGPH_GND');
        $this->createTrainingPosition($category, 'EGKK_TWR');

        $mentorCtsMember = $this->getOrCreateCtsMember($this->panelUser);
        $otherMentorCtsMember = $this->getOrCreateCtsMember(Account::factory()->createQuietly());
        $studentCtsMember = $this->getOrCreateCtsMember(Account::factory()->createQuietly());

        $tomorrow = Carbon::tomorrow()->format('Y-m-d H:i:s');

        $session = fn (int $mentorId, string $position, array $attributes = []) => Session::on('cts')->find(
            $this->insertSession($mentorId, $studentCtsMember->id, $position, ...array_merge(['takenDate' => $tomorrow], $attributes))
        );

        $futureSession = $session($otherMentorCtsMember->id, 'EGPH_GND');
        $otherPositionInGroupSession = $session($otherMentorCtsMember->id, 'EGKK_TWR');
        $pastSession = $session($mentorCtsMember->id, 'EGPH_GND', ['takenDate' => Carbon::yesterday()->format('Y-m-d H:i:s')]);
        $filedSession = $session($mentorCtsMember->id, 'EGPH_GND', ['filed' => now()->toDateTimeString()]);
        $cancelledSession = $session($mentorCtsMember->id, 'EGPH_GND', ['cancelledDatetime' => now()->toDateTimeString()]);
        $noShowSession = $session($mentorCtsMember->id, 'EGPH_GND', ['noShow' => 1]);

        Livewire::actingAs($this->panelUser)
            ->test(UpcomingMentoringSessions::class, ['category' => $category])
            ->assertCanSeeTableRecords([$futureSession, $otherPositionInGroupSession])
            ->assertCanNotSeeTableRecords([$pastSession, $filedSession, $cancelledSession, $noShowSession]);
    }

    #[Test]
    public function it_shows_sessions_for_all_visible_categories_or_the_selected_category_only(): void
    {
        $this->panelUser->givePermissionTo('training.mentors.view.atc');

        $categoryOne = MentorPermissionService::atcCategories()[0];
        $categoryTwo = MentorPermissionService::atcCategories()[1];

        $this->createTrainingPosition($categoryOne, 'EGKK_GND');
        $this->createTrainingPosition($categoryTwo, 'EGKK_TWR');

        $mentorCtsMember = $this->getOrCreateCtsMember($this->panelUser);
        $student = Account::factory()->createQuietly();
        $studentCtsMember = $this->getOrCreateCtsMember($student);

        $tomorrow = Carbon::tomorrow()->format('Y-m-d H:i:s');

        $sessionOne = Session::on('cts')->find($this->insertSession($mentorCtsMember->id, $studentCtsMember->id, 'EGKK_GND', takenDate: $tomorrow));
        $sessionTwo = Session::on('cts')->find($this->insertSession($mentorCtsMember->id, $studentCtsMember->id, 'EGKK_TWR', takenDate: $tomorrow));

        Livewire::actingAs($this->panelUser)
            ->test(UpcomingMentoringSessions::class, ['category' => MentorPermissionService::ALL_CATEGORIES])
            ->assertSet('category', MentorPermissionService::ALL_CATEGORIES)
            ->assertCanSeeTableRecords([$sessionOne, $sessionTwo]);

        Livewire::actingAs($this->panelUser)
            ->test(UpcomingMentoringSessions::class, ['category' => $categoryOne])
            ->assertCanSeeTableRecords([$sessionOne])
            ->assertCanNotSeeTableRecords([$sessionTwo]);
    }

    #[Test]
    public function it_has_no_table_record_actions_and_hides_reallocate_without_manage_permission(): void
    {
        $this->panelUser->givePermissionTo('training.mentors.view.atc');

        $category = MentorPermissionService::atcCategories()[0];
        $this->createTrainingPosition($category, 'EGPF_GND');

        $ownCtsMember = $this->getOrCreateCtsMember($this->panelUser);
        $otherMentorCtsMember = $this->getOrCreateCtsMember(Account::factory()->createQuietly());
        $studentCtsMember = $this->getOrCreateCtsMember(Account::factory()->createQuietly());

        $tomorrow = Carbon::tomorrow()->format('Y-m-d H:i:s');

        $ownSession = Session::on('cts')->find($this->insertSession($ownCtsMember->id, $studentCtsMember->id, 'EGPF_GND', takenDate: $tomorrow));
        $otherMentorSession = Session::on('cts')->find($this->insertSession($otherMentorCtsMember->id, $studentCtsMember->id, 'EGPF_GND', takenDate: $tomorrow));

        Livewire::actingAs($this->panelUser)
            ->test(UpcomingMentoringSessions::class, ['category' => $category])
            ->assertCanSeeTableRecords([$ownSession, $otherMentorSession])
            ->assertDontSee('View Report')
            ->assertDontSee('Reallocate');
    }

    #[Test]
    public function it_renders_both_sections_and_an_empty_state_when_no_upcoming_sessions_exist(): void
    {
        $this->panelUser->givePermissionTo('training.mentors.view.atc');

        $category = MentorPermissionService::atcCategories()[0];
        $this->createTrainingPosition($category, 'EGPO_GND');

        Livewire::actingAs($this->panelUser)
            ->test(UpcomingMentoringSessions::class, ['category' => $category])
            ->assertSee('Pending Reports')
            ->assertSee('Upcoming Sessions')
            ->assertSee('No upcoming mentoring sessions in this training group');
    }

    #[Test]
    public function pending_reports_table_filters_sessions(): void
    {
        $this->panelUser->givePermissionTo('training.mentors.view.atc');

        $categoryOne = MentorPermissionService::atcCategories()[0];
        $categoryTwo = MentorPermissionService::atcCategories()[1];

        $this->createTrainingPosition($categoryOne, 'EGPD_GND');
        $this->createTrainingPosition($categoryTwo, 'EGPC_TWR');

        $mentorCtsMember = $this->getOrCreateCtsMember($this->panelUser);
        $studentCtsMember = $this->getOrCreateCtsMember(Account::factory()->createQuietly());

        $yesterday = Carbon::yesterday()->format('Y-m-d H:i:s');

        $session = fn (string $position, array $attributes = []) => Session::on('cts')->find(
            $this->insertSession($mentorCtsMember->id, $studentCtsMember->id, $position, ...array_merge(['takenDate' => $yesterday], $attributes))
        );

        $pendingSession = $session('EGPD_GND');
        $futureSession = $session('EGPD_GND', ['takenDate' => Carbon::tomorrow()->format('Y-m-d H:i:s')]);
        $filedSession = $session('EGPD_GND', ['filed' => now()->toDateTimeString()]);
        $cancelledSession = $session('EGPD_GND', ['cancelledDatetime' => now()->toDateTimeString()]);
        $noShowSession = $session('EGPD_GND', ['noShow' => 1]);
        $otherCategorySession = $session('EGPC_TWR');

        Livewire::actingAs($this->panelUser)
            ->test(PendingMentoringReportsTable::class, ['category' => $categoryOne])
            ->assertCanSeeTableRecords([$pendingSession])
            ->assertCanNotSeeTableRecords([$futureSession, $filedSession, $cancelledSession, $noShowSession, $otherCategorySession]);
    }

    #[Test]
    public function it_builds_calendar_link_object_with_correct_properties(): void
    {
        $this->panelUser->givePermissionTo('training.mentors.view.atc');

        $category = MentorPermissionService::atcCategories()[0];
        $this->createTrainingPosition($category, 'EGLL_APP');

        $mentorCtsMember = $this->getOrCreateCtsMember($this->panelUser);
        $student = Account::factory()->create();
        $studentCtsMember = $this->getOrCreateCtsMember($student);

        $sessionId = $this->insertSession(
            $mentorCtsMember->id,
            $studentCtsMember->id,
            'EGLL_APP',
            takenDate: Carbon::tomorrow()->format('Y-m-d H:i:s'),
        );
        DB::connection('cts')->table('sessions')->where('id', $sessionId)->update(['taken_to' => '12:00:00']);
        $session = Session::on('cts')->find($sessionId);

        $method = new \ReflectionMethod(UpcomingMentoringSessions::class, 'buildCalendarLinkObject');
        $page = new UpcomingMentoringSessions;
        $link = $method->invoke($page, $session);

        $this->assertInstanceOf(Link::class, $link);
        $this->assertSame('EGLL_APP - Mentoring session', $link->title);
        $this->assertSame($session->taken_date.' 10:00:00', $link->from->format('Y-m-d H:i:s'));
        $this->assertSame($session->taken_date.' 12:00:00', $link->to->format('Y-m-d H:i:s'));
        $this->assertStringContainsString('Position: EGLL_APP', $link->description);
        $this->assertStringEndsWith('Manage: '.Mentoring::getUrl(panel: 'training'), $link->description);
        $this->assertSame('EGLL_APP', $link->address);
    }

    #[Test]
    public function pending_reports_table_category_cannot_be_changed_client_side(): void
    {
        $this->panelUser->givePermissionTo('training.mentors.view.atc');

        $category = MentorPermissionService::atcCategories()[0];
        $this->createTrainingPosition($category, 'EGPC_GND');

        $this->expectException(CannotUpdateLockedPropertyException::class);

        Livewire::actingAs($this->panelUser)
            ->test(PendingMentoringReportsTable::class, ['category' => $category])
            ->set('category', MentorPermissionService::pilotCategories()[0]);
    }

    #[Test]
    public function reallocate_button_is_visible_for_users_with_reallocate_permission(): void
    {
        $this->panelUser->givePermissionTo('training.mentoring.sessions.reallocate.*');
        $this->panelUser->givePermissionTo('training.mentoring.view.*');

        $category = MentorPermissionService::atcCategories()[0];
        $this->createTrainingPosition($category, 'EGPH_GND');

        $mentor = Account::factory()->create();
        $mentorCtsMember = $this->getOrCreateCtsMember($mentor);

        $student = Account::factory()->create();
        $studentCtsMember = $this->getOrCreateCtsMember($student);

        $sessionId = $this->insertSession(
            $mentorCtsMember->id,
            $studentCtsMember->id,
            'EGPH_GND',
            takenDate: Carbon::tomorrow()->format('Y-m-d H:i:s'),
        );
        $session = Session::on('cts')->find($sessionId);

        Livewire::actingAs($this->panelUser)
            ->test(UpcomingMentoringSessions::class, ['category' => $category])
            ->assertCanSeeTableRecords([$session])
            ->assertSee('Reallocate');
    }

    private function createTrainingPosition(string $category, string $callsign): TrainingPosition
    {
        CtsPosition::firstOrCreate(['callsign' => $callsign]);

        return TrainingPosition::factory()->create([
            'category' => $category,
            'cts_positions' => [$callsign],
        ]);
    }

    private function insertSession(
        int $mentorId,
        int $studentId,
        string $position,
        int $taken = 1,
        int $noShow = 0,
        ?string $filed = null,
        ?string $cancelledDatetime = null,
        ?string $takenDate = null,
    ): int {
        return DB::connection('cts')->table('sessions')->insertGetId([
            'mentor_id' => $mentorId,
            'student_id' => $studentId,
            'position' => $position,
            'progress_sheet_id' => 1,
            'taken' => $taken,
            'session_done' => $filed !== null ? 1 : 0,
            'noShow' => $noShow,
            'filed' => $filed,
            'cancelled_datetime' => $cancelledDatetime,
            'taken_date' => $takenDate ?? now()->format('Y-m-d H:i:s'),
            'taken_from' => '10:00:00',
        ]);
    }

    private function getOrCreateCtsMember(Account $account): Member
    {
        return Member::on('cts')->firstOrCreate(
            ['cid' => $account->id],
            [
                'id' => $account->id,
                'old_rts_id' => 0,
                'name' => $account->name,
                'joined' => now(),
                'joined_div' => now(),
            ]
        );
    }
}
