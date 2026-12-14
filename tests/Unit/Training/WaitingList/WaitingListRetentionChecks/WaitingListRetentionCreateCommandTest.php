<?php

namespace Tests\Unit\Training\WaitingList\WaitingListRetentionChecks;

use App\Models\Mship\Account;
use App\Models\Training\WaitingList;
use App\Models\Training\WaitingList\WaitingListRetentionCheck;
use App\Notifications\Training\WaitingListRetentionCheckAccountNotification;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Notification;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

class WaitingListRetentionCreateCommandTest extends TestCase
{
    use DatabaseTransactions;

    #[Test]
    public function test_creates_retention_checks_after_three_months_on_list_only_when_enabled()
    {
        Notification::fake();

        $disabledWaitingList = WaitingList::factory()->create([
            'retention_checks_enabled' => false,
        ]);
        $disabledAccount = Account::factory()->create();
        $disabledWaitingListAccount = $disabledWaitingList->addToWaitingList($disabledAccount, $this->privacc, now()->subMonths(3)->subDays(1));

        $waitingList = WaitingList::factory()->create([
            'retention_checks_enabled' => true,
            'retention_checks_months' => 3,
        ]);
        $account = Account::factory()->create();
        $waitingListAccount = $waitingList->addToWaitingList($account, $this->privacc, now()->subMonths(3)->subDays(1));

        Artisan::call('waiting-lists:create-retention-checks');

        $this->assertDatabaseMissing('training_waiting_list_retention_checks', [
            'waiting_list_account_id' => $disabledWaitingListAccount->id,
        ]);

        $this->assertDatabaseHas('training_waiting_list_retention_checks', [
            'waiting_list_account_id' => $waitingListAccount->id,
            'status' => WaitingListRetentionCheck::STATUS_PENDING,
        ]);
        Notification::assertSentTo($account, WaitingListRetentionCheckAccountNotification::class);
    }

    #[Test]
    public function test_creates_new_retention_check_when_previous_check_email_date_is_old()
    {
        Notification::fake();

        $waitingList = WaitingList::factory()->create([
            'retention_checks_enabled' => true,
            'retention_checks_months' => 3,
        ]);

        $account = Account::factory()->create();
        $waitingListAccount = $waitingList->addToWaitingList($account, $this->privacc, now()->subMonths(7));

        // Create an existing retention check that's 4 months old and has since expired
        $existingCheck = WaitingListRetentionCheck::factory()->create([
            'waiting_list_account_id' => $waitingListAccount->id,
            'status' => WaitingListRetentionCheck::STATUS_EXPIRED,
            'created_at' => now()->subMonths(4)->subDays(2),
            'email_sent_at' => now()->subMonths(4),
            'token' => 'existing-token',
        ]);
        $existingCheck->save();

        Artisan::call('waiting-lists:create-retention-checks');

        // Should have 2 retention checks: the original one we created and a new one
        $this->assertEquals(2, $waitingListAccount->retentionChecks()->count());

        // Check that the newest one was created just now
        $latestCheck = $waitingListAccount->retentionChecks()->latest('created_at')->first();
        $this->assertNotEquals($existingCheck->id, $latestCheck->id);
        $this->assertEquals(WaitingListRetentionCheck::STATUS_PENDING, $latestCheck->status);

        Notification::assertSentTo($account, WaitingListRetentionCheckAccountNotification::class);
    }
}
