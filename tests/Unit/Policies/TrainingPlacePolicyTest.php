<?php

namespace Tests\Unit\Policies;

use App\Models\Mship\Account;
use App\Models\Mship\Qualification;
use App\Models\Training\TrainingPlace\TrainingPlace;
use App\Models\Training\TrainingPosition\TrainingPosition;
use App\Models\Training\WaitingList;
use App\Policies\TrainingPlacePolicy;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

class TrainingPlacePolicyTest extends TestCase
{
    use DatabaseTransactions;

    private TrainingPlacePolicy $policy;

    protected function setUp(): void
    {
        parent::setUp();

        $this->policy = app(TrainingPlacePolicy::class);
    }

    #[Test]
    public function view_respects_department_permissions(): void
    {
        // view any allows when user has atc or pilot view permission
        $atcOnly = Account::factory()->create();
        $atcOnly->givePermissionTo('training.training-places.view.atc');

        $pilotOnly = Account::factory()->create();
        $pilotOnly->givePermissionTo('training.training-places.view.pilot');

        $neither = Account::factory()->create();

        $this->assertTrue($this->policy->viewAny($atcOnly));
        $this->assertTrue($this->policy->viewAny($pilotOnly));
        $this->assertFalse($this->policy->viewAny($neither));

        // view any allows wildcard view permission
        $account = Account::factory()->create();
        $account->givePermissionTo('training.training-places.view.*');

        $this->assertTrue($this->policy->viewAny($account));

        // view respects department permissions
        $atcPlace = TrainingPlace::withoutEvents(fn () => TrainingPlace::factory()
            ->forTrainingPosition(TrainingPosition::factory()->create())
            ->create());

        $qualification = Qualification::firstWhere('code', 'PPL')
            ?? Qualification::factory()->create(['code' => 'PPL', 'type' => 'pilot']);

        $pilotPlace = TrainingPlace::withoutEvents(fn () => TrainingPlace::factory()
            ->forQualification($qualification)
            ->create());

        $atcOnly = Account::factory()->create();
        $atcOnly->givePermissionTo('training.training-places.view.atc');

        $pilotOnly = Account::factory()->create();
        $pilotOnly->givePermissionTo('training.training-places.view.pilot');

        $this->assertTrue($this->policy->view($atcOnly, $atcPlace));
        $this->assertFalse($this->policy->view($atcOnly, $pilotPlace));

        $this->assertTrue($this->policy->view($pilotOnly, $pilotPlace));
        $this->assertFalse($this->policy->view($pilotOnly, $atcPlace));

        // view allows wildcard for either department
        $atcPlace = TrainingPlace::withoutEvents(fn () => TrainingPlace::factory()
            ->forTrainingPosition(TrainingPosition::factory()->create())
            ->create());

        $qualification = Qualification::firstWhere('code', 'PPL')
            ?? Qualification::factory()->create(['code' => 'PPL', 'type' => 'pilot']);

        $pilotPlace = TrainingPlace::withoutEvents(fn () => TrainingPlace::factory()
            ->forQualification($qualification)
            ->create());

        $account = Account::factory()->create();
        $account->givePermissionTo('training.training-places.view.*');

        $this->assertTrue($this->policy->view($account, $atcPlace));
        $this->assertTrue($this->policy->view($account, $pilotPlace));
        $this->assertTrue($this->policy->canViewDepartment($account, WaitingList::ATC_DEPARTMENT));
        $this->assertTrue($this->policy->canViewDepartment($account, WaitingList::PILOT_DEPARTMENT));

        // view allows both department permissions together
        $atcPlace = TrainingPlace::withoutEvents(fn () => TrainingPlace::factory()
            ->forTrainingPosition(TrainingPosition::factory()->create())
            ->create());

        $qualification = Qualification::firstWhere('code', 'PPL')
            ?? Qualification::factory()->create(['code' => 'PPL', 'type' => 'pilot']);

        $pilotPlace = TrainingPlace::withoutEvents(fn () => TrainingPlace::factory()
            ->forQualification($qualification)
            ->create());

        $account = Account::factory()->create();
        $account->givePermissionTo([
            'training.training-places.view.atc',
            'training.training-places.view.pilot',
        ]);

        $this->assertTrue($this->policy->viewAny($account));
        $this->assertTrue($this->policy->view($account, $atcPlace));
        $this->assertTrue($this->policy->view($account, $pilotPlace));
    }

    #[Test]
    public function create_adhoc_respects_permissions(): void
    {
        // create adhoc with atc permission allows atc department via gate
        $account = Account::factory()->create();
        $account->givePermissionTo('training.training-places.create-adhoc.atc');

        $this->assertTrue($account->can('createAdhoc', [TrainingPlace::class, WaitingList::ATC_DEPARTMENT]));
        $this->assertFalse($account->can('createAdhoc', [TrainingPlace::class, WaitingList::PILOT_DEPARTMENT]));

        // create adhoc with pilot permission allows pilot department via gate
        $account = Account::factory()->create();
        $account->givePermissionTo('training.training-places.create-adhoc.pilot');

        $this->assertTrue($account->can('createAdhoc', [TrainingPlace::class, WaitingList::PILOT_DEPARTMENT]));
        $this->assertFalse($account->can('createAdhoc', [TrainingPlace::class, WaitingList::ATC_DEPARTMENT]));

        // create adhoc with bare permission allows either department
        $account = Account::factory()->create();
        $account->givePermissionTo('training.training-places.create-adhoc');

        $this->assertTrue($account->can('createAdhoc', [TrainingPlace::class, WaitingList::ATC_DEPARTMENT]));
        $this->assertTrue($account->can('createAdhoc', [TrainingPlace::class, WaitingList::PILOT_DEPARTMENT]));
        $this->assertTrue($this->policy->createAdhoc($account));

        // create adhoc without permission denies
        $account = Account::factory()->create();

        $this->assertFalse($account->can('createAdhoc', [TrainingPlace::class, WaitingList::ATC_DEPARTMENT]));
        $this->assertFalse($account->can('createAdhoc', TrainingPlace::class));
    }
}
