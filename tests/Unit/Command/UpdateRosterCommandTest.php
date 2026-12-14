<?php

declare(strict_types=1);

namespace Tests\Unit\Command;

use App\Models\Atc\Position;
use App\Models\Atc\PositionGroup;
use App\Models\Mship\Account;
use App\Models\Mship\Account\Endorsement;
use App\Models\Mship\Qualification;
use App\Models\Mship\State;
use App\Models\NetworkData\Atc;
use App\Models\Roster;
use App\Models\Training\WaitingList;
use App\Notifications\Roster\RemovedFromRoster;
use Carbon\CarbonInterface;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Notification;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

class UpdateRosterCommandTest extends TestCase
{
    /** @var array<string, PositionGroup> */
    private array $positionGroups = [];

    protected function setUp(): void
    {
        parent::setUp();

        Http::fake();
    }

    #[Test]
    public function it_applies_the_shanwick_visitor_exemption(): void
    {
        // Visitor who only holds the Shanwick endorsement: kept
        $shanwickOnlyVisitor = $this->makeController('VISITING');
        $this->giveGroupEndorsement($shanwickOnlyVisitor, PositionGroup::SHANWICK_POSITION_GROUP);

        // Visitor endorsed on a position in the Shanwick group: kept
        $shanwickPositionVisitor = $this->makeController('VISITING');
        $position = Position::factory()->create();
        $this->positionGroup(PositionGroup::SHANWICK_POSITION_GROUP)->positions()->attach($position->id);

        Endorsement::createQuietly([
            'account_id' => $shanwickPositionVisitor->id,
            'endorsable_type' => Position::class,
            'endorsable_id' => $position->id,
        ]);

        // Visitor with endorsements beyond Shanwick: removed
        $beyondShanwickVisitor = $this->makeController('VISITING');
        $this->giveGroupEndorsement($beyondShanwickVisitor, PositionGroup::SHANWICK_POSITION_GROUP);
        $this->giveGroupEndorsement($beyondShanwickVisitor, 'Heathrow');

        // Home member who only holds the Shanwick endorsement: removed
        $shanwickOnlyHomeMember = $this->makeController('DIVISION');
        $this->giveGroupEndorsement($shanwickOnlyHomeMember, PositionGroup::SHANWICK_POSITION_GROUP);

        // Visitor without endorsements on a roster membership waiting list: removed from roster and list
        $nonShanwickVisitor = $this->makeController('VISITING');
        $nonShanwickWaitingListAccountId = $this->addToRosterMembershipWaitingList($nonShanwickVisitor);

        // Shanwick-only visitor on a roster membership waiting list: kept on the list
        $shanwickWaitingListVisitor = $this->makeController('VISITING');
        $this->giveGroupEndorsement($shanwickWaitingListVisitor, PositionGroup::SHANWICK_POSITION_GROUP);
        $shanwickWaitingListAccountId = $this->addToRosterMembershipWaitingList($shanwickWaitingListVisitor);

        $this->runRosterUpdate();

        $this->assertDatabaseHas('roster', ['account_id' => $shanwickOnlyVisitor->id]);
        $this->assertDatabaseMissing('roster_history', ['account_id' => $shanwickOnlyVisitor->id]);
        Notification::assertNotSentTo($shanwickOnlyVisitor, RemovedFromRoster::class);

        $this->assertDatabaseHas('roster', ['account_id' => $shanwickPositionVisitor->id]);

        $this->assertDatabaseMissing('roster', ['account_id' => $beyondShanwickVisitor->id]);
        $this->assertDatabaseHas('roster_history', ['account_id' => $beyondShanwickVisitor->id]);
        Notification::assertSentTo($beyondShanwickVisitor, RemovedFromRoster::class);

        $this->assertDatabaseMissing('roster', ['account_id' => $shanwickOnlyHomeMember->id]);
        $this->assertDatabaseHas('roster_history', ['account_id' => $shanwickOnlyHomeMember->id]);

        $this->assertDatabaseMissing('roster', ['account_id' => $nonShanwickVisitor->id]);
        $this->assertDatabaseHas('roster_history', ['account_id' => $nonShanwickVisitor->id]);
        $this->assertSoftDeleted('training_waiting_list_account', ['id' => $nonShanwickWaitingListAccountId]);

        $this->assertDatabaseHas('training_waiting_list_account', [
            'id' => $shanwickWaitingListAccountId,
            'deleted_at' => null,
        ]);
    }

    #[Test]
    public function it_logs_a_warning_when_the_shanwick_position_group_is_missing(): void
    {
        Log::spy();

        $account = $this->makeController('VISITING');

        $this->runRosterUpdate();

        Log::shouldHaveReceived('warning')
            ->withArgs(fn (string $message) => str_contains($message, 'position group not found'))
            ->once();

        // Without the exemption the visitor falls back to the normal removal rules.
        $this->assertDatabaseMissing('roster', ['account_id' => $account->id]);
    }

    #[Test]
    public function it_applies_the_hours_requirement_without_adding_controllers(): void
    {
        // Eligible controller not already on the roster: not added
        $notOnRoster = Account::factory()->create();
        $notOnRoster->addState(State::findByCode('DIVISION'));
        $this->giveControllingHours($notOnRoster);

        // Controller removed from the roster: not re-added
        $removed = $this->makeController('DIVISION');
        $this->giveControllingHours($removed);

        Roster::withoutGlobalScopes()->where('account_id', $removed->id)->first()->remove();

        $this->assertDatabaseMissing('roster', ['account_id' => $removed->id]);

        // Newly qualified S1 who has not met the hours requirement: kept
        $newS1 = $this->makeController('DIVISION');
        $this->giveS1Qualification($newS1, now()->subMonth());

        // S1 past their first full quarter without the hours: removed
        $oldS1 = $this->makeController('DIVISION');
        $this->giveS1Qualification($oldS1, now()->subMonths(4));

        // A manually removed controller who still meets the hours requirement is not on the roster, so they should no longer count as a roster member for waiting lists.
        $ineligible = Account::factory()->create();
        $ineligible->addState(State::findByCode('DIVISION'));
        $this->giveControllingHours($ineligible);
        $waitingListAccountId = $this->addToRosterMembershipWaitingList($ineligible);

        $this->runRosterUpdate();

        $this->assertDatabaseMissing('roster', ['account_id' => $notOnRoster->id]);

        $this->assertDatabaseMissing('roster', ['account_id' => $removed->id]);

        $this->assertDatabaseHas('roster', ['account_id' => $newS1->id]);
        Notification::assertNotSentTo($newS1, RemovedFromRoster::class);

        $this->assertDatabaseMissing('roster', ['account_id' => $oldS1->id]);
        Notification::assertSentTo($oldS1, RemovedFromRoster::class);

        $this->assertSoftDeleted('training_waiting_list_account', ['id' => $waitingListAccountId]);
    }

    private function makeController(string $state): Account
    {
        $account = Account::factory()->create();
        $account->addState(State::findByCode($state));

        Roster::create(['account_id' => $account->id]);

        return $account->fresh();
    }

    private function giveS1Qualification(Account $account, CarbonInterface $createdAt): void
    {
        $qualification = Qualification::code('S1')->firstOrFail();

        $account->qualifications()->attach($qualification->id);

        DB::table('mship_account_qualification')
            ->where('account_id', $account->id)
            ->where('qualification_id', $qualification->id)
            ->update(['created_at' => $createdAt]);
    }

    private function giveControllingHours(Account $account): void
    {
        factory(Atc::class)->states('offline')->create([
            'account_id' => $account->id,
            'callsign' => 'EGKK_TWR',
            'connected_at' => now()->subHours(4),
            'disconnected_at' => now()->subHours(1),
            'minutes_online' => 240,
        ]);
    }

    private function positionGroup(string $name): PositionGroup
    {
        return $this->positionGroups[$name] ??= PositionGroup::factory()->create(['name' => $name]);
    }

    private function giveGroupEndorsement(Account $account, string $positionGroupName): Endorsement
    {
        return Endorsement::createQuietly([
            'account_id' => $account->id,
            'endorsable_type' => PositionGroup::class,
            'endorsable_id' => $this->positionGroup($positionGroupName)->id,
        ]);
    }

    private function addToRosterMembershipWaitingList(Account $account): int
    {
        $waitingList = WaitingList::factory()->create([
            'department' => WaitingList::ATC_DEPARTMENT,
            'requires_roster_membership' => true,
        ]);

        return DB::table('training_waiting_list_account')->insertGetId([
            'list_id' => $waitingList->id,
            'account_id' => $account->id,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    private function runRosterUpdate(): void
    {
        Artisan::call('roster:update', [
            'fromDate' => now()->subMonths(3)->toDateString(),
            'toDate' => now()->toDateString(),
        ]);
    }
}
