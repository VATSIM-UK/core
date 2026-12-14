<?php

declare(strict_types=1);

namespace Tests\Unit\Training\Mentoring;

use App\Models\Mship\Account;
use App\Models\Training\Mentoring\ManageMentorsScope;
use App\Policies\Training\Mentoring\ManageMentorsPolicy;
use App\Services\Training\MentorPermissionService;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

class ManageMentorsPolicyTest extends TestCase
{
    use DatabaseTransactions;

    private ManageMentorsPolicy $policy;

    protected function setUp(): void
    {
        parent::setUp();

        $this->policy = app(ManageMentorsPolicy::class);
    }

    #[Test]
    public function view_any_allows_atc_or_pilot_view_permissions_and_denies_others(): void
    {
        $atcViewer = Account::factory()->create();
        $atcViewer->givePermissionTo('training.mentors.view.atc');

        $pilotViewer = Account::factory()->create();
        $pilotViewer->givePermissionTo('training.mentors.view.pilot');

        $account = Account::factory()->create();

        $this->assertTrue($this->policy->viewAny($atcViewer));
        $this->assertTrue($this->policy->viewAny($pilotViewer));
        $this->assertFalse($this->policy->viewAny($account));
    }

    #[Test]
    public function view_and_manage_category_respect_atc_and_pilot_scopes(): void
    {
        $atcViewer = Account::factory()->create();
        $atcViewer->givePermissionTo('training.mentors.view.atc');

        $atcCategory = MentorPermissionService::atcCategories()[0];
        $pilotCategory = MentorPermissionService::pilotCategories()[0];

        $this->assertTrue($this->policy->viewCategory($atcViewer, new ManageMentorsScope, $atcCategory));
        $this->assertFalse($this->policy->viewCategory($atcViewer, new ManageMentorsScope, $pilotCategory));

        $manager = Account::factory()->create();
        $manager->givePermissionTo('training.mentors.manage.atc');

        $this->assertTrue($this->policy->manageCategory($manager, new ManageMentorsScope, $atcCategory));
        $this->assertFalse($this->policy->manageCategory($manager, new ManageMentorsScope, $pilotCategory));
    }
}
