<?php

namespace Tests\Unit\VisitTransfer;

use App\Enums\VTCheckStatus;
use App\Models\Mship\Account;
use App\Models\VisitTransfer\Application;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Tests\TestCase;

class ApplicationPolicyTest extends TestCase
{
    use DatabaseTransactions;

    protected Account $user;

    protected function setUp(): void
    {
        parent::setUp();

        $this->user = Account::factory()->create();

        $this->user->givePermissionTo(['vt.application.view.*', 'vt.application.accept.*', 'vt.application.reject.*', 'vt.application.complete.*', 'vt.application.modify.*']);
    }

    public static function providerApplicationState(): array
    {
        // Application Status, Checks Met, Can Accept, Can Reject, Can Complete, Can Cancel
        return [
            [Application::STATUS_CANCELLED, VTCheckStatus::Failed, false, false, false],
            [Application::STATUS_IN_PROGRESS, VTCheckStatus::Failed, false, true, false],
            [Application::STATUS_SUBMITTED, VTCheckStatus::Passed, true, true, false],
            [Application::STATUS_UNDER_REVIEW, VTCheckStatus::Passed, true, true, false],
            [Application::STATUS_ACCEPTED, VTCheckStatus::Passed, false, false, true],
        ];
    }

    public function test_actions_policy()
    {
        foreach (self::providerApplicationState() as [$status, $checks_met, $can_accept, $can_reject, $can_complete]) {
            $this->assertActionsPolicy($status, $checks_met, $can_accept, $can_reject, $can_complete);
        }
    }

    private function assertActionsPolicy($status, $checks_met, $can_accept, $can_reject, $can_complete): void
    {
        $application = Application::factory()->create([
            'status' => $status,
            'check_outcome_90_day' => $checks_met,
            'check_outcome_50_hours' => $checks_met,
        ]);

        $policy = app(\App\Policies\VisitTransfer\ApplicationPolicy::class);

        $this->assertEquals($can_accept, $policy->accept($this->user, $application));
        $this->assertEquals($can_reject, $policy->reject($this->user, $application));
        $this->assertEquals($can_complete, $policy->complete($this->user, $application));
    }

    public function test_applicant_cannot_accept_their_own_application()
    {
        $application = Application::factory()->create([
            'account_id' => $this->user->id,
            'status' => Application::STATUS_SUBMITTED,
            'check_outcome_90_day' => VTCheckStatus::Passed,
            'check_outcome_50_hours' => VTCheckStatus::Passed,
        ]);

        $policy = app(\App\Policies\VisitTransfer\ApplicationPolicy::class);

        $this->assertFalse($policy->accept($this->user, $application));
    }

    public function test_change_facility_and_reopen_for_review_policies()
    {
        $policy = app(\App\Policies\VisitTransfer\ApplicationPolicy::class);

        // Change facility is allowed for an accepted application
        $application = Application::factory()->create([
            'status' => Application::STATUS_ACCEPTED,
        ]);

        $this->assertTrue($policy->changeFacility($this->user, $application));

        // Reopen for review is allowed for a rejected application
        $rejected = Application::factory()->create([
            'status' => Application::STATUS_REJECTED,
        ]);

        $this->assertTrue($policy->reopenForReview($this->user, $rejected));

        // ...but requires the accept permission
        $this->assertFalse($policy->reopenForReview(Account::factory()->create(), $rejected));

        // Reopen for review is not allowed for a non-rejected application
        foreach ([
            Application::STATUS_SUBMITTED,
            Application::STATUS_UNDER_REVIEW,
            Application::STATUS_ACCEPTED,
            Application::STATUS_CANCELLED,
            Application::STATUS_WITHDRAWN,
        ] as $status) {
            $application = Application::factory()->create([
                'status' => $status,
            ]);

            $this->assertFalse($policy->reopenForReview($this->user, $application), $status);
        }
    }
}
