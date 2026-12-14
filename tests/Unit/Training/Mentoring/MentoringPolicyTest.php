<?php

declare(strict_types=1);

namespace Tests\Unit\Training\Mentoring;

use App\Models\Cts\Member;
use App\Models\Cts\Session;
use App\Models\Mship\Account;
use App\Models\Training\Mentoring\MentoringScope;
use App\Models\Training\Mentoring\MentorTrainingPosition;
use App\Models\Training\TrainingPlace\TrainingPlace;
use App\Models\Training\TrainingPosition\TrainingPosition;
use App\Policies\Training\Mentoring\MentoringPolicy;
use App\Services\Training\MentoringReportAccessService;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\Gate;
use PHPUnit\Framework\Attributes\Test;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

class MentoringPolicyTest extends TestCase
{
    use DatabaseTransactions;

    private MentoringPolicy $policy;

    protected function setUp(): void
    {
        parent::setUp();

        $this->policy = app(MentoringPolicy::class);
    }

    #[Test]
    public function view_any_allows_mentors_view_all_users_and_tgis_but_denies_others(): void
    {
        $this->assertTrue($this->policy->viewAny($this->createMentorWithPosition('EGLL_APP')));

        $viewAll = Account::factory()->create();
        $viewAll->givePermissionTo('training.mentoring.view.*');
        $this->assertTrue($this->policy->viewAny($viewAll));

        $reportsViewAll = Account::factory()->create();
        $reportsViewAll->givePermissionTo(MentoringReportAccessService::VIEW_ALL_PERMISSION);
        $this->assertTrue($this->policy->viewAny($reportsViewAll));

        Role::firstOrCreate(['name' => 'ATC APP Instructor', 'guard_name' => 'web']);
        $tgi = Account::factory()->create();
        $tgi->assignRole('ATC APP Instructor');
        $this->assertTrue($this->policy->viewAny($tgi));

        $this->assertFalse($this->policy->viewAny(Account::factory()->create()));
    }

    #[Test]
    public function view_allows_the_student_when_member_id_differs_from_account_id(): void
    {
        $student = Account::factory()->create();
        $studentMember = Member::factory()->create([
            'id' => $student->id + 1000,
            'cid' => $student->id,
        ]);
        $session = Session::factory()->create([
            'student_id' => $studentMember->id,
            'filed' => now(),
        ]);

        $this->assertTrue($this->policy->view($student, $session));
    }

    #[Test]
    public function gate_allows_a_mentor_with_permission_for_the_session_position_when_the_student_holds_a_place(): void
    {
        $student = Account::factory()->create();
        $studentMember = Member::factory()->forAccount($student)->create();

        $mentor = $this->createMentorWithPosition('EGLL_APP');
        $session = Session::factory()->create([
            'student_id' => $studentMember->id,
            'position' => 'EGLL_APP',
            'filed' => now(),
        ]);

        $this->createTrainingPlaceFor($student, 'S3 Training');

        $this->assertTrue(Gate::forUser($mentor)->allows('view', $session));
    }

    #[Test]
    public function view_denies_unfiled_reports_even_for_the_mentor_and_view_all_users(): void
    {
        $mentor = Account::factory()->create();
        $mentorMember = Member::factory()->forAccount($mentor)->create();
        $session = Session::factory()->create(['mentor_id' => $mentorMember->id]);

        $this->assertFalse($this->policy->view($mentor, $session));

        $admin = Account::factory()->create();
        $admin->givePermissionTo('training.mentoring.view.*');
        $session = Session::factory()->create(['position' => 'EGLL_APP']);

        $this->assertFalse($this->policy->view($admin, $session));
    }

    #[Test]
    public function view_denies_unrelated_users(): void
    {
        $account = Account::factory()->create();
        $session = Session::factory()->create([
            'position' => 'EGLL_APP',
            'filed' => now(),
        ]);

        $this->assertFalse($this->policy->view($account, $session));
    }

    #[Test]
    public function view_category_allows_only_assigned_categories(): void
    {
        $mentor = $this->createMentorWithPosition('EGLL_APP', 'S3 Training');

        $this->assertTrue($this->policy->viewCategory($mentor, new MentoringScope, 'S3 Training'));
        $this->assertFalse($this->policy->viewCategory($mentor, new MentoringScope, 'S2 Training'));
    }

    #[Test]
    public function reallocate_requires_view_all_or_reallocate_permission(): void
    {
        $session = Session::factory()->create(['position' => 'EGLL_APP']);

        $admin = Account::factory()->create();
        $admin->givePermissionTo('training.mentoring.view.*');
        $this->assertTrue($this->policy->reallocate($admin, $session));

        $manager = Account::factory()->create();
        $manager->givePermissionTo('training.mentoring.sessions.reallocate.*');
        $this->assertTrue($this->policy->reallocate($manager, $session));

        $this->assertFalse($this->policy->reallocate(Account::factory()->create(), $session));
    }

    #[Test]
    public function visible_cts_positions_for_category_includes_all_positions_for_view_all_users(): void
    {
        $admin = Account::factory()->create();
        $admin->givePermissionTo('training.mentoring.view.*');

        TrainingPosition::factory()->create([
            'category' => 'S3 Training',
            'cts_positions' => ['EGLL_APP', 'EGKK_APP'],
        ]);

        $positions = $this->policy->visibleCtsPositionsForCategory($admin, new MentoringScope, 'S3 Training');

        $this->assertContains('EGLL_APP', $positions);
        $this->assertContains('EGKK_APP', $positions);
    }

    private function createMentorWithPosition(string $callsign, string $category = 'S3 Training'): Account
    {
        $account = Account::factory()->create();

        $trainingPosition = TrainingPosition::factory()->create([
            'category' => $category,
            'cts_positions' => [$callsign],
        ]);

        MentorTrainingPosition::create([
            'account_id' => $account->id,
            'mentorable_type' => TrainingPosition::class,
            'mentorable_id' => $trainingPosition->id,
            'created_by' => $account->id,
        ]);

        return $account;
    }

    private function createTrainingPlaceFor(Account $student, string $category): TrainingPlace
    {
        return TrainingPlace::factory()
            ->forTrainingPosition(TrainingPosition::factory()->create([
                'category' => $category,
                'cts_positions' => ['EGLL_APP'],
            ]))
            ->createQuietly(['account_id' => $student->id]);
    }
}
