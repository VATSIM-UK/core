<?php

namespace Tests\Unit\Jobs\VisitTransfer;

use App\Jobs\VisitTransfer\RemoveIneligibleVisitors;
use App\Models\Atc\PositionGroup;
use App\Models\Mship\Account;
use App\Models\Mship\Account\Endorsement;
use App\Models\Mship\State;
use App\Models\Roster;
use App\Models\RosterHistory;
use App\Models\VisitTransfer\Application;
use App\Notifications\VisitTransfer\VisitingStatusRevoked;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

class RemoveIneligibleVisitorsTest extends TestCase
{
    /** @var array<string, PositionGroup> */
    private array $positionGroups = [];

    protected function setUp(): void
    {
        parent::setUp();

        DB::table('mship_account_state')
            ->where('state_id', State::findByCode('VISITING')->id)
            ->whereNull('end_at')
            ->update(['end_at' => now()]);
    }

    #[Test]
    public function it_removes_ineligible_visitors(): void
    {
        $noApplication = $this->makeVisitor(null);
        $cancelledApplication = $this->makeVisitor(Application::STATUS_CANCELLED);

        $offRosterSixMonths = $this->makeVisitor(Application::STATUS_COMPLETED, now()->subYear());
        $this->giveEndorsement($offRosterSixMonths, 'Heathrow');
        $this->recordRosterRemoval($offRosterSixMonths, now()->subMonths(7));

        $leftRosterTwice = $this->makeVisitor(Application::STATUS_COMPLETED, now()->subYears(2));
        $this->giveEndorsement($leftRosterTwice, 'Heathrow');
        Roster::create(['account_id' => $leftRosterTwice->id]);
        $this->recordRosterRemoval($leftRosterTwice, now()->subMonths(13));
        $this->recordRosterRemoval($leftRosterTwice, now()->subMonths(2));

        $neverOnRoster = $this->makeVisitor(Application::STATUS_COMPLETED, now()->subYear());
        $this->giveEndorsement($neverOnRoster, 'Heathrow');

        $pilotVisitor = $this->makeVisitor(Application::STATUS_COMPLETED, now()->subYear(), 'pilot');

        $beyondShanwick = $this->makeVisitor(Application::STATUS_COMPLETED, now()->subYear());
        $this->giveEndorsement($beyondShanwick, PositionGroup::SHANWICK_POSITION_GROUP);
        $this->giveEndorsement($beyondShanwick, 'Heathrow');
        $this->recordRosterRemoval($beyondShanwick, now()->subMonths(7));

        $this->assertSame(7, (new RemoveIneligibleVisitors)->handle());

        foreach ([$noApplication, $cancelledApplication, $offRosterSixMonths, $leftRosterTwice, $neverOnRoster, $pilotVisitor, $beyondShanwick] as $account) {
            $this->assertFalse($account->fresh()->hasState('VISITING'));
        }

        $this->assertRemovalNoted($noApplication, RemoveIneligibleVisitors::REASON_NO_APPLICATION);
        $this->assertRemovalNoted($cancelledApplication, RemoveIneligibleVisitors::REASON_NO_APPLICATION);
        $this->assertRemovalNoted($offRosterSixMonths, RemoveIneligibleVisitors::REASON_SIX_MONTHS);
        $this->assertRemovalNoted($leftRosterTwice, RemoveIneligibleVisitors::REASON_TWICE_IN_TWO_YEARS);
        $this->assertRemovalNoted($neverOnRoster, RemoveIneligibleVisitors::REASON_NEVER_ON_ROSTER);
        $this->assertRemovalNoted($pilotVisitor, RemoveIneligibleVisitors::REASON_NON_ATC_APPLICATION);

        // The roster entry of a removed visitor is cleared
        $this->assertDatabaseMissing('roster', ['account_id' => $leftRosterTwice->id]);
        $this->assertFalse($leftRosterTwice->fresh()->onRoster());

        // No visiting removal is recorded and the member is not notified
        $this->assertDatabaseMissing('visiting_removals', ['account_id' => $cancelledApplication->id]);
        Notification::assertNotSentTo($cancelledApplication, VisitingStatusRevoked::class);
    }

    #[Test]
    public function it_keeps_eligible_visitors(): void
    {
        $acceptedApplication = $this->makeVisitor(Application::STATUS_ACCEPTED, now()->subYear());
        $this->giveEndorsement($acceptedApplication, 'Heathrow');
        $this->recordRosterRemoval($acceptedApplication, now()->subMonths(7));

        $completedOnRoster = $this->makeVisitor(Application::STATUS_COMPLETED, now()->subYear());
        Roster::create(['account_id' => $completedOnRoster->id]);
        $this->recordRosterRemoval($completedOnRoster, now()->subMonths(7));

        $completedShanwickOnly = $this->makeVisitor(Application::STATUS_COMPLETED, now()->subYear());
        $this->giveEndorsement($completedShanwickOnly, PositionGroup::SHANWICK_POSITION_GROUP);

        $shanwickOnlyWithoutApplication = $this->makeVisitor(null);
        $this->giveEndorsement($shanwickOnlyWithoutApplication, PositionGroup::SHANWICK_POSITION_GROUP);

        $recentlyLeftRoster = $this->makeVisitor(Application::STATUS_COMPLETED, now()->subYear());
        $this->giveEndorsement($recentlyLeftRoster, 'Heathrow');
        $this->recordRosterRemoval($recentlyLeftRoster, now()->subMonths(2));

        $this->assertSame(0, (new RemoveIneligibleVisitors)->handle());

        foreach ([$acceptedApplication, $completedOnRoster, $completedShanwickOnly, $shanwickOnlyWithoutApplication, $recentlyLeftRoster] as $account) {
            $this->assertTrue($account->fresh()->hasState('VISITING'));
        }

        foreach ([$acceptedApplication, $completedOnRoster, $completedShanwickOnly] as $account) {
            $this->assertDatabaseMissing('mship_account_note', ['account_id' => $account->id]);
        }

        // Shanwick-only visitors are returned to the roster
        $this->assertDatabaseHas('roster', ['account_id' => $completedShanwickOnly->id]);
        $this->assertTrue($completedShanwickOnly->fresh()->onRoster());
        $this->assertTrue($shanwickOnlyWithoutApplication->fresh()->onRoster());
    }

    private function makeVisitor(?int $status, ?Carbon $visitingSince = null, string $team = 'atc'): Account
    {
        $account = Account::factory()->create();
        $account->addState(State::findByCode('VISITING'));

        DB::table('mship_account_state')
            ->where('account_id', $account->id)
            ->update(['start_at' => $visitingSince ?? now()]);

        if ($status !== null) {
            Application::factory()->visit($team)->create([
                'account_id' => $account->id,
                'status' => $status,
            ]);
        }

        return $account->fresh();
    }

    private function giveEndorsement(Account $account, string $positionGroupName): Endorsement
    {
        return Endorsement::createQuietly([
            'account_id' => $account->id,
            'endorsable_type' => PositionGroup::class,
            'endorsable_id' => ($this->positionGroups[$positionGroupName] ??= PositionGroup::factory()->create(['name' => $positionGroupName]))->id,
        ]);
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

    private function assertRemovalNoted(Account $account, string $reason): void
    {
        $this->assertDatabaseHas('mship_account_note', [
            'account_id' => $account->id,
            'content' => 'Removed as visitor for '.RemoveIneligibleVisitors::reasonText($reason).'.',
        ]);
    }
}
