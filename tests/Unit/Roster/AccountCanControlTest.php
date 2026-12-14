<?php

namespace Tests\Unit\Roster;

use App\Models\Atc\Position;
use App\Models\Atc\PositionGroup;
use App\Models\Mship\Account;
use App\Models\Mship\Account\Endorsement;
use App\Models\Mship\Qualification;
use App\Models\Mship\State;
use App\Models\Roster;
use Illuminate\Support\Facades\Event;
use Tests\TestCase;

class AccountCanControlTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        Event::fake();
    }

    private function rosterFor(?string $rating, ?string $state): Roster
    {
        $account = Account::factory()->create();

        if ($rating) {
            $account->addQualification(Qualification::code($rating)->first());
        }

        if ($state) {
            $account->addState(State::findByCode($state));
        }

        return Roster::create([
            'account_id' => $account->id,
        ]);
    }

    private function endorse(Roster $roster, string $endorsableType, int $endorsableId, array $attributes = []): void
    {
        Endorsement::create(array_merge([
            'account_id' => $roster->account_id,
            'endorsable_type' => $endorsableType,
            'endorsable_id' => $endorsableId,
            'created_by' => $this->privacc->id,
        ], $attributes));
    }

    public function test_detects_cannot_control_based_on_state_and_rating()
    {
        $position = Position::factory()->create([
            'type' => Position::TYPE_TOWER,
        ]);

        // Home member without the rating
        $this->assertFalse($this->rosterFor('S1', 'DIVISION')->accountCanControl($position));

        // Rated visiting/transferring members without an endorsement
        $this->assertFalse($this->rosterFor('S2', 'VISITING')->accountCanControl($position));
        $this->assertFalse($this->rosterFor('S2', 'TRANSFERRING')->accountCanControl($position));

        // Rated region/international members
        $this->assertFalse($this->rosterFor('S2', 'REGION')->accountCanControl($position));
        $this->assertFalse($this->rosterFor('S2', 'INTERNATIONAL')->accountCanControl($position));
    }

    public function test_detects_can_control_based_on_rating_and_endorsement()
    {
        $qualification = Qualification::code('S2')->first();

        $position = Position::factory()->create([
            'type' => Position::TYPE_TOWER,
        ]);

        // Rated home member
        $this->assertTrue($this->rosterFor('S2', 'DIVISION')->accountCanControl($position));

        // Rated visiting/transferring members endorsed to the qualification
        foreach (['VISITING', 'TRANSFERRING'] as $state) {
            $roster = $this->rosterFor('S2', $state);
            $this->endorse($roster, Qualification::class, $qualification->id);

            $this->assertTrue($roster->accountCanControl($position), $state);
        }
    }

    public function test_detects_control_of_positions_in_position_groups()
    {
        // Position in multiple position groups, endorsed on one of them
        $position = Position::factory()->create();

        $positionGroup1 = PositionGroup::factory()->create();
        $positionGroup2 = PositionGroup::factory()->create(['id' => $positionGroup1->id + 1]);
        $positionGroup1->positions()->attach($position);
        $positionGroup2->positions()->attach($position);

        $roster = $this->rosterFor('OBS', null);
        $this->endorse($roster, PositionGroup::class, $positionGroup2->id);

        $this->assertTrue($roster->accountCanControl($position));

        // Endorsed on the position group
        $position = Position::factory()->create();
        $positionGroup = PositionGroup::factory()->create();
        $positionGroup->positions()->attach($position);

        $roster = $this->rosterFor('OBS', null);
        $this->endorse($roster, PositionGroup::class, $positionGroup->id);

        $this->assertTrue($roster->accountCanControl($position));

        // Not endorsed on the position group, even if rated
        $position = Position::factory()->create(['type' => Position::TYPE_TOWER]);
        $positionGroup = PositionGroup::factory()->create();
        $positionGroup->positions()->attach($position);

        $this->assertFalse($this->rosterFor('S2', 'DIVISION')->accountCanControl($position));
        $this->assertFalse($this->rosterFor('S2', 'VISITING')->accountCanControl($position));
        $this->assertFalse($this->rosterFor('S2', 'TRANSFERRING')->accountCanControl($position));

        // Not endorsed, but the rating exceeds the group's maximum qualification
        $position = Position::factory()->create([
            'type' => Position::TYPE_TOWER,
        ]);

        $positionGroup = PositionGroup::factory()->create(['maximum_atc_qualification_id' => Qualification::code('S1')->first()->id]);
        $positionGroup->positions()->attach($position);

        $this->assertTrue($this->rosterFor('S2', 'DIVISION')->accountCanControl($position));
    }

    public function test_detects_control_with_solo_and_direct_position_endorsements()
    {
        // approach exceeds the 'S2' requirements' VATSIM attribute.
        $position = Position::factory()->create([
            'type' => Position::TYPE_APPROACH,
            'temporarily_endorsable' => true,
        ]);

        // Active solo endorsement
        $roster = $this->rosterFor('S2', null);
        $this->endorse($roster, Position::class, $position->id, ['expires_at' => now()->addDays(1)]);

        $this->assertTrue($roster->accountCanControl($position));

        // Expired solo endorsement
        $roster = $this->rosterFor('S2', 'DIVISION');
        $this->endorse($roster, Position::class, $position->id, ['expires_at' => now()->subDays(1)]);

        $this->assertFalse($roster->accountCanControl($position));

        // Direct endorsement without expiry
        $position = Position::factory()->create();

        $roster = $this->rosterFor('OBS', null);
        $this->endorse($roster, Position::class, $position->id);

        $this->assertTrue($roster->accountCanControl($position));
    }
}
