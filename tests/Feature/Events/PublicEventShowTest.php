<?php

declare(strict_types=1);

namespace Tests\Feature\Events;

use App\Livewire\Events\Show;
use App\Models\Events\Event;
use App\Models\Mship\Account;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Livewire\Livewire;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

class PublicEventShowTest extends TestCase
{
    use DatabaseTransactions;

    #[Test]
    public function it_shows_a_published_event_publicly(): void
    {
        $manager = Account::factory()->createQuietly(['id' => 1234567, 'name_first' => 'Alex', 'name_last' => 'Smith']);
        $event = Event::factory()->published()->withManagers($manager)->create([
            'name' => 'Lorem Ipsum Dolor',
            'rostered' => false,
            'start' => Carbon::parse('2026-10-18 18:00:00', 'UTC'),
            'end' => Carbon::parse('2026-10-18 22:00:00', 'UTC'),
            'description' => '<p>Join us</p><script>alert(1)</script><a href="javascript:alert(1)">click</a>',
        ]);

        $this->get(route('site.events.show', $event))
            ->assertOk()
            ->assertSee('Lorem Ipsum Dolor')
            // Date in the admin format, times in Zulu.
            ->assertSee('18. 10. 2026')
            ->assertSee('18:00')
            ->assertSee('18:00Z', false)
            ->assertSee('22:00Z', false)
            // Organisers are abbreviated with their CID.
            ->assertSee('Alex S. (1234567)')
            // Unrostered events link to the bookings calendar.
            ->assertSee('Book a position')
            ->assertSee(route('site.bookings.calendar', ['year' => 2026, 'month' => 10]))
            // The description is sanitised.
            ->assertSee('<p>Join us</p>', false)
            ->assertDontSee('<script>alert(1)</script>', false)
            ->assertDontSee('javascript:alert(1)', false);
    }

    #[Test]
    public function it_returns_not_found_for_a_draft_event(): void
    {
        $event = Event::factory()->create(['published_at' => null]);

        $this->get(route('site.events.show', $event))->assertNotFound();
    }

    #[Test]
    public function it_links_to_neither_the_bookings_calendar_nor_a_roster_when_rostered_without_a_url(): void
    {
        $event = Event::factory()->published()->create(['rostered' => true]);

        $this->get(route('site.events.show', $event))
            ->assertOk()
            ->assertDontSee('Book a position')
            ->assertDontSee('View roster');
    }

    #[Test]
    public function it_links_to_the_roster_when_rostered(): void
    {
        $event = Event::factory()->published()->create([
            'rostered' => true,
            'roster_url' => 'https://example.com/roster',
        ]);

        $this->get(route('site.events.show', $event))
            ->assertOk()
            ->assertSee('View roster')
            ->assertSee('https://example.com/roster');
    }

    #[Test]
    public function it_offers_calendar_links_and_downloads_an_ics_file(): void
    {
        $event = Event::factory()->published()->create(['name' => 'Lorem Ipsum Dolor']);

        Livewire::test(Show::class, ['event' => $event])
            ->assertSee('Google Calendar')
            ->assertSee('Add to calendar')
            ->call('downloadIcs')
            ->assertFileDownloaded();
    }

    #[Test]
    public function it_emits_open_graph_metadata_for_the_event(): void
    {
        $event = Event::factory()->published()->create([
            'name' => 'Heathrow Nights',
            'tagline' => 'A busy evening at Heathrow',
            'image_url' => 'https://cdn.example.com/heathrow.png',
        ]);

        $this->get(route('site.events.show', $event))
            ->assertOk()
            ->assertSee('<meta property="og:title" content="VATSIM UK | Heathrow Nights">', false)
            ->assertSee('<meta property="og:description" content="A busy evening at Heathrow">', false)
            ->assertSee('<meta property="og:image" content="https://cdn.example.com/heathrow.png">', false)
            ->assertDontSee('<meta property="og:image:width"', false);
    }

    #[Test]
    public function it_decodes_escapes_strips_and_falls_back_in_event_metadata(): void
    {
        $default = '<meta property="og:description" content="The United Kingdom division of VATSIM, the virtual air traffic simulation network.">';

        $decoded = Event::factory()->published()->create([
            'tagline' => null,
            'description' => '<p>Fast &amp; furious</p>',
        ]);

        $this->get(route('site.events.show', $decoded))
            ->assertOk()
            ->assertSee('<meta property="og:description" content="Fast &amp; furious">', false);

        foreach (['<p>&nbsp;</p>', ''] as $description) {
            $event = Event::factory()->published()->create([
                'tagline' => null,
                'description' => $description,
            ]);

            $this->get(route('site.events.show', $event))
                ->assertOk()
                ->assertSee($default, false);
        }

        $stripped = Event::factory()->published()->create([
            'tagline' => null,
            'description' => '<p>Join <b>us</b></p><script>alert(1)</script>',
            'image_url' => null,
        ]);

        $this->get(route('site.events.show', $stripped))
            ->assertOk()
            ->assertSee('<meta property="og:description" content="Join us">', false)
            ->assertDontSee('alert(1)', false)
            ->assertSee('<meta property="og:image" content="'.asset('images/social/vatsimuk-og.png').'">', false);

        $escaped = Event::factory()->published()->create([
            'name' => 'Heathrow & "Gatwick"',
            'tagline' => "It's fast & 'furious'",
        ]);

        $this->get(route('site.events.show', $escaped))
            ->assertOk()
            ->assertSee('<meta property="og:title" content="VATSIM UK | Heathrow &amp; &quot;Gatwick&quot;">', false)
            ->assertSee('<meta property="og:description" content="It&#039;s fast &amp; &#039;furious&#039;">', false);
    }
}
