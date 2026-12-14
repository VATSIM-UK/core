<?php

namespace Tests\Unit\Atc;

use App\Models\Atc\PositionGroup;
use App\Models\Mship\Account;
use App\Models\Mship\Account\Endorsement;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Tests\TestCase;

class PositionGroupTest extends TestCase
{
    use DatabaseTransactions;

    public function test_detects_unassigned_position_groups_for_account(): void
    {
        // test detects account assigned endorsement for group
        $account = Account::factory()->create();
        $positionGroup = PositionGroup::factory()->create();
        Endorsement::factory()->create([
            'account_id' => $account->id,
            'endorsable_type' => PositionGroup::class,
            'endorsable_id' => $positionGroup->id,
        ]);

        $result = $positionGroup->unassignedFor($account);

        $this->assertFalse($result->contains($positionGroup));

        // test detects account not assigned endorsement for group
        $account = Account::factory()->create();
        $positionGroup = PositionGroup::factory()->create();
        $otherPositionGroup = PositionGroup::factory()->create();

        Endorsement::factory()->create([
            'account_id' => $account->id,
            'endorsable_type' => PositionGroup::class,
            'endorsable_id' => $otherPositionGroup->id,
        ]);

        $result = $positionGroup->unassignedFor($account);

        $this->assertTrue($result->contains($positionGroup));
        $this->assertFalse($result->contains($otherPositionGroup));

        // test detects as not assigned when solo endorsement expired
        $account = Account::factory()->create();
        $positionGroup = PositionGroup::factory()->create();
        $otherPositionGroup = PositionGroup::factory()->create();

        Endorsement::factory()->create([
            'account_id' => $account->id,
            'endorsable_type' => PositionGroup::class,
            'endorsable_id' => $otherPositionGroup->id,
            'expires_at' => now()->subDay(),
        ]);

        $result = $positionGroup->unassignedFor($account);

        $this->assertTrue($result->contains($positionGroup));
        $this->assertTrue($result->contains($otherPositionGroup));

        // test detects when active solo endorsement assigned
        $account = Account::factory()->create();
        $positionGroup = PositionGroup::factory()->create();
        $otherPositionGroup = PositionGroup::factory()->create();

        Endorsement::factory()->create([
            'account_id' => $account->id,
            'endorsable_type' => PositionGroup::class,
            'endorsable_id' => $otherPositionGroup->id,
            'expires_at' => now()->addDay(),
        ]);

        $result = $positionGroup->unassignedFor($account);

        $this->assertTrue($result->contains($positionGroup));
        $this->assertFalse($result->contains($otherPositionGroup));
    }
}
