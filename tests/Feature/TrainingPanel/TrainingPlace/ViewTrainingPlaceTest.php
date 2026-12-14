<?php

namespace Tests\Feature\TrainingPanel\TrainingPlace;

use App\Filament\Training\Pages\Mentor\ViewMentoringReport;
use App\Filament\Training\Pages\TrainingPlace\ViewTrainingPlace;
use App\Models\Atc\Position;
use App\Models\Cts\ExamBooking;
use App\Models\Cts\Member;
use App\Models\Cts\Session;
use App\Models\Mship\Account;
use App\Models\Mship\Qualification;
use App\Models\Mship\State;
use App\Models\Training\TrainingPlace\TrainingPlace;
use App\Models\Training\TrainingPosition\TrainingPosition;
use App\Models\Training\WaitingList;
use Illuminate\Support\Facades\Event;
use Livewire\Livewire;
use PHPUnit\Framework\Attributes\Test;
use Tests\Feature\TrainingPanel\BaseTrainingPanelTestCase;

/**
 * When asserting that a training place has been revoked/deleted, use
 * assertSoftDeleted('training_places', ['id' => $id]) — not assertDatabaseMissing.
 * TrainingPlace uses SoftDeletes, so the row remains with deleted_at set.
 */
class ViewTrainingPlaceTest extends BaseTrainingPanelTestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        $this->panelUser->givePermissionTo('training.training-places.view.*');

        Livewire::actingAs($this->panelUser);

        // disable training place observer
        Event::fake();
    }

    public function test_page_returns_404_for_invalid_training_place_id()
    {
        Livewire::test(ViewTrainingPlace::class, ['trainingPlaceId' => 'non-existent-id'])
            ->assertNotFound();
    }

    public function test_page_cannot_be_accessed_without_permission()
    {
        $trainingPlace = $this->createTrainingPlace();

        // Create a user without the training.training-places.view.* permission
        $userWithoutPermission = Account::factory()->create();
        Member::factory()->forAccount($userWithoutPermission)->create();
        $userWithoutPermission->givePermissionTo('training.access'); // Has training panel access but not training places

        Livewire::actingAs($userWithoutPermission)
            ->test(ViewTrainingPlace::class, ['trainingPlaceId' => $trainingPlace->id])
            ->assertForbidden();
    }

    public function test_page_cannot_be_accessed_with_mismatched_department_permission()
    {
        $atcPlace = $this->createTrainingPlace();

        $qualification = Qualification::firstWhere('code', 'PPL')
            ?? Qualification::factory()->create(['code' => 'PPL', 'type' => 'pilot']);

        $pilotPlace = TrainingPlace::withoutEvents(fn () => TrainingPlace::factory()
            ->forQualification($qualification)
            ->create());

        $atcUser = Account::factory()->create();
        Member::factory()->forAccount($atcUser)->create();
        $atcUser->givePermissionTo('training.access');
        $atcUser->givePermissionTo('training.training-places.view.atc');

        Livewire::actingAs($atcUser)
            ->test(ViewTrainingPlace::class, ['trainingPlaceId' => $pilotPlace->id])
            ->assertForbidden();

        $pilotUser = Account::factory()->create();
        Member::factory()->forAccount($pilotUser)->create();
        $pilotUser->givePermissionTo('training.access');
        $pilotUser->givePermissionTo('training.training-places.view.pilot');

        Livewire::actingAs($pilotUser)
            ->test(ViewTrainingPlace::class, ['trainingPlaceId' => $atcPlace->id])
            ->assertForbidden();
    }

    public function test_infolist_displays_training_place_details()
    {
        $trainingPlace = $this->createTrainingPlace();

        $formattedTrainingStart = $trainingPlace->created_at->toPanelDate();
        $formattedWaitingListJoin = $trainingPlace->waitingListAccount->created_at->toPanelDate();

        Livewire::test(ViewTrainingPlace::class, ['trainingPlaceId' => $trainingPlace->id])
            ->assertStatus(200)
            ->assertSee($trainingPlace->account->name)
            ->assertSee((string) $trainingPlace->account->id)
            ->assertSee('Position')
            ->assertSee($trainingPlace->trainingPosition->position->name)
            ->assertSee($formattedTrainingStart)
            ->assertSee($formattedWaitingListJoin)
            ->assertSee('Mentoring session history')
            ->assertSee('No mentoring sessions found');
    }

    public function test_infolist_displays_qualification_label_for_pilot_training_places()
    {
        $qualification = Qualification::firstWhere('code', 'PPL')
            ?? Qualification::factory()->create(['code' => 'PPL', 'type' => 'pilot']);

        $trainingPlace = TrainingPlace::withoutEvents(fn () => TrainingPlace::factory()
            ->forQualification($qualification)
            ->create());

        Livewire::test(ViewTrainingPlace::class, ['trainingPlaceId' => $trainingPlace->id])
            ->assertStatus(200)
            ->assertSee('Qualification')
            ->assertSee($trainingPlace->display_name);
    }

    public function test_session_table_lists_sessions_with_statuses()
    {
        $trainingPlace = $this->createTrainingPlace(['EGLL_APP', 'EGLL_TWR']);
        $studentId = $trainingPlace->account->member->id;
        $mentor = Member::factory()->create();

        $pendingSession = Session::factory()->create([
            'student_id' => $studentId,
            'position' => 'EGLL_APP',
            'taken_date' => now()->subDays(5),
            'noShow' => 0,
            'cancelled_datetime' => null,
            'session_done' => 0,
            'taken' => 1,
        ]);

        $completedSession = Session::factory()->create([
            'student_id' => $studentId,
            'position' => 'EGLL_TWR',
            'taken_date' => now()->subDays(3),
            'noShow' => 0,
            'cancelled_datetime' => null,
            'filed' => now(),
            'taken' => 1,
            'mentor_id' => $mentor->id,
        ]);

        Session::factory()->create([
            'student_id' => $studentId,
            'position' => 'EGLL_APP',
            'taken_date' => now()->subDays(5),
            'noShow' => 1,
            'cancelled_datetime' => null,
            'session_done' => 0,
            'taken' => 1,
        ]);

        Session::factory()->create([
            'student_id' => $studentId,
            'position' => 'EGLL_TWR',
            'taken_date' => now()->subDays(5),
            'cancelled_datetime' => now()->subDays(6)->toDateTimeString(),
            'noShow' => 0,
            'session_done' => 0,
            'taken' => 1,
        ]);

        $otherPositionSession = Session::factory()->create([
            'student_id' => $studentId,
            'position' => 'EGKK_TWR',
            'taken' => 1,
            'taken_date' => now()->subDays(5),
        ]);

        Livewire::test(ViewTrainingPlace::class, ['trainingPlaceId' => $trainingPlace->id])
            ->assertStatus(200)
            ->assertSee('EGLL_APP')
            ->assertSee('EGLL_TWR')
            ->assertDontSee($otherPositionSession->position)
            ->assertSee($pendingSession->taken_date->toPanelDate())
            ->assertSee($mentor->cid)
            ->assertSee($mentor->name)
            ->assertSee('Pending')
            ->assertSee('Completed')
            ->assertSee('No Show')
            ->assertSee('Cancelled')
            ->assertTableActionHasUrl(
                'view',
                ViewMentoringReport::getUrl(['sessionId' => $completedSession->getKey()]),
                record: $completedSession,
            );
    }

    #[Test]
    public function it_shows_enabled_forward_for_exam_action_when_user_has_permission_and_no_pending_exam()
    {
        $trainingPlace = $this->createTrainingPlace();
        $this->panelUser->givePermissionTo('training.exams.setup');

        Livewire::test(ViewTrainingPlace::class, ['trainingPlaceId' => $trainingPlace->id])
            ->assertStatus(200)
            ->assertSeeHtml('Forward for Practical Exam')
            ->assertActionEnabled('forwardForExam');
    }

    #[Test]
    public function it_does_not_show_forward_for_exam_action_without_permission()
    {
        $trainingPlace = $this->createTrainingPlace();
        $this->panelUser->revokePermissionTo('training.exams.setup');

        Livewire::test(ViewTrainingPlace::class, ['trainingPlaceId' => $trainingPlace->id])
            ->assertStatus(200)
            ->assertDontSeeHtml('Forward for Practical Exam');
    }

    #[Test]
    public function it_disables_forward_for_exam_action_when_member_has_pending_exam()
    {
        $trainingPlace = $this->createTrainingPlace();
        $this->panelUser->givePermissionTo('training.exams.setup');

        // Create a pending exam booking for the student
        ExamBooking::factory()->create([
            'student_id' => $trainingPlace->account->member->id,
            'finished' => ExamBooking::NOT_FINISHED_FLAG,
        ]);

        Livewire::test(ViewTrainingPlace::class, ['trainingPlaceId' => $trainingPlace->id])
            ->assertStatus(200)
            ->assertActionDisabled('forwardForExam')
            ->assertActionHasIcon('forwardForExam', 'heroicon-o-arrow-right');
    }

    #[Test]
    public function it_can_forward_member_for_exam()
    {
        $trainingPlace = $this->createTrainingPlace();
        $this->panelUser->givePermissionTo('training.exams.setup');

        $position = Position::factory()->create([
            'callsign' => 'EGKK_TWR',
            'type' => Position::TYPE_TOWER,
        ]);

        Livewire::actingAs($this->panelUser)
            ->test(ViewTrainingPlace::class, ['trainingPlaceId' => $trainingPlace->id])
            ->assertStatus(200)
            ->callAction('forwardForExam', data: ['position_id' => $position->id])
            ->assertNotified();
    }

    #[Test]
    public function it_can_forward_member_for_pilot_exam()
    {
        $trainingPlace = $this->createPilotTrainingPlace('PPL');
        $this->panelUser->givePermissionTo('training.exams.setup');

        Livewire::actingAs($this->panelUser)
            ->test(ViewTrainingPlace::class, ['trainingPlaceId' => $trainingPlace->id])
            ->assertStatus(200)
            ->assertActionVisible('forwardForExam')
            ->callAction('forwardForExam', data: ['pilot_exam_type' => 'P1'])
            ->assertNotified();

        $this->assertDatabaseHas('exam_setup', [
            'student_id' => $trainingPlace->account->member->id,
            'exam' => 'P1',
            'position_1' => 'P1_PPL(A)',
            'setup_by' => $this->panelUser->id,
        ], 'cts');
    }

    #[Test]
    public function it_rejects_forwarding_for_exam_without_setup_permission()
    {
        $trainingPlace = $this->createTrainingPlace();

        $position = Position::factory()->create([
            'callsign' => 'EGKK_TWR',
            'type' => Position::TYPE_TOWER,
        ]);

        Livewire::actingAs($this->panelUser)
            ->test(ViewTrainingPlace::class, ['trainingPlaceId' => $trainingPlace->id])
            ->call('forwardForExam', $position->id)
            ->assertForbidden();

        $this->assertDatabaseMissing('exam_setup', [
            'student_id' => $trainingPlace->account->member->id,
        ], 'cts');
    }

    #[Test]
    public function it_rejects_forwarding_for_pilot_exam_without_setup_permission()
    {
        $trainingPlace = $this->createPilotTrainingPlace('PPL');

        Livewire::actingAs($this->panelUser)
            ->test(ViewTrainingPlace::class, ['trainingPlaceId' => $trainingPlace->id])
            ->call('forwardPilotForExam', 'P1')
            ->assertForbidden();

        $this->assertDatabaseMissing('exam_setup', [
            'student_id' => $trainingPlace->account->member->id,
        ], 'cts');
    }

    #[Test]
    public function it_rejects_forwarding_for_pilot_exam_with_invalid_exam_type()
    {
        $trainingPlace = $this->createPilotTrainingPlace('PPL');
        $this->panelUser->givePermissionTo('training.exams.setup');

        Livewire::actingAs($this->panelUser)
            ->test(ViewTrainingPlace::class, ['trainingPlaceId' => $trainingPlace->id])
            ->call('forwardPilotForExam', 'not-a-pilot-exam-type')
            ->assertForbidden();

        $this->assertDatabaseMissing('exam_setup', [
            'student_id' => $trainingPlace->account->member->id,
        ], 'cts');
    }

    #[Test]
    public function it_rejects_forwarding_for_exam_when_member_has_pending_exam()
    {
        $trainingPlace = $this->createTrainingPlace();
        $this->panelUser->givePermissionTo('training.exams.setup');

        ExamBooking::factory()->create([
            'student_id' => $trainingPlace->account->member->id,
            'finished' => ExamBooking::NOT_FINISHED_FLAG,
        ]);

        $position = Position::factory()->create([
            'callsign' => 'EGKK_TWR',
            'type' => Position::TYPE_TOWER,
        ]);

        Livewire::actingAs($this->panelUser)
            ->test(ViewTrainingPlace::class, ['trainingPlaceId' => $trainingPlace->id])
            ->call('forwardForExam', $position->id)
            ->assertForbidden();

        $this->assertDatabaseMissing('exam_setup', [
            'student_id' => $trainingPlace->account->member->id,
        ], 'cts');
    }

    #[Test]
    public function it_rejects_forwarding_for_exam_on_a_revoked_training_place()
    {
        $trainingPlace = $this->createTrainingPlace();
        $this->panelUser->givePermissionTo('training.exams.setup');

        $trainingPlace->delete();

        $position = Position::factory()->create([
            'callsign' => 'EGKK_TWR',
            'type' => Position::TYPE_TOWER,
        ]);

        Livewire::actingAs($this->panelUser)
            ->test(ViewTrainingPlace::class, ['trainingPlaceId' => $trainingPlace->id])
            ->call('forwardForExam', $position->id)
            ->assertForbidden();

        $this->assertDatabaseMissing('exam_setup', [
            'student_id' => $trainingPlace->account->member->id,
        ], 'cts');
    }

    #[Test]
    public function it_shows_error_when_member_lacks_atc_qualification()
    {
        $trainingPlace = $this->createTrainingPlace();
        $this->panelUser->givePermissionTo('training.exams.setup');

        // Remove ATC qualification from the member's account
        $trainingPlace->account->update(['qualification_atc' => 0]);

        $position = Position::factory()->create([
            'callsign' => 'EGKK_TWR',
            'type' => Position::TYPE_TOWER,
        ]);

        Livewire::actingAs($this->panelUser)
            ->test(ViewTrainingPlace::class, ['trainingPlaceId' => $trainingPlace->id])
            ->assertStatus(200)
            ->callAction('forwardForExam', data: ['position_id' => $position->id])
            ->assertNotified();
    }

    /**
     * Helper method to create a training place with all required relationships
     */
    private function createTrainingPlace(array $cts_positions = ['EGLL_APP']): TrainingPlace
    {
        // Create an account for the student
        $student = Account::factory()->create();
        $student->addState(State::findByCode('DIVISION'));

        Member::factory()->forAccount($student)->create();

        // Create a waiting list
        $waitingList = WaitingList::factory()->create(['department' => 'atc']);

        // Add student to waiting list
        $waitingListAccount = $waitingList->addToWaitingList($student, $this->panelUser);

        // Create position
        $position = Position::factory()->create();

        // Create training position
        $trainingPosition = TrainingPosition::factory()
            ->withCtsPositions($cts_positions)
            ->create([
                'position_id' => $position->id,
                'created_at' => now()->subDays(14),
            ]);

        // Create and return training place
        return TrainingPlace::factory()->create([
            'waiting_list_account_id' => $waitingListAccount->id,
            'account_id' => $student->id,
            'training_position_id' => $trainingPosition->id,
        ]);
    }

    private function createPilotTrainingPlace(string $qualificationCode = 'PPL'): TrainingPlace
    {
        $student = Account::factory()->create();
        $student->addState(State::findByCode('DIVISION'));
        Member::factory()->forAccount($student)->create();

        $qualification = Qualification::firstWhere('code', $qualificationCode)
            ?? Qualification::factory()->create(['code' => $qualificationCode, 'type' => 'pilot']);

        return TrainingPlace::withoutEvents(fn () => TrainingPlace::factory()
            ->forQualification($qualification)
            ->create(['account_id' => $student->id]));
    }

    #[Test]
    public function it_does_not_show_revoke_training_place_action_without_permission()
    {
        $trainingPlace = $this->createTrainingPlace();

        $this->panelUser->roles()->detach();
        $this->panelUser->refresh();

        Livewire::actingAs($this->panelUser)
            ->test(ViewTrainingPlace::class, ['trainingPlaceId' => $trainingPlace->id])
            ->assertActionHidden('revokeTrainingPlace');
    }

    #[Test]
    public function it_can_revoke_training_place_with_reason()
    {
        $trainingPlace = $this->createTrainingPlace();
        $this->panelUser->givePermissionTo('training.training-places.revoke.*');
        $reason = 'test reason.';

        Livewire::actingAs($this->panelUser)
            ->test(ViewTrainingPlace::class, ['trainingPlaceId' => $trainingPlace->id])
            ->assertStatus(200)
            ->assertActionVisible('revokeTrainingPlace')
            ->callAction('revokeTrainingPlace', data: ['reason' => $reason])
            ->assertNotified();

        $this->assertSoftDeleted('training_places', ['id' => $trainingPlace->id]);

        $this->assertDatabaseHas('mship_account_note', [
            'account_id' => $trainingPlace->account->id,
            'content' => "Training place revoked on {$trainingPlace->trainingPosition->position->callsign}. Reason: {$reason}",
        ]);
    }

    #[Test]
    public function it_shows_and_hides_sections_based_on_feature_toggles()
    {
        $soloOnly = $this->createTrainingPlaceWithToggles(
            showSoloEndorsement: true,
            showRecentControlling: false,
        );

        Livewire::test(ViewTrainingPlace::class, ['trainingPlaceId' => $soloOnly->id])
            ->assertStatus(200)
            ->assertSee('Solo endorsements')
            ->assertDontSee('Controlling during training');

        $recentControllingOnly = $this->createTrainingPlaceWithToggles(
            showSoloEndorsement: false,
            showRecentControlling: true,
        );

        Livewire::test(ViewTrainingPlace::class, ['trainingPlaceId' => $recentControllingOnly->id])
            ->assertStatus(200)
            ->assertDontSee('Solo endorsements')
            ->assertSee('Controlling during training');
    }

    private function createTrainingPlaceWithToggles(bool $showSoloEndorsement, bool $showRecentControlling): TrainingPlace
    {
        $student = Account::factory()->create();
        $student->addState(State::findByCode('DIVISION'));
        Member::factory()->forAccount($student)->create();

        $waitingList = WaitingList::factory()->create(['department' => 'atc']);

        $waitingListAccount = $waitingList->addToWaitingList($student, $this->panelUser);

        $position = Position::factory()->create();
        $trainingPosition = TrainingPosition::factory()
            ->withCtsPositions(['EGLL_APP'])
            ->create([
                'position_id' => $position->id,
                'feature_toggles' => [
                    'show_solo_endorsement' => $showSoloEndorsement,
                    'show_recent_controlling' => $showRecentControlling,
                ],
            ]);

        return TrainingPlace::factory()->create([
            'waiting_list_account_id' => $waitingListAccount->id,
            'account_id' => $student->id,
            'training_position_id' => $trainingPosition->id,
        ]);
    }

    #[Test]
    public function it_displays_details_for_a_deleted_training_place()
    {
        $trainingPlace = $this->createTrainingPlace();
        $trainingPlace->delete();

        Livewire::test(ViewTrainingPlace::class, ['trainingPlaceId' => $trainingPlace->id])
            ->assertStatus(200)
            ->assertSee($trainingPlace->account->name)
            ->assertSee($trainingPlace->trainingPosition->position->name);
    }

    #[Test]
    public function it_does_not_show_restore_training_place_action_without_permission()
    {
        $trainingPlace = $this->createTrainingPlace();
        $trainingPlace->delete();

        $this->panelUser->roles()->detach();
        $this->panelUser->refresh();
        $this->panelUser->givePermissionTo('training.training-places.view.*');

        Livewire::actingAs($this->panelUser)
            ->test(ViewTrainingPlace::class, ['trainingPlaceId' => $trainingPlace->id])
            ->assertActionHidden('restoreTrainingPlace');
    }

    #[Test]
    public function it_hides_restore_training_place_action_when_training_place_is_active()
    {
        $trainingPlace = $this->createTrainingPlace();
        $this->panelUser->givePermissionTo('training.training-places.restore.*');

        Livewire::test(ViewTrainingPlace::class, ['trainingPlaceId' => $trainingPlace->id])
            ->assertActionHidden('restoreTrainingPlace');
    }

    #[Test]
    public function it_shows_availability_grace_period_notice_only_while_within_grace(): void
    {
        $withinGrace = $this->createTrainingPlace();
        $withinGrace->forceFill(['created_at' => now()])->saveQuietly();
        $endsAt = $withinGrace->fresh()->availabilityCheckGracePeriodEndsAt()->toPanelDateTime();

        Livewire::test(ViewTrainingPlace::class, ['trainingPlaceId' => $withinGrace->id])
            ->assertStatus(200)
            ->assertSee('Availability warnings')
            ->assertSee('No automated availability checks are run')
            ->assertSee($endsAt);

        $graceElapsed = $this->createTrainingPlace();
        $graceElapsed->forceFill([
            'created_at' => now()->subHours(TrainingPlace::AVAILABILITY_CHECK_GRACE_PERIOD_HOURS + 1),
        ])->saveQuietly();

        Livewire::test(ViewTrainingPlace::class, ['trainingPlaceId' => $graceElapsed->id])
            ->assertStatus(200)
            ->assertDontSee('No automated availability checks are run');
    }
}
