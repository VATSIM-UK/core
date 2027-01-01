<?php

declare(strict_types=1);

use App\Models\Mship\Account;
use App\Services\Training\MentorPermissionService;
use Illuminate\Database\Migrations\Migration;
use Spatie\Permission\Models\Role;

return new class extends Migration
{
    public function up(): void
    {
        $service = app(MentorPermissionService::class);

        // Deployments run migrations before the roles and permissions seeder.
        foreach (MentorPermissionService::PILOT_CATEGORY_ROLE_MAP as $category => $roleName) {
            $role = Role::findOrCreate($roleName, 'web');

            $service->accountsWithMentoringInCategoryQuery($category)
                ->with('roles')
                ->eachById(function (Account $account) use ($role): void {
                    if (! $account->hasRole($role)) {
                        $account->assignRole($role);
                    }
                });
        }
    }

    public function down(): void
    {
        // Backfilled grants cannot be distinguished from pre-existing or subsequent grants.
    }
};
