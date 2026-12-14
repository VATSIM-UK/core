<?php

namespace Tests\Unit\Jobs\Training;

use App\Enums\AvailabilityCheckStatus;
use App\Jobs\Training\ActionExpiredAvailabilityWarningRemoval;
use App\Jobs\Training\ActionFourthAvailabilityFailureRemoval;
use App\Jobs\Training\CheckAvailability;
use App\Models\Atc\Position as AtcPosition;
use App\Models\Cts\ExamBooking;
use App\Models\Cts\Member;
use App\Models\Cts\Session;
use App\Models\Mship\Account;
use App\Models\Mship\Qualification;
use App\Models\Training\Availability;
use App\Models\Training\TrainingPlace\AvailabilityCheck;
use App\Models\Training\TrainingPlace\AvailabilityWarning;
use App\Models\Training\TrainingPlace\TrainingPlace;
use App\Models\Training\TrainingPlace\TrainingPlaceLeaveOfAbsence;
use App\Models\Training\TrainingPosition\TrainingPosition;
use App\Models\Training\TrainingShutdown;
use App\Models\Training\WaitingList;
use App\Notifications\Training\AvailabilityWarningCreated;
use App\Services\Training\AvailabilityService;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Notification;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

class CheckAvailabilityTest extends TestCase
{
    use DatabaseTransactions;

    private Account $account;

    private Member $ctsMember;

    private TrainingPlace $trainingPlace;

    private TrainingPosition $trainingPosition;

    protected function setUp(): void
    {
        parent::setUp();

        // Create CTS member first as the CID is not overwritten when using a factory
        $this->ctsMember = Member::factory()->create();
        $this->account = Account::factory()->create(['id' => $this->ctsMember->cid]);

        // Create a waiting list and add the account to it
        $waitingList = WaitingList::factory()->create();
        $waitingListAccount = $waitingList->addToWaitingList($this->account, Account::factory()->create());

        // Create a training position with CTS positions
        $this->trainingPosition = TrainingPosition::factory()->create([
            'cts_positions' => ['EGLL_APP', 'EGLL_TWR'],
        ]);

        // Create a training place for this waiting list account
        $this->trainingPlace = TrainingPlace::factory()->create([
            'waiting_list_account_id' => $waitingListAccount->id,
            'training_position_id' => $this->trainingPosition->id,
        ]);

        $this->trainingPlace->forceFill([
            'created_at' => now()->subHours(TrainingPlace::AVAILABILITY_CHECK_GRACE_PERIOD_HOURS + 1),
        ])->saveQuietly();
    }

    /**
     * Run the job against a fresh copy of the training place and return the check it created.
     */
    private function runCheck(?TrainingPlace $place = null): ?AvailabilityCheck
    {
        $place ??= $this->trainingPlace;
        $existing = AvailabilityCheck::where('training_place_id', $place->id)->pluck('id');

        (new CheckAvailability($place->fresh()))->handle(app(AvailabilityService::class));

        return AvailabilityCheck::where('training_place_id', $place->id)->whereNotIn('id', $existing)->first();
    }

    private function createPilotTrainingPlace(): TrainingPlace
    {
        $qualification = Qualification::firstWhere('code', 'PPL')
            ?? Qualification::factory()->create(['code' => 'PPL', 'type' => 'pilot']);

        $pilotPlace = TrainingPlace::withoutEvents(fn () => TrainingPlace::factory()
            ->forQualification($qualification)
            ->create([
                'account_id' => $this->account->id,
                'waiting_list_account_id' => null,
            ]));

        $pilotPlace->forceFill([
            'created_at' => now()->subHours(TrainingPlace::AVAILABILITY_CHECK_GRACE_PERIOD_HOURS + 1),
        ])->saveQuietly();

        return $pilotPlace;
    }

    #[Test]
    public function it_creates_on_leave_availability_check_and_sends_no_warning_when_on_leave_of_absence(): void
    {
        // Arrange: Training place has a current leave of absence
        TrainingPlaceLeaveOfAbsence::create([
            'training_place_id' => $this->trainingPlace->id,
            'begins_at' => now()->subDay(),
            'ends_at' => now()->addDays(7),
            'reason' => 'Annual leave',
        ]);

        Notification::fake();

        // Act: Run the job
        $job = new CheckAvailability($this->trainingPlace);
        $job->handle(app(AvailabilityService::class));

        // Assert: An availability check with status on leave is created
        $this->assertDatabaseHas('availability_checks', [
            'training_place_id' => $this->trainingPlace->id,
            'status' => AvailabilityCheckStatus::OnLeave->value,
        ]);

        // Assert: No availability warning is created
        $this->assertDatabaseMissing('availability_warnings', [
            'training_place_id' => $this->trainingPlace->id,
        ]);

        // Assert: No availability warning notification is sent
        Notification::assertNothingSent();
    }

    #[Test]
    public function it_only_records_on_leave_checks_within_grace_period_after_creation(): void
    {
        Notification::fake();

        $this->trainingPlace->forceFill(['created_at' => now()])->saveQuietly();

        $this->assertNull($this->runCheck());

        $this->assertDatabaseMissing('availability_checks', [
            'training_place_id' => $this->trainingPlace->id,
        ]);

        // A leave of absence is still recorded within the grace period
        TrainingPlaceLeaveOfAbsence::create([
            'training_place_id' => $this->trainingPlace->id,
            'begins_at' => now()->subDay(),
            'ends_at' => now()->addDays(7),
            'reason' => 'Annual leave',
        ]);

        $this->assertSame(AvailabilityCheckStatus::OnLeave, $this->runCheck()?->status);

        Notification::assertNothingSent();
    }

    #[Test]
    public function it_records_an_on_leave_check_and_sends_no_warning_during_a_department_shutdown(): void
    {
        TrainingShutdown::create([
            'department' => WaitingList::ATC_DEPARTMENT,
            'begins_at' => now()->subDay(),
            'ends_at' => now()->addDays(7),
            'reason' => 'Christmas shutdown',
        ]);

        Notification::fake();

        (new CheckAvailability($this->trainingPlace))->handle(app(AvailabilityService::class));

        $this->assertDatabaseHas('availability_checks', [
            'training_place_id' => $this->trainingPlace->id,
            'status' => AvailabilityCheckStatus::OnLeave->value,
        ]);

        $this->assertDatabaseMissing('availability_warnings', [
            'training_place_id' => $this->trainingPlace->id,
        ]);

        Notification::assertNothingSent();
    }

    #[Test]
    public function it_passes_whenever_availability_exists_regardless_of_sessions(): void
    {
        Availability::factory()->forAccount($this->account->id)->create();

        // Only availability
        $this->assertSame(AvailabilityCheckStatus::Passed, $this->runCheck()?->status);

        // Another student has a session on a matching position
        Session::factory()->create([
            'student_id' => Member::factory()->create()->id,
            'position' => 'EGLL_APP',
        ]);
        $this->assertSame(AvailabilityCheckStatus::Passed, $this->runCheck()?->status);

        // Untaken request on a non-matching position
        Session::factory()->create([
            'student_id' => $this->ctsMember->id,
            'position' => 'EGKK_APP',
        ]);
        $this->assertSame(AvailabilityCheckStatus::Passed, $this->runCheck()?->status);

        // A session that has already been taken
        Session::factory()->accepted()->create([
            'student_id' => $this->ctsMember->id,
            'position' => 'EGLL_APP',
        ]);
        $this->assertSame(AvailabilityCheckStatus::Passed, $this->runCheck()?->status);

        // A past, undone booking
        Session::factory()->create([
            'student_id' => $this->ctsMember->id,
            'position' => 'EGLL_APP',
            'taken_time' => now()->subDay(),
            'taken_date' => now()->subDay(),
            'session_done' => 0,
        ]);
        $this->assertSame(AvailabilityCheckStatus::Passed, $this->runCheck()?->status);

        // Training position has no CTS positions
        $this->trainingPosition->update(['cts_positions' => null]);
        $this->assertSame(AvailabilityCheckStatus::Passed, $this->runCheck()?->status);

        // Training place has no training position
        $this->trainingPlace->update(['trainable_type' => null, 'trainable_id' => null]);
        $this->assertSame(AvailabilityCheckStatus::Passed, $this->runCheck()?->status);

        $this->assertDatabaseMissing('availability_warnings', [
            'training_place_id' => $this->trainingPlace->id,
        ]);
    }

    #[Test]
    public function it_creates_and_notifies_an_availability_warning_when_no_availability_exists(): void
    {
        Notification::fake();

        $job = new CheckAvailability($this->trainingPlace);
        $job->handle(app(AvailabilityService::class));

        $this->assertDatabaseHas('availability_warnings', [
            'training_place_id' => $this->trainingPlace->id,
            'status' => 'pending',
        ]);

        // The warning expires at the end of day 5 days from now
        $warning = AvailabilityWarning::where('training_place_id', $this->trainingPlace->id)->first();
        $this->assertNotNull($warning);
        $this->assertEqualsWithDelta(
            now()->addDays(5)->endOfDay()->timestamp,
            $warning->expires_at->timestamp,
            60 // Allow 60 seconds delta for test execution time
        );

        // The warning is linked to the failed check
        $failedCheck = AvailabilityCheck::where('training_place_id', $this->trainingPlace->id)
            ->where('status', AvailabilityCheckStatus::Failed)
            ->first();

        $this->assertNotNull($failedCheck);
        $this->assertEquals($failedCheck->id, $warning->availability_check_id);

        // The account is notified about the same warning by email
        Notification::assertSentTo(
            $this->account,
            AvailabilityWarningCreated::class,
            function ($notification, $channels) use ($warning) {
                $this->assertContains('mail', $channels);
                $this->assertInstanceOf(AvailabilityWarning::class, $notification->availabilityWarning);
                $this->assertEquals($this->trainingPlace->id, $notification->availabilityWarning->training_place_id);

                return $notification->availabilityWarning->id === $warning->id;
            }
        );
    }

    #[Test]
    public function it_creates_a_five_day_availability_warning_for_pilot_training_places_without_a_recent_matching_session(): void
    {
        $pilotPlace = $this->createPilotTrainingPlace();

        // No sessions at all
        $this->assertSame(AvailabilityCheckStatus::Failed, $this->runCheck($pilotPlace)?->status);

        $warning = AvailabilityWarning::where('training_place_id', $pilotPlace->id)->first();
        $this->assertNotNull($warning);
        $this->assertEqualsWithDelta(
            now()->addDays(5)->endOfDay()->timestamp,
            $warning->expires_at->timestamp,
            60
        );

        // Completed session more than 7 days ago
        Session::factory()->create([
            'student_id' => $this->ctsMember->id,
            'position' => 'P1_PPL(A)',
            'taken_date' => now()->subDays(14)->format('Y-m-d'),
            'taken_to' => now()->subDays(14)->format('H:i:s'),
            'cancelled_datetime' => null,
        ]);

        $this->assertSame(AvailabilityCheckStatus::Failed, $this->runCheck($pilotPlace)?->status);
        $this->assertDatabaseHas('availability_warnings', ['training_place_id' => $pilotPlace->id]);

        // Completed session within the last 7 days but on a non-matching callsign
        Session::factory()->create([
            'student_id' => $this->ctsMember->id,
            'position' => 'P2_SEIR(A)',
            'taken_date' => now()->subDays(3)->format('Y-m-d'),
            'taken_to' => now()->subDays(3)->format('H:i:s'),
            'cancelled_datetime' => null,
        ]);

        $this->assertSame(AvailabilityCheckStatus::Failed, $this->runCheck($pilotPlace)?->status);
        $this->assertDatabaseHas('availability_warnings', ['training_place_id' => $pilotPlace->id]);
    }

    #[Test]
    public function it_passes_pilot_training_places_with_a_session_completed_within_seven_days(): void
    {
        Notification::fake();

        $pilotPlace = $this->createPilotTrainingPlace();

        // Completed session within the last 7 days, matching the PPL callsign
        Session::factory()->create([
            'student_id' => $this->ctsMember->id,
            'position' => 'P1_PPL(A)',
            'taken_date' => now()->subDays(3)->format('Y-m-d'),
            'taken_to' => now()->subDays(3)->format('H:i:s'),
            'cancelled_datetime' => null,
        ]);

        // No availability records at all: the check passes
        $this->assertSame(AvailabilityCheckStatus::Passed, $this->runCheck($pilotPlace)?->status);
        $this->assertDatabaseMissing('availability_checks', [
            'training_place_id' => $pilotPlace->id,
            'status' => AvailabilityCheckStatus::Failed->value,
        ]);
        $this->assertDatabaseMissing('availability_warnings', [
            'training_place_id' => $pilotPlace->id,
        ]);
        Notification::assertNothingSent();

        // An existing pending warning is resolved by the passed check
        $existingCheck = AvailabilityCheck::factory()->failed()->create([
            'training_place_id' => $pilotPlace->id,
        ]);
        AvailabilityWarning::factory()->pending()->create([
            'training_place_id' => $pilotPlace->id,
            'availability_check_id' => $existingCheck->id,
        ]);

        $passedCheck = $this->runCheck($pilotPlace);
        $this->assertSame(AvailabilityCheckStatus::Passed, $passedCheck?->status);

        $resolvedWarning = AvailabilityWarning::where('training_place_id', $pilotPlace->id)
            ->where('status', 'resolved')
            ->first();
        $this->assertNotNull($resolvedWarning, 'Job should resolve the pending warning when check passes due to recent session');
        $this->assertEquals($passedCheck->id, $resolvedWarning->resolved_availability_check_id);

        // No new warning is created
        $this->assertDatabaseMissing('availability_warnings', [
            'training_place_id' => $pilotPlace->id,
            'status' => 'pending',
        ]);
    }

    #[Test]
    public function it_does_not_create_new_warning_when_pending_warning_already_exists(): void
    {
        // Arrange: Create an existing pending warning
        $existingCheck = AvailabilityCheck::factory()->failed()->create([
            'training_place_id' => $this->trainingPlace->id,
        ]);

        AvailabilityWarning::factory()->pending()->create([
            'training_place_id' => $this->trainingPlace->id,
            'availability_check_id' => $existingCheck->id,
        ]);

        // Act: Run the job again (still no availability)
        $job = new CheckAvailability($this->trainingPlace);
        $job->handle(app(AvailabilityService::class));

        // Assert: Only one pending warning should exist
        $pendingWarnings = AvailabilityWarning::where('training_place_id', $this->trainingPlace->id)
            ->where('status', 'pending')
            ->get();

        $this->assertCount(1, $pendingWarnings);

        // Assert: A new failed check should still be created
        $failedChecks = AvailabilityCheck::where('training_place_id', $this->trainingPlace->id)
            ->where('status', AvailabilityCheckStatus::Failed)
            ->get();

        $this->assertCount(2, $failedChecks); // The existing one + the new one
    }

    #[Test]
    public function it_creates_new_warning_when_previous_warnings_were_resolved_or_expired(): void
    {
        // Arrange: Create an existing resolved warning and an existing expired warning
        foreach (['resolved', 'expired'] as $state) {
            $existingCheck = AvailabilityCheck::factory()->failed()->create([
                'training_place_id' => $this->trainingPlace->id,
            ]);

            AvailabilityWarning::factory()->{$state}()->create([
                'training_place_id' => $this->trainingPlace->id,
                'availability_check_id' => $existingCheck->id,
            ]);
        }

        // Act: Run the job again (still no availability)
        $job = new CheckAvailability($this->trainingPlace);
        $job->handle(app(AvailabilityService::class));

        // Assert: A new pending warning should be created
        $this->assertCount(1, AvailabilityWarning::where('training_place_id', $this->trainingPlace->id)->where('status', 'pending')->get());

        // Assert: The resolved and expired warnings should still exist
        $this->assertCount(1, AvailabilityWarning::where('training_place_id', $this->trainingPlace->id)->where('status', 'resolved')->get());
        $this->assertCount(1, AvailabilityWarning::where('training_place_id', $this->trainingPlace->id)->where('status', 'expired')->get());
    }

    #[Test]
    public function it_removes_training_place_immediately_on_fourth_availability_failure_after_three_resolved_warnings(): void
    {
        Bus::fake();
        Notification::fake();

        // Arrange: Create 3 resolved warnings (member failed then passed within window on 3 previous occasions)
        for ($i = 0; $i < 3; $i++) {
            $failedCheck = AvailabilityCheck::factory()->failed()->create([
                'training_place_id' => $this->trainingPlace->id,
            ]);
            AvailabilityWarning::factory()->resolved()->create([
                'training_place_id' => $this->trainingPlace->id,
                'availability_check_id' => $failedCheck->id,
            ]);
        }

        // Act: Run the job with failure conditions (no availability) - 4th failure
        $job = new CheckAvailability($this->trainingPlace);
        $job->handle(app(AvailabilityService::class));

        // Assert: A failed check was recorded
        $this->assertDatabaseHas('availability_checks', [
            'training_place_id' => $this->trainingPlace->id,
            'status' => AvailabilityCheckStatus::Failed->value,
        ]);

        // Assert: A 4th warning was created with expires_at = now() (immediate removal)
        $fourthWarning = AvailabilityWarning::where('training_place_id', $this->trainingPlace->id)
            ->where('status', 'pending')
            ->latest()
            ->first();
        $this->assertNotNull($fourthWarning);
        $this->assertFalse($fourthWarning->expires_at->isFuture(), 'Fourth failure warning should have expires_at in the past for immediate removal');

        // Assert: Fourth-failure removal job was dispatched for the 4th warning
        Bus::assertDispatched(ActionFourthAvailabilityFailureRemoval::class, function ($dispatchedJob) use ($fourthWarning) {
            return $dispatchedJob->availabilityWarning->id === $fourthWarning->id;
        });
        Bus::assertNotDispatched(ActionExpiredAvailabilityWarningRemoval::class);

        // Assert: No "warning created" notification (job only sends it for normal 5-day warnings, not 4th failure)
        Notification::assertNotSentTo($this->account, AvailabilityWarningCreated::class);
    }

    #[Test]
    public function it_creates_normal_warning_when_only_two_previous_warnings_were_resolved(): void
    {
        Bus::fake();

        // Arrange: Create 2 resolved warnings (not yet at the 3-strike threshold)
        for ($i = 0; $i < 2; $i++) {
            $failedCheck = AvailabilityCheck::factory()->failed()->create([
                'training_place_id' => $this->trainingPlace->id,
            ]);
            AvailabilityWarning::factory()->resolved()->create([
                'training_place_id' => $this->trainingPlace->id,
                'availability_check_id' => $failedCheck->id,
            ]);
        }

        // Act: Run the job with failure conditions
        $job = new CheckAvailability($this->trainingPlace);
        $job->handle(app(AvailabilityService::class));

        // Assert: A normal 5-day warning was created (not immediate removal)
        $thirdWarning = AvailabilityWarning::where('training_place_id', $this->trainingPlace->id)
            ->where('status', 'pending')
            ->latest()
            ->first();
        $this->assertNotNull($thirdWarning);
        $this->assertTrue($thirdWarning->expires_at->isFuture(), 'Third failure should still get the normal 5-day window');

        Bus::assertNotDispatched(ActionExpiredAvailabilityWarningRemoval::class);
        Bus::assertNotDispatched(ActionFourthAvailabilityFailureRemoval::class);
    }

    #[Test]
    public function it_can_transition_from_failed_to_passed_checks(): void
    {
        // Arrange & Act: First run without availability or session
        $job1 = new CheckAvailability($this->trainingPlace);
        $job1->handle(app(AvailabilityService::class));

        // Assert: Failed check and pending warning should exist
        $this->assertDatabaseHas('availability_checks', [
            'training_place_id' => $this->trainingPlace->id,
            'status' => AvailabilityCheckStatus::Failed->value,
        ]);

        $this->assertDatabaseHas('availability_warnings', [
            'training_place_id' => $this->trainingPlace->id,
            'status' => 'pending',
        ]);

        // Arrange: Now create both availability and session
        Availability::factory()->forAccount($this->account->id)->create();
        Session::factory()->create([
            'student_id' => $this->ctsMember->id,
            'position' => 'EGLL_APP',
        ]);

        // Act: Run the job again
        $job2 = new CheckAvailability($this->trainingPlace);
        $job2->handle(app(AvailabilityService::class));

        // Assert: A passed check should now exist
        $this->assertDatabaseHas('availability_checks', [
            'training_place_id' => $this->trainingPlace->id,
            'status' => AvailabilityCheckStatus::Passed->value,
        ]);

        // Assert: The existing pending warning should be marked resolved and linked to the passed check
        $passedCheck = AvailabilityCheck::where('training_place_id', $this->trainingPlace->id)
            ->where('status', AvailabilityCheckStatus::Passed)
            ->first();
        $this->assertNotNull($passedCheck);

        $resolvedWarning = AvailabilityWarning::where('training_place_id', $this->trainingPlace->id)
            ->where('status', 'resolved')
            ->first();
        $this->assertNotNull($resolvedWarning, 'Job should resolve the pending warning when check passes');
        $this->assertEquals($passedCheck->id, $resolvedWarning->resolved_availability_check_id);
    }

    #[Test]
    public function it_creates_passed_check_when_both_availability_and_session_exist(): void
    {
        Notification::fake();

        // Arrange: Create availability and session for the student
        Availability::factory()->forAccount($this->account->id)->create();
        Session::factory()->create([
            'student_id' => $this->ctsMember->id,
            'position' => 'EGLL_APP', // Matches one of the cts_positions
        ]);

        // Act: Run the job
        $job = new CheckAvailability($this->trainingPlace);
        $job->handle(app(AvailabilityService::class));

        // Assert: A passed availability check should be created
        $this->assertDatabaseHas('availability_checks', [
            'training_place_id' => $this->trainingPlace->id,
            'status' => AvailabilityCheckStatus::Passed->value,
        ]);

        // Assert: No availability warning should be created
        $this->assertDatabaseMissing('availability_warnings', [
            'training_place_id' => $this->trainingPlace->id,
        ]);

        // Assert: No notification should be sent
        Notification::assertNothingSent();
    }

    #[Test]
    public function it_creates_passed_check_when_member_has_pending_exam(): void
    {
        // Arrange: No availability or session, but member has a pending (unfinished) exam booking
        // hasPendingExam matches on position_1 vs training position's exam_callsign (or position->callsign)
        $this->trainingPosition->update(['exam_callsign' => 'EGLL_APP']);
        // A freshly forwarded exam has not been scheduled yet, so it has no date.
        ExamBooking::factory()->create([
            'student_id' => $this->ctsMember->id,
            'finished' => ExamBooking::NOT_FINISHED_FLAG,
            'position_1' => 'EGLL_APP',
            'taken_date' => null,
        ]);
        $this->trainingPlace->unsetRelation('trainable');

        Notification::fake();

        // Act: Run the job
        $job = new CheckAvailability($this->trainingPlace);
        $job->handle(app(AvailabilityService::class));

        // Assert: A passed availability check should be created
        $this->assertDatabaseHas('availability_checks', [
            'training_place_id' => $this->trainingPlace->id,
            'status' => AvailabilityCheckStatus::Passed->value,
        ]);

        // Assert: No availability warning should be created
        $this->assertDatabaseMissing('availability_warnings', [
            'training_place_id' => $this->trainingPlace->id,
        ]);

        // Assert: No notification should be sent
        Notification::assertNothingSent();
    }

    #[Test]
    public function it_creates_passed_check_when_member_has_an_exam_booked_for_a_future_date(): void
    {
        $this->trainingPosition->update(['exam_callsign' => 'EGLL_APP']);
        ExamBooking::factory()->create([
            'student_id' => $this->ctsMember->id,
            'finished' => ExamBooking::NOT_FINISHED_FLAG,
            'position_1' => 'EGLL_APP',
            'taken_date' => now()->addDays(3)->format('Y-m-d'),
            'taken_from' => '10:00:00',
            'taken_to' => '12:00:00',
            'pass' => 0,
        ]);
        $this->trainingPlace->unsetRelation('trainable');

        (new CheckAvailability($this->trainingPlace))->handle(app(AvailabilityService::class));

        $this->assertDatabaseHas('availability_checks', [
            'training_place_id' => $this->trainingPlace->id,
            'status' => AvailabilityCheckStatus::Passed->value,
        ]);
        $this->assertDatabaseMissing('availability_warnings', [
            'training_place_id' => $this->trainingPlace->id,
        ]);
    }

    #[Test]
    public function it_creates_passed_check_when_past_exam_was_passed_but_not_yet_finished(): void
    {
        $this->trainingPosition->update(['exam_callsign' => 'EGLL_APP']);
        ExamBooking::factory()->create([
            'student_id' => $this->ctsMember->id,
            'finished' => ExamBooking::NOT_FINISHED_FLAG,
            'position_1' => 'EGLL_APP',
            'taken_date' => now()->subDay()->format('Y-m-d'),
            'taken_from' => '10:00:00',
            'taken_to' => '12:00:00',
            'pass' => 1,
        ]);
        $this->trainingPlace->unsetRelation('trainable');

        (new CheckAvailability($this->trainingPlace))->handle(app(AvailabilityService::class));

        $this->assertDatabaseHas('availability_checks', [
            'training_place_id' => $this->trainingPlace->id,
            'status' => AvailabilityCheckStatus::Passed->value,
        ]);
        $this->assertDatabaseMissing('availability_warnings', [
            'training_place_id' => $this->trainingPlace->id,
        ]);
    }

    #[Test]
    public function it_resolves_pending_warning_when_check_passes_due_to_pending_exam(): void
    {
        // Arrange: Existing pending warning and a pending exam (no availability/session)
        $this->trainingPosition->update(['exam_callsign' => 'EGLL_APP']);
        $existingCheck = AvailabilityCheck::factory()->failed()->create([
            'training_place_id' => $this->trainingPlace->id,
        ]);
        AvailabilityWarning::factory()->pending()->create([
            'training_place_id' => $this->trainingPlace->id,
            'availability_check_id' => $existingCheck->id,
        ]);
        ExamBooking::factory()->create([
            'student_id' => $this->ctsMember->id,
            'finished' => ExamBooking::NOT_FINISHED_FLAG,
            'position_1' => 'EGLL_APP',
            'taken_date' => null,
        ]);
        $this->trainingPlace->unsetRelation('trainable');

        // Act: Run the job
        $job = new CheckAvailability($this->trainingPlace);
        $job->handle(app(AvailabilityService::class));

        // Assert: A passed check was created
        $passedCheck = AvailabilityCheck::where('training_place_id', $this->trainingPlace->id)
            ->where('status', AvailabilityCheckStatus::Passed)
            ->first();
        $this->assertNotNull($passedCheck);

        // Assert: The pending warning was resolved and linked to the passed check
        $resolvedWarning = AvailabilityWarning::where('training_place_id', $this->trainingPlace->id)
            ->where('status', 'resolved')
            ->first();
        $this->assertNotNull($resolvedWarning, 'Job should resolve the pending warning when check passes due to pending exam');
        $this->assertEquals($passedCheck->id, $resolvedWarning->resolved_availability_check_id);
    }

    #[Test]
    public function it_creates_failed_check_when_the_member_has_no_qualifying_exam(): void
    {
        $this->trainingPosition->update(['exam_callsign' => 'EGLL_APP']);

        // Pending exam for a different position (hasPendingExam checks position_1)
        ExamBooking::factory()->create([
            'student_id' => $this->ctsMember->id,
            'finished' => ExamBooking::NOT_FINISHED_FLAG,
            'position_1' => 'EGKK_TWR',
            'taken_date' => null,
        ]);

        $this->assertSame(AvailabilityCheckStatus::Failed, $this->runCheck()?->status);
        $this->assertDatabaseHas('availability_warnings', [
            'training_place_id' => $this->trainingPlace->id,
        ]);

        // A failed exam is no longer pending, so the student is expected to be available again
        ExamBooking::factory()->create([
            'student_id' => $this->ctsMember->id,
            'finished' => ExamBooking::NOT_FINISHED_FLAG,
            'position_1' => 'EGLL_APP',
            'taken_date' => now()->subDay()->format('Y-m-d'),
            'taken_from' => '10:00:00',
            'taken_to' => '12:00:00',
            'pass' => 0,
        ]);

        $this->assertSame(AvailabilityCheckStatus::Failed, $this->runCheck()?->status);
        $this->assertDatabaseHas('availability_warnings', [
            'training_place_id' => $this->trainingPlace->id,
        ]);
    }

    #[Test]
    public function it_matches_pending_exams_against_the_position_callsign_when_exam_callsign_is_not_set(): void
    {
        // exam_callsign is not set; hasPendingExam falls back to training position's position->callsign
        $atcPosition = AtcPosition::factory()->create(['callsign' => 'EGLL_TWR']);
        $this->trainingPosition->update([
            'position_id' => $atcPosition->id,
            'exam_callsign' => null,
        ]);
        $matchingExam = ExamBooking::factory()->create([
            'student_id' => $this->ctsMember->id,
            'finished' => ExamBooking::NOT_FINISHED_FLAG,
            'position_1' => 'EGLL_TWR',
            'taken_date' => null,
        ]);

        // Passed check (pending exam matched via position->callsign fallback)
        $this->assertSame(AvailabilityCheckStatus::Passed, $this->runCheck()?->status);
        $this->assertDatabaseMissing('availability_warnings', [
            'training_place_id' => $this->trainingPlace->id,
        ]);

        // Pending exam position_1 does not match the fallback position->callsign
        $matchingExam->delete();
        ExamBooking::factory()->create([
            'student_id' => $this->ctsMember->id,
            'finished' => ExamBooking::NOT_FINISHED_FLAG,
            'position_1' => 'EGKK_APP',
            'taken_date' => null,
        ]);

        $this->assertSame(AvailabilityCheckStatus::Failed, $this->runCheck()?->status);
        $this->assertDatabaseHas('availability_warnings', [
            'training_place_id' => $this->trainingPlace->id,
        ]);
    }

    #[Test]
    public function it_creates_passed_check_when_future_booking_matches_any_cts_position_without_availability(): void
    {
        Session::factory()->create([
            'student_id' => $this->ctsMember->id,
            'position' => 'EGLL_TWR',
            'taken_time' => now()->addDay(),
            'taken_date' => now()->addDay(),
            'session_done' => 0,
        ]);

        (new CheckAvailability($this->trainingPlace))->handle(app(AvailabilityService::class));

        $this->assertDatabaseHas('availability_checks', [
            'training_place_id' => $this->trainingPlace->id,
            'status' => AvailabilityCheckStatus::Passed->value,
        ]);
        $this->assertDatabaseMissing('availability_warnings', [
            'training_place_id' => $this->trainingPlace->id,
        ]);
    }

    #[Test]
    public function it_fails_without_availability_regardless_of_non_qualifying_sessions(): void
    {
        $assertFailedWithWarning = function (): void {
            $this->assertSame(AvailabilityCheckStatus::Failed, $this->runCheck()?->status);
            $this->assertDatabaseHas('availability_warnings', [
                'training_place_id' => $this->trainingPlace->id,
                'status' => 'pending',
            ]);
        };

        // Only an untaken session request
        Session::factory()->create([
            'student_id' => $this->ctsMember->id,
            'position' => 'EGLL_APP',
        ]);
        $assertFailedWithWarning();

        // Future booking on a non-matching position
        Session::factory()->create([
            'student_id' => $this->ctsMember->id,
            'position' => 'EGKK_APP',
            'taken_time' => now()->addDay(),
            'taken_date' => now()->addDay(),
            'session_done' => 0,
        ]);
        $assertFailedWithWarning();

        // Past, undone booking
        Session::factory()->create([
            'student_id' => $this->ctsMember->id,
            'position' => 'EGLL_APP',
            'taken_time' => now()->subDay(),
            'taken_date' => now()->subDay(),
            'session_done' => 0,
        ]);
        $assertFailedWithWarning();

        // Future booking that is already done
        Session::factory()->create([
            'student_id' => $this->ctsMember->id,
            'position' => 'EGLL_APP',
            'taken_time' => now()->addDay(),
            'taken_date' => now()->addDay(),
            'session_done' => 1,
        ]);
        $assertFailedWithWarning();

        // Availability belonging to a different student
        $otherMember = Member::factory()->create();
        Account::factory()->create(['id' => $otherMember->cid]);
        Availability::factory()->forAccount($otherMember->cid)->create();
        $assertFailedWithWarning();

        // A recently completed session (the 7-day grace period applies to pilot places only)
        Session::factory()->create([
            'student_id' => $this->ctsMember->id,
            'position' => 'EGLL_TWR',
            'taken_date' => now()->subDays(3)->format('Y-m-d'),
            'taken_to' => now()->subDays(3)->format('H:i:s'),
            'cancelled_datetime' => null,
        ]);
        $assertFailedWithWarning();
    }

    #[Test]
    public function it_only_counts_availability_within_the_window(): void
    {
        Session::factory()->create(['student_id' => $this->ctsMember->id, 'position' => 'EGLL_TWR', 'taken_time' => null]);

        Availability::factory()->forAccount($this->account->id)->onDate(now()->subDay()->toDateString())->create();
        $this->assertSame(AvailabilityCheckStatus::Failed, $this->runCheck()?->status);

        Availability::factory()->forAccount($this->account->id)->onDate(now()->addDays(AvailabilityService::MAX_FUTURE_DAYS + 1)->toDateString())->create();
        $this->assertSame(AvailabilityCheckStatus::Failed, $this->runCheck()?->status);

        Availability::factory()->forAccount($this->account->id)->onDate(now()->addDays(AvailabilityService::MAX_FUTURE_DAYS)->toDateString())->create();
        $this->assertSame(AvailabilityCheckStatus::Passed, $this->runCheck()?->status);
    }
}
