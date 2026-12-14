<?php

namespace Tests\Unit\Training\WaitingList;

use App\Models\Mship\Account;
use App\Models\Training\WaitingList;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

class WaitingListCapacityTest extends TestCase
{
    use DatabaseTransactions, WaitingListTestHelper;

    private WaitingList $waitingList;

    protected function setUp(): void
    {
        parent::setUp();
        $this->waitingList = $this->createList();
        $this->actingAs($this->privacc);
    }

    #[Test]
    public function it_has_no_capacity_limit_by_default_and_can_set_one()
    {
        $this->assertFalse($this->waitingList->hasCapacityLimit());
        $this->assertNull($this->waitingList->max_capacity);

        $this->waitingList->addToWaitingList(Account::factory()->create(), $this->privacc);

        $this->assertFalse($this->waitingList->isAtCapacity());
        $this->assertTrue($this->waitingList->hasSpaceAvailable());
        $this->assertNull($this->waitingList->getRemainingCapacity());

        $this->waitingList->update(['max_capacity' => 5]);

        $this->assertTrue($this->waitingList->hasCapacityLimit());
        $this->assertEquals(5, $this->waitingList->max_capacity);
    }

    #[Test]
    public function it_returns_current_capacity_correctly()
    {
        $this->assertEquals(0, $this->waitingList->getCurrentCapacity());

        // Add some users
        $account1 = Account::factory()->create();
        $account2 = Account::factory()->create();

        $this->waitingList->addToWaitingList($account1, $this->privacc);
        $this->assertEquals(1, $this->waitingList->getCurrentCapacity());

        $this->waitingList->addToWaitingList($account2, $this->privacc);
        $this->assertEquals(2, $this->waitingList->getCurrentCapacity());
    }

    #[Test]
    public function it_is_at_capacity_only_once_the_limit_is_reached()
    {
        $this->waitingList->update(['max_capacity' => 3]);

        for ($i = 0; $i < 2; $i++) {
            $this->waitingList->addToWaitingList(Account::factory()->create(), $this->privacc);
        }

        $this->assertFalse($this->waitingList->isAtCapacity());
        $this->assertTrue($this->waitingList->hasSpaceAvailable());
        $this->assertEquals(1, $this->waitingList->getRemainingCapacity());

        $this->waitingList->addToWaitingList(Account::factory()->create(), $this->privacc);

        $this->assertTrue($this->waitingList->isAtCapacity());
        $this->assertFalse($this->waitingList->hasSpaceAvailable());
        $this->assertEquals(0, $this->waitingList->getRemainingCapacity());
    }

    #[Test]
    public function it_throws_exception_when_trying_to_add_user_at_capacity()
    {
        $this->waitingList->update(['max_capacity' => 2]);

        // Fill the waiting list to capacity
        $account1 = Account::factory()->create();
        $account2 = Account::factory()->create();
        $this->waitingList->addToWaitingList($account1, $this->privacc);
        $this->waitingList->addToWaitingList($account2, $this->privacc);

        // Try to add one more user
        $account3 = Account::factory()->create();

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage("Cannot add account to waiting list '{$this->waitingList->name}' as it has reached its maximum capacity of 2 users.");

        $this->waitingList->addToWaitingList($account3, $this->privacc);
    }

    #[Test]
    public function it_can_add_users_after_removing_someone_from_capacity_limited_list()
    {
        $this->waitingList->update(['max_capacity' => 2]);

        // Fill the waiting list to capacity
        $account1 = Account::factory()->create();
        $account2 = Account::factory()->create();
        $this->waitingList->addToWaitingList($account1, $this->privacc);
        $this->waitingList->addToWaitingList($account2, $this->privacc);

        $this->assertTrue($this->waitingList->isAtCapacity());

        // Remove one user
        $removal = new WaitingList\Removal(
            WaitingList\RemovalReason::TrainingPlace,
            $this->privacc->id
        );
        $this->waitingList->removeFromWaitingList($account1, $removal);

        $this->assertFalse($this->waitingList->isAtCapacity());
        $this->assertEquals(1, $this->waitingList->getRemainingCapacity());

        // Now we can add another user
        $account3 = Account::factory()->create();
        $this->waitingList->addToWaitingList($account3, $this->privacc);

        $this->assertTrue($this->waitingList->isAtCapacity());
    }

    #[Test]
    public function it_handles_capacity_correctly_when_capacity_is_updated()
    {
        // Start with no capacity limit and add 2 users
        for ($i = 0; $i < 2; $i++) {
            $account = Account::factory()->create();
            $this->waitingList->addToWaitingList($account, $this->privacc);
        }

        $this->assertEquals(2, $this->waitingList->getCurrentCapacity());
        $this->assertFalse($this->waitingList->isAtCapacity());

        // Set capacity limit to 1 (below current count)
        $this->waitingList->update(['max_capacity' => 1]);

        // List should now be over capacity, with zero (not negative) remaining capacity
        $this->assertTrue($this->waitingList->isAtCapacity());
        $this->assertEquals(0, $this->waitingList->getRemainingCapacity());

        // Should not be able to add more users
        $account = Account::factory()->create();
        $this->expectException(InvalidArgumentException::class);
        $this->waitingList->addToWaitingList($account, $this->privacc);
    }
}
