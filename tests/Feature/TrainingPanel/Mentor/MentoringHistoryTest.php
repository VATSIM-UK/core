<?php

declare(strict_types=1);

namespace Tests\Feature\TrainingPanel\Mentor;

use App\Filament\Training\Pages\Mentor\MentoringHistory;
use App\Models\Cts\Member;
use App\Models\Cts\Position as CtsPosition;
use App\Models\Cts\Session;
use App\Models\Mship\Account;
use App\Models\Training\TrainingPlace\TrainingPlace;
use App\Models\Training\TrainingPosition\TrainingPosition;
use App\Services\Training\MentorPermissionService;
use Illuminate\Support\Facades\DB;
use Livewire\Livewire;
use PHPUnit\Framework\Attributes\Test;
use Tests\Feature\TrainingPanel\BaseTrainingPanelTestCase;

class MentoringHistoryTest extends BaseTrainingPanelTestCase
{
    #[Test]
    public function it_is_forbidden_when_user_has_no_mentoring_positions_and_no_mentor_sessions(): void
    {
        Livewire::actingAs($this->panelUser)
            ->test(MentoringHistory::class)
            ->assertForbidden();
    }

    #[Test]
    public function it_defaults_to_the_first_visible_category_when_category_is_empty_or_invalid(): void
    {
        $category = MentorPermissionService::atcCategories()[0];
        $trainingPosition = $this->createTrainingPosition($category, 'EGLL_GND');

        app(MentorPermissionService::class)->assignToMentorable($this->panelUser, $trainingPosition, $this->panelUser, $category);

        Livewire::actingAs($this->panelUser)
            ->test(MentoringHistory::class)
            ->assertSuccessful()
            ->assertSet('category', $category)
            ->assertSee('No mentoring sessions found in this training group');

        // Forget the remembered category so the fallback is resolved from scratch.
        session()->forget('training.mentoring.last_category');

        Livewire::actingAs($this->panelUser)
            ->test(MentoringHistory::class, ['category' => 'Not A Real Category'])
            ->assertSet('category', $category);
    }

    #[Test]
    public function it_defaults_to_all_when_category_is_empty_or_invalid_and_multiple_groups_are_visible(): void
    {
        $categoryOne = MentorPermissionService::atcCategories()[0];
        $categoryTwo = MentorPermissionService::atcCategories()[1];

        $positionOne = $this->createTrainingPosition($categoryOne, 'EGLL_GND');
        $positionTwo = $this->createTrainingPosition($categoryTwo, 'EGKK_TWR');

        app(MentorPermissionService::class)->assignToMentorable($this->panelUser, $positionOne, $this->panelUser, $categoryOne);
        app(MentorPermissionService::class)->assignToMentorable($this->panelUser, $positionTwo, $this->panelUser, $categoryTwo);

        Livewire::actingAs($this->panelUser)
            ->test(MentoringHistory::class)
            ->assertSet('category', MentorPermissionService::ALL_CATEGORIES);

        // Forget the remembered category so the fallback is resolved from scratch.
        session()->forget('training.mentoring.last_category');

        Livewire::actingAs($this->panelUser)
            ->test(MentoringHistory::class, ['category' => 'Not A Real Category'])
            ->assertSet('category', MentorPermissionService::ALL_CATEGORIES);
    }

    #[Test]
    public function it_shows_sessions_for_all_visible_categories_or_the_selected_category_only(): void
    {
        $categoryOne = MentorPermissionService::atcCategories()[0];
        $categoryTwo = MentorPermissionService::atcCategories()[1];

        $positionOne = $this->createTrainingPosition($categoryOne, 'EGKK_GND');
        $positionTwo = $this->createTrainingPosition($categoryTwo, 'EGKK_TWR');

        $mentorCtsMember = $this->getOrCreateCtsMember($this->panelUser);

        app(MentorPermissionService::class)->assignToMentorable($this->panelUser, $positionOne, $this->panelUser, $categoryOne);
        app(MentorPermissionService::class)->assignToMentorable($this->panelUser, $positionTwo, $this->panelUser, $categoryTwo);

        $student = Account::factory()->createQuietly();
        $studentCtsMember = $this->getOrCreateCtsMember($student);

        $this->createTrainingPlaceFor($student, $positionOne);
        $this->createTrainingPlaceFor($student, $positionTwo);

        $otherMentor = Account::factory()->createQuietly();
        $otherMentorCtsMember = $this->getOrCreateCtsMember($otherMentor);

        $sessionOne = Session::on('cts')->find($this->insertSession($mentorCtsMember->id, $studentCtsMember->id, 'EGKK_GND'));
        $sessionTwo = Session::on('cts')->find($this->insertSession($mentorCtsMember->id, $studentCtsMember->id, 'EGKK_TWR'));
        $otherMentorSessionTwo = Session::on('cts')->find($this->insertSession($otherMentorCtsMember->id, $studentCtsMember->id, 'EGKK_TWR'));

        Livewire::actingAs($this->panelUser)
            ->test(MentoringHistory::class, ['category' => MentorPermissionService::ALL_CATEGORIES])
            ->assertSet('category', MentorPermissionService::ALL_CATEGORIES)
            ->assertCanSeeTableRecords([$sessionOne, $sessionTwo]);

        Livewire::actingAs($this->panelUser)
            ->test(MentoringHistory::class, ['category' => $categoryOne])
            ->assertCanSeeTableRecords([$sessionOne])
            ->assertCanNotSeeTableRecords([$sessionTwo, $otherMentorSessionTwo]);
    }

    #[Test]
    public function it_shows_view_action_only_for_filed_sessions_and_the_correct_status_badges(): void
    {
        $category = MentorPermissionService::atcCategories()[0];
        $trainingPosition = $this->createTrainingPosition($category, 'EGNM_GND');

        $mentorCtsMember = $this->getOrCreateCtsMember($this->panelUser);
        app(MentorPermissionService::class)->assignToMentorable($this->panelUser, $trainingPosition, $this->panelUser, $category);

        $student = Account::factory()->createQuietly();
        $studentCtsMember = $this->getOrCreateCtsMember($student);

        $this->createTrainingPlaceFor($student, $trainingPosition);

        $filedSession = Session::on('cts')->find($this->insertSession($mentorCtsMember->id, $studentCtsMember->id, 'EGNM_GND', filed: now()->toDateTimeString()));
        $unfiledSession = Session::on('cts')->find($this->insertSession($mentorCtsMember->id, $studentCtsMember->id, 'EGNM_GND', filed: null));
        $noShowSession = Session::on('cts')->find($this->insertSession($mentorCtsMember->id, $studentCtsMember->id, 'EGNM_GND', noShow: 1, filed: null));

        Livewire::actingAs($this->panelUser)
            ->test(MentoringHistory::class, ['category' => $category])
            ->assertTableActionVisible('view', $filedSession)
            ->assertTableActionHidden('view', $unfiledSession)
            ->assertTableColumnStateSet('status', 'Completed', record: $filedSession)
            ->assertTableColumnStateSet('status', 'No Show', record: $noShowSession);
    }

    #[Test]
    public function it_shows_sessions_where_user_was_the_mentor_even_without_position_permissions(): void
    {
        $mentorCtsMember = $this->getOrCreateCtsMember($this->panelUser);

        $student = Account::factory()->create();
        $studentCtsMember = $this->getOrCreateCtsMember($student);

        $this->createTrainingPlaceFor($student, $this->createTrainingPosition('OBS to S1 Training', 'EGLL_GND'));

        $sessionId = $this->insertSession(
            $mentorCtsMember->id,
            $studentCtsMember->id,
            'EGLL_GND',
            filed: now()->toDateTimeString(),
            takenDate: now()->subDay()->format('Y-m-d H:i:s'),
        );

        $session = Session::on('cts')->find($sessionId);

        Livewire::actingAs($this->panelUser)
            ->test(MentoringHistory::class)
            ->assertSuccessful()
            ->assertCanSeeTableRecords([$session]);
    }

    #[Test]
    public function it_only_shows_sessions_within_the_selected_category_even_when_user_was_the_mentor(): void
    {
        $visibleCategory = MentorPermissionService::atcCategories()[0];
        $hiddenCategory = MentorPermissionService::atcCategories()[1];

        $visiblePosition = $this->createTrainingPosition($visibleCategory, 'EGLL_GND');
        $this->createTrainingPosition($hiddenCategory, 'EGKK_TWR');

        $mentorCtsMember = $this->getOrCreateCtsMember($this->panelUser);
        app(MentorPermissionService::class)->assignToMentorable(
            $this->panelUser, $visiblePosition, $this->panelUser, $visibleCategory
        );

        $student = Account::factory()->create();
        $studentCtsMember = $this->getOrCreateCtsMember($student);

        $this->createTrainingPlaceFor($student, $visiblePosition);

        $otherMentor = Account::factory()->create();
        $otherMentorCtsMember = $this->getOrCreateCtsMember($otherMentor);

        $visibleSessionId = $this->insertSession(
            $otherMentorCtsMember->id,
            $studentCtsMember->id,
            'EGLL_GND',
            filed: now()->toDateTimeString(),
            takenDate: now()->subDay()->format('Y-m-d H:i:s'),
        );

        $hiddenMentorSessionId = $this->insertSession(
            $mentorCtsMember->id,
            $studentCtsMember->id,
            'EGKK_TWR',
            filed: now()->toDateTimeString(),
            takenDate: now()->subDay()->format('Y-m-d H:i:s'),
        );

        $visibleSession = Session::on('cts')->find($visibleSessionId);
        $hiddenMentorSession = Session::on('cts')->find($hiddenMentorSessionId);

        Livewire::actingAs($this->panelUser)
            ->test(MentoringHistory::class, ['category' => $visibleCategory])
            ->assertCanSeeTableRecords([$visibleSession])
            ->assertCanNotSeeTableRecords([$hiddenMentorSession]);
    }

    #[Test]
    public function it_hides_higher_rated_history_for_students_who_only_hold_a_lower_place(): void
    {
        $appPosition = $this->createTrainingPosition('S3 Training', 'EGLL_APP');
        $gndPosition = $this->createTrainingPosition('OBS to S1 Training', 'EGLL_GND');
        $twrPosition = $this->createTrainingPosition('S2 Training', 'EGLL_TWR');

        $mentorCtsMember = $this->getOrCreateCtsMember($this->panelUser);
        app(MentorPermissionService::class)->assignToMentorable($this->panelUser, $appPosition, $this->panelUser, 'S3 Training');

        $student = Account::factory()->create();
        $studentCtsMember = $this->getOrCreateCtsMember($student);

        $this->createTrainingPlaceFor($student, $gndPosition);

        $obsSessionId = $this->insertSession($mentorCtsMember->id, $studentCtsMember->id, 'EGLL_GND', filed: now()->toDateTimeString());
        $s2SessionId = $this->insertSession($mentorCtsMember->id, $studentCtsMember->id, 'EGLL_TWR', filed: now()->toDateTimeString());

        $obsSession = Session::on('cts')->find($obsSessionId);
        $s2Session = Session::on('cts')->find($s2SessionId);

        Livewire::actingAs($this->panelUser)
            ->test(MentoringHistory::class, ['category' => MentorPermissionService::ALL_CATEGORIES])
            ->assertCanSeeTableRecords([$obsSession])
            ->assertCanNotSeeTableRecords([$s2Session]);
    }

    private function createTrainingPosition(string $category, string $callsign): TrainingPosition
    {
        CtsPosition::firstOrCreate(['callsign' => $callsign]);

        return TrainingPosition::factory()->create([
            'category' => $category,
            'cts_positions' => [$callsign],
        ]);
    }

    private function createTrainingPlaceFor(Account $account, TrainingPosition $trainingPosition): TrainingPlace
    {
        return TrainingPlace::factory()
            ->forTrainingPosition($trainingPosition)
            ->createQuietly(['account_id' => $account->id]);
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
        ]);
    }

    private static int $nextCtsMemberId = 900000;

    private function getOrCreateCtsMember(Account $account): Member
    {
        $member = Member::on('cts')->firstOrCreate(
            ['cid' => $account->id],
            [
                'id' => self::$nextCtsMemberId++,
                'old_rts_id' => 0,
                'name' => $account->name,
                'joined' => now(),
                'joined_div' => now(),
            ]
        );

        return $member;
    }
}
