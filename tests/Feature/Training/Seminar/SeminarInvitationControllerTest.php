<?php

declare(strict_types=1);

namespace Tests\Feature\Training\Seminar;

use App\Enums\SeminarInvitationStatus;
use App\Models\Mship\Account;
use App\Models\Training\Seminar\Seminar;
use App\Models\Training\Seminar\SeminarInvitation;
use App\Models\Training\WaitingList;
use Illuminate\Support\Facades\Event;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

class SeminarInvitationControllerTest extends TestCase
{
    private Seminar $seminar;

    private Account $student;

    private SeminarInvitation $invitation;

    protected function setUp(): void
    {
        parent::setUp();

        Event::fake();

        $this->student = Account::factory()->create();

        $waitingList = WaitingList::factory()->create(['department' => 'atc']);
        $waitingList->addToWaitingList($this->student, $this->privacc);

        $this->seminar = Seminar::factory()->create([
            'waiting_list_id' => $waitingList->id,
            'date' => now()->addDays(14)->format('Y-m-d'),
            'from' => '10:00',
            'to' => '16:00',
            'capacity' => 10,
            'invitation_expiry_hours' => 168,
            'created_by' => $this->privacc->id,
        ]);

        $this->invitation = SeminarInvitation::factory()->create([
            'seminar_id' => $this->seminar->id,
            'account_id' => $this->student->id,
            'token' => 'valid-test-token-1234567890',
            'status' => SeminarInvitationStatus::Sent,
            'expires_at' => now()->addDays(5),
        ]);
    }

    #[Test]
    public function authenticated_member_can_accept_invitation(): void
    {
        $this->actingAs($this->student)
            ->get(route('mship.waiting-lists.seminar-invitation.accept', 'valid-test-token-1234567890'))
            ->assertOk()
            ->assertViewIs('training.seminar-invitation.result')
            ->assertViewHas('result', 'accepted');

        $this->assertEquals(
            SeminarInvitationStatus::Attending,
            $this->invitation->fresh()->status
        );

        $this->assertDatabaseHas('training_seminar_attendees', [
            'seminar_id' => $this->seminar->id,
            'account_id' => $this->student->id,
            'invitation_id' => $this->invitation->id,
        ]);
    }

    #[Test]
    public function expired_invitation_shows_expired_view_and_is_not_updated(): void
    {
        $this->invitation->update(['expires_at' => now()->subDay()]);

        foreach (['accept', 'not-interested', 'cannot-attend'] as $action) {
            // Accounts created with events faked have no role, so avoid the inactivity check on repeat requests.
            $this->flushSession();

            $this->actingAs($this->student)
                ->get(route("mship.waiting-lists.seminar-invitation.{$action}", $this->invitation->token))
                ->assertOk()
                ->assertViewIs('training.seminar-invitation.expired');

            $this->assertEquals(
                SeminarInvitationStatus::Sent,
                $this->invitation->fresh()->status
            );
        }
    }

    #[Test]
    public function invalid_token_returns_404(): void
    {
        foreach (['accept', 'not-interested', 'cannot-attend'] as $action) {
            // Accounts created with events faked have no role, so avoid the inactivity check on repeat requests.
            $this->flushSession();

            $this->actingAs($this->student)
                ->get(route("mship.waiting-lists.seminar-invitation.{$action}", 'non-existent-token'))
                ->assertNotFound();
        }
    }

    #[Test]
    public function accept_shows_accepted_when_invitation_already_attending(): void
    {
        $this->invitation->update([
            'status' => SeminarInvitationStatus::Attending,
            'responded_at' => now(),
        ]);

        $this->actingAs($this->student)
            ->get(route('mship.waiting-lists.seminar-invitation.accept', $this->invitation->token))
            ->assertOk()
            ->assertViewIs('training.seminar-invitation.result')
            ->assertViewHas('result', 'accepted');
    }

    #[Test]
    public function another_member_cannot_respond_to_someone_elses_invitation(): void
    {
        $anotherMember = Account::factory()->create();

        foreach (['accept', 'not-interested', 'cannot-attend'] as $action) {
            // Accounts created with events faked have no role, so avoid the inactivity check on repeat requests.
            $this->flushSession();

            $this->actingAs($anotherMember)
                ->get(route("mship.waiting-lists.seminar-invitation.{$action}", $this->invitation->token))
                ->assertForbidden();
        }

        $this->invitation->update([
            'status' => SeminarInvitationStatus::Attending,
            'responded_at' => now(),
        ]);

        $this->flushSession();

        $this->actingAs($anotherMember)
            ->get(route('mship.waiting-lists.seminar-invitation.accept', $this->invitation->token))
            ->assertForbidden();
    }

    #[Test]
    public function unauthenticated_user_redirected_to_login(): void
    {
        $this->get(route('mship.waiting-lists.seminar-invitation.accept', $this->invitation->token))
            ->assertRedirect();
    }

    #[Test]
    public function authenticated_member_can_mark_not_interested(): void
    {
        $this->actingAs($this->student)
            ->get(route('mship.waiting-lists.seminar-invitation.not-interested', $this->invitation->token))
            ->assertOk()
            ->assertViewIs('training.seminar-invitation.result')
            ->assertViewHas('result', 'not_interested');

        $this->assertEquals(
            SeminarInvitationStatus::NotInterested,
            $this->invitation->fresh()->status
        );
    }

    #[Test]
    public function authenticated_member_can_mark_cannot_attend(): void
    {
        $this->actingAs($this->student)
            ->get(route('mship.waiting-lists.seminar-invitation.cannot-attend', $this->invitation->token))
            ->assertOk()
            ->assertViewIs('training.seminar-invitation.result')
            ->assertViewHas('result', 'cannot_attend');

        $this->assertEquals(
            SeminarInvitationStatus::CannotAttend,
            $this->invitation->fresh()->status
        );
    }
}
