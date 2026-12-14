<?php

namespace Tests\Feature\Account;

use App\Models\Mship\Account;
use App\Models\Mship\State;
use App\Models\Training\WaitingList;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

class WaitingListCapacityFeatureTest extends TestCase
{
    #[Test]
    public function it_handles_concurrent_enrollment_attempts_gracefully()
    {
        $waitingList = WaitingList::factory()->create([
            'self_enrolment_enabled' => true,
            'max_capacity' => 1,
            'home_members_only' => false,
            'requires_roster_membership' => false,
        ]);

        $account1 = Account::factory()->create();
        $account1->addState(State::findByCode('DIVISION'));

        $account2 = Account::factory()->create();
        $account2->addState(State::findByCode('DIVISION'));

        // First user enrolls successfully
        $this->actingAs($account1)
            ->post(route('mship.waiting-lists.self-enrol', $waitingList))
            ->assertRedirect(route('mship.waiting-lists.index'))
            ->assertSessionHas('success');

        // Second user tries to enroll (should be denied by policy due to capacity - 403)
        $this->actingAs($account2)
            ->post(route('mship.waiting-lists.self-enrol', $waitingList))
            ->assertStatus(403);

        // Verify only the first user is on the list
        $this->assertTrue($waitingList->includesAccount($account1));
        $this->assertFalse($waitingList->includesAccount($account2));
        $this->assertEquals(1, $waitingList->getCurrentCapacity());
    }
}
