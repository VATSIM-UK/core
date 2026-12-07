<?php

declare(strict_types=1);

namespace App\Jobs\Events;

use App\Jobs\Concerns\LogsJobFailure;
use App\Jobs\Job;
use App\Models\Events\Event;
use App\Services\Events\EventVatsimNetSyncService;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;

class SyncEventToVatsimNet extends Job implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, LogsJobFailure, SerializesModels;

    public function __construct(
        private readonly int $eventId,
    ) {}

    public function handle(EventVatsimNetSyncService $service): void
    {
        $event = Event::find($this->eventId);

        if ($event === null) {
            return;
        }

        $event->isPublished()
            ? $service->publish($event)
            : $service->unpublish($event);
    }

    protected function logJobContext(): array
    {
        return [
            'event_id' => $this->eventId,
        ];
    }
}
