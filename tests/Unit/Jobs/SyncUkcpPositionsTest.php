<?php

declare(strict_types=1);

namespace Tests\Unit\Jobs;

use App\Jobs\SyncUkcpPositions;
use App\Libraries\UKCP;
use App\Models\Atc\Position;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Collection;
use Mockery\MockInterface;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

class SyncUkcpPositionsTest extends TestCase
{
    use DatabaseTransactions;

    private function buildUkcpPosition(int $id, string $callsign, float $frequency, ?string $description = null): object
    {
        return (object) [
            'id' => $id,
            'callsign' => $callsign,
            'frequency' => $frequency,
            'description' => $description,
        ];
    }

    private function buildUkcpV2Position(int $id, string $callsign, float $frequency, array $topDown): object
    {
        return (object) [
            'id' => $id,
            'callsign' => $callsign,
            'frequency' => $frequency,
            'top_down' => $topDown,
        ];
    }

    private function mockUkcp(Collection $positions, ?Collection $v2Positions = null): void
    {
        $this->mock(UKCP::class, function (MockInterface $mock) use ($positions, $v2Positions) {
            $mock->shouldReceive('getAllControllerPositions')
                ->once()
                ->andReturn($positions);

            $mock->shouldReceive('getControllerPositionsV2Dependency')
                ->once()
                ->andReturn($v2Positions ?? new Collection);
        });
    }

    #[Test]
    public function it_creates_new_positions_from_ukcp_data(): void
    {
        $this->mockUkcp(new Collection([
            $this->buildUkcpPosition(1, 'EGBB_APP', 123.950, 'Birmingham Approach'),
            $this->buildUkcpPosition(2, 'EGBB_DEL', 121.920),
            $this->buildUkcpPosition(3, 'EGPH_TWR', 118.700, null),
            $this->buildUkcpPosition(4, 'EGPH_GND', 121.750),
            $this->buildUkcpPosition(5, 'LON_C_CTR', 127.100),
            $this->buildUkcpPosition(6, 'EGBB_ATIS', 136.025),
        ]));

        (new SyncUkcpPositions)->handle(app(UKCP::class));

        $this->assertDatabaseHas('positions', [
            'callsign' => 'EGBB_APP',
            'frequency' => 123.950,
            'name' => 'Birmingham Approach',
            'type' => Position::TYPE_APPROACH,
            'ukcp_position_id' => 1,
            'virtual' => false,
            'temporarily_endorsable' => false,
        ]);

        // Callsign is used as the name when the description is null
        $this->assertDatabaseHas('positions', ['callsign' => 'EGPH_TWR', 'name' => 'EGPH_TWR']);

        // Type is inferred from the callsign suffix
        $this->assertDatabaseHas('positions', ['callsign' => 'EGBB_DEL', 'type' => Position::TYPE_DELIVERY]);
        $this->assertDatabaseHas('positions', ['callsign' => 'EGPH_TWR', 'type' => Position::TYPE_TOWER]);
        $this->assertDatabaseHas('positions', ['callsign' => 'EGPH_GND', 'type' => Position::TYPE_GROUND]);
        $this->assertDatabaseHas('positions', ['callsign' => 'LON_C_CTR', 'type' => Position::TYPE_ENROUTE]);
        $this->assertDatabaseHas('positions', ['callsign' => 'EGBB_ATIS', 'type' => Position::TYPE_ATIS]);
    }

    #[Test]
    public function it_updates_existing_positions_frequency_and_ukcp_id(): void
    {
        $position = Position::factory()->create([
            'callsign' => 'EGBB_APP',
            'frequency' => 123.950,
            'ukcp_position_id' => null,
            'name' => 'Birmingham Approach',
            'type' => Position::TYPE_APPROACH,
        ]);

        $customised = Position::factory()->create([
            'callsign' => 'EGPH_TWR',
            'name' => 'Custom Name',
            'type' => Position::TYPE_TOWER,
            'temporarily_endorsable' => true,
            'virtual' => true,
        ]);

        $this->mockUkcp(new Collection([
            $this->buildUkcpPosition(42, 'EGBB_APP', 123.980),
            $this->buildUkcpPosition(1, 'EGPH_TWR', 118.705, 'UKCP Description'),
        ]));

        (new SyncUkcpPositions)->handle(app(UKCP::class));

        $position->refresh();

        // Frequency and ukcp_position_id updated
        $this->assertEquals(123.980, $position->frequency);
        $this->assertEquals(42, $position->ukcp_position_id);

        // Core-only fields preserved (type accessor returns string label)
        $this->assertEquals('Birmingham Approach', $position->name);
        $this->assertEquals('Approach/Radar', $position->type);

        $customised->refresh();

        $this->assertEquals('Custom Name', $customised->name);
        $this->assertEquals('Tower', $customised->type);
        $this->assertEquals(1, $customised->temporarily_endorsable);
        $this->assertTrue($customised->virtual);
    }

    #[Test]
    public function it_skips_update_when_nothing_changed(): void
    {
        $position = Position::factory()->create([
            'callsign' => 'EGBB_APP',
            'frequency' => 123.950,
            'ukcp_position_id' => 5,
        ]);

        $ukcpPositions = new Collection([
            $this->buildUkcpPosition(5, 'EGBB_APP', 123.950),
        ]);

        $this->mock(UKCP::class, function (MockInterface $mock) use ($ukcpPositions) {
            $mock->shouldReceive('getAllControllerPositions')
                ->once()
                ->andReturn($ukcpPositions);

            $mock->shouldReceive('getControllerPositionsV2Dependency')
                ->once()
                ->andReturn(new Collection);
        });

        // Capture the updated_at before the sync
        $originalUpdatedAt = $position->updated_at;

        (new SyncUkcpPositions)->handle(app(UKCP::class));

        $position->refresh();

        // Timestamps should not have changed since no columns were updated
        $this->assertEquals($originalUpdatedAt->timestamp, $position->updated_at->timestamp);
    }

    #[Test]
    public function it_soft_deletes_synced_positions_removed_from_ukcp(): void
    {
        $toRemove = Position::factory()->create([
            'callsign' => 'EGBB_APP',
            'ukcp_position_id' => 1,
            'virtual' => false,
        ]);

        $toKeep = Position::factory()->create([
            'callsign' => 'EGPH_TWR',
            'ukcp_position_id' => 2,
            'virtual' => false,
        ]);

        $coreNative = Position::factory()->create([
            'callsign' => 'EGXX_ATIS',
            'ukcp_position_id' => null,
        ]);

        $this->mockUkcp(new Collection([
            $this->buildUkcpPosition(2, 'EGPH_TWR', 118.700),
        ]));

        (new SyncUkcpPositions)->handle(app(UKCP::class));

        // Removed position is soft-deleted and its UKCP id is nulled
        $this->assertSoftDeleted($toRemove);
        $this->assertDatabaseHas('positions', [
            'id' => $toRemove->id,
            'ukcp_position_id' => null,
        ]);

        // Kept position is still active
        $this->assertNotSoftDeleted($toKeep);

        // Core-native positions (no ukcp_position_id) are never touched
        $this->assertNotSoftDeleted($coreNative);
    }

    #[Test]
    public function it_allows_ukcp_id_reuse_after_soft_delete(): void
    {
        // Simulate: UKCP had position 1 (EGBB_APP), removed from feed, then re-added as a different position
        Position::factory()->create([
            'callsign' => 'EGBB_APP',
            'ukcp_position_id' => 1,
            'virtual' => false,
        ]);

        $ukcpPositions = new Collection([
            $this->buildUkcpPosition(2, 'EGPH_TWR', 118.700),
        ]);

        $this->mock(UKCP::class, function (MockInterface $mock) use ($ukcpPositions) {
            $mock->shouldReceive('getAllControllerPositions')
                ->once()
                ->andReturn($ukcpPositions);

            $mock->shouldReceive('getControllerPositionsV2Dependency')
                ->once()
                ->andReturn(new Collection);
        });

        (new SyncUkcpPositions)->handle(app(UKCP::class));

        // Position 1 is soft-deleted with its UKCP ID nullified
        $this->assertDatabaseHas('positions', [
            'callsign' => 'EGBB_APP',
            'ukcp_position_id' => null,
        ]);

        // Now UKCP reuses ID 1 for a completely new position
        $ukcpPositions = new Collection([
            $this->buildUkcpPosition(1, 'EGKK_TWR', 118.975),
            $this->buildUkcpPosition(2, 'EGPH_TWR', 118.700),
        ]);

        $this->mock(UKCP::class, function (MockInterface $mock) use ($ukcpPositions) {
            $mock->shouldReceive('getAllControllerPositions')
                ->once()
                ->andReturn($ukcpPositions);

            $mock->shouldReceive('getControllerPositionsV2Dependency')
                ->once()
                ->andReturn(new Collection);
        });

        (new SyncUkcpPositions)->handle(app(UKCP::class));

        // The reused ID 1 should have been created without constraint violation
        $this->assertDatabaseHas('positions', [
            'callsign' => 'EGKK_TWR',
            'ukcp_position_id' => 1,
            'deleted_at' => null,
        ]);
    }

    #[Test]
    public function dry_run_mode_makes_no_database_changes(): void
    {
        Position::factory()->create([
            'callsign' => 'EGBB_APP',
            'frequency' => 123.950,
            'ukcp_position_id' => null,
        ]);

        $topDownPosition = Position::factory()->create([
            'callsign' => 'LON_S_CTR',
            'ukcp_position_id' => 3,
        ]);

        $this->mockUkcp(
            new Collection([
                $this->buildUkcpPosition(1, 'EGBB_APP', 123.980),
                $this->buildUkcpPosition(2, 'EGGP_APP', 119.850),
                $this->buildUkcpPosition(3, 'LON_S_CTR', 129.425),
            ]),
            new Collection([
                $this->buildUkcpV2Position(3, 'LON_S_CTR', 129.425, ['EGLL', 'EGKK']),
            ]),
        );

        (new SyncUkcpPositions(dryRun: true))->handle(app(UKCP::class));

        // EGBB_APP frequency NOT updated
        $this->assertDatabaseHas('positions', [
            'callsign' => 'EGBB_APP',
            'frequency' => 123.950,
        ]);

        // EGGP_APP NOT created
        $this->assertDatabaseMissing('positions', [
            'callsign' => 'EGGP_APP',
        ]);

        // top_down NOT updated
        $this->assertNull($topDownPosition->refresh()->top_down);
    }

    #[Test]
    public function it_updates_callsign_when_ukcp_renames_a_position(): void
    {
        // Core has position linked to UKCP id 1
        Position::factory()->create([
            'callsign' => 'EGBB_APP',
            'ukcp_position_id' => 1,
            'name' => 'Birmingham Approach',
            'type' => Position::TYPE_APPROACH,
        ]);

        // UKCP renames it but keeps id 1
        $ukcpPositions = new Collection([
            $this->buildUkcpPosition(1, 'EGBB_APP_2', 123.950),
        ]);

        $this->mock(UKCP::class, function (MockInterface $mock) use ($ukcpPositions) {
            $mock->shouldReceive('getAllControllerPositions')
                ->once()
                ->andReturn($ukcpPositions);

            $mock->shouldReceive('getControllerPositionsV2Dependency')
                ->once()
                ->andReturn(new Collection);
        });

        (new SyncUkcpPositions)->handle(app(UKCP::class));

        // Old callsign was updated to the new one (not soft-deleted)
        $this->assertDatabaseMissing('positions', [
            'callsign' => 'EGBB_APP',
            'deleted_at' => null,
        ]);

        // New callsign exists with same UKCP id and preserved metadata
        $this->assertDatabaseHas('positions', [
            'callsign' => 'EGBB_APP_2',
            'ukcp_position_id' => 1,
            'name' => 'Birmingham Approach',
        ]);
    }

    #[Test]
    public function it_handles_empty_api_response_gracefully(): void
    {
        Position::factory()->create([
            'callsign' => 'EGBB_APP',
            'ukcp_position_id' => 1,
        ]);

        $this->mock(UKCP::class, function (MockInterface $mock) {
            $mock->shouldReceive('getAllControllerPositions')
                ->once()
                ->andReturn(new Collection);
        });

        // Should not throw, and should not delete anything
        (new SyncUkcpPositions)->handle(app(UKCP::class));

        $this->assertDatabaseHas('positions', [
            'callsign' => 'EGBB_APP',
            'deleted_at' => null,
        ]);
    }

    #[Test]
    public function it_syncs_top_down_from_v2_endpoint(): void
    {
        $notInV2 = Position::factory()->create([
            'callsign' => 'EGLL_TWR',
            'ukcp_position_id' => 1,
        ]);

        $emptyTopDown = Position::factory()->create([
            'callsign' => 'EGKK_TWR',
            'ukcp_position_id' => 2,
        ]);

        $changed = Position::factory()->create([
            'callsign' => 'LON_S_CTR',
            'ukcp_position_id' => 3,
            'top_down' => ['EGLL'],
        ]);

        $this->mockUkcp(
            new Collection([
                $this->buildUkcpPosition(1, 'EGLL_TWR', 118.500),
                $this->buildUkcpPosition(2, 'EGKK_TWR', 124.225),
                $this->buildUkcpPosition(3, 'LON_S_CTR', 129.425),
            ]),
            new Collection([
                $this->buildUkcpV2Position(2, 'EGKK_TWR', 124.225, []),
                $this->buildUkcpV2Position(3, 'LON_S_CTR', 129.425, ['EGLL', 'EGKK', 'EGLF']),
            ]),
        );

        (new SyncUkcpPositions)->handle(app(UKCP::class));

        $this->assertNull($notInV2->refresh()->top_down);
        $this->assertEquals([], $emptyTopDown->refresh()->top_down);
        $this->assertEquals(['EGLL', 'EGKK', 'EGLF'], $changed->refresh()->top_down);
    }

    #[Test]
    public function it_restores_soft_deleted_positions_when_ukcp_re_adds_them(): void
    {
        // Re-added with the same callsign but a new id
        $sameCallsign = Position::factory()->create([
            'callsign' => 'EGKK_TWR',
            'ukcp_position_id' => 1,
        ]);
        $sameCallsign->delete();
        $sameCallsign->update(['ukcp_position_id' => null]);

        // Re-added with the same id
        $sameId = Position::factory()->create([
            'callsign' => 'EGPH_TWR',
            'ukcp_position_id' => 3,
        ]);
        $sameId->delete();
        $sameId->update(['ukcp_position_id' => null]);

        $this->mockUkcp(new Collection([
            $this->buildUkcpPosition(2, 'EGKK_TWR', 118.975, 'Gatwick Tower'),
            $this->buildUkcpPosition(3, 'EGPH_TWR', 118.700),
        ]));

        (new SyncUkcpPositions)->handle(app(UKCP::class));

        $sameCallsign->refresh();

        $this->assertNull($sameCallsign->deleted_at);
        $this->assertEquals(2, $sameCallsign->ukcp_position_id);
        $this->assertEquals(1, Position::where('callsign', 'EGKK_TWR')->count());

        $sameId->refresh();

        $this->assertNull($sameId->deleted_at);
        $this->assertEquals(3, $sameId->ukcp_position_id);
    }

    #[Test]
    public function it_allows_callsign_rename_when_only_conflict_is_soft_deleted(): void
    {
        $softDeleted = Position::factory()->create([
            'callsign' => 'EGGP_APP',
            'ukcp_position_id' => 1,
        ]);
        $softDeleted->delete();
        $softDeleted->update(['ukcp_position_id' => null]);

        Position::factory()->create([
            'callsign' => 'EGBB_APP',
            'ukcp_position_id' => 2,
            'name' => 'Birmingham Approach',
            'type' => Position::TYPE_APPROACH,
        ]);

        $ukcpPositions = new Collection([
            $this->buildUkcpPosition(2, 'EGGP_APP', 123.950),
        ]);

        $this->mock(UKCP::class, function (MockInterface $mock) use ($ukcpPositions) {
            $mock->shouldReceive('getAllControllerPositions')
                ->once()
                ->andReturn($ukcpPositions);

            $mock->shouldReceive('getControllerPositionsV2Dependency')
                ->once()
                ->andReturn(new Collection);
        });

        (new SyncUkcpPositions)->handle(app(UKCP::class));

        $this->assertDatabaseHas('positions', [
            'callsign' => 'EGGP_APP',
            'ukcp_position_id' => 2,
            'deleted_at' => null,
            'name' => 'Birmingham Approach',
        ]);

        $this->assertDatabaseMissing('positions', [
            'callsign' => 'EGBB_APP',
            'deleted_at' => null,
        ]);

        $this->assertSoftDeleted($softDeleted);
    }
}
