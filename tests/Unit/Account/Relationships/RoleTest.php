<?php

namespace Tests\Unit\Account\Relationships;

use Illuminate\Foundation\Testing\DatabaseTransactions;
use PHPUnit\Framework\Attributes\Test;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

class RoleTest extends TestCase
{
    use DatabaseTransactions;

    #[Test]
    public function it_correctly_determines_that_this_role_does_not_have_a_specific_permission()
    {
        $role = factory(Role::class)->create();
        $permissionA = factory(Permission::class)->create(['name' => 'adm/visit-transfer/dashboard']);
        $permissionB = factory(Permission::class)->create(['name' => 'adm/visit-transfer/elsewhere']);

        $role->givePermissionTo($permissionA);

        $this->assertDatabaseHas('mship_role_permission', [
            'role_id' => $role->id,
            'permission_id' => $permissionA->id,
        ]);

        $this->assertDatabaseMissing('mship_role_permission', [
            'role_id' => $role->id,
            'permission_id' => $permissionB->id,
        ]);

        $this->assertTrue($role->fresh()->hasPermissionTo($permissionA));
        $this->assertFalse($role->fresh()->hasPermissionTo($permissionB));
    }
}
