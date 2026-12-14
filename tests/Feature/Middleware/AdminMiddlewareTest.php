<?php

namespace Tests\Feature\Middleware;

use App\Models\Mship\Account;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

class AdminMiddlewareTest extends TestCase
{
    use DatabaseTransactions;

    #[Test]
    public function test_telescope_and_horizon_are_not_available_to_guests()
    {
        $this->get(config('telescope.path'))
            ->assertRedirect(route('landing'));

        $this->get(config('horizon.path'))
            ->assertRedirect(route('landing'));
    }

    #[Test]
    public function test_telescope_and_horizon_are_not_available_to_normal_users()
    {
        $this->actingAs($this->user)
            ->get(config('telescope.path'))
            ->assertForbidden();

        $this->actingAs($this->user)
            ->get(config('horizon.path'))
            ->assertForbidden();
    }

    #[Test]
    public function test_telescope_and_horizon_are_available_to_authorised_users()
    {
        $telescopeAdmin = Account::factory()->create();
        $telescopeAdmin->givePermissionTo('telescope.access');

        $this->actingAs($telescopeAdmin)
            ->get(config('telescope.path'))
            ->assertSuccessful();

        $horizonAdmin = Account::factory()->create();
        $horizonAdmin->givePermissionTo('horizon.access');

        $this->actingAs($horizonAdmin)
            ->get(config('horizon.path'))
            ->assertSuccessful();

        $this->actingAs($this->privacc)
            ->get(config('telescope.path'))
            ->assertSuccessful();

        $this->actingAs($this->privacc)
            ->get(config('horizon.path'))
            ->assertSuccessful();
    }
}
