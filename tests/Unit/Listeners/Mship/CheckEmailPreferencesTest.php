<?php

namespace Tests\Unit\Listeners\Mship;

use App\Enums\EmailType;
use App\Listeners\Mship\CheckEmailPreferences;
use App\Models\Mship\Account;
use App\Notifications\Contracts\HasEmailType;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Notifications\Events\NotificationSending;
use Illuminate\Notifications\Notification;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

class CheckEmailPreferencesTest extends TestCase
{
    use DatabaseTransactions;

    private CheckEmailPreferences $listener;

    protected function setUp(): void
    {
        parent::setUp();
        $this->listener = new CheckEmailPreferences;
    }

    private function buildEvent(object $notifiable, Notification $notification): NotificationSending
    {
        return new NotificationSending(
            $notifiable,
            $notification,
            'mail'
        );
    }

    #[Test]
    public function it_only_blocks_mail_when_the_email_type_is_disabled(): void
    {
        $account = Account::factory()->create();

        // Notification without an email type
        $notification = new class extends Notification
        {
            public function via($notifiable)
            {
                return ['mail'];
            }
        };

        $this->assertTrue($this->listener->handle($this->buildEvent($account, $notification)));

        $notification = $this->notificationFor(EmailType::ExamAccepted);

        // Email enabled
        $this->assertTrue($this->listener->handle($this->buildEvent($account, $notification)));

        // Notifiable without an isEmailEnabled method
        $notifiable = new class
        {
            // No isEmailEnabled method
        };

        $this->assertTrue($this->listener->handle($this->buildEvent($notifiable, $notification)));

        // Email disabled
        $account->setEmailEnabled(EmailType::ExamAccepted, false);

        $this->assertFalse($this->listener->handle($this->buildEvent($account->fresh(), $notification)));
    }

    private function notificationFor(EmailType $type): Notification
    {
        return new class($type) extends Notification implements HasEmailType
        {
            public function __construct(private EmailType $type) {}

            public function getEmailType(): EmailType
            {
                return $this->type;
            }

            public function via($notifiable)
            {
                return ['mail'];
            }
        };
    }
}
