<?php

namespace Tests\Unit\Endorsements;

use App\Models\Atc\PositionGroup;
use App\Models\Atc\PositionGroupCondition;
use App\Models\NetworkData\Atc;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\Cache;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

class PositionGroupModelTest extends TestCase
{
    use DatabaseTransactions;

    private $positionGroup;

    protected function setUp(): void
    {
        parent::setUp();

        $this->positionGroup = factory(PositionGroup::class)->create();
    }

    #[Test]
    public function it_reports_conditions_met_only_when_network_data_is_present_for_single_airfield()
    {
        $this->createMockCondition();

        // network data not present for the specified position
        $this->assertFalse($this->positionGroup->fresh()->conditionsMetForUser($this->user));

        Cache::flush();

        // create the network data
        factory(Atc::class)->create([
            'account_id' => $this->user->id,
            'callsign' => 'EGKK_TWR',
            'minutes_online' => 60,
        ]);

        $this->assertTrue($this->positionGroup->fresh()->conditionsMetForUser($this->user));
    }

    #[Test]
    public function it_reports_conditions_met_for_multiple_airfields_only_when_the_required_time_is_met()
    {
        $this->createMockCondition(['EGKK_%', 'EGLL_%'], PositionGroupCondition::TYPE_SUM_OF_AIRFIELDS);

        // create the network data
        factory(Atc::class)->create([
            'account_id' => $this->user->id,
            'callsign' => 'EGKK_TWR',
            'minutes_online' => 10,
        ]);
        factory(Atc::class)->create([
            'account_id' => $this->user->id,
            'callsign' => 'EGLL_S_TWR',
            'minutes_online' => 10,
        ]);

        $this->assertFalse($this->positionGroup->fresh()->conditionsMetForUser($this->user));

        Cache::flush();

        factory(Atc::class)->create([
            'account_id' => $this->user->id,
            'callsign' => 'EGKK_TWR',
            'minutes_online' => 20,
        ]);
        factory(Atc::class)->create([
            'account_id' => $this->user->id,
            'callsign' => 'EGLL_S_TWR',
            'minutes_online' => 20,
        ]);

        // should return true as it sums up to the 60 mins required in the mock condition.
        $this->assertTrue($this->positionGroup->fresh()->conditionsMetForUser($this->user));
    }

    #[Test]
    public function it_should_return_value_from_cache_during_condition_test()
    {
        $this->createMockCondition();

        Cache::shouldReceive('has')
            ->once()
            ->andReturn(true);

        Cache::shouldReceive('get')
            ->once()
            ->andReturn(true);

        // true assertion based upon the return value of the mocked cache facade above.
        $this->assertTrue($this->positionGroup->fresh()->conditionsMetForUser($this->user));
    }

    private function createMockCondition($positions = ['EGKK_%'], $type = PositionGroupCondition::TYPE_ON_SINGLE_AIRFIELD)
    {
        // create condition requiring an hour on a EGKK_TWR
        return factory(PositionGroupCondition::class)->create(
            [
                'position_group_id' => $this->positionGroup->id,
                'required_hours' => 1,
                'within_months' => null,
                'type' => $type,
                'positions' => $positions,
            ]
        );
    }
}
