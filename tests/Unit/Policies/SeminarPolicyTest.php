<?php

namespace Tests\Unit\Policies;

use App\Models\Mship\Account;
use App\Models\Training\Seminar\Seminar;
use App\Policies\Training\SeminarPolicy;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

class SeminarPolicyTest extends TestCase
{
    use DatabaseTransactions;

    private SeminarPolicy $policy;

    protected function setUp(): void
    {
        parent::setUp();

        $this->policy = app(SeminarPolicy::class);
    }

    #[Test]
    public function view_respects_permissions(): void
    {
        // view any allows when user has atc or pilot view permission
        $atcOnly = $this->accountWith('training.seminars.view.atc');
        $pilotOnly = $this->accountWith('training.seminars.view.pilot');
        $wildcard = $this->accountWith('training.seminars.view.*');
        $neither = Account::factory()->create();

        $this->assertTrue($this->policy->viewAny($atcOnly));
        $this->assertTrue($this->policy->viewAny($pilotOnly));
        $this->assertTrue($this->policy->viewAny($wildcard));
        $this->assertFalse($this->policy->viewAny($neither));

        // view respects department permissions
        $atcOnly = $this->accountWith('training.seminars.view.atc');
        $pilotOnly = $this->accountWith('training.seminars.view.pilot');

        $this->assertTrue($this->policy->view($atcOnly, $this->seminar('OBS to S1 Training')));
        $this->assertFalse($this->policy->view($atcOnly, $this->seminar('P1 Training')));
        $this->assertFalse($this->policy->view($atcOnly, $this->seminar('P4 Training')));

        $this->assertTrue($this->policy->view($pilotOnly, $this->seminar('P1 Training')));
        $this->assertTrue($this->policy->view($pilotOnly, $this->seminar('P2 Training')));
        $this->assertTrue($this->policy->view($pilotOnly, $this->seminar('P3 Training')));
        $this->assertTrue($this->policy->view($pilotOnly, $this->seminar('P4 Training')));
        $this->assertFalse($this->policy->view($pilotOnly, $this->seminar('OBS to S1 Training')));

        // view allows wildcard for every training group
        $wildcard = $this->accountWith('training.seminars.view.*');

        foreach (Seminar::ALLOWED_TRAINING_GROUPS as $trainingGroup) {
            $this->assertTrue($this->policy->view($wildcard, $this->seminar($trainingGroup)));
        }

        // view denies without a permission
        $account = Account::factory()->create();

        $this->assertFalse($this->policy->viewAny($account));
        $this->assertFalse($this->policy->view($account, $this->seminar('OBS to S1 Training')));
        $this->assertSame([], $this->policy->allowedTrainingGroups($account, 'view'));

        // view does not follow manage permissions
        $manager = $this->accountWith('training.seminars.manage.atc');

        $this->assertFalse($this->policy->view($manager, $this->seminar('OBS to S1 Training')));
        $this->assertTrue($this->policy->update($manager, $this->seminar('OBS to S1 Training')));
    }

    #[Test]
    public function create_update_and_delete_respect_manage_permissions(): void
    {
        // update and delete respect department permissions
        $atcManager = $this->accountWith('training.seminars.manage.atc');
        $pilotManager = $this->accountWith('training.seminars.manage.pilot');

        $this->assertTrue($this->policy->update($atcManager, $this->seminar('OBS to S1 Training')));
        $this->assertTrue($this->policy->delete($atcManager, $this->seminar('OBS to S1 Training')));
        $this->assertFalse($this->policy->update($atcManager, $this->seminar('P1 Training')));
        $this->assertFalse($this->policy->delete($atcManager, $this->seminar('P1 Training')));

        $this->assertTrue($this->policy->update($pilotManager, $this->seminar('P3 Training')));
        $this->assertTrue($this->policy->delete($pilotManager, $this->seminar('P3 Training')));
        $this->assertFalse($this->policy->update($pilotManager, $this->seminar('OBS to S1 Training')));
        $this->assertFalse($this->policy->delete($pilotManager, $this->seminar('OBS to S1 Training')));

        // update and delete allow wildcard manage permission
        $wildcard = $this->accountWith('training.seminars.manage.*');

        foreach (Seminar::ALLOWED_TRAINING_GROUPS as $trainingGroup) {
            $this->assertTrue($this->policy->update($wildcard, $this->seminar($trainingGroup)));
            $this->assertTrue($this->policy->delete($wildcard, $this->seminar($trainingGroup)));
        }

        // create allows any manage permission
        $this->assertTrue($this->policy->create($this->accountWith('training.seminars.manage.atc')));
        $this->assertTrue($this->policy->create($this->accountWith('training.seminars.manage.pilot')));
        $this->assertTrue($this->policy->create($this->accountWith('training.seminars.manage.*')));

        $this->assertFalse($this->policy->create($this->accountWith('training.seminars.view.atc')));
        $this->assertFalse($this->policy->create(Account::factory()->create()));
    }

    #[Test]
    public function allowed_training_groups_returns_only_permitted_groups(): void
    {
        $this->assertSame(
            ['OBS to S1 Training'],
            $this->policy->allowedTrainingGroups($this->accountWith('training.seminars.view.atc'), 'view')
        );

        $this->assertSame(
            ['P1 Training', 'P2 Training', 'P3 Training', 'P4 Training'],
            $this->policy->allowedTrainingGroups($this->accountWith('training.seminars.view.pilot'), 'view')
        );

        $this->assertSame(
            ['OBS to S1 Training'],
            $this->policy->allowedTrainingGroups($this->accountWith('training.seminars.manage.atc'), 'manage')
        );

        $this->assertSame(
            Seminar::ALLOWED_TRAINING_GROUPS,
            $this->policy->allowedTrainingGroups($this->accountWith('training.seminars.manage.*'), 'manage')
        );
    }

    #[Test]
    public function gate_enforces_the_policy(): void
    {
        $atcViewer = $this->accountWith('training.seminars.view.atc');
        $atcManager = $this->accountWith('training.seminars.manage.atc');

        $obs = $this->seminar('OBS to S1 Training');
        $pilot = $this->seminar('P1 Training');

        $this->assertTrue($atcViewer->can('viewAny', Seminar::class));
        $this->assertTrue($atcViewer->can('view', $obs));
        $this->assertFalse($atcViewer->can('view', $pilot));
        $this->assertFalse($atcViewer->can('update', $obs));

        $this->assertTrue($atcManager->can('create', Seminar::class));
        $this->assertTrue($atcManager->can('update', $obs));
        $this->assertFalse($atcManager->can('update', $pilot));
    }

    private function accountWith(string ...$permissions): Account
    {
        $account = Account::factory()->create();
        $account->givePermissionTo($permissions);

        return $account;
    }

    private function seminar(string $trainingGroup): Seminar
    {
        return new Seminar(['training_group' => $trainingGroup]);
    }
}
