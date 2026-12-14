<?php

namespace Tests\Feature\Admin\Role\RelationManagers;

use App\Filament\Admin\Resources\Roles\Pages\EditRole;
use App\Filament\Admin\Resources\Roles\Pages\ViewRole;
use App\Filament\Admin\Resources\Roles\RelationManagers\DelegatesRelationManager;
use App\Models\Mship\Account;
use App\Services\Roles\DelegateRoleManagementService;
use Livewire\Livewire;
use Spatie\Permission\Models\Role;
use Tests\Feature\Admin\BaseAdminTestCase;

class DelegatesRelationManagerTest extends BaseAdminTestCase
{
    private Role $role;

    private DelegateRoleManagementService $service;

    protected function setUp(): void
    {
        parent::setUp();

        $memberRole = Role::findByName('member');
        $memberRole->permissions()->detach();

        $this->user->givePermissionTo('account.view-insensitive.*');

        $this->service = new DelegateRoleManagementService;
        $this->role = Role::create(['name' => 'Test Role', 'guard_name' => 'web']);
    }

    public function test_shows_the_table_to_a_role_viewer_but_not_a_pure_delegate(): void
    {
        $this->service->createDelegatePermission($this->role);
        $this->user->givePermissionTo($this->service->delegatePermissionName($this->role));

        $this->actingAs($this->user);

        $this->assertFalse(DelegatesRelationManager::canViewForRecord($this->role, ViewRole::class));

        $this->user->givePermissionTo('role.view.*');
        $this->actingAs($this->user->fresh());

        $this->assertTrue(DelegatesRelationManager::canViewForRecord($this->role, ViewRole::class));
    }

    public function test_create_delegate_permission_action_requires_permission_and_no_existing_delegate_permission()
    {
        $this->user->givePermissionTo('role.view.*');

        Livewire::actingAs($this->user)
            ->test(DelegatesRelationManager::class, [
                'ownerRecord' => $this->role,
                'pageClass' => EditRole::class,
            ])
            ->assertDontSee('Create Delegate Permission');

        $this->user->givePermissionTo('role.manage-delegates.*');

        Livewire::actingAs($this->user->fresh())
            ->test(DelegatesRelationManager::class, [
                'ownerRecord' => $this->role,
                'pageClass' => EditRole::class,
            ])
            ->assertSee('No Delegates')
            ->assertSee('Create a delegate permission first to enable delegation.')
            ->assertSee('Create Delegate Permission');

        $this->service->createDelegatePermission($this->role);

        $this->assertDatabaseHas('mship_permission', ['name' => $this->service->delegatePermissionName($this->role), 'guard_name' => 'web']);

        Livewire::actingAs($this->user->fresh())
            ->test(DelegatesRelationManager::class, [
                'ownerRecord' => $this->role,
                'pageClass' => EditRole::class,
            ])
            ->assertDontSee('Create Delegate Permission');
    }

    public function test_add_delegate_action_requires_permission()
    {
        $this->user->givePermissionTo('role.view.*');
        $this->service->createDelegatePermission($this->role);
        $expectedPermissionName = $this->service->delegatePermissionName($this->role);

        Livewire::actingAs($this->user)
            ->test(DelegatesRelationManager::class, [
                'ownerRecord' => $this->role,
                'pageClass' => EditRole::class,
            ])
            ->assertTableActionHidden('add_delegate');

        $this->user->givePermissionTo('role.manage-delegates.*');

        Livewire::actingAs($this->user->fresh())
            ->test(DelegatesRelationManager::class, [
                'ownerRecord' => $this->role,
                'pageClass' => EditRole::class,
            ])
            ->assertTableActionVisible('add_delegate');

        $delegateAccount = Account::factory()->createQuietly();
        $delegateAccount->givePermissionTo($expectedPermissionName);

        $this->assertTrue($delegateAccount->fresh()->hasPermissionTo($expectedPermissionName));
    }

    public function test_cannot_add_ineligible_or_missing_delegate()
    {
        $this->user->givePermissionTo('role.view.*');
        $this->user->givePermissionTo('role.manage-delegates.*');

        $this->service->createDelegatePermission($this->role);

        $member = Account::factory()->createQuietly();

        $this->actingAs($this->user);

        Livewire::test(DelegatesRelationManager::class, [
            'ownerRecord' => $this->role,
            'pageClass' => EditRole::class,
        ])
            ->callTableAction('add_delegate', data: ['users_id' => $member->id])
            ->assertHasFormErrors(['users_id']);

        Livewire::test(DelegatesRelationManager::class, [
            'ownerRecord' => $this->role,
            'pageClass' => EditRole::class,
        ])
            ->callTableAction('add_delegate', data: ['users_id' => 999999])
            ->assertHasFormErrors(['users_id']);

        $this->assertFalse($member->fresh()->hasPermissionTo($this->service->delegatePermissionName($this->role)));
    }

    public function test_table_shows_delegated_users()
    {
        $this->user->givePermissionTo('role.view.*');
        $this->user->givePermissionTo('role.manage-delegates.*');

        $this->service->createDelegatePermission($this->role);
        $delegate1 = Account::factory()->createQuietly(['name_first' => 'John', 'name_last' => 'Doe']);
        $delegate2 = Account::factory()->createQuietly(['name_first' => 'Jane', 'name_last' => 'Smith']);

        $delegate1->givePermissionTo($this->service->delegatePermissionName($this->role));
        $delegate2->givePermissionTo($this->service->delegatePermissionName($this->role));

        $this->actingAs($this->user);

        Livewire::test(DelegatesRelationManager::class, [
            'ownerRecord' => $this->role,
            'pageClass' => EditRole::class,
        ])
            ->assertCanSeeTableRecords([$delegate1, $delegate2])
            ->assertCountTableRecords(2);
    }
}
