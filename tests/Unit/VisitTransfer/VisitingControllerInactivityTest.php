<?php

namespace Tests\Unit\VisitTransfer;

use App\Models\Atc\PositionGroup;
use App\Models\Mship\Account;
use App\Models\Mship\Account\Endorsement;
use App\Models\Mship\State;
use App\Models\Roster;
use App\Models\RosterHistory;
use App\Models\VisitTransfer\Application;
use App\Services\VisitTransfer\VisitingControllerInactivity;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

class VisitingControllerInactivityTest extends TestCase
{
    private VisitingControllerInactivity $service;

    protected function setUp(): void
    {
        parent::setUp();

        $this->service = new VisitingControllerInactivity;
    }

    #[Test]
    public function it_identifies_inactive_visiting_controllers(): void
    {
        // eligible() only returns eligible visiting controllers
        $eligible = $this->makeVisitingController(now()->subYear());
        $this->recordRosterRemoval($eligible, now()->subMonths(7));

        $ineligible = $this->makeVisitingController(now()->subYear());
        $this->recordRosterRemoval($ineligible, now()->subMonths(2));

        $results = $this->service->eligible();

        $this->assertCount(1, $results);
        $this->assertSame($eligible->id, $results->first()['account']->id);
        $this->assertSame(VisitingControllerInactivity::REASON_SIX_MONTHS, $results->first()['reason']);

        // Currently on the roster with a single old removal
        $account = $this->makeVisitingController(now()->subYear());
        Roster::create(['account_id' => $account->id]);
        $this->recordRosterRemoval($account, now()->subMonths(8));

        $this->assertNull($this->service->reasonFor($account));

        // Removals that predate the current visiting state are ignored
        $account = $this->makeVisitingController(now()->subMonths(2));
        $this->recordRosterRemoval($account, now()->subMonths(8));

        $this->assertNull($this->service->reasonFor($account));

        // Removals older than two years are ignored
        $account = $this->makeVisitingController(now()->subYears(4));
        Roster::create(['account_id' => $account->id]);

        $this->recordRosterRemoval($account, now()->subYears(3));
        $this->recordRosterRemoval($account, now()->subMonths(25));

        $this->assertNull($this->service->reasonFor($account));

        // Manual roster removals are ignored
        $account = $this->makeVisitingController(now()->subYear());

        RosterHistory::create([
            'account_id' => $account->id,
            'original_created_at' => now()->subMonths(7),
            'original_updated_at' => now()->subMonths(7),
            'removed_by' => $this->user->id,
            'roster_update_id' => null,
        ]);

        $this->assertNull($this->service->reasonFor($account));

        // Visitors with an open application are not flagged
        foreach ([
            Application::STATUS_IN_PROGRESS,
            Application::STATUS_SUBMITTED,
            Application::STATUS_UNDER_REVIEW,
            Application::STATUS_ACCEPTED,
        ] as $status) {
            $account = $this->makeVisitingController(now()->subYear());
            $this->recordRosterRemoval($account, now()->subMonths(7));

            Application::factory()->visit('atc')->create([
                'account_id' => $account->id,
                'status' => $status,
            ]);

            $this->assertNull($this->service->reasonFor($account->fresh()), "An application with status {$status} should exclude the visitor from removal.");
        }

        // Visitors whose earlier application was cancelled are flagged
        $account = $this->makeVisitingController(now()->subYear());
        $this->recordRosterRemoval($account, now()->subMonths(7));

        Application::factory()->visit('atc')->create([
            'account_id' => $account->id,
            'status' => Application::STATUS_CANCELLED,
        ]);

        $this->assertSame(VisitingControllerInactivity::REASON_SIX_MONTHS, $this->service->reasonFor($account->fresh()));

        // Visitors who hold endorsements beyond Shanwick are flagged
        $account = $this->makeVisitingController(now()->subYear());
        $this->recordRosterRemoval($account, now()->subMonths(7));

        $shanwick = PositionGroup::factory()->create(['name' => PositionGroup::SHANWICK_POSITION_GROUP]);
        $heathrow = PositionGroup::factory()->create(['name' => 'Heathrow']);

        foreach ([$shanwick, $heathrow] as $positionGroup) {
            Endorsement::createQuietly([
                'account_id' => $account->id,
                'endorsable_type' => PositionGroup::class,
                'endorsable_id' => $positionGroup->id,
            ]);
        }

        $this->assertSame(VisitingControllerInactivity::REASON_SIX_MONTHS, $this->service->reasonFor($account->fresh()));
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
