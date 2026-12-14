<?php

namespace Tests\Feature\VisitTransfer;

use App\Models\Atc\PositionGroup;
use App\Models\Mship\Account;
use App\Models\Mship\Account\Endorsement;
use App\Models\Mship\State;
use App\Models\Roster;
use App\Models\RosterHistory;
use App\Models\VisitTransfer\Application;
use App\Notifications\VisitTransfer\VisitingStatusRevoked;
use App\Services\VisitTransfer\VisitingControllerInactivity;
use Carbon\Carbon;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

class VisitingControllerInactivityCheckTest extends TestCase
{
    #[Test]
    public function it_removes_the_visiting_rights_of_an_eligible_controller_and_emails_the_reason(): void
    {
        $account = $this->makeVisitingController(now()->subYear());
        $this->recordRosterRemoval($account, now()->subMonths(7));

        Artisan::call('visit-transfer:check-inactivity');

        $this->assertFalse($account->fresh()->hasState('VISITING'));
        $this->assertDatabaseHas('visiting_removals', [
            'account_id' => $account->id,
            'reason' => VisitingControllerInactivity::REASON_SIX_MONTHS,
        ]);

        Notification::assertSentTo($account, VisitingStatusRevoked::class, function (VisitingStatusRevoked $notification) use ($account) {
            $mail = $notification->toMail($account);

            $this->assertSame('VATSIM UK Visiting Status Removed', $mail->subject);
            $this->assertStringContainsString(
                'you have remained inactive on the UK controller roster for at least six consecutive months',
                $mail->render()
            );
            $this->assertStringContainsString('Community Department', $mail->render());
            $this->assertStringNotContainsString('Member Services', $mail->render());

            return true;
        });
    }

    #[Test]
    public function it_removes_a_controller_inactive_twice_and_clears_their_roster_entry(): void
    {
        $account = $this->makeVisitingController(now()->subYears(2));
        Roster::create(['account_id' => $account->id]);

        $this->recordRosterRemoval($account, now()->subMonths(13));
        $this->recordRosterRemoval($account, now()->subMonths(2));

        Artisan::call('visit-transfer:check-inactivity');

        $this->assertFalse($account->fresh()->hasState('VISITING'));
        $this->assertDatabaseMissing('roster', ['account_id' => $account->id]);
        $this->assertDatabaseHas('visiting_removals', [
            'account_id' => $account->id,
            'reason' => VisitingControllerInactivity::REASON_TWICE_IN_TWO_YEARS,
        ]);
    }

    #[Test]
    public function it_leaves_ineligible_controllers_accounts_without_a_visiting_state_and_excluded_visitors_alone(): void
    {
        $recentlyRemoved = $this->makeVisitingController(now()->subYear());
        $this->recordRosterRemoval($recentlyRemoved, now()->subMonths(2));

        $divisionMember = Account::factory()->create();
        $divisionMember->addState(State::findByCode('DIVISION'));
        $this->recordRosterRemoval($divisionMember, now()->subMonths(7));

        $pilotVisitor = $this->makeVisitingController(now()->subYear(), 'pilot');
        $this->recordRosterRemoval($pilotVisitor, now()->subMonths(7));

        $withOpenApplication = $this->makeVisitingController(now()->subYear());
        $this->recordRosterRemoval($withOpenApplication, now()->subMonths(7));
        Application::factory()->visit('atc')->create([
            'account_id' => $withOpenApplication->id,
            'status' => Application::STATUS_UNDER_REVIEW,
        ]);

        $shanwickOnly = $this->makeVisitingController(now()->subYear());
        $this->recordRosterRemoval($shanwickOnly, now()->subMonths(7));
        Endorsement::createQuietly([
            'account_id' => $shanwickOnly->id,
            'endorsable_type' => PositionGroup::class,
            'endorsable_id' => PositionGroup::factory()->create(['name' => PositionGroup::SHANWICK_POSITION_GROUP])->id,
        ]);

        Artisan::call('visit-transfer:check-inactivity');

        foreach ([$recentlyRemoved, $pilotVisitor, $withOpenApplication, $shanwickOnly] as $account) {
            $this->assertTrue($account->fresh()->hasState('VISITING'));
        }

        foreach ([$recentlyRemoved, $divisionMember, $pilotVisitor, $withOpenApplication, $shanwickOnly] as $account) {
            $this->assertDatabaseMissing('visiting_removals', ['account_id' => $account->id]);
            Notification::assertNotSentTo($account, VisitingStatusRevoked::class);
        }
    }

    private function makeVisitingController(Carbon $visitingSince, string $team = 'atc'): Account
    {
        $account = Account::factory()->create();
        $account->addState(State::findByCode('VISITING'));

        DB::table('mship_account_state')
            ->where('account_id', $account->id)
            ->update(['start_at' => $visitingSince]);

        Application::factory()->visit($team)->create([
            'account_id' => $account->id,
            'status' => Application::STATUS_COMPLETED,
        ]);

        return $account->fresh();
    }

    private function recordRosterRemoval(Account $account, Carbon $removedAt): void
    {
        $history = RosterHistory::create([
            'account_id' => $account->id,
            'original_created_at' => $removedAt,
            'original_updated_at' => $removedAt,
            'removed_by' => null,
            'roster_update_id' => 1,
        ]);

        $history->created_at = $removedAt;
        $history->saveQuietly();
    }
}
