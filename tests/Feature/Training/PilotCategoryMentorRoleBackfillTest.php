<?php

declare(strict_types=1);

namespace Tests\Feature\Training;

use App\Events\Mship\Roles\RoleAssigned;
use App\Models\Mship\Account;
use App\Models\Mship\Qualification;
use Illuminate\Support\Facades\Event;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

#[Group('migration')]
class PilotCategoryMentorRoleBackfillTest extends TestCase
{
    #[Test]
    #[DataProvider('categories')]
    public function it_only_grants_missing_roles_to_current_core_mentors_once(string $code, string $role): void
    {
        Event::fake([RoleAssigned::class]);
        $mentor = Account::factory()->createQuietly();
        $existing = Account::factory()->createQuietly()->assignRole($role);
        $deleted = Account::factory()->createQuietly(['deleted_at' => now()]);
        $ratingOnly = Account::factory()->createQuietly();
        $qualification = $this->qualification($code);
        $ratingOnly->qualifications()->attach($qualification);

        foreach ([$mentor, $existing, $deleted] as $account) {
            $account->mentorTrainingPositions()->create([
                'mentorable_type' => Qualification::class,
                'mentorable_id' => $qualification->id,
                'created_by' => $this->user->id,
            ]);
        }

        Event::fake([RoleAssigned::class]);
        $migration = require database_path('migrations/2027_01_01_113519_backfill_pilot_category_mentor_roles.php');
        $migration->up();
        $migration->up();

        $this->assertTrue($mentor->fresh()->hasRole($role));
        $this->assertTrue($existing->fresh()->hasRole($role));
        $this->assertFalse($ratingOnly->fresh()->hasRole($role));
        $this->assertFalse($deleted->fresh()->hasRole($role));
        Event::assertDispatchedTimes(RoleAssigned::class, 1);
    }

    public static function categories(): array
    {
        return [
            'P1' => ['PPL', 'P1 Mentor'],
            'P2' => ['IR', 'P2 Mentor'],
            'P3' => ['CMEL', 'P3 Mentor'],
            'P4' => ['ATPL', 'P4 Mentor'],
            'TFP' => ['TFP', 'TFP Mentor'],
        ];
    }

    private function qualification(string $code): Qualification
    {
        return Qualification::firstWhere('code', $code)
            ?? Qualification::factory()->create([
                'code' => $code,
                'type' => $code === 'TFP' ? 'pilot_virtual' : 'pilot',
                'vatsim' => 0,
            ]);
    }
}
