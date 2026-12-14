<?php

declare(strict_types=1);

namespace Tests\Unit\Console\Commands\Training;

use App\Models\Cts\Member;
use App\Models\Cts\Session;
use App\Models\Mship\Account;
use App\Notifications\Training\Mentoring\MentoringReportOutstandingNotification;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\Notification;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

class CheckForPendingMentoringReportsCommandTest extends TestCase
{
    use DatabaseTransactions;

    private Account $mentorAccount;

    private Member $mentorMember;

    protected function setUp(): void
    {
        parent::setUp();

        $this->mentorAccount = Account::factory()->create();
        $this->mentorMember = Member::factory()->create([
            'id' => $this->mentorAccount->id,
            'cid' => $this->mentorAccount->id,
        ]);
    }

    private function createSession(array $overrides = []): Session
    {
        return Session::factory()->create(array_merge([
            'mentor_id' => $this->mentorMember->id,
            'filed' => null,
            'cancelled_datetime' => null,
            'noShow' => 0,
            'taken_date' => now()->subDays(4),
            'taken_from' => now()->format('H:i:s'),
        ], $overrides));
    }

    /**
     * Create a session whose combined taken_date + taken_from equals the given instant.
     */
    private function createSessionTakenAt(Carbon $takenAt, array $overrides = []): Session
    {
        return $this->createSession(array_merge([
            'taken_date' => $takenAt->toDateString(),
            'taken_from' => $takenAt->format('H:i:s'),
        ], $overrides));
    }

    #[Test]
    public function it_does_not_send_notification_for_sessions_that_do_not_need_a_report(): void
    {
        // Filed report
        $this->createSession(['filed' => now()]);

        // Cancelled session
        $this->createSession(['cancelled_datetime' => now()]);

        // No-show session
        $this->createSession(['noShow' => 1]);

        // Session within 72 hours
        $this->createSession(['taken_date' => now()->subHours(48)]);

        // taken_date alone is over 72 hours but combined with taken_from it is not
        $this->createSessionTakenAt(now()->subHours(71));

        $this->artisan('training:check-for-pending-mentoring-reports')->assertExitCode(0);
        Notification::assertNothingSent();
    }

    #[Test]
    public function it_sends_notification_when_combined_taken_date_and_taken_from_is_over_72_hours(): void
    {
        $this->createSessionTakenAt(now()->subHours(73));

        $this->artisan('training:check-for-pending-mentoring-reports')->assertExitCode(0);
        Notification::assertSentTo($this->mentorAccount, MentoringReportOutstandingNotification::class);
    }
}
