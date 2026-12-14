<?php

namespace Tests\Feature\TrainingPanel\Exams;

use App\Filament\Training\Pages\Exam\ManageExaminers;
use App\Models\Mship\Account;
use Illuminate\Support\Facades\Queue;
use Livewire\Livewire;
use PHPUnit\Framework\Attributes\Test;
use Spatie\Permission\Models\Role;
use Tests\Feature\TrainingPanel\BaseTrainingPanelTestCase;

class ManageExaminersTest extends BaseTrainingPanelTestCase
{
    private const array PILOT_ROLES = [
        'p1' => 'Pilot Examiner (P1)',
        'p2' => 'Pilot Examiner (P2)',
        'p3' => 'Pilot Examiner (P3)',
    ];

    protected function setUp(): void
    {
        parent::setUp();

        Queue::fake();
    }

    #[Test]
    public function it_loads_when_user_has_view_wildcard_permission(): void
    {
        $this->panelUser->givePermissionTo('training.examiners.view.*');

        Livewire::actingAs($this->panelUser)
            ->test(ManageExaminers::class)
            ->assertSuccessful();
    }

    #[Test]
    public function it_defaults_to_obs_role_for_atc_only_users(): void
    {
        $this->panelUser->givePermissionTo('training.examiners.view.atc');

        Livewire::actingAs($this->panelUser)
            ->test(ManageExaminers::class)
            ->assertSuccessful()
            ->assertSet('role', 'obs');

        // Invalid role query is normalised to obs
        Livewire::actingAs($this->panelUser)
            ->test(ManageExaminers::class, ['role' => 'invalid'])
            ->assertSet('role', 'obs');

        // Pilot roles cannot be reached via the URL
        Livewire::actingAs($this->panelUser)
            ->test(ManageExaminers::class, ['role' => 'p1'])
            ->assertSet('role', 'obs');
    }

    #[Test]
    public function it_defaults_to_p1_when_user_lacks_atc_view_permission(): void
    {
        $this->panelUser->givePermissionTo('training.examiners.view.pilot');

        Livewire::actingAs($this->panelUser)
            ->test(ManageExaminers::class)
            ->assertSuccessful()
            ->assertSet('role', 'p1');

        // ATC roles cannot be reached via the URL
        Livewire::actingAs($this->panelUser)
            ->test(ManageExaminers::class, ['role' => 'obs'])
            ->assertSet('role', 'p1');
    }

    #[Test]
    public function it_lists_accounts_with_the_selected_atc_examiner_role(): void
    {
        $this->panelUser->givePermissionTo('training.examiners.view.atc');

        $obsExaminer = Account::factory()->createQuietly();
        $obsExaminer->assignRole(Role::findByName('ATC Examiner (OBS)', 'web'));

        $twrExaminer = Account::factory()->createQuietly();
        $twrExaminer->assignRole(Role::findByName('ATC Examiner (TWR)', 'web'));

        Livewire::actingAs($this->panelUser)
            ->test(ManageExaminers::class)
            ->assertSet('role', 'obs')
            ->assertSee($obsExaminer->name)
            ->assertDontSee($twrExaminer->name);

        Livewire::actingAs($this->panelUser)
            ->test(ManageExaminers::class, ['role' => 'twr'])
            ->assertSet('role', 'twr')
            ->assertSee($twrExaminer->name)
            ->assertDontSee($obsExaminer->name);
    }

    #[Test]
    public function it_lists_pilot_examiners_for_the_correct_role(): void
    {
        $this->panelUser->givePermissionTo([
            'training.examiners.view.atc',
            'training.examiners.view.pilot',
        ]);

        $examiners = [];
        foreach (self::PILOT_ROLES as $roleKey => $roleName) {
            $examiners[$roleKey] = Account::factory()->createQuietly();
            $examiners[$roleKey]->assignRole(Role::findByName($roleName, 'web'));
        }

        $atcExaminer = Account::factory()->createQuietly();
        $atcExaminer->assignRole(Role::findByName('ATC Examiner (OBS)', 'web'));

        foreach (array_keys(self::PILOT_ROLES) as $roleKey) {
            $component = Livewire::actingAs($this->panelUser)
                ->test(ManageExaminers::class, ['role' => $roleKey])
                ->assertSet('role', $roleKey)
                ->assertSee($examiners[$roleKey]->name)
                ->assertDontSee($atcExaminer->name);

            foreach ($examiners as $otherRoleKey => $otherExaminer) {
                if ($otherRoleKey !== $roleKey) {
                    $component->assertDontSee($otherExaminer->name);
                }
            }
        }
    }

    #[Test]
    public function atc_manage_permission_only_grants_manage_access_to_atc_roles(): void
    {
        $this->panelUser->givePermissionTo([
            'training.examiners.view.atc',
            'training.examiners.view.pilot',
            'training.examiners.manage.atc',
        ]);

        $atcExaminer = Account::factory()->createQuietly();
        $atcExaminer->assignRole(Role::findByName('ATC Examiner (OBS)', 'web'));

        $pilotExaminer = Account::factory()->createQuietly();
        $pilotExaminer->assignRole(Role::findByName('Pilot Examiner (P1)', 'web'));

        Livewire::actingAs($this->panelUser)
            ->test(ManageExaminers::class, ['role' => 'obs'])
            ->assertTableActionVisible('addMember')
            ->assertTableActionVisible('remove', $atcExaminer);

        Livewire::actingAs($this->panelUser)
            ->test(ManageExaminers::class, ['role' => 'p1'])
            ->assertTableActionHidden('addMember')
            ->assertTableActionHidden('remove', $pilotExaminer);
    }

    #[Test]
    public function pilot_manage_permission_only_grants_manage_access_to_pilot_roles(): void
    {
        $this->panelUser->givePermissionTo([
            'training.examiners.view.atc',
            'training.examiners.view.pilot',
            'training.examiners.manage.pilot',
        ]);

        $atcExaminer = Account::factory()->createQuietly();
        $atcExaminer->assignRole(Role::findByName('ATC Examiner (OBS)', 'web'));

        $pilotExaminer = Account::factory()->createQuietly();
        $pilotExaminer->assignRole(Role::findByName('Pilot Examiner (P1)', 'web'));

        Livewire::actingAs($this->panelUser)
            ->test(ManageExaminers::class, ['role' => 'p1'])
            ->assertTableActionVisible('addMember')
            ->assertTableActionVisible('remove', $pilotExaminer);

        Livewire::actingAs($this->panelUser)
            ->test(ManageExaminers::class, ['role' => 'obs'])
            ->assertTableActionHidden('addMember')
            ->assertTableActionHidden('remove', $atcExaminer);
    }

    #[Test]
    public function it_shows_manage_actions_when_user_has_manage_wildcard_permission(): void
    {
        $this->panelUser->givePermissionTo([
            'training.examiners.view.atc',
            'training.examiners.manage.*',
        ]);

        $examiner = Account::factory()->createQuietly();
        $examiner->assignRole(Role::findByName('ATC Examiner (OBS)', 'web'));

        Livewire::actingAs($this->panelUser)
            ->test(ManageExaminers::class)
            ->assertTableActionVisible('addMember')
            ->assertTableActionVisible('remove', $examiner);
    }

    #[Test]
    public function it_can_assign_and_remove_the_active_atc_examiner_role(): void
    {
        $this->panelUser->givePermissionTo([
            'training.examiners.view.atc',
            'training.examiners.manage.atc',
        ]);

        $target = Account::factory()->createQuietly();
        $obsRole = Role::findByName('ATC Examiner (OBS)', 'web');

        $this->assertFalse($target->hasRole($obsRole));

        Livewire::actingAs($this->panelUser)
            ->test(ManageExaminers::class)
            ->callTableAction('addMember', data: ['account_id' => $target->id])
            ->assertHasNoTableActionErrors();

        $target = $target->fresh();
        $this->assertTrue($target->hasRole($obsRole));

        Livewire::actingAs($this->panelUser)
            ->test(ManageExaminers::class)
            ->callTableAction('remove', $target)
            ->assertHasNoTableActionErrors();

        $this->assertFalse($target->fresh()->hasRole($obsRole));
    }

    #[Test]
    public function it_can_assign_and_remove_each_pilot_examiner_role(): void
    {
        $this->panelUser->givePermissionTo([
            'training.examiners.view.pilot',
            'training.examiners.manage.pilot',
        ]);

        foreach (self::PILOT_ROLES as $roleKey => $roleName) {
            $target = Account::factory()->createQuietly();
            $pilotRole = Role::findByName($roleName, 'web');

            $this->assertFalse($target->hasRole($pilotRole));

            Livewire::actingAs($this->panelUser)
                ->test(ManageExaminers::class, ['role' => $roleKey])
                ->callTableAction('addMember', data: ['account_id' => $target->id])
                ->assertHasNoTableActionErrors();

            $target = $target->fresh();
            $this->assertTrue($target->hasRole($pilotRole), "{$roleName} was not assigned.");

            // Only the active pilot role is assigned
            foreach (self::PILOT_ROLES as $otherRoleName) {
                if ($otherRoleName !== $roleName) {
                    $this->assertFalse($target->hasRole($otherRoleName), "{$otherRoleName} was assigned on the {$roleKey} page.");
                }
            }

            Livewire::actingAs($this->panelUser)
                ->test(ManageExaminers::class, ['role' => $roleKey])
                ->callTableAction('remove', $target)
                ->assertHasNoTableActionErrors();

            $this->assertFalse($target->fresh()->hasRole($pilotRole), "{$roleName} was not removed.");
        }
    }
}
