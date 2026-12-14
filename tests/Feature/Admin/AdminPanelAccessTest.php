<?php

namespace Tests\Feature\Admin\Filament;

use App\Http\Middleware\AdminPanelFilamentAccessMiddleware;
use App\Models\Mship\Account;
use App\Models\Mship\Account\Ban;
use Livewire\Livewire;
use PHPUnit\Framework\Attributes\Test;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

class AdminPanelAccessTest extends TestCase
{
    #[Test]
    public function it_allows_privacc_to_access_filament()
    {
        $this->actingAs($this->privacc);

        $this->get('/admin')->assertStatus(200);
    }

    #[Test]
    public function it_redirects_to_login_when_unauthenticated_including_livewire_updates()
    {
        $this->get('/admin')->assertRedirect('/login');

        // Panel access is re-checked on Livewire update requests too.
        $this->assertContains(AdminPanelFilamentAccessMiddleware::class, Livewire::getPersistentMiddleware());
    }

    #[Test]
    public function it_only_allows_access_to_accounts_with_a_role_granting_access()
    {
        $account = Account::factory()->create();

        $this->actingAs($account);

        $this->get('/admin')->assertStatus(404);

        $role = factory(Role::class)->create();
        $role->givePermissionTo('admin.access');

        $account->assignRole($role);

        $this->actingAs($account->fresh());

        $this->get('/admin')->assertStatus(200);
    }

    #[Test]
    public function it_redirects_banned_accounts_to_the_ban_page()
    {
        $account = Account::factory()->has(Ban::factory())->create();
        $account->givePermissionTo('admin.access');

        $this->actingAs($account);

        $this->get('/admin')->assertRedirect(route('banned.local'));
    }
}
