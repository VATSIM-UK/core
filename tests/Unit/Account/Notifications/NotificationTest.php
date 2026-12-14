<?php

namespace Tests\Unit\Account\Notifications;

use App\Models\Sys\Notification;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

class NotificationTest extends TestCase
{
    use DatabaseTransactions;

    #[Test]
    public function it_tracks_read_and_unread_notifications()
    {
        $notification1 = factory(Notification::class)->create(['status' => Notification::STATUS_GENERAL]);
        $notification2 = factory(Notification::class)->create(['status' => Notification::STATUS_GENERAL]);
        $this->assertCount(0, $this->user->readSystemNotifications);
        $this->assertCount(2, $this->user->unread_notifications);
        $this->user->readSystemNotifications()
            ->attach($notification1->id, ['created_at' => Carbon::now()]);
        $this->assertTrue($this->user->hasReadNotification($notification1));
        $this->assertFalse($this->user->hasReadNotification($notification2));
        $this->assertCount(1, $this->user->fresh()->readSystemNotifications);
    }
}
