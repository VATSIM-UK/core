<?php

namespace Tests\Unit\Training\TrainingPlace;

use App\Models\Atc\Position;
use App\Models\Cts\Member;
use App\Models\Cts\Position as CtsPosition;
use App\Models\Cts\Session as CtsSession;
use App\Models\Mship\Account;
use App\Models\Training\TrainingPlace\TrainingPlace;
use App\Models\Training\TrainingPosition\TrainingPosition;
use App\Models\Training\WaitingList;
use App\Notifications\Training\Mentoring\MentoringSessionCancelledTrainingPlaceRemovedNotification;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\Notification;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

class TrainingPlaceDeletionTest extends TestCase
{
    use DatabaseTransactions;

    #[Test]
    public function test_delete_pending_session_requests(): void
    {
        $student = Account::factory()->create();
        $member = Member::factory()->create(['cid' => $student->id]);
        $admin = Account::factory()->create();

        $waitingList = WaitingList::factory()->create();
        $waitingListAccount = $waitingList->addToWaitingList($student, $admin);

        $position = Position::factory()->create();
        $ctsPosition = CtsPosition::factory()->create(['callsign' => 'EGLL_APP']);
        $callsign = $ctsPosition->callsign;
        $trainingPosition = TrainingPosition::factory()
            ->create([
                'position_id' => $position->id,
                'cts_positions' => [$callsign],
                'cts_primary_position' => $callsign,
            ]);

        $trainingPlace = TrainingPlace::factory()->create([
            'waiting_list_account_id' => $waitingListAccount->id,
            'training_position_id' => $trainingPosition->id,
        ]);

        CtsSession::factory()->create([
            'student_id' => $member->id,
            'position' => $callsign,
            'taken_date' => null,
            'session_done' => 0,
        ]);

        $this->assertTrue(
            CtsSession::query()
                ->where('student_id', $member->id)
                ->where('position', $callsign)
                ->whereNull('taken_date')
                ->exists()
        );

        $trainingPlace->delete();

        $this->assertFalse(
            CtsSession::query()
                ->where('student_id', $member->id)
                ->where('position', $callsign)
                ->whereNull('taken_date')
                ->exists()
        );
    }

    #[Test]
    public function test_delete_cancels_upcoming_mentoring_sessions_and_notifies_the_mentor(): void
    {
        Notification::fake();

        $student = Account::factory()->create();
        $member = Member::factory()->forAccount($student)->create();
        $mentor = Account::factory()->create();
        $mentorMember = Member::factory()->forAccount($mentor)->create();

        $trainingPlace = $this->createTrainingPlace($student);

        $session = CtsSession::factory()->create([
            'student_id' => $member->id,
            'mentor_id' => $mentorMember->id,
            'position' => 'EGLL_APP',
            'taken' => 1,
            'taken_date' => Carbon::tomorrow()->format('Y-m-d'),
            'taken_from' => '10:00:00',
            'taken_to' => '12:00:00',
            'session_done' => 0,
            'cancelled_datetime' => null,
        ]);

        $trainingPlace->delete();

        $session->refresh();

        $this->assertNotNull($session->cancelled_datetime);
        $this->assertSame(1, (int) $session->session_done);

        $this->assertDatabaseHas('cancel_reason', [
            'sesh_id' => $session->id,
            'sesh_type' => 'ME',
        ], 'cts');

        Notification::assertSentTo($mentor, MentoringSessionCancelledTrainingPlaceRemovedNotification::class);
    }

    #[Test]
    public function test_delete_leaves_past_and_unrelated_sessions_alone(): void
    {
        Notification::fake();

        $student = Account::factory()->create();
        $member = Member::factory()->forAccount($student)->create();
        $mentor = Account::factory()->create();
        $mentorMember = Member::factory()->forAccount($mentor)->create();

        $trainingPlace = $this->createTrainingPlace($student);

        $pastSession = CtsSession::factory()->create([
            'student_id' => $member->id,
            'mentor_id' => $mentorMember->id,
            'position' => 'EGLL_APP',
            'taken' => 1,
            'taken_date' => Carbon::yesterday()->format('Y-m-d'),
            'taken_from' => '10:00:00',
            'taken_to' => '12:00:00',
            'session_done' => 0,
            'cancelled_datetime' => null,
        ]);

        $otherPositionSession = CtsSession::factory()->create([
            'student_id' => $member->id,
            'mentor_id' => $mentorMember->id,
            'position' => 'EGKK_TWR',
            'taken' => 1,
            'taken_date' => Carbon::tomorrow()->format('Y-m-d'),
            'taken_from' => '10:00:00',
            'taken_to' => '12:00:00',
            'session_done' => 0,
            'cancelled_datetime' => null,
        ]);

        $trainingPlace->delete();

        $this->assertNull($pastSession->fresh()->cancelled_datetime);
        $this->assertNull($otherPositionSession->fresh()->cancelled_datetime);

        Notification::assertNothingSent();
    }

    private function createTrainingPlace(Account $student): TrainingPlace
    {
        $position = Position::factory()->create();
        $ctsPosition = CtsPosition::factory()->create(['callsign' => 'EGLL_APP']);

        $trainingPosition = TrainingPosition::factory()->create([
            'position_id' => $position->id,
            'cts_positions' => [$ctsPosition->callsign],
            'cts_primary_position' => $ctsPosition->callsign,
        ]);

        $waitingList = WaitingList::factory()->create();
        $waitingListAccount = $waitingList->addToWaitingList($student, $this->privacc);

        return TrainingPlace::factory()->create([
            'waiting_list_account_id' => $waitingListAccount->id,
            'account_id' => $student->id,
            'training_position_id' => $trainingPosition->id,
        ]);
    }
}
