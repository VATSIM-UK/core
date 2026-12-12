<?php

declare(strict_types=1);

namespace Tests\Unit\Jobs\Events;

use App\Jobs\Events\SyncEventToVatsimNet;
use App\Models\Atc\Position;
use App\Models\Events\Event;
use App\Models\Mship\Account;
use App\Services\Events\EventService;
use App\Services\Events\EventVatsimNetSyncService;
use Illuminate\Support\Facades\Http;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

class SyncEventToVatsimNetTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        config(['services.vatsim-net.bookings.key' => 'test-key']);
    }

    #[Test]
    public function it_publishes_when_the_event_is_published(): void
    {
        Http::fake(['atc-bookings.vatsim.net/*' => Http::response(['id' => 5], 201)]);

        $event = Event::factory()->published(Account::factory()->create())->create([
            'rostered' => true,
            'publish_bookings_to_vatsim_net' => true,
        ]);
        $event->positions()->attach(Position::factory()->create(['callsign' => 'EGKK_TWR'])->id);

        (new SyncEventToVatsimNet($event->id))->handle(app(EventVatsimNetSyncService::class));

        Http::assertSent(fn ($request): bool => $request->method() === 'POST' && $request['type'] === 'event');
    }

    #[Test]
    public function it_removes_entries_when_the_event_is_a_draft(): void
    {
        Http::fake(['atc-bookings.vatsim.net/*' => Http::response('', 204)]);

        $event = Event::factory()->published(Account::factory()->create())->create();
        $position = Position::factory()->create(['callsign' => 'EGKK_TWR']);
        $event->positions()->attach($position->id);
        $event->positions()->updateExistingPivot($position->id, ['vatsim_net_booking_id' => 44]);
        $event->updateQuietly(['published_at' => null]);

        (new SyncEventToVatsimNet($event->id))->handle(app(EventVatsimNetSyncService::class));

        Http::assertSent(fn ($request): bool => $request->method() === 'DELETE'
            && str_ends_with($request->url(), '/booking/44'));
        $this->assertNull($event->positions()->find($position->id)->pivot->vatsim_net_booking_id);
    }

    #[Test]
    public function it_does_nothing_when_the_event_no_longer_exists(): void
    {
        Http::fake();

        (new SyncEventToVatsimNet(999999))->handle(app(EventVatsimNetSyncService::class));

        Http::assertNothingSent();
    }

    #[Test]
    public function it_publishes_removes_and_republishes_an_event(): void
    {
        Http::fake(fn ($request) => $request->method() === 'DELETE'
            ? Http::response('', 204)
            : Http::response(['id' => 5], 201));

        $position = Position::factory()->create(['callsign' => 'EGKK_TWR']);
        $event = Event::factory()->create([
            'rostered' => true,
            'publish_bookings_to_vatsim_net' => true,
        ]);
        $event->positions()->attach($position->id);
        $events = app(EventService::class);

        $events->publish($event, Account::factory()->create());
        (new SyncEventToVatsimNet($event->id))->handle(app(EventVatsimNetSyncService::class));
        $this->assertSame(5, (int) $event->positions()->find($position->id)->pivot->vatsim_net_booking_id);

        $events->unpublish($event->fresh());
        (new SyncEventToVatsimNet($event->id))->handle(app(EventVatsimNetSyncService::class));
        $this->assertNull($event->positions()->find($position->id)->pivot->vatsim_net_booking_id);
        Http::assertSent(fn ($request): bool => $request->method() === 'DELETE'
            && str_ends_with($request->url(), '/booking/5'));

        $republisher = Account::factory()->create();
        $events->publish($event->fresh(), $republisher);
        (new SyncEventToVatsimNet($event->id))->handle(app(EventVatsimNetSyncService::class));

        $creates = Http::recorded(fn ($request): bool => $request->method() === 'POST');
        $this->assertCount(2, $creates);
        $this->assertSame($republisher->id, $creates->last()[0]['cid']);
        $this->assertSame(5, (int) $event->positions()->find($position->id)->pivot->vatsim_net_booking_id);
    }
}
