<?php

declare(strict_types=1);

namespace Tests\Unit\Events;

use App\Models\Atc\Position;
use App\Models\Events\Event;
use App\Services\Events\EventCalendarService;
use Carbon\Carbon;
use Tests\TestCase;

class EventCalendarServiceTest extends TestCase
{
    private EventCalendarService $service;

    protected function setUp(): void
    {
        parent::setUp();

        $this->service = resolve(EventCalendarService::class);
    }

    private function event(array $attributes = []): Event
    {
        return Event::factory()->create(array_merge([
            'name' => 'Lorem Ipsum Dolor',
            'tagline' => 'Consectetur adipiscing elit sed do eiusmod.',
            'description' => '<p>Ut enim ad <strong>minim</strong> veniam.</p>',
            'start' => Carbon::parse('2026-10-18 18:00:00', 'UTC'),
            'end' => Carbon::parse('2026-10-18 22:00:00', 'UTC'),
        ], $attributes));
    }

    public function test_it_builds_calendar_provider_urls(): void
    {
        $event = $this->event();

        $this->assertStringStartsWith('https://calendar.google.com', $this->service->google($event));
        $this->assertStringStartsWith('https://calendar.yahoo.com', $this->service->yahoo($event));
        $this->assertStringStartsWith('https://outlook.live.com', $this->service->webOutlook($event));
        $this->assertStringStartsWith('https://outlook.cloud.microsoft', $this->service->webOffice($event));
    }

    public function test_it_produces_an_ics_calendar_containing_the_event(): void
    {
        $event = $this->event();
        $event->positions()->attach(Position::factory()->create(['callsign' => 'EGGW_TWR'])->id);

        $ics = $this->service->ics($event->fresh());

        $this->assertStringContainsString('BEGIN:VCALENDAR', $ics);
        $this->assertStringContainsString('Lorem Ipsum Dolor', $ics);
        $this->assertStringContainsString('DTSTART:20261018T180000Z', $ics);
        $this->assertStringContainsString('DTEND:20261018T220000Z', $ics);

        // The description is the tagline, not the event description
        $this->assertStringContainsString('Consectetur adipiscing elit sed do eiusmod.', $ics);
        $this->assertStringNotContainsString('Ut enim ad', $ics);
        $this->assertStringNotContainsString('<strong>', $ics);

        // Covered positions are not included
        $this->assertStringNotContainsString('EGGW_TWR', $ics);
        $this->assertStringNotContainsString('LOCATION:', $ics);
    }

    public function test_it_builds_a_slugged_ics_filename(): void
    {
        $this->assertSame('vatsim-uk-lorem-ipsum-dolor.ics', $this->service->icsFilename($this->event()));

        // Falls back to the event id when the name has no slug
        $event = $this->event(['name' => '???']);

        $this->assertSame('vatsim-uk-event-'.$event->id.'.ics', $this->service->icsFilename($event));
    }
}
