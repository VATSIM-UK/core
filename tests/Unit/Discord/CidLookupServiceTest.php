<?php

declare(strict_types=1);

namespace Tests\Unit\Discord;

use App\Models\Mship\Account;
use App\Services\Discord\CidLookupService;
use App\Services\Discord\CidLookupStatus;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

class CidLookupServiceTest extends TestCase
{
    #[Test]
    public function it_looks_up_discord_ids_by_cid()
    {
        $service = new CidLookupService;

        // Non-positive CID
        $result = $service->lookup(0);
        $this->assertSame(CidLookupStatus::Invalid, $result->status);
        $this->assertNull($result->discordId);

        // AccountFactory only generates ids in 100_000..9_999_999, so this is guaranteed unused.
        $result = $service->lookup(999999999);
        $this->assertSame(CidLookupStatus::NotFound, $result->status);
        $this->assertNull($result->discordId);

        // Account without a Discord id
        $account = Account::factory()->createQuietly(['discord_id' => null]);
        $result = $service->lookup($account->id);
        $this->assertSame(CidLookupStatus::NotLinked, $result->status);
        $this->assertNull($result->discordId);

        // Linked account
        $account = Account::factory()->createQuietly(['discord_id' => 555444333]);
        $result = $service->lookup($account->id);
        $this->assertSame(CidLookupStatus::Found, $result->status);
        $this->assertSame('555444333', $result->discordId);
    }
}
