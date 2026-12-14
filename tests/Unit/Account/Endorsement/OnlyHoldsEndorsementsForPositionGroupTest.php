<?php

namespace Tests\Unit\Account\Endorsement;

use App\Models\Atc\Position;
use App\Models\Atc\PositionGroup;
use App\Models\Mship\Account;
use App\Models\Mship\Account\Endorsement;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

class OnlyHoldsEndorsementsForPositionGroupTest extends TestCase
{
    #[Test]
    public function it_determines_whether_an_account_only_holds_endorsements_for_the_position_group(): void
    {
        $positionGroup = $this->makePositionGroup();
        $positionInGroup = Position::factory()->create();
        $positionGroup->positions()->attach($positionInGroup->id);
        $positionOutsideGroup = Position::factory()->create();

        $account = $this->endorse(Account::factory()->createQuietly(), Position::class, $positionInGroup->id);
        $this->assertTrue($account->onlyHoldsEndorsementsForPositionGroup($positionGroup), 'A position within the group counts as an endorsement for the group');

        $this->assertFalse(Account::factory()->createQuietly()->onlyHoldsEndorsementsForPositionGroup($positionGroup), 'No active endorsements');

        $account = $this->endorse(Account::factory()->createQuietly(), PositionGroup::class, $positionGroup->id, now()->subDay());
        $this->assertFalse($account->onlyHoldsEndorsementsForPositionGroup($positionGroup), 'Only endorsement has expired');

        $account = $this->endorse(Account::factory()->createQuietly(), Position::class, $positionOutsideGroup->id);
        $this->assertFalse($account->onlyHoldsEndorsementsForPositionGroup($positionGroup), 'Position outside the group');
    }

    private function makePositionGroup(): PositionGroup
    {
        return PositionGroup::factory()->create(['name' => PositionGroup::SHANWICK_POSITION_GROUP]);
    }

    private function endorse(Account $account, string $endorsableType, int $endorsableId, mixed $expiresAt = null): Account
    {
        Endorsement::createQuietly([
            'account_id' => $account->id,
            'endorsable_type' => $endorsableType,
            'endorsable_id' => $endorsableId,
            'expires_at' => $expiresAt,
        ]);

        return $account->fresh();
    }
}
