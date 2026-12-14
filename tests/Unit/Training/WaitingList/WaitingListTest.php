<?php

namespace Tests\Unit\Training\WaitingList;

use App\Models\Mship\Account;
use App\Models\Mship\Qualification;
use App\Models\Training\TrainingPosition\TrainingPosition;
use App\Models\Training\WaitingList;
use App\Models\Training\WaitingList\WaitingListFlag;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

class WaitingListTest extends TestCase
{
    use DatabaseTransactions, WaitingListTestHelper;

    private WaitingList $waitingList;

    private $staffUser;

    protected function setUp(): void
    {
        parent::setUp();

        $this->waitingList = $this->createList();

        $this->actingAs($this->privacc);
    }

    #[Test]
    public function it_displays_name_on_to_string()
    {
        $this->assertEquals($this->waitingList->name, $this->waitingList);
    }

    #[Test]
    public function it_detects_if_atc_or_pilot_list()
    {
        $atcList = WaitingList::factory()->create(['department' => 'atc']);

        $this->assertTrue($atcList->isAtcList());
        $this->assertFalse($atcList->isPilotList());

        $pilotList = WaitingList::factory()->create(['department' => 'pilot']);

        $this->assertTrue($pilotList->isPilotList());
        $this->assertFalse($pilotList->isAtcList());
    }

    #[Test]
    public function it_can_have_students()
    {
        $account = Account::factory()->make();

        $this->waitingList->addToWaitingList($account, $this->privacc);

        $this->assertCount(1, $this->waitingList->waitingListAccounts);

        $this->assertDatabaseHas('training_waiting_list_account',
            ['account_id' => $account->id, 'list_id' => $this->waitingList->id]);
    }

    #[Test]
    public function it_can_find_position_of_account()
    {
        $accounts_added_at = [Carbon::now()->subDays(10), Carbon::now()->subDays(1), Carbon::now()->subDays(4)];
        $accounts = [];
        foreach ($accounts_added_at as $date) {
            $accounts[] = Account::factory()->create();
        }

        $this->waitingList->department = WaitingList::PILOT_DEPARTMENT;
        $this->waitingList->save();
        $flag = $this->waitingList->addFlag(WaitingListFlag::factory()->create(['default_value' => false]));

        // Add to list
        foreach ($accounts as $i => $account) {
            $this->waitingList->addToWaitingList($account, $this->privacc, $accounts_added_at[$i]);
            WaitingList\WaitingListAccount::where('account_id', $account->id)->first()->markFlag($flag);
        }

        $this->waitingList = $this->waitingList->fresh();

        $findWaitingListAccount = function (Account $account) {
            return WaitingList\WaitingListAccount::whereAccountId($account->id)
                ->where('list_id', $this->waitingList->id)
                ->firstOrFail();
        };

        $this->assertEquals(1, $this->waitingList->positionOf($findWaitingListAccount($accounts[0]))); // First user is oldest, should be number 1
        $this->assertEquals(3, $this->waitingList->positionOf($findWaitingListAccount($accounts[1]))); // Second user is newest, should be number 3
        $this->assertEquals(2, $this->waitingList->positionOf($findWaitingListAccount($accounts[2])));
    }

    /** @test * */
    public function it_can_remove_users()
    {
        $account = Account::factory()->make();

        $this->waitingList->addToWaitingList($account, $this->privacc);

        $this->assertDatabaseHas('training_waiting_list_account',
            ['account_id' => $account->id, 'list_id' => $this->waitingList->id]);

        $this->waitingList->removeFromWaitingList($account, new WaitingList\Removal(WaitingList\RemovalReason::Other, null));

        $this->assertDatabaseHas('training_waiting_list_account',
            [
                'account_id' => $account->id, 'list_id' => $this->waitingList->id, 'deleted_at' => now(),
            ]);
    }

    /** @test * */
    public function it_updates_positions_on_waiting_list_removal()
    {
        $accounts = Account::factory(3)->create()->each(function ($account) {
            $this->waitingList->addToWaitingList($account, $this->privacc);
        });

        $this->waitingList->removeFromWaitingList($accounts[1], new WaitingList\Removal(WaitingList\RemovalReason::Other, null));

        $this->assertDatabaseHas('training_waiting_list_account', [
            'list_id' => $this->waitingList->id,
            'account_id' => $accounts[2]->id,
        ]);
    }

    #[Test]
    public function it_can_have_a_boolean_flag_added_and_removed()
    {
        $flag = WaitingListFlag::factory()->create();
        $this->waitingList->addFlag($flag);

        $this->assertTrue($this->waitingList->flags->contains($flag));

        $this->waitingList->removeFlag($flag);

        $this->assertFalse($this->waitingList->fresh()->flags->contains($flag));
    }

    #[Test]
    public function it_resolves_feature_toggles_with_defaults()
    {
        $this->waitingList->department = WaitingList::ATC_DEPARTMENT;
        $this->waitingList->feature_toggles = null;
        $this->waitingList->save();

        // defaults to true in absence of feature toggle
        $this->assertTrue($this->waitingList->should_check_atc_hours);
        $this->assertTrue($this->waitingList->should_check_cts_theory_exam);
        // check defaults when column not set.
        $this->assertEquals((object) ['check_atc_hours' => true, 'check_cts_theory_exam' => true, 'is_vt' => false], $this->waitingList->feature_toggles_formatted);

        $this->waitingList->feature_toggles = ['check_atc_hours' => true];
        $this->waitingList->save();

        $this->assertTrue($this->waitingList->should_check_atc_hours);
        // check_cts_theory_exam is not set, so it should default to true
        $this->assertEquals((object) ['check_atc_hours' => true, 'check_cts_theory_exam' => true, 'is_vt' => false], $this->waitingList->feature_toggles_formatted);

        $this->waitingList->feature_toggles = ['check_cts_theory_exam' => true];
        $this->waitingList->save();

        $this->assertTrue($this->waitingList->should_check_cts_theory_exam);
        // check_atc_hours is not set, so it should default to true
        $this->assertEquals((object) ['check_atc_hours' => true, 'check_cts_theory_exam' => true, 'is_vt' => false], $this->waitingList->feature_toggles_formatted);

        $this->waitingList->feature_toggles = ['check_atc_hours' => false, 'check_cts_theory_exam' => false];
        $this->waitingList->save();

        $this->assertFalse($this->waitingList->should_check_atc_hours);
        $this->assertFalse($this->waitingList->should_check_cts_theory_exam);
        // both values are false set so return value
        $this->assertEquals((object) ['check_atc_hours' => false, 'check_cts_theory_exam' => false, 'is_vt' => false], $this->waitingList->feature_toggles_formatted);
    }

    #[Test]
    public function it_stores_training_positions_and_qualifications_polymorphically_as_trainables()
    {
        $trainingPositions = TrainingPosition::factory()->count(3)->create();
        $qualification = Qualification::factory()->pilot()->create();

        $this->waitingList->trainingPositions()->attach($trainingPositions->pluck('id'));
        $this->waitingList->qualifications()->attach($qualification->id);

        $waitingList = $this->waitingList->fresh();

        $this->assertCount(3, $waitingList->trainingPositions);
        $trainingPositions->each(function ($position) use ($waitingList) {
            $this->assertTrue($waitingList->trainingPositions->contains($position));

            $this->assertDatabaseHas('trainable_waiting_list', [
                'trainable_type' => TrainingPosition::class,
                'trainable_id' => $position->id,
                'waiting_list_id' => $this->waitingList->id,
            ]);
        });

        // The inverse relation resolves the waiting list from the training position.
        $this->assertTrue($trainingPositions->first()->waitingLists->contains($this->waitingList));

        $this->assertTrue($waitingList->qualifications->contains($qualification));
        $this->assertCount(1, $waitingList->qualifications);

        $this->assertDatabaseHas('trainable_waiting_list', [
            'trainable_type' => Qualification::class,
            'trainable_id' => $qualification->id,
            'waiting_list_id' => $this->waitingList->id,
        ]);

        $trainables = $waitingList->trainables;

        $this->assertCount(4, $trainables);
        $this->assertTrue($trainables->contains(fn ($trainable) => $trainable instanceof TrainingPosition && $trainable->is($trainingPositions->first())));
        $this->assertTrue($trainables->contains(fn ($trainable) => $trainable instanceof Qualification && $trainable->is($qualification)));
    }

    #[Test]
    public function it_cascades_pivot_deletes_on_training_position_delete_and_waiting_list_force_delete_only()
    {
        $deletedPosition = TrainingPosition::factory()->create();
        $trainingPosition = TrainingPosition::factory()->create();
        $this->waitingList->trainingPositions()->attach([$deletedPosition->id, $trainingPosition->id]);

        $waitingListId = $this->waitingList->id;

        $this->assertDatabaseHas('trainable_waiting_list', [
            'trainable_type' => TrainingPosition::class,
            'trainable_id' => $deletedPosition->id,
            'waiting_list_id' => $waitingListId,
        ]);

        $deletedPosition->delete();

        $this->assertDatabaseMissing('trainable_waiting_list', [
            'trainable_type' => TrainingPosition::class,
            'trainable_id' => $deletedPosition->id,
            'waiting_list_id' => $waitingListId,
        ]);

        // Soft delete does not cascade to pivot table
        $this->waitingList->delete();

        $this->assertDatabaseHas('trainable_waiting_list', [
            'trainable_type' => TrainingPosition::class,
            'trainable_id' => $trainingPosition->id,
            'waiting_list_id' => $waitingListId,
        ]);

        // Force delete should cascade
        $this->waitingList->forceDelete();

        $this->assertDatabaseMissing('trainable_waiting_list', [
            'trainable_type' => TrainingPosition::class,
            'trainable_id' => $trainingPosition->id,
            'waiting_list_id' => $waitingListId,
        ]);
    }

    #[Test]
    public function it_prevents_duplicate_training_position_attachments()
    {
        $trainingPosition = TrainingPosition::factory()->create();

        $this->waitingList->trainingPositions()->attach($trainingPosition->id);

        $this->expectException(\Illuminate\Database\QueryException::class);
        $this->waitingList->trainingPositions()->attach($trainingPosition->id);
    }
}
