<?php

declare(strict_types=1);

namespace App\Services\Events;

use App\Libraries\VatsimNetBookings;
use App\Models\Atc\Position;
use App\Models\Booking;
use App\Models\Events\Event;
use Illuminate\Http\Client\RequestException;
use Illuminate\Support\Facades\Log;

class EventVatsimNetSyncService
{
    public function __construct(
        private readonly VatsimNetBookings $bookings,
    ) {}

    public function publish(Event $event): void
    {
        if (! $this->enabled($event)) {
            return;
        }

        foreach ($event->positions()->get() as $position) {
            if ($position->isVirtual()) {
                continue;
            }

            $payload = $this->payload($event, $position);

            try {
                $remoteId = $position->pivot->vatsim_net_booking_id;

                if ($remoteId !== null) {
                    // Republish: keep the same entry but move it to the current publisher.
                    $this->bookings->update((int) $remoteId, $payload);

                    continue;
                }

                $this->deleteOverlaps($event, $position);

                $event->positions()->updateExistingPivot($position->id, [
                    'vatsim_net_booking_id' => $this->bookings->create($payload),
                ]);
            } catch (\Throwable $e) {
                Log::warning('Failed to publish event position to .net', [
                    'event_id' => $event->id,
                    'position_id' => $position->id,
                    'exception' => $e,
                ]);
            }
        }
    }

    public function unpublish(Event $event): void
    {
        if ((string) config('services.vatsim-net.bookings.key') === '') {
            return;
        }

        $positions = $event->positions()->wherePivotNotNull('vatsim_net_booking_id')->get();

        foreach ($positions as $position) {
            $remoteId = (int) $position->pivot->vatsim_net_booking_id;

            try {
                $this->bookings->delete($remoteId);
            } catch (RequestException $e) {
                Log::warning('Failed to remove event position from .net', [
                    'event_id' => $event->id,
                    'position_id' => $position->id,
                    'exception' => $e,
                ]);

                if ($e->response->status() !== 404) {
                    continue;
                }
            } catch (\Throwable $e) {
                Log::warning('Failed to remove event position from .net', [
                    'event_id' => $event->id,
                    'position_id' => $position->id,
                    'exception' => $e,
                ]);

                continue;
            }

            $event->positions()->updateExistingPivot($position->id, ['vatsim_net_booking_id' => null]);
        }
    }

    /**
     * @return array<string, int|string>
     */
    private function payload(Event $event, Position $position): array
    {
        return [
            'callsign' => $position->callsign,
            'cid' => (int) $event->published_by,
            'type' => 'event',
            'start' => $event->start->format('Y-m-d H:i:s'),
            'end' => $event->end->format('Y-m-d H:i:s'),
        ];
    }

    private function enabled(Event $event): bool
    {
        return (string) config('services.vatsim-net.bookings.key') !== ''
            && $event->rostered
            && $event->publish_bookings_to_vatsim_net
            && $event->isPublished()
            && $event->published_by !== null;
    }

    private function deleteOverlaps(Event $event, Position $position): void
    {
        // Only standard bookings give way; exams, mentoring, seminars and CTS
        // event imports are safer left in place even if .net then rejects us.
        $overlaps = Booking::query()
            ->where('position_id', $position->id)
            ->where('type', Booking::TYPE_STANDARD)
            ->where('starts_at', '<', $event->end)
            ->where('ends_at', '>', $event->start)
            ->get();

        foreach ($overlaps as $booking) {
            if ($booking->vatsim_net_booking_id !== null) {
                try {
                    $this->bookings->delete((int) $booking->vatsim_net_booking_id);
                } catch (\Throwable $e) {
                    Log::warning('Failed to remove overlapping booking from .net', [
                        'booking_id' => $booking->id,
                        'exception' => $e,
                    ]);
                }
            }

            $booking->deleteQuietly();
        }
    }
}
