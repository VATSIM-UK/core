<?php

declare(strict_types=1);

namespace Tests\Unit\Support;

use App\Models\Mship\Account;
use App\Support\MemberDisplayName;
use Tests\TestCase;

class MemberDisplayNameTest extends TestCase
{
    public function test_it_abbreviates_member_names(): void
    {
        // test it abbreviates to preferred first name and last initial
        $account = Account::factory()->make(['name_first' => 'Alexander', 'name_last' => 'Smith']);

        $this->assertSame('Alexander S.', MemberDisplayName::abbreviated($account));

        // test it prefers the nickname over the first name
        $account = Account::factory()->make(['name_first' => 'Alexander', 'name_last' => 'Smith', 'nickname' => 'Alex']);

        $this->assertSame('Alex S.', MemberDisplayName::abbreviated($account));

        // test it appends the cid
        $account = Account::factory()->make(['id' => 1234567, 'name_first' => 'Alex', 'name_last' => 'Smith']);

        $this->assertSame('Alex S. (1234567)', MemberDisplayName::abbreviatedWithCid($account));
    }
}
