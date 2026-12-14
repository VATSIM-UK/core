<?php

namespace Tests\Unit\Training;

use App\Models\Atc\Position;
use App\Models\Atc\PositionGroup;
use App\Models\Mship\Account;
use App\Models\Mship\Account\Endorsement;
use App\Models\Training\TrainingPlace\TrainingPlace;
use App\Models\Training\TrainingPosition\TrainingPosition;
use App\Models\Training\WaitingList;
use App\Services\Training\EndorsementService;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Validation\ValidationException;
use Tests\TestCase;

class EndorsementServiceTest extends TestCase
{
    use DatabaseTransactions;

    private Position $position;

    private Account $student;

    protected function setUp(): void
    {
        parent::setUp();

        $this->student = Account::factory()->create();

        // Create a position with a specific callsign (e.g., EGBB_TWR)
        $this->position = Position::factory()->create([
            'callsign' => 'EGBB_TWR',
        ]);
    }

    private function createTrainingPlace(): TrainingPlace
    {
        $trainingPosition = TrainingPosition::factory()->create([
            'position_id' => $this->position->id,
        ]);

        $waitingList = WaitingList::factory()->create();
        $waitingListAccount = $waitingList->addToWaitingList($this->student, $this->privacc);

        return TrainingPlace::factory()->create([
            'waiting_list_account_id' => $waitingListAccount->id,
            'training_position_id' => $trainingPosition->id,
            'created_at' => now()->subDays(30),
        ]);
    }

    private function endorse(Position $position, array $attributes = [], ?Account $account = null): Endorsement
    {
        return Endorsement::factory()->create(array_merge([
            'account_id' => ($account ?? $this->student)->id,
            'endorsable_type' => Position::class,
            'endorsable_id' => $position->id,
            'expires_at' => now()->addDays(30),
            'created_at' => now()->subDays(10),
        ], $attributes));
    }

    public function test_get_solo_endorsements_for_training_place_only_returns_matching_endorsements()
    {
        $trainingPlace = $this->createTrainingPlace();

        $validEndorsement = $this->endorse($this->position);

        // Related position with the same suffix (should not be included)
        $this->endorse(Position::factory()->create(['callsign' => 'EGLL_TWR']));

        // Created before the training place started (should not be included)
        $this->endorse($this->position, ['created_at' => now()->subDays(60)]);

        // Permanent endorsement without expiry (should not be included)
        $this->endorse($this->position, ['expires_at' => null]);

        // Endorsement for a different student (should not be included)
        $this->endorse($this->position, [], Account::factory()->create());

        $result = EndorsementService::getSoloEndorsementsForTrainingPlace($trainingPlace)->get();

        $this->assertCount(1, $result);
        $this->assertEquals($validEndorsement->id, $result->first()->id);
        $this->assertEquals($this->student->id, $result->first()->account_id);
    }

    public function test_get_all_solo_endorsements_includes_related_positions_with_categories_and_ordering()
    {
        $trainingPlace = $this->createTrainingPlace();

        $this->assertCount(0, EndorsementService::getAllSoloEndorsementsIncludingRelatedPositionsForTrainingPlace($trainingPlace)->get());

        // Direct position endorsements, before and after the training place started (both included)
        $oldDirect = $this->endorse($this->position, ['created_at' => now()->subDays(60)]);
        $newDirect = $this->endorse($this->position, ['created_at' => now()->subDays(5)]);

        // Related positions by suffix, created earlier than the direct endorsements (included)
        $relatedPosition1 = Position::factory()->create(['callsign' => 'EGLL_TWR']);
        $relatedPosition2 = Position::factory()->create(['callsign' => 'EGKK_TWR']);
        $oldRelated = $this->endorse($relatedPosition1, ['created_at' => now()->subDays(90)]);
        $related = $this->endorse($relatedPosition2, ['created_at' => now()->subDays(15)]);

        // Different suffix (should not be included)
        $this->endorse(Position::factory()->create(['callsign' => 'EGBB_APP']));

        $result = EndorsementService::getAllSoloEndorsementsIncludingRelatedPositionsForTrainingPlace($trainingPlace)->get();

        $this->assertCount(4, $result);
        $endorsementIds = $result->pluck('id')->toArray();
        $this->assertContains($oldDirect->id, $endorsementIds);
        $this->assertContains($newDirect->id, $endorsementIds);
        $this->assertContains($oldRelated->id, $endorsementIds);
        $this->assertContains($related->id, $endorsementIds);

        $this->assertTrue($result->first()->offsetExists('endorsement_category'));

        // Direct position endorsements are ordered first
        $this->assertEquals('Training Place Position', $result->first()->endorsement_category);
        $this->assertEquals($this->position->id, $result->first()->endorsable_id);
        $this->assertEquals('Training Place Position', $result->where('id', $newDirect->id)->first()->endorsement_category);
        $this->assertEquals('Related Position by Rating', $result->where('endorsable_id', $relatedPosition1->id)->first()->endorsement_category);
        $this->assertEquals('Related Position by Rating', $result->last()->endorsement_category);
        $this->assertContains($result->last()->endorsable_id, [$relatedPosition1->id, $relatedPosition2->id]);
    }

    public function test_create_temporary_solo_endorsement_cannot_exceed_cumulative_limit()
    {
        // 85 of the 90 cumulative days have already been used on this position.
        Endorsement::factory()->create([
            'account_id' => $this->student->id,
            'endorsable_type' => Position::class,
            'endorsable_id' => $this->position->id,
            'created_at' => now()->subDays(100)->startOfDay(),
            'expires_at' => now()->subDays(15)->startOfDay(),
        ]);

        $this->expectException(ValidationException::class);

        EndorsementService::createTemporary($this->position, $this->student, $this->user, 10);
    }

    public function test_create_temporary_non_solo_endorsement_cannot_exceed_365_days()
    {
        $positionGroup = PositionGroup::factory()->create();

        $this->expectException(ValidationException::class);

        EndorsementService::createTemporary($positionGroup, $this->student, $this->user, 366);
    }

    public function test_bypass_permission_allows_exceeding_the_temporary_limit()
    {
        $this->user->givePermissionTo('endorsement.bypass.maximumdays');

        $endorsement = EndorsementService::createTemporary($this->position, $this->student, $this->user, 200);

        $this->assertTrue($endorsement->expires_at->isSameDay(now()->addDays(200)));
    }

    public function test_has_active_solo_endorsement_only_counts_unexpired_temporary_endorsements_for_the_position_and_account()
    {
        // No endorsements
        $this->assertFalse(EndorsementService::hasActiveSoloEndorsement($this->position, $this->student));

        // Active endorsement for a different account
        $this->endorse($this->position, [], Account::factory()->create());
        $this->assertFalse(EndorsementService::hasActiveSoloEndorsement($this->position, $this->student));

        // Active endorsement for a different position
        $this->endorse(Position::factory()->create(['callsign' => 'EGLL_APP']));
        $this->assertFalse(EndorsementService::hasActiveSoloEndorsement($this->position, $this->student));

        // Permanent endorsement (no expiry date)
        $this->endorse($this->position, ['expires_at' => null]);
        $this->assertFalse(EndorsementService::hasActiveSoloEndorsement($this->position, $this->student));

        // Expired endorsement
        $this->endorse($this->position, ['expires_at' => now()->subDays(1)]);
        $this->assertFalse(EndorsementService::hasActiveSoloEndorsement($this->position, $this->student));

        // An endorsement expiring at the end of today is active, even alongside an expired one
        $this->endorse($this->position, ['expires_at' => now()->endOfDay()]);
        $this->assertTrue(EndorsementService::hasActiveSoloEndorsement($this->position, $this->student));

        // A further active endorsement keeps it active
        $this->endorse($this->position, ['expires_at' => now()->addDays(30)]);
        $this->assertTrue(EndorsementService::hasActiveSoloEndorsement($this->position, $this->student));
    }
}
