<?php

declare(strict_types=1);

namespace Tests\Unit\Services\Training;

use App\Enums\AvailabilityCheckStatus;
use App\Models\Cts\Member;
use App\Models\Mship\Account;
use App\Models\Training\TrainingPlace\AvailabilityCheck;
use App\Models\Training\TrainingPlace\AvailabilityWarning;
use App\Models\Training\TrainingPlace\TrainingPlace;
use App\Models\Training\TrainingPosition\TrainingPosition;
use App\Models\Training\WaitingList;
use App\Services\Training\AvailabilityWarnings;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

class AvailabilityWarningsTest extends TestCase
{
    use DatabaseTransactions;

    private function createTrainingPlaceWithFullRelations(): TrainingPlace
    {
        $account = Account::factory()->create();
        Member::factory()->create(['cid' => $account->id]);

        $waitingList = WaitingList::factory()->create();
        $waitingListAccount = $waitingList->addToWaitingList($account, $account);
        $trainingPosition = TrainingPosition::factory()->create(['cts_positions' => []]);

        return TrainingPlace::factory()->create([
            'waiting_list_account_id' => $waitingListAccount->id,
            'training_position_id' => $trainingPosition->id,
        ]);
    }

    #[Test]
    public function it_uses_given_date_for_expiry_comparison(): void
    {
        $trainingPlace = $this->createTrainingPlaceWithFullRelations();
        $check = AvailabilityCheck::factory()->failed()->create(['training_place_id' => $trainingPlace->id]);

        AvailabilityWarning::factory()->pending()->create([
            'training_place_id' => $trainingPlace->id,
            'availability_check_id' => $check->id,
            'expires_at' => Carbon::parse('2025-01-15 23:59:59'),
        ]);

        $before = AvailabilityWarnings::getExpiredPendingWarnings(Carbon::parse('2025-01-14'));
        $after = AvailabilityWarnings::getExpiredPendingWarnings(Carbon::parse('2025-01-16'));

        $this->assertCount(0, $before);
        $this->assertCount(1, $after);
    }

    #[Test]
    public function it_deletes_warning_and_updates_linked_availability_check_to_passed(): void
    {
        $trainingPlace = $this->createTrainingPlaceWithFullRelations();
        $check = AvailabilityCheck::factory()->failed()->create(['training_place_id' => $trainingPlace->id]);
        $warning = AvailabilityWarning::factory()->pending()->create([
            'training_place_id' => $trainingPlace->id,
            'availability_check_id' => $check->id,
            'expires_at' => now()->addDays(1),
        ]);

        AvailabilityWarnings::deleteWarning($warning);

        $this->assertDatabaseMissing('availability_warnings', ['id' => $warning->id]);
        $this->assertEquals(
            AvailabilityCheckStatus::Passed,
            $check->fresh()->status
        );
    }
}
