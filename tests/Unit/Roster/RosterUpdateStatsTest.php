<?php

declare(strict_types=1);

namespace Tests\Unit\Roster;

use App\Models\Mship\Account;
use App\Models\Mship\State;
use App\Models\RosterUpdate;
use App\Models\Training\WaitingList;
use App\Models\Training\WaitingList\RemovalReason;
use App\Services\Roster\RosterUpdateStats;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

class RosterUpdateStatsTest extends TestCase
{
    /** @var array<string, int> state code => state id */
    private array $stateIds = [];

    protected function setUp(): void
    {
        parent::setUp();

        $this->stateIds = State::pluck('id', 'code')->all();

        // The test database can hold local development data. Start each test
        // with empty tables. DatabaseTransactions rolls these deletes back.
        foreach ([
            'roster',
            'roster_history',
            'roster_updates',
            'training_waiting_list_account',
            'training_waiting_list',
        ] as $table) {
            DB::table($table)->delete();
        }
    }

    #[Test]
    public function it_counts_only_removals_linked_to_this_update(): void
    {
        $update = $this->makeUpdate('2027-01-01 12:00:00', '2027-01-01 12:05:00');
        $otherUpdate = $this->makeUpdate('2027-04-01 12:00:00', '2027-04-01 12:05:00');

        // Removed by this update. Linked twice: counts once.
        $removedOnce = $this->makeAccount();
        $this->state($removedOnce, 'DIVISION');
        $this->removedMembership($removedOnce, '2026-06-01 00:00:00', '2027-01-01 12:04:00', $update);
        $this->removedMembership($removedOnce, '2026-06-01 00:00:00', '2027-01-01 12:04:00', $update);

        $removedTwice = $this->makeAccount();
        $this->state($removedTwice, 'VISITING');
        $this->removedMembership($removedTwice, '2026-06-01 00:00:00', '2027-01-01 12:04:00', $update);

        // Removed by hand: no update link, so not part of any update.
        $removedByHand = $this->makeAccount();
        $this->state($removedByHand, 'DIVISION');
        $this->removedMembership($removedByHand, '2026-06-01 00:00:00', '2027-01-01 12:04:00');

        // Removed by another update.
        $removedByOther = $this->makeAccount();
        $this->state($removedByOther, 'DIVISION');
        $this->removedMembership($removedByOther, '2026-06-01 00:00:00', '2027-04-01 12:04:00', $otherUpdate);

        $summary = new RosterUpdateStats($update)->summary();

        $this->assertSame([
            'removed_from_roster',
            'home_members_removed',
            'visiting_and_transferring_removed',
            'roster_size_before_removal',
            'roster_size_after_removal',
            'removed_from_waiting_lists',
        ], array_keys($summary));

        $this->assertSame(2, $summary['removed_from_roster']);
        $this->assertSame(1, $summary['home_members_removed']);
        $this->assertSame(1, $summary['visiting_and_transferring_removed']);
    }

    #[Test]
    public function it_classifies_removals_by_state_at_the_end_of_the_period(): void
    {
        Log::spy();

        $update = $this->makeUpdate('2027-01-01 12:00:00', '2027-01-01 12:05:00');

        // Home at the period end, visiting now.
        $wasHomeNowVisiting = $this->makeAccount();
        $this->state($wasHomeNowVisiting, 'DIVISION', '2024-01-01 00:00:00', '2027-01-01 00:00:00');
        $this->state($wasHomeNowVisiting, 'VISITING', '2027-01-01 00:00:00');
        $this->removedMembership($wasHomeNowVisiting, '2026-06-01 00:00:00', '2027-01-01 12:04:00', $update);

        // Visiting at the period end, home now.
        $wasVisitingNowHome = $this->makeAccount();
        $this->state($wasVisitingNowHome, 'VISITING', '2024-01-01 00:00:00', '2027-01-01 00:00:00');
        $this->state($wasVisitingNowHome, 'DIVISION', '2027-01-01 00:00:00');
        $this->removedMembership($wasVisitingNowHome, '2026-06-01 00:00:00', '2027-01-01 12:04:00', $update);

        // Transferring at the period end.
        $transferring = $this->makeAccount();
        $this->state($transferring, 'TRANSFERRING');
        $this->removedMembership($transferring, '2026-06-01 00:00:00', '2027-01-01 12:04:00', $update);

        // Home at the period end.
        $home = $this->makeAccount();
        $this->state($home, 'DIVISION');
        $this->removedMembership($home, '2026-06-01 00:00:00', '2027-01-01 12:04:00', $update);

        // Holds DIVISION and VISITING at the same time: counts as home only.
        $homeAndVisiting = $this->makeAccount();
        $this->state($homeAndVisiting, 'DIVISION');
        $this->state($homeAndVisiting, 'VISITING');
        $this->removedMembership($homeAndVisiting, '2026-06-01 00:00:00', '2027-01-01 12:04:00', $update);

        // State ended before the period end: no state at the reference time.
        $stateEnded = $this->makeAccount();
        $this->state($stateEnded, 'VISITING', '2024-01-01 00:00:00', '2026-06-01 00:00:00');
        $this->removedMembership($stateEnded, '2026-06-01 00:00:00', '2027-01-01 12:04:00', $update);

        // No state at all.
        $noState = $this->makeAccount();
        $this->removedMembership($noState, '2026-06-01 00:00:00', '2027-01-01 12:04:00', $update);

        $summary = new RosterUpdateStats($update)->summary();

        $this->assertSame(7, $summary['removed_from_roster']);
        $this->assertSame(3, $summary['home_members_removed']);
        $this->assertSame(2, $summary['visiting_and_transferring_removed']);

        // The two accounts with no home or V/T state log a warning each.
        Log::shouldHaveReceived('warning')
            ->withArgs(fn (string $message) => str_contains($message, 'no home or visiting/transferring state'))
            ->twice();
    }

    #[Test]
    public function it_reports_the_roster_size_before_and_after_removal(): void
    {
        $update = $this->makeUpdate('2027-01-01 12:00:00', '2027-01-01 12:05:00');

        // On the roster before and after the update.
        $stayed = $this->makeAccount();
        $this->state($stayed, 'DIVISION');
        $this->rosterMembership($stayed, '2026-06-01 00:00:00');

        // Removed by this update: on the roster before, not after.
        $removed = $this->makeAccount();
        $this->state($removed, 'DIVISION');
        $this->removedMembership($removed, '2026-06-01 00:00:00', '2027-01-01 12:04:00', $update);

        // Removed after the update finished: on the roster before and after.
        $removedLater = $this->makeAccount();
        $this->state($removedLater, 'DIVISION');
        $this->removedMembership($removedLater, '2026-06-01 00:00:00', '2027-01-02 00:00:00');

        // Joined the roster after the update finished: counted in neither.
        $joinedLater = $this->makeAccount();
        $this->state($joinedLater, 'DIVISION');
        $this->rosterMembership($joinedLater, '2027-02-01 00:00:00');

        // Removed before the update ran: counted in neither.
        $removedEarlier = $this->makeAccount();
        $this->state($removedEarlier, 'DIVISION');
        $this->removedMembership($removedEarlier, '2026-01-01 00:00:00', '2026-12-01 00:00:00');

        // Removed earlier, then re-added before the update: counted once in both.
        $returned = $this->makeAccount();
        $this->state($returned, 'DIVISION');
        $this->removedMembership($returned, '2026-01-01 00:00:00', '2026-06-01 00:00:00');
        $this->rosterMembership($returned, '2026-12-15 00:00:00');

        $summary = new RosterUpdateStats($update)->summary();

        $this->assertSame(1, $summary['removed_from_roster']);
        $this->assertSame(3, $summary['roster_size_after_removal']);
        $this->assertSame(4, $summary['roster_size_before_removal']);
    }

    #[Test]
    public function it_counts_waiting_list_inactivity_removals_made_by_the_update(): void
    {
        $update = $this->makeUpdate('2027-01-01 12:00:00', '2027-01-01 12:05:00');
        // A later update closes the window of the first update.
        $this->makeUpdate('2027-04-01 12:00:00', '2027-04-01 12:05:00');

        $listA = $this->makeWaitingList('Roster Test A');
        $listB = $this->makeWaitingList('Roster Test B');
        $account = $this->makeAccount();

        // Inside the window: exactly at the start and inside it.
        $this->waitingListRemoval($listA, $account, '2027-01-01 12:00:00');
        $this->waitingListRemoval($listA, $account, '2027-01-01 12:04:00');
        $this->waitingListRemoval($listB, $account, '2027-03-31 12:00:00');

        // Before the window.
        $this->waitingListRemoval($listA, $account, '2027-01-01 11:59:59');

        // Exactly when the next update started: belongs to the next update.
        $this->waitingListRemoval($listA, $account, '2027-04-01 12:00:00');

        // Inside the window, but not an inactivity removal.
        $this->waitingListRemoval($listA, $account, '2027-01-01 12:05:00', RemovalReason::Request);

        $summary = new RosterUpdateStats($update)->summary();

        $this->assertSame([
            $listA->id => 2,
            $listB->id => 1,
        ], $summary['removed_from_waiting_lists']);
    }

    #[Test]
    public function it_lists_all_atc_waiting_lists_with_zero_when_nothing_was_removed(): void
    {
        $update = $this->makeUpdate('2027-01-01 12:00:00', '2027-01-01 12:05:00');

        $atcListA = $this->makeWaitingList('Zero Test ATC A');
        $atcListB = $this->makeWaitingList('Zero Test ATC B');
        $pilotList = $this->makeWaitingList('Zero Test Pilot', WaitingList::PILOT_DEPARTMENT);

        // A removal outside the window does not count.
        $this->waitingListRemoval($atcListA, $this->makeAccount(), '2026-12-31 23:59:59');

        $removals = new RosterUpdateStats($update)->summary()['removed_from_waiting_lists'];

        $this->assertNotEmpty($removals);
        $this->assertSame(0, $removals[$atcListA->id]);
        $this->assertSame(0, $removals[$atcListB->id]);
        $this->assertArrayNotHasKey($pilotList->id, $removals);
        $this->assertSame([], array_filter($removals), 'Every waiting list should show zero.');
    }

    #[Test]
    public function it_counts_the_roster_size_at_any_point_in_time(): void
    {
        $update = $this->makeUpdate('2027-01-01 12:00:00', '2027-01-01 12:05:00');

        // On the roster from January to September 2026.
        $endedInSeptember = $this->makeAccount();
        $this->removedMembership($endedInSeptember, '2026-01-01 00:00:00', '2026-09-01 00:00:00');

        // On the roster from June 2026, still open.
        $joinedInJune = $this->makeAccount();
        $this->rosterMembership($joinedInJune, '2026-06-01 00:00:00');

        // On the roster from October 2026, still open.
        $joinedInOctober = $this->makeAccount();
        $this->rosterMembership($joinedInOctober, '2026-10-01 00:00:00');

        // Removed in 2025.
        $removedIn2025 = $this->makeAccount();
        $this->removedMembership($removedIn2025, '2024-01-01 00:00:00', '2025-01-01 00:00:00');

        $stats = new RosterUpdateStats($update);

        $this->assertSame(1, $stats->rosterSizeAt(Carbon::parse('2026-03-01 00:00:00')));
        $this->assertSame(1, $stats->rosterSizeAt(Carbon::parse('2026-09-01 00:00:00')));
        $this->assertSame(2, $stats->rosterSizeAt(Carbon::parse('2026-10-01 00:00:00')));
        $this->assertSame(0, $stats->rosterSizeAt(Carbon::parse('2025-06-01 00:00:00')));
    }

    private function makeUpdate(string $createdAt, string $updatedAt, string $periodStart = '2026-01-01 00:00:00', string $periodEnd = '2026-12-31 23:59:59'): RosterUpdate
    {
        $update = RosterUpdate::create([
            'period_start' => Carbon::parse($periodStart),
            'period_end' => Carbon::parse($periodEnd),
            'data' => [],
        ]);

        DB::table('roster_updates')->where('id', $update->getKey())->update([
            'created_at' => $createdAt,
            'updated_at' => $updatedAt,
        ]);

        return $update->fresh();
    }

    private function makeAccount(): Account
    {
        return Account::factory()->createQuietly();
    }

    private function makeWaitingList(string $name, string $department = WaitingList::ATC_DEPARTMENT): WaitingList
    {
        return WaitingList::factory()->createQuietly([
            'name' => $name,
            'department' => $department,
            'requires_roster_membership' => true,
        ]);
    }

    private function state(Account $account, string $code, ?string $startAt = '2024-01-01 00:00:00', ?string $endAt = null): void
    {
        DB::table('mship_account_state')->insert([
            'account_id' => $account->id,
            'state_id' => $this->stateIds[$code],
            'region' => 'EUR',
            'division' => 'GBR',
            'start_at' => $startAt,
            'end_at' => $endAt,
        ]);
    }

    private function rosterMembership(Account $account, string $joinedAt): void
    {
        DB::table('roster')->insert([
            'account_id' => $account->id,
            'created_at' => $joinedAt,
            'updated_at' => $joinedAt,
            'restriction_note_id' => null,
        ]);
    }

    private function removedMembership(Account $account, string $joinedAt, string $removedAt, ?RosterUpdate $update = null): void
    {
        DB::table('roster_history')->insert([
            'account_id' => $account->id,
            'original_created_at' => $joinedAt,
            'original_updated_at' => $joinedAt,
            'removed_by' => null,
            'roster_update_id' => $update?->getKey(),
            'created_at' => $removedAt,
            'updated_at' => $removedAt,
        ]);
    }

    private function waitingListRemoval(WaitingList $waitingList, Account $account, string $removedAt, RemovalReason $reason = RemovalReason::Inactivity): void
    {
        DB::table('training_waiting_list_account')->insert([
            'list_id' => $waitingList->id,
            'account_id' => $account->id,
            'added_by' => null,
            'notes' => '',
            'created_at' => '2025-01-01 00:00:00',
            'updated_at' => $removedAt,
            'deleted_at' => $removedAt,
            'removal_type' => $reason->value,
        ]);
    }
}
