<?php

declare(strict_types=1);

namespace Tests\Feature\Events;

use App\Models\Events\Event;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

class PublicEventsIndexTest extends TestCase
{
    use DatabaseTransactions;

    #[Test]
    public function it_lists_published_upcoming_and_past_events_publicly(): void
    {
        $start = now('UTC')->addWeek()->setTime(18, 0);

        Event::factory()->published()->create([
            'name' => 'Lorem Ipsum Dolor',
            'rostered' => true,
            'start' => $start,
            'end' => $start->copy()->addHours(4),
        ]);
        Event::factory()->published()->create([
            'name' => 'Open Event',
            'rostered' => false,
            'start' => now()->addDays(2)->setTime(10, 0),
            'end' => now()->addDays(2)->setTime(12, 0),
        ]);
        Event::factory()->create([
            'name' => 'Tempor Incididunt Draft',
            'published_at' => null,
            'start' => now()->addDay(),
            'end' => now()->addDay()->addHours(2),
        ]);
        Event::factory()->published()->create([
            'name' => 'Sed Do Eiusmod',
            'start' => now()->subDays(5),
            'end' => now()->subDays(5)->addHours(2),
        ]);

        $this->get(route('site.events.index'))
            ->assertOk()
            ->assertSee('Lorem Ipsum Dolor')
            ->assertDontSee('Tempor Incididunt Draft')
            ->assertSee('Past events')
            ->assertSee('Sed Do Eiusmod')
            ->assertSee('Rostered')
            ->assertSee('Bookable')
            ->assertSee('18:00Z', false)
            ->assertSee('22:00Z', false);
    }

    #[Test]
    public function it_paginates_past_events(): void
    {
        foreach (range(1, 13) as $i) {
            Event::factory()->published()->create([
                'name' => "Past Event {$i}",
                'start' => now()->subDays($i + 1),
                'end' => now()->subDays($i),
            ]);
        }

        $response = $this->get(route('site.events.index'));

        $response->assertOk();
        $response->assertSee('Go to page 2');
        $response->assertSee('Past Event 12');
        $response->assertDontSee('Past Event 13');

        $this->get(route('site.events.index', ['page' => 2]))
            ->assertOk()
            ->assertSee('Past Event 13');
    }
}
