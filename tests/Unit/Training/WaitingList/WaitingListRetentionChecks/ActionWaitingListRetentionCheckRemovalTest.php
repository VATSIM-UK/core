<?php

namespace Tests\Unit\Training\WaitingList\WaitingListRetentionChecks;

use App\Jobs\Training\ActionWaitingListRetentionCheckRemoval;
use App\Models\Mship\Account;
use App\Models\Training\WaitingList;
use App\Models\Training\WaitingList\WaitingListRetentionCheck;
use App\Models\VisitTransfer\Application;
use App\Models\VisitTransfer\Facility;
use Illuminate\Support\Facades\Notification;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

class ActionWaitingListRetentionCheckRemovalTest extends TestCase
{
    private WaitingListRetentionCheck $retentionCheck;

    private Account $account;

    private WaitingList $waitingList;

    private Facility $facility;

    protected function setUp(): void
    {
        parent::setUp();

        Notification::fake();

        $this->account = Account::factory()->create();
        $this->waitingList = WaitingList::factory()->create();
        $this->facility = Facility::factory()->create();

        $waitingListAccount = $this->waitingList->addToWaitingList($this->account, $this->account);

        $this->retentionCheck = WaitingListRetentionCheck::factory()->create([
            'waiting_list_account_id' => $waitingListAccount->id,
            'expires_at' => now()->subDay(),
            'status' => WaitingListRetentionCheck::STATUS_PENDING,
        ]);
    }

    private function setWaitingListAsVt(bool $isVt = true): void
    {
        $this->waitingList->update(['feature_toggles' => ['is_vt' => $isVt]]);
        $this->waitingList->refresh();
    }

    private function makeAcceptedApplication(Account $account): Application
    {
        return Application::factory()->create([
            'account_id' => $account->id,
            'facility_id' => $this->facility->id,
            'status' => Application::STATUS_ACCEPTED,
            'type' => Application::TYPE_VISIT,
            'training_team' => 'atc',
        ]);
    }

    #[Test]
    public function it_cancels_only_the_accounts_accepted_vt_applications_when_the_waiting_list_is_a_vt_list(): void
    {
        $this->setWaitingListAsVt();

        $applicationOne = $this->makeAcceptedApplication($this->account);
        $applicationTwo = $this->makeAcceptedApplication($this->account);

        $submittedApplication = Application::factory()->create([
            'account_id' => $this->account->id,
            'facility_id' => $this->facility->id,
            'status' => Application::STATUS_SUBMITTED,
        ]);

        $otherAccount = Account::factory()->create();
        $otherAccountApplication = $this->makeAcceptedApplication($otherAccount);

        (new ActionWaitingListRetentionCheckRemoval($this->retentionCheck))->handle();

        $this->assertEquals(Application::STATUS_CANCELLED, $applicationOne->fresh()->status);
        $this->assertEquals(Application::STATUS_CANCELLED, $applicationTwo->fresh()->status);
        $this->assertEquals(Application::STATUS_SUBMITTED, $submittedApplication->fresh()->status);
        $this->assertEquals(Application::STATUS_ACCEPTED, $otherAccountApplication->fresh()->status);
    }

    #[Test]
    public function it_does_not_cancel_vt_applications_when_the_waiting_list_is_not_a_vt_list(): void
    {
        $this->setWaitingListAsVt(false);

        $application = $this->makeAcceptedApplication($this->account);

        (new ActionWaitingListRetentionCheckRemoval($this->retentionCheck))->handle();

        $this->assertEquals(Application::STATUS_ACCEPTED, $application->fresh()->status);
    }
}
