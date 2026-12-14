<?php

namespace Tests\Feature\Middleware;

use App\Models\Mship\Account;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\Test;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

class InactivityMiddlewareTest extends TestCase
{
    use DatabaseTransactions;

    #[Test]
    public function test_a_user_is_logged_out_only_after_the_session_timeout()
    {
        $role = factory(Role::class)->create(['session_timeout' => 90]);
        // Attached directly so RoleAssigned does not run the account sync jobs.
        DB::table('mship_account_role')->insert([
            'model_type' => Account::class,
            'model_id' => $this->user->id,
            'role_id' => $role->id,
        ]);
        $user = $this->user->fresh();

        // Activity inside the timeout keeps the user logged in.
        $this->actingAs($user)
            ->get(route('mship.manage.dashboard'))
            ->assertSuccessful();

        Carbon::setTestNow(Carbon::now()->addMinutes($role->session_timeout - 1));

        $this->actingAs($user)
            ->get(route('mship.manage.dashboard'))
            ->assertSuccessful();

        // Inactivity beyond the timeout logs them out.
        Carbon::setTestNow(Carbon::now()->addMinutes($role->session_timeout + 1));

        $this->actingAs($user)
            ->get(route('mship.manage.dashboard'))
            ->assertRedirect('/dashboard');

        // A public page is still served after the timeout has elapsed.
        $this->actingAs($user)
            ->get(route('site.home'))
            ->assertSuccessful();

        Carbon::setTestNow(Carbon::now()->addMinutes($role->session_timeout));

        $this->actingAs($user)
            ->get(route('site.home'))
            ->assertSuccessful();
    }
}
