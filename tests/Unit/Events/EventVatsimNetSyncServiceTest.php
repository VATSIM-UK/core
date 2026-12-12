<?php

declare(strict_types=1);

namespace Tests\Unit\Events;

use App\Models\Atc\Position;
use App\Models\Booking;
use App\Models\Events\Event;
use App\Models\Mship\Account;
use App\Services\Events\EventVatsimNetSyncService;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

class EventVatsimNetSyncServiceTest extends TestCase
{
    private EventVatsimNetSyncService $service;

    private Account $publisher;

    protected function setUp(): void
    {
        parent::setUp();

        config(['services.vatsim-net.bookings.key' => 'test-key']);

        $this->service = app(EventVatsimNetSyncService::class);
        $this->publisher = Account::factory()->create();
    }

    #[Test]
    public function it_creates_an_event_booking_per_real_position_with_the_publisher_cid(): void
    {
        Http::fake(['atc-bookings.vatsim.net/*' => Http::response(['id' => 501], 201)]);

        $event = $this->makeEvent();
        $tower = $this->attach($event, 'EGKK_TWR');
        $this->attach($event, 'EGKK_GND');

        $this->service->publish($event);

        Http::assertSentCount(2);

        Http::assertSent(fn ($request): bool => $request['callsign'] === 'EGKK_TWR'
            && $request['cid'] === $this->publisher->id
            && $request['type'] === 'event'
            && $request['start'] === $event->start->format('Y-m-d H:i:s')
            && $request['end'] === $event->end->format('Y-m-d H:i:s'));

        $this->assertSame(501, (int) $event->positions()->find($tower->id)->pivot->vatsim_net_booking_id);
    }

    #[Test]
    public function it_sends_nothing_when_the_event_has_no_positions(): void
    {
        Http::fake();

        $this->service->publish($this->makeEvent());

        Http::assertNothingSent();
    }

    #[Test]
    public function it_skips_virtual_positions(): void
    {
        Http::fake(['atc-bookings.vatsim.net/*' => Http::response(['id' => 1], 201)]);

        $event = $this->makeEvent();
        $this->attach($event, 'EGKK_TWR');
        $this->attach($event, 'EGKK_APP', virtual: true);

        $this->service->publish($event);

        Http::assertSentCount(1);
        Http::assertSent(fn ($request): bool => $request['callsign'] === 'EGKK_TWR');
    }

    #[Test]
    public function it_skips_a_non_rostered_event(): void
    {
        Http::fake();

        $event = $this->makeEvent(rostered: false);
        $this->attach($event, 'EGKK_TWR');

        $this->service->publish($event);

        Http::assertNothingSent();
    }

    #[Test]
    public function it_skips_a_draft_event(): void
    {
        Http::fake();

        $event = Event::factory()->create(['rostered' => true]);
        $this->attach($event, 'EGKK_TWR');

        $this->service->publish($event);

        Http::assertNothingSent();
    }

    #[Test]
    public function it_skips_when_net_publishing_is_disabled(): void
    {
        Http::fake();

        $event = Event::factory()->published($this->publisher)->create([
            'rostered' => true,
            'publish_bookings_to_vatsim_net' => false,
        ]);
        $this->attach($event, 'EGKK_TWR');

        $this->service->publish($event);

        Http::assertNothingSent();
    }

    #[Test]
    public function it_updates_positions_that_already_have_a_remote_id(): void
    {
        Http::fake(['atc-bookings.vatsim.net/*' => Http::response(['id' => 77], 200)]);

        $event = $this->makeEvent();
        $this->attach($event, 'EGKK_TWR');
        $republisher = Account::factory()->create();
        $event->update(['published_by' => $republisher->id]);
        $event->positions()->updateExistingPivot($event->positions()->first()->id, ['vatsim_net_booking_id' => 77]);

        $this->service->publish($event);

        Http::assertSentCount(1);
        Http::assertSent(fn ($request): bool => $request->method() === 'PUT'
            && str_ends_with($request->url(), '/booking/77')
            && $request['cid'] === $republisher->id);
    }

    #[Test]
    public function it_sends_nothing_when_every_position_is_virtual(): void
    {
        Http::fake();

        $event = $this->makeEvent();
        $this->attach($event, 'EGKK_TWR', virtual: true);
        $this->attach($event, 'EGKK_GND', virtual: true);

        $this->service->publish($event);

        Http::assertNothingSent();
    }

    #[Test]
    public function it_deletes_overlapping_local_bookings_and_their_remote_rows(): void
    {
        Queue::fake();

        Http::fake(fn ($request) => $request->method() === 'DELETE'
            ? Http::response('', 204)
            : Http::response(['id' => 501], 201));

        $event = $this->makeEvent();
        $position = $this->attach($event, 'EGKK_TWR');

        $booking = Booking::factory()->create([
            'position_id' => $position->id,
            'type' => Booking::TYPE_STANDARD,
            'starts_at' => $event->start->copy()->subHour(),
            'ends_at' => $event->start->copy()->addHour(),
            'vatsim_net_booking_id' => 55,
        ]);

        $this->service->publish($event);

        $this->assertModelMissing($booking);
        Http::assertSent(fn ($request): bool => $request->method() === 'DELETE'
            && str_ends_with($request->url(), '/booking/55'));
        Http::assertSent(fn ($request): bool => $request->method() === 'POST');
    }

    #[Test]
    public function it_leaves_overlapping_event_bookings_alone(): void
    {
        Queue::fake();

        Http::fake(['atc-bookings.vatsim.net/*' => Http::response(['id' => 501], 201)]);

        $event = $this->makeEvent();
        $position = $this->attach($event, 'EGKK_TWR');

        $booking = Booking::factory()->forEvent()->create([
            'position_id' => $position->id,
            'starts_at' => $event->start,
            'ends_at' => $event->end,
        ]);

        $this->service->publish($event);

        $this->assertModelExists($booking);
    }

    #[Test]
    public function it_leaves_overlapping_non_standard_bookings_alone(): void
    {
        Queue::fake();

        Http::fake(['atc-bookings.vatsim.net/*' => Http::response(['id' => 501], 201)]);

        $event = $this->makeEvent();
        $position = $this->attach($event, 'EGKK_TWR');

        $bookings = collect([
            Booking::TYPE_EXAM,
            Booking::TYPE_MENTORING,
            Booking::TYPE_GROUP_SEMINAR,
        ])->map(fn (string $type): Booking => Booking::factory()->create([
            'position_id' => $position->id,
            'type' => $type,
            'starts_at' => $event->start,
            'ends_at' => $event->end,
        ]));

        $this->service->publish($event);

        foreach ($bookings as $booking) {
            $this->assertModelExists($booking);
        }
    }

    #[Test]
    public function it_deletes_local_overlaps_even_when_the_create_is_rejected(): void
    {
        Queue::fake();

        Http::fake(fn ($request) => $request->method() === 'DELETE'
            ? Http::response('', 204)
            : Http::response(['message' => 'overlap'], 422));

        $event = $this->makeEvent();
        $position = $this->attach($event, 'EGKK_TWR');

        $booking = Booking::factory()->create([
            'position_id' => $position->id,
            'starts_at' => $event->start,
            'ends_at' => $event->end,
        ]);

        $this->service->publish($event);

        $this->assertModelMissing($booking);
        $this->assertNull($event->positions()->find($position->id)->pivot->vatsim_net_booking_id);
    }

    #[Test]
    public function it_keeps_going_when_a_position_is_rejected(): void
    {
        Http::fake(fn ($request) => $request['callsign'] === 'EGKK_TWR'
            ? Http::response(['message' => 'overlap'], 422)
            : Http::response(['id' => 9], 201));

        $event = $this->makeEvent();
        $rejected = $this->attach($event, 'EGKK_TWR');
        $accepted = $this->attach($event, 'EGLC_TWR');

        $this->service->publish($event);

        $this->assertNull($event->positions()->find($rejected->id)->pivot->vatsim_net_booking_id);
        $this->assertSame(9, (int) $event->positions()->find($accepted->id)->pivot->vatsim_net_booking_id);
    }

    #[Test]
    public function it_deletes_remote_entries_and_clears_the_pivot_on_unpublish(): void
    {
        Http::fake(['atc-bookings.vatsim.net/*' => Http::response('', 204)]);

        $event = $this->makeEvent();
        $tower = $this->attach($event, 'EGKK_TWR');
        $ground = $this->attach($event, 'EGKK_GND');
        $event->positions()->updateExistingPivot($tower->id, ['vatsim_net_booking_id' => 11]);
        $event->positions()->updateExistingPivot($ground->id, ['vatsim_net_booking_id' => 12]);

        $this->service->unpublish($event);

        Http::assertSentCount(2);
        Http::assertSent(fn ($request): bool => $request->method() === 'DELETE'
            && str_ends_with($request->url(), '/booking/11'));
        Http::assertSent(fn ($request): bool => $request->method() === 'DELETE'
            && str_ends_with($request->url(), '/booking/12'));
        $this->assertNull($event->positions()->find($tower->id)->pivot->vatsim_net_booking_id);
        $this->assertNull($event->positions()->find($ground->id)->pivot->vatsim_net_booking_id);
    }

    #[Test]
    public function it_unpublish_keeps_going_when_a_remote_delete_fails(): void
    {
        Http::fake(['atc-bookings.vatsim.net/*' => Http::response([], 404)]);

        $event = $this->makeEvent();
        $tower = $this->attach($event, 'EGKK_TWR');
        $ground = $this->attach($event, 'EGKK_GND');
        $event->positions()->updateExistingPivot($tower->id, ['vatsim_net_booking_id' => 11]);
        $event->positions()->updateExistingPivot($ground->id, ['vatsim_net_booking_id' => 12]);

        $this->service->unpublish($event);

        $this->assertNull($event->positions()->find($tower->id)->pivot->vatsim_net_booking_id);
        $this->assertNull($event->positions()->find($ground->id)->pivot->vatsim_net_booking_id);
    }

    #[Test]
    public function it_unpublish_keeps_the_remote_id_when_the_delete_errors(): void
    {
        Http::fake(['atc-bookings.vatsim.net/*' => Http::response([], 500)]);

        $event = $this->makeEvent();
        $tower = $this->attach($event, 'EGKK_TWR');
        $event->positions()->updateExistingPivot($tower->id, ['vatsim_net_booking_id' => 11]);

        $this->service->unpublish($event);

        $this->assertSame(11, (int) $event->positions()->find($tower->id)->pivot->vatsim_net_booking_id);
    }

    private function makeEvent(bool $rostered = true): Event
    {
        return Event::factory()->published($this->publisher)->create([
            'rostered' => $rostered,
            'publish_bookings_to_vatsim_net' => true,
        ]);
    }

    private function attach(Event $event, string $callsign, bool $virtual = false): Position
    {
        $position = Position::factory()->create(['callsign' => $callsign, 'virtual' => $virtual]);

        $event->positions()->attach($position->id);

        return $position;
    }
}
