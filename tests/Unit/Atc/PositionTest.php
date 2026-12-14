<?php

namespace Tests\Unit\Atc;

use App\Models\Atc\Position;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Tests\TestCase;

class PositionTest extends TestCase
{
    use DatabaseTransactions;

    public function test_temporarily_endorsable_and_virtual_positions(): void
    {
        // test detects as temporarily endorsable
        $position = Position::factory()->create([
            'temporarily_endorsable' => true,
        ]);

        $result = $position->isTemporarilyEndorsable();

        $this->assertTrue($result);

        // test defaults to not temporarily endorsable
        $position = Position::factory()->create();

        $result = $position->isTemporarilyEndorsable();

        $this->assertFalse($result);

        // test retrieves only temporarily endorsable
        $position = Position::factory()->temporarilyEndorsable()->create();

        $nonEndorsablePosition = Position::factory()->create([
            'temporarily_endorsable' => false,
        ]);

        $result = Position::temporarilyEndorsable()->get();

        $this->assertTrue($result->contains($position));

        $this->assertFalse($result->contains($nonEndorsablePosition));

        // test retrieves only virtual positions
        $virtualPosition = Position::factory()->create([
            'virtual' => true,
        ]);

        $realPosition = Position::factory()->create();

        $result = Position::virtual()->get();

        $this->assertTrue($result->contains($virtualPosition));
        $this->assertFalse($result->contains($realPosition));
    }
}
