<?php

declare(strict_types=1);

namespace Tests\Unit\Training\Mentoring;

use App\Enums\PositionValidationStatusEnum;
use App\Models\Cts\Member;
use App\Models\Cts\Position as CtsPosition;
use App\Models\Cts\PositionValidation;
use App\Models\Cts\Session;
use App\Models\Mship\Account;
use App\Models\Mship\Qualification;
use App\Models\Training\Mentoring\MentorTrainingPosition;
use App\Models\Training\TrainingPosition\TrainingPosition;
use App\Notifications\Training\Mentoring\MentoringPermissionsRemovedForInactivityNotification;
use App\Services\Training\MentorInactivityService;
use App\Services\Training\MentorPermissionService;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use PHPUnit\Framework\Attributes\Test;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

class MentorInactivityServiceTest extends TestCase
{
    use DatabaseTransactions;

    private MentorInactivityService $service;

    private MentorPermissionService $permissionService;

    protected function setUp(): void
    {
        parent::setUp();

        // The development databases contain historical mentoring data; clear it
        // within the transaction so each test only sees the fixtures it creates.
        MentorTrainingPosition::query()->delete();

        $this->service = app(MentorInactivityService::class);
        $this->permissionService = app(MentorPermissionService::class);
    }

    #[Test]
    public function it_flags_a_mentor_who_has_never_mentored_within_six_months_of_being_assigned(): void
    {
        $mentor = $this->createMentor();
        $this->assignMentor($mentor, 'S2 Training', ['EGTEST_TWR']);
        $this->ageMentorAssignment($mentor, now()->subMonths(6)->subDay());

        $assignments = $this->service->inactiveMentoringAssignments();

        $this->assertCount(1, $assignments);
        $this->assertSame($mentor->id, $assignments->first()['account']->id);
        $this->assertSame('S2 Training', $assignments->first()['category']);
        $this->assertNull($assignments->first()['last_mentored_at']);
    }

    #[Test]
    public function it_flags_a_mentor_whose_assignment_date_is_unknown(): void
    {
        $mentor = $this->createMentor();
        $this->assignMentor($mentor, 'S2 Training', ['EGLEGACY_TWR']);

        DB::table('mentor_training_positions')
            ->where('account_id', $mentor->id)
            ->update(['created_at' => null]);

        $assignments = $this->service->inactiveMentoringAssignments();

        $this->assertCount(1, $assignments);
        $this->assertNull($assignments->first()['assigned_at']);
    }

    #[Test]
    public function it_does_not_flag_mentors_who_are_new_recently_active_or_out_of_scope(): void
    {
        // Newly assigned and has not mentored yet.
        $newMentor = $this->createMentor();
        $this->assignMentor($newMentor, 'S2 Training', ['EGNEW_TWR']);

        // Regranted recently; older sessions are stale.
        $regrantedMentor = $this->createMentor();
        $this->assignMentor($regrantedMentor, 'S2 Training', ['EGREGRA_TWR']);
        $this->createMentoringSession($regrantedMentor, 'EGREGRA_TWR', now()->subMonths(9));
        $this->ageMentorAssignment($regrantedMentor, now()->subDay());

        // Assigned within the last six months and has not mentored yet.
        $graceMentor = $this->createMentor();
        $this->assignMentor($graceMentor, 'S2 Training', ['EGGRACE_TWR']);
        $this->ageMentorAssignment($graceMentor, now()->subMonths(5));

        // Mentored within the last six months.
        $activeMentor = $this->createMentor();
        $this->assignMentor($activeMentor, 'S2 Training', ['EGTEST_TWR']);
        $this->createMentoringSession($activeMentor, 'EGTEST_TWR', now()->subMonths(5));

        // The most recent session determines activity.
        $recentSessionMentor = $this->createMentor();
        $this->assignMentor($recentSessionMentor, 'S2 Training', ['EGTEST2_TWR']);
        $this->createMentoringSession($recentSessionMentor, 'EGTEST2_TWR', now()->subMonths(8));
        $this->createMentoringSession($recentSessionMentor, 'EGTEST2_TWR', now()->subMonth());

        // Pilot training groups are not reviewed.
        $pilotMentor = $this->createMentor();
        $this->assignPilotMentor($pilotMentor, 'P1 Training', 'PPL');

        $this->assertCount(0, $this->service->inactiveMentoringAssignments());
    }

    #[Test]
    public function it_flags_a_mentor_whose_last_session_was_over_six_months_ago(): void
    {
        $mentor = $this->createMentor();
        $this->assignMentor($mentor, 'S2 Training', ['EGTEST_TWR']);
        $this->ageMentorAssignment($mentor, now()->subMonths(6)->subDay());
        $this->createMentoringSession($mentor, 'EGTEST_TWR', now()->subMonths(6)->subDay());

        $assignments = $this->service->inactiveMentoringAssignments();

        $this->assertCount(1, $assignments);
        $this->assertSame('S2 Training', $assignments->first()['category']);
        $this->assertNotNull($assignments->first()['last_mentored_at']);
    }

    #[Test]
    public function it_does_not_flag_a_mentor_with_a_future_session_booked(): void
    {
        $mentor = $this->createMentor();
        $this->assignMentor($mentor, 'S2 Training', ['EGTEST_TWR']);
        $this->ageMentorAssignment($mentor, now()->subMonths(6)->subDay());
        $this->createMentoringSession($mentor, 'EGTEST_TWR', now()->subMonths(6)->subDay());
        $this->createBookedSession($mentor, 'EGTEST_TWR', now()->addDays(3));

        $this->assertCount(0, $this->service->inactiveMentoringAssignments());
    }

    #[Test]
    public function it_does_not_flag_a_mentor_with_a_cancelled_future_session(): void
    {
        $mentor = $this->createMentor();
        $this->assignMentor($mentor, 'S2 Training', ['EGTEST_TWR']);
        $this->ageMentorAssignment($mentor, now()->subMonths(6)->subDay());
        $this->createMentoringSession($mentor, 'EGTEST_TWR', now()->subMonths(6)->subDay());

        $member = Member::query()->where('cid', $mentor->id)->firstOrFail();
        Session::factory()->create([
            'mentor_id' => $member->id,
            'position' => 'EGTEST_TWR',
            'taken' => 1,
            'session_done' => 0,
            'cancelled_datetime' => now(),
            'taken_date' => now()->addDays(3)->toDateString(),
            'taken_from' => '18:00:00',
            'taken_to' => '19:00:00',
        ]);

        $this->assertCount(1, $this->service->inactiveMentoringAssignments());
    }

    #[Test]
    public function it_only_flags_categories_in_which_the_mentor_has_not_mentored(): void
    {
        $mentor = $this->createMentor();
        $this->assignMentor($mentor, 'S2 Training', ['EGTEST_TWR']);
        $this->assignMentor($mentor, 'S3 Training', ['EGTEST_APP']);
        $this->ageMentorAssignment($mentor, now()->subMonths(6)->subDay());
        $this->createMentoringSession($mentor, 'EGTEST_APP', now()->subMonth());

        $assignments = $this->service->inactiveMentoringAssignments();

        $this->assertCount(1, $assignments);
        $this->assertSame('S2 Training', $assignments->first()['category']);
    }

    #[Test]
    public function it_exempts_training_group_instructors_and_other_training_staff(): void
    {
        $instructor = $this->createMentor();
        $this->assignMentor($instructor, 'S3 Training', ['EGTEST_APP']);
        $this->ageMentorAssignment($instructor, now()->subMonths(6)->subDay());

        Role::firstOrCreate(['name' => 'ATC APP Instructor', 'guard_name' => 'web']);
        $instructor->assignRole('ATC APP Instructor');

        $director = $this->createMentor();
        $this->assignMentor($director, 'S2 Training', ['EGTEST_TWR']);
        $this->ageMentorAssignment($director, now()->subMonths(6)->subDay());

        Role::firstOrCreate(['name' => 'ATC Training Director', 'guard_name' => 'web']);
        $director->assignRole('ATC Training Director');

        $this->assertCount(0, $this->service->inactiveMentoringAssignments());
    }

    #[Test]
    public function it_removes_permissions_and_notifies_only_inactive_non_exempt_mentors(): void
    {
        $mentor = $this->createMentor();
        $position = $this->assignMentor($mentor, 'S2 Training', ['EGREM_TWR']);
        $this->ageMentorAssignment($mentor, now()->subMonths(6)->subDay());

        $ctsValidation = PositionValidation::query()
            ->where('member_id', $mentor->member->id)
            ->where('status', PositionValidationStatusEnum::Mentor->value)
            ->firstOrFail();

        $activeMentor = $this->createMentor();
        $activePosition = $this->assignMentor($activeMentor, 'S2 Training', ['EGACTIVE_TWR']);
        $this->createMentoringSession($activeMentor, 'EGACTIVE_TWR', now()->subMonth());

        $exemptMentor = $this->createMentor();
        $exemptPosition = $this->assignMentor($exemptMentor, 'S3 Training', ['EGSTAFF_APP']);
        $this->ageMentorAssignment($exemptMentor, now()->subMonths(6)->subDay());

        Role::firstOrCreate(['name' => 'ATC APP Instructor', 'guard_name' => 'web']);
        $exemptMentor->assignRole('ATC APP Instructor');

        $this->service->removeInactiveMentoringPermissions();

        $this->assertDatabaseMissing('mentor_training_positions', [
            'account_id' => $mentor->id,
            'mentorable_id' => $position->id,
        ]);

        $this->assertDatabaseMissing('position_validations', [
            'member_id' => $mentor->member->id,
            'position_id' => $ctsValidation->position_id,
            'status' => PositionValidationStatusEnum::Mentor->value,
        ], 'cts');

        $this->assertFalse($mentor->fresh()->hasRole('ATC Mentor (TWR)'));

        Notification::assertSentTo(
            $mentor,
            MentoringPermissionsRemovedForInactivityNotification::class,
            function (MentoringPermissionsRemovedForInactivityNotification $notification, array $channels) {
                return in_array('mail', $channels, true);
            },
        );

        // Active mentors keep their permissions and are not notified.
        $this->assertDatabaseHas('mentor_training_positions', [
            'account_id' => $activeMentor->id,
            'mentorable_id' => $activePosition->id,
        ]);
        Notification::assertNotSentTo($activeMentor, MentoringPermissionsRemovedForInactivityNotification::class);

        // Exempt staff keep their permissions and are not notified.
        $this->assertDatabaseHas('mentor_training_positions', [
            'account_id' => $exemptMentor->id,
            'mentorable_id' => $exemptPosition->id,
        ]);
        Notification::assertNotSentTo($exemptMentor, MentoringPermissionsRemovedForInactivityNotification::class);
    }

    /**
     * Backdate the mentoring rights the mentor currently holds, as the inactivity
     * grace period is measured from the date they were assigned those rights.
     */
    private function ageMentorAssignment(Account $mentor, \Carbon\Carbon $assignedAt): void
    {
        MentorTrainingPosition::query()
            ->where('account_id', $mentor->id)
            ->update(['created_at' => $assignedAt]);
    }

    private function createMentor(): Account
    {
        $account = Account::factory()->create();

        Member::factory()->forAccount($account)->create();

        return $account->fresh();
    }

    /**
     * @param  array<int, string>  $callsigns
     */
    private function assignMentor(Account $mentor, string $category, array $callsigns): TrainingPosition
    {
        foreach ($callsigns as $callsign) {
            CtsPosition::firstOrCreate(['callsign' => $callsign]);
        }

        $position = TrainingPosition::factory()->create([
            'category' => $category,
            'cts_positions' => $callsigns,
        ]);

        $this->permissionService->assignToMentorable($mentor, $position, Account::factory()->create(), $category);

        return $position;
    }

    private function assignPilotMentor(Account $mentor, string $category, string $code): Qualification
    {
        $callsign = MentorPermissionService::QUALIFICATION_CTS_MENTOR_POSITION_MAP[$code]
            ?? MentorPermissionService::QUALIFICATION_CTS_POSITION_MAP[$code];

        CtsPosition::firstOrCreate(['callsign' => $callsign]);

        $qualification = Qualification::firstWhere('code', $code) ?? Qualification::factory()->create([
            'code' => $code,
            'type' => $code === 'TFP' ? 'pilot_virtual' : 'pilot',
            'vatsim' => 0,
        ]);

        $this->permissionService->assignToMentorable($mentor, $qualification, Account::factory()->create(), $category);

        return $qualification;
    }

    private function createBookedSession(Account $mentor, string $callsign, \Carbon\Carbon $takenAt): Session
    {
        $member = Member::query()->where('cid', $mentor->id)->firstOrFail();

        return Session::factory()->create([
            'mentor_id' => $member->id,
            'position' => $callsign,
            'taken' => 1,
            'session_done' => 0,
            'cancelled_datetime' => null,
            'taken_date' => $takenAt->toDateString(),
            'taken_from' => '18:00:00',
            'taken_to' => '19:00:00',
        ]);
    }

    private function createMentoringSession(Account $mentor, string $callsign, \Carbon\Carbon $takenAt): Session
    {
        $member = Member::query()->where('cid', $mentor->id)->firstOrFail();

        return Session::factory()->create([
            'mentor_id' => $member->id,
            'position' => $callsign,
            'taken' => 1,
            'session_done' => 1,
            'cancelled_datetime' => null,
            'taken_date' => $takenAt->toDateString(),
        ]);
    }
}
