<?php

namespace Tests\Unit\Account;

use App\Models\Mship\Account;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

class ResetTwoFactorPolicyTest extends TestCase
{
    #[Test]
    public function it_requires_the_reset_permission_and_the_self_permission_for_self_reset(): void
    {
        $actor = Account::factory()->create();
        $subject = Account::factory()->create();

        $this->assertFalse($actor->can('resetTwoFactor', $subject), 'Denied without the permission');

        $actor->givePermissionTo('account.reset-two-factor.*');
        $actor = $actor->fresh();

        $this->assertTrue($actor->can('resetTwoFactor', $subject), 'Allowed with the reset-two-factor permission');
        $this->assertFalse($actor->can('resetTwoFactor', $actor), 'Self reset denied without the self permission');

        $actor->givePermissionTo('account.self');

        $this->assertTrue($actor->fresh()->can('resetTwoFactor', $actor), 'Self reset allowed with the self permission');
    }
}
