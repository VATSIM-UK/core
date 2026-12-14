<?php

namespace Tests\Unit\Roster;

use App\Jobs\Mship\SyncToDiscord;
use App\Models\Mship\Account;
use App\Models\Roster;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\Queue;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

class RosterObserverTest extends TestCase
{
    use DatabaseTransactions;

    protected function setUp(): void
    {
        parent::setUp();

        config(['services.discord.token' => null]);
    }

    #[Test]
    public function it_dispatches_sync_to_discord_on_roster_changes_for_linked_accounts(): void
    {
        // No Discord account: nothing dispatched
        Queue::fake();

        Roster::create(['account_id' => Account::factory()->create()->id]);

        Queue::assertNotPushed(SyncToDiscord::class);

        // Created
        Queue::fake();

        $account = Account::factory()->create();
        $account->discord_id = 1234;
        $account->saveQuietly();

        $roster = Roster::create(['account_id' => $account->id]);

        Queue::assertPushed(SyncToDiscord::class, 1);

        // Deleted
        Queue::fake();

        $roster->delete();

        Queue::assertPushed(SyncToDiscord::class, 1);
    }
}
