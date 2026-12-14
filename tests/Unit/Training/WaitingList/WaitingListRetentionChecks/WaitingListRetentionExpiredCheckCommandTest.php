<?php

namespace Tests\Unit\Training\WaitingList\WaitingListRetentionChecks;

use App\Jobs\Training\ActionWaitingListRetentionCheckRemoval;
use App\Models\Training\WaitingList\WaitingListRetentionCheck;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Bus;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

class WaitingListRetentionExpiredCheckCommandTest extends TestCase
{
    #[Test]
    public function test_dispatches_removal_jobs_only_for_expired_pending_retention_checks()
    {
        Bus::fake();

        $retentionCheck = WaitingListRetentionCheck::factory()->create([
            'expires_at' => now()->subDays(1),
            'status' => WaitingListRetentionCheck::STATUS_PENDING,
        ]);

        $retentionCheckAlreadyExpired = WaitingListRetentionCheck::factory()->create([
            'expires_at' => now()->subDays(1),
            'status' => WaitingListRetentionCheck::STATUS_EXPIRED,
        ]);

        $nonExpiredRetentionCheck = WaitingListRetentionCheck::factory()->create([
            'expires_at' => now()->addDays(1),
            'status' => WaitingListRetentionCheck::STATUS_PENDING,
        ]);

        Artisan::call('waiting-lists:check-for-expired-retention-checks');

        Bus::assertDispatched(ActionWaitingListRetentionCheckRemoval::class, function ($job) use ($retentionCheck) {
            return $job->retentionCheck->id === $retentionCheck->id;
        });

        Bus::assertNotDispatched(ActionWaitingListRetentionCheckRemoval::class, function ($job) use ($retentionCheckAlreadyExpired) {
            return $job->retentionCheck->id === $retentionCheckAlreadyExpired->id;
        });

        Bus::assertNotDispatched(ActionWaitingListRetentionCheckRemoval::class, function ($job) use ($nonExpiredRetentionCheck) {
            return $job->retentionCheck->id === $nonExpiredRetentionCheck->id;
        });
    }
}
