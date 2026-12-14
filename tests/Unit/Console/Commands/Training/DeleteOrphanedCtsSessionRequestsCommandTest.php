<?php

declare(strict_types=1);

namespace Tests\Unit\Console\Commands\Training;

use App\Models\Cts\Member;
use App\Models\Cts\Session as CtsSession;
use App\Models\Mship\Account;
use App\Models\Training\TrainingPlace\TrainingPlace;
use App\Models\Training\TrainingPosition\TrainingPosition;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

class DeleteOrphanedCtsSessionRequestsCommandTest extends TestCase
{
    use DatabaseTransactions;

    protected function setUp(): void
    {
        parent::setUp();

        // Local databases can already hold active training places. Clear their
        // orphaned requests inside this transaction so later counts are exact.
        $this->artisan('training-places:delete-orphaned-cts-session-requests')->assertSuccessful();
    }

    #[Test]
    public function it_deletes_untaken_requests_on_matching_callsigns_of_active_training_places_only(): void
    {
        $member = Member::factory()->create();
        $account = Account::factory()->createQuietly(['id' => $member->cid]);

        $trainingPosition = TrainingPosition::factory()->create([
            'cts_positions' => ['EGLL_APP', 'EGLL_TWR'],
            'cts_primary_position' => 'EGLL_APP',
        ]);

        TrainingPlace::factory()->createQuietly([
            'account_id' => $account->id,
            'training_position_id' => $trainingPosition->id,
        ]);

        $primaryRequest = $this->ctsSession($member, 'EGLL_APP');
        $secondaryRequest = $this->ctsSession($member, 'EGLL_TWR');
        $otherCallsignRequest = $this->ctsSession($member, 'EGKK_APP');
        $bookedSession = $this->ctsSession($member, 'EGLL_APP', [
            'taken_date' => now()->addDay()->toDateString(),
            'session_done' => 0,
        ]);
        $filedSession = $this->ctsSession($member, 'EGLL_APP', [
            'session_done' => 1,
        ]);

        // Member without an active training place
        $memberWithoutPlace = Member::factory()->create();
        $requestWithoutPlace = $this->ctsSession($memberWithoutPlace, 'EGLL_APP');

        // Member whose training place was removed
        $removedPlaceMember = Member::factory()->create();
        $removedPlaceAccount = Account::factory()->createQuietly(['id' => $removedPlaceMember->cid]);

        $removedPlacePosition = TrainingPosition::factory()->create([
            'cts_positions' => ['EGPH_APP', 'EGPH_TWR'],
            'cts_primary_position' => 'EGPH_APP',
        ]);

        $removedTrainingPlace = TrainingPlace::factory()->createQuietly([
            'account_id' => $removedPlaceAccount->id,
            'training_position_id' => $removedPlacePosition->id,
        ]);

        $removedPlaceRequest = $this->ctsSession($removedPlaceMember, 'EGPH_TWR');

        TrainingPlace::withoutEvents(fn () => $removedTrainingPlace->delete());

        // Training place without a CTS member
        TrainingPlace::factory()->createQuietly([
            'account_id' => Account::factory()->createQuietly()->id,
            'training_position_id' => TrainingPosition::factory()->create([
                'cts_positions' => ['EGCC_APP'],
                'cts_primary_position' => 'EGCC_APP',
            ])->id,
        ]);

        $this->artisan('training-places:delete-orphaned-cts-session-requests')
            ->expectsOutput('Deleted 2 orphaned CTS session request(s).')
            ->assertSuccessful();

        $this->assertDatabaseMissing('sessions', ['id' => $primaryRequest->id], 'cts');
        $this->assertDatabaseMissing('sessions', ['id' => $secondaryRequest->id], 'cts');
        $this->assertDatabaseHas('sessions', ['id' => $otherCallsignRequest->id], 'cts');
        $this->assertDatabaseHas('sessions', ['id' => $bookedSession->id], 'cts');
        $this->assertDatabaseHas('sessions', ['id' => $filedSession->id], 'cts');
        $this->assertDatabaseHas('sessions', ['id' => $requestWithoutPlace->id], 'cts');
        $this->assertDatabaseHas('sessions', ['id' => $removedPlaceRequest->id], 'cts');
    }

    /**
     * @param  array<string, mixed>  $overrides
     */
    private function ctsSession(Member $member, string $position, array $overrides = []): CtsSession
    {
        return CtsSession::factory()->create(array_merge([
            'student_id' => $member->id,
            'position' => $position,
            'taken_date' => null,
            'session_done' => 0,
        ], $overrides));
    }
}
