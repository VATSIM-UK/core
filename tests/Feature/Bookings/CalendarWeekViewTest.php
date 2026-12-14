<?php

declare(strict_types=1);

namespace Tests\Feature\Bookings;

use App\Livewire\Bookings\Calendar;
use App\Models\Atc\Position;
use App\Models\Booking;
use App\Models\Events\Event;
use App\Models\Mship\Account;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Livewire\Livewire;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

class CalendarWeekViewTest extends TestCase
{
    use DatabaseTransactions;

    #[Test]
    public function it_switches_between_day_and_week_view_modes(): void
    {
        $date = Carbon::today()->addDays(2);

        Livewire::test(Calendar::class)
            ->assertSet('viewMode', 'day')
            ->call('setViewMode', 'bogus')
            ->assertSet('viewMode', 'day')
            ->call('setViewMode', 'week')
            ->assertSet('viewMode', 'week')
            ->call('jumpToDate', Carbon::today()->addDays(10)->toDateString())
            ->assertSet('viewMode', 'week')
            ->call('jumpToDate', Carbon::today()->addDays(5)->toDateString())
            // Switching back to day view centres on today.
            ->call('setViewMode', 'day')
            ->assertSet('viewMode', 'day')
            ->assertSet('selectedDate', Carbon::today())
            // Clicking a week day header switches to that day.
            ->call('setViewMode', 'week')
            ->call('viewDayFromWeek', $date->toDateString())
            ->assertSet('viewMode', 'day')
            ->assertSet('selectedDate', $date->copy()->startOfDay());
    }

    #[Test]
    public function it_only_includes_bookings_within_the_seven_day_window(): void
    {
        // Anchor to a known Wednesday so the Mon-Sun window is deterministic.
        $anchor = Carbon::parse('2026-09-16');
        $weekStart = $anchor->copy()->startOfWeek(Carbon::MONDAY);
        $weekEnd = $weekStart->copy()->addDays(6);

        $position = Position::factory()->create();

        Booking::factory()->create([
            'position_id' => $position->id,
            'starts_at' => $weekStart->copy()->setHour(9),
            'ends_at' => $weekStart->copy()->setHour(10),
        ]);
        Booking::factory()->create([
            'position_id' => $position->id,
            'starts_at' => $weekEnd->copy()->setHour(9),
            'ends_at' => $weekEnd->copy()->setHour(10),
        ]);
        $outsideBefore = Booking::factory()->create([
            'position_id' => $position->id,
            'starts_at' => $weekStart->copy()->subDay()->setHour(9),
            'ends_at' => $weekStart->copy()->subDay()->setHour(10),
        ]);
        $outsideAfter = Booking::factory()->create([
            'position_id' => $position->id,
            'starts_at' => $weekEnd->copy()->addDay()->setHour(9),
            'ends_at' => $weekEnd->copy()->addDay()->setHour(10),
        ]);

        $weekBookings = Livewire::test(Calendar::class)
            ->call('setViewMode', 'week')
            ->call('jumpToDate', $anchor->toDateString())
            ->get('weekBookings');

        $this->assertCount(1, $weekBookings[$weekStart->toDateString()]);
        $this->assertCount(1, $weekBookings[$weekEnd->toDateString()]);

        $allIds = collect($weekBookings)->flatten(1)->pluck('id')->map(fn ($id) => (string) $id)->all();
        $this->assertNotContains((string) $outsideBefore->id, $allIds);
        $this->assertNotContains((string) $outsideAfter->id, $allIds);
    }

    #[Test]
    public function it_filters_week_bookings_by_callsign_prefix_and_excludes_events(): void
    {
        $anchor = Carbon::parse('2026-09-16');
        $egll = Position::factory()->create(['callsign' => 'EGLL_TWR']);
        $egkk = Position::factory()->create(['callsign' => 'EGKK_APP']);

        Booking::factory()->create([
            'position_id' => $egll->id,
            'starts_at' => $anchor->copy()->setHour(9),
            'ends_at' => $anchor->copy()->setHour(10),
        ]);
        Booking::factory()->create([
            'position_id' => $egkk->id,
            'starts_at' => $anchor->copy()->setHour(9),
            'ends_at' => $anchor->copy()->setHour(10),
        ]);
        Event::factory()->published()->create([
            'name' => 'Test event',
            'start' => $anchor->copy()->setHour(18),
            'end' => $anchor->copy()->setHour(20),
        ]);

        $weekBookings = Livewire::test(Calendar::class)
            ->call('setViewMode', 'week')
            ->call('jumpToDate', $anchor->toDateString())
            ->set('positionFilter', 'EGLL')
            ->get('weekBookings');

        $rows = $weekBookings[$anchor->toDateString()];
        $this->assertCount(1, $rows);
        $this->assertSame('EGLL_TWR', $rows[0]['position']);
    }

    #[Test]
    public function it_discards_event_type_bookings_with_a_position_from_the_week_grid(): void
    {
        $position = Position::factory()->create(['callsign' => 'EGKK_APP', 'type' => Position::TYPE_APPROACH]);

        Booking::factory()->create([
            'position_id' => $position->id,
            'type' => Booking::TYPE_EVENT,
            'starts_at' => Carbon::today()->setHour(14),
            'ends_at' => Carbon::today()->setHour(16),
        ]);

        $weekBookings = Livewire::test(Calendar::class)
            ->call('setViewMode', 'week')
            ->get('weekBookings');

        $this->assertSame([], collect($weekBookings)->flatten(1)->all(), 'A booking on a real position during an event must not appear at all');
    }

    #[Test]
    public function it_includes_published_events_in_the_week_grid(): void
    {
        $eventDate = Carbon::today()->addDays(2);

        Event::factory()->published()->create([
            'name' => 'UK Controller Meet',
            'start' => $eventDate->copy()->setHour(19),
            'end' => $eventDate->copy()->setHour(21),
        ]);

        $component = Livewire::test(Calendar::class)
            ->call('setViewMode', 'week')
            ->call('jumpToDate', $eventDate->toDateString())
            ->assertSee('UK Controller Meet');

        $dayEntries = $component->get('weekBookings')[$eventDate->toDateString()];

        $this->assertCount(1, $dayEntries);
        $this->assertSame('EV', $dayEntries[0]['type']);
        $this->assertSame('UK Controller Meet', $dayEntries[0]['event_name']);
    }

    #[Test]
    public function it_switches_to_day_mode_and_jumps_when_viewing_a_week_booking(): void
    {
        $bookings = [
            // On another date.
            Booking::factory()->create([
                'starts_at' => Carbon::today()->addDays(3)->setHour(9),
                'ends_at' => Carbon::today()->addDays(3)->setHour(10),
            ]),
            // Already on the selected date.
            Booking::factory()->create([
                'starts_at' => Carbon::today()->setHour(9),
                'ends_at' => Carbon::today()->setHour(10),
            ]),
        ];

        foreach ($bookings as $booking) {
            Livewire::test(Calendar::class)
                ->call('setViewMode', 'week')
                ->assertSet('viewMode', 'week')
                ->call('viewBookingFromWeek', $booking->starts_at->toDateString(), 'core', $booking->id, null)
                ->assertSet('viewMode', 'day')
                ->assertSet('selectedDate', $booking->starts_at->copy()->startOfDay())
                ->assertDispatched('scroll-to-booking', source: 'core', id: $booking->id, ctsBookingId: null, instant: true);
        }
    }

    #[Test]
    public function it_renders_the_empty_week_grid(): void
    {
        $this->travelTo(Carbon::parse('2026-09-16 12:00:00'));

        // Not assertDontSee('Position') -- the create modal has its own "Position" label, always rendered.
        Livewire::test(Calendar::class)
            ->call('setViewMode', 'week')
            ->assertSeeHtml("wire:click=\"viewDayFromWeek('".Carbon::today()->toDateString()."')\"")
            ->assertSeeHtml('data-day-state="past"')
            ->assertSeeHtml('data-day-state="today"')
            ->assertSeeHtml('data-day-state="future"')
            ->assertDontSee('Previous day')
            ->assertSee('Search callsign...')
            ->assertDontSee('Drag across an empty slot to book')
            ->assertDontSee('No positions available for this date.')
            ->assertSee('No bookings')
            ->assertSee('Day')
            ->assertSee('Week')
            ->assertSee('Week 38');
    }

    #[Test]
    public function it_shows_the_timeline_and_date_navigation_in_day_mode(): void
    {
        // Asserting a real booking's callsign, not "Position" -- the create modal has its own "Position" label.
        $position = Position::factory()->create(['callsign' => 'EGKK_APP', 'type' => Position::TYPE_APPROACH]);

        Booking::factory()->create([
            'position_id' => $position->id,
            'starts_at' => Carbon::today()->setHour(9),
            'ends_at' => Carbon::today()->setHour(10),
        ]);

        Livewire::test(Calendar::class)
            ->assertSee('Day')
            ->assertSee('Week')
            ->assertSee('Previous day')
            ->assertSee('Search callsign...')
            ->assertSee('Drag across an empty slot to book')
            ->assertSee('EGKK_APP');
    }

    #[Test]
    public function it_renders_an_unmerged_standard_booking_in_the_week_grid(): void
    {
        $position = Position::factory()->create(['callsign' => 'EGKK_APP', 'type' => Position::TYPE_APPROACH]);

        $booking = Booking::factory()->create([
            'position_id' => $position->id,
            'starts_at' => Carbon::today()->setHour(9),
            'ends_at' => Carbon::today()->setHour(10),
        ]);

        $component = Livewire::test(Calendar::class)
            ->call('setViewMode', 'week')
            ->assertSee('EGKK_APP')
            ->assertSee('09:00')
            ->assertSeeHtml("new CustomEvent('open-detail-modal'")
            ->assertDontSeeHtml('rounded shrink-0 flex items-center justify-center text-white w-4 h-4');

        $blocks = $component->instance()->buildWeekDayBlocks(Carbon::today()->toDateString());

        $this->assertCount(1, $blocks);
        $this->assertSame('EGKK_APP', $blocks[0]['label']);
        $this->assertSame(1, $blocks[0]['count']);
        $this->assertSame((int) $booking->id, $blocks[0]['id']);
        $this->assertSame('core', $blocks[0]['source']);
        $this->assertSame('09:00', $blocks[0]['from']);
        $this->assertSame('10:00', $blocks[0]['to']);
        $this->assertSame((string) $booking->id, $blocks[0]['raw']['id']);
        $this->assertSame('EGKK_APP', $blocks[0]['raw']['position']);
    }

    #[Test]
    public function it_merges_overlapping_bookings_on_the_same_aerodrome_into_one_block(): void
    {
        $position = Position::factory()->create(['callsign' => 'EGKK_APP', 'type' => Position::TYPE_APPROACH]);

        Booking::factory()->create([
            'position_id' => $position->id,
            'starts_at' => Carbon::today()->setHour(9),
            'ends_at' => Carbon::today()->setHour(11),
        ]);
        Booking::factory()->create([
            'position_id' => $position->id,
            'starts_at' => Carbon::today()->setHour(10),
            'ends_at' => Carbon::today()->setHour(12),
        ]);

        $blocks = Livewire::test(Calendar::class)
            ->call('setViewMode', 'week')
            ->instance()
            ->buildWeekDayBlocks(Carbon::today()->toDateString());

        $this->assertCount(1, $blocks);
        $this->assertSame(2, $blocks[0]['count']);
        $this->assertSame('EGKK', $blocks[0]['label'], 'A merged block shows the aerodrome, not one position\'s full name');
        $this->assertNull($blocks[0]['id'], 'A merged block cannot point at a single booking');
        $this->assertNull($blocks[0]['raw']);
        $this->assertSame('09:00', $blocks[0]['from']);
        $this->assertSame('12:00', $blocks[0]['to']);
    }

    #[Test]
    public function it_does_not_merge_non_overlapping_bookings_on_the_same_aerodrome(): void
    {
        $position = Position::factory()->create(['callsign' => 'EGKK_APP', 'type' => Position::TYPE_APPROACH]);

        Booking::factory()->create([
            'position_id' => $position->id,
            'starts_at' => Carbon::today()->setHour(6),
            'ends_at' => Carbon::today()->setHour(7),
        ]);
        Booking::factory()->create([
            'position_id' => $position->id,
            'starts_at' => Carbon::today()->setHour(9),
            'ends_at' => Carbon::today()->setHour(10),
        ]);

        $blocks = Livewire::test(Calendar::class)
            ->call('setViewMode', 'week')
            ->instance()
            ->buildWeekDayBlocks(Carbon::today()->toDateString());

        $this->assertCount(2, $blocks);
        $this->assertSame([1, 1], array_column($blocks, 'count'));
    }

    #[Test]
    public function it_does_not_merge_overlapping_bookings_on_different_aerodromes(): void
    {
        $egkk = Position::factory()->create(['callsign' => 'EGKK_APP', 'type' => Position::TYPE_APPROACH]);
        $egll = Position::factory()->create(['callsign' => 'EGLL_APP', 'type' => Position::TYPE_APPROACH]);

        Booking::factory()->create([
            'position_id' => $egkk->id,
            'starts_at' => Carbon::today()->setHour(9),
            'ends_at' => Carbon::today()->setHour(11),
        ]);
        Booking::factory()->create([
            'position_id' => $egll->id,
            'starts_at' => Carbon::today()->setHour(10),
            'ends_at' => Carbon::today()->setHour(12),
        ]);

        $blocks = Livewire::test(Calendar::class)
            ->call('setViewMode', 'week')
            ->instance()
            ->buildWeekDayBlocks(Carbon::today()->toDateString());

        $this->assertCount(2, $blocks, 'Clashing aerodromes must stay as separate entries, not merge into one');
        $this->assertSame(['EGKK_APP', 'EGLL_APP'], array_column($blocks, 'label'));
        $this->assertSame([1, 1], array_column($blocks, 'count'));
    }

    #[Test]
    public function it_does_not_merge_two_different_overlapping_events(): void
    {
        Event::factory()->published()->create([
            'name' => 'Event One',
            'start' => Carbon::today()->setHour(19),
            'end' => Carbon::today()->setHour(21),
        ]);
        Event::factory()->published()->create([
            'name' => 'Event Two',
            'start' => Carbon::today()->setHour(20),
            'end' => Carbon::today()->setHour(22),
        ]);

        $blocks = Livewire::test(Calendar::class)
            ->call('setViewMode', 'week')
            ->instance()
            ->buildWeekDayBlocks(Carbon::today()->toDateString());

        $this->assertCount(2, $blocks);
        $this->assertSame(['Event One', 'Event Two'], array_column($blocks, 'label'));
        $this->assertSame([1, 1], array_column($blocks, 'count'));
    }

    #[Test]
    public function it_shows_event_blocks_before_booking_blocks_regardless_of_start_time(): void
    {
        $date = Carbon::today()->addYears(2);
        $position = Position::factory()->create(['callsign' => 'EGKK_APP', 'type' => Position::TYPE_APPROACH]);

        Booking::factory()->create([
            'position_id' => $position->id,
            'starts_at' => $date->copy()->setHour(6),
            'ends_at' => $date->copy()->setHour(7),
        ]);
        Event::factory()->published()->create([
            'name' => 'Test Event',
            'start' => $date->copy()->setHour(19),
            'end' => $date->copy()->setHour(21),
        ]);

        $blocks = Livewire::test(Calendar::class)
            ->call('setViewMode', 'week')
            ->call('jumpToDate', $date->toDateString())
            ->instance()
            ->buildWeekDayBlocks($date->toDateString());

        $this->assertCount(2, $blocks);
        $this->assertSame('Test Event', $blocks[0]['label'], 'Event must render above bookings even though it starts later');
        $this->assertSame('EGKK_APP', $blocks[1]['label']);
    }

    #[Test]
    public function it_starts_the_week_window_on_the_monday_of_the_selected_dates_week(): void
    {
        $wednesday = Carbon::parse('2026-09-16');
        $this->assertSame(3, $wednesday->dayOfWeekIso, 'sanity check: 2026-09-16 must be a Wednesday');
        $monday = Carbon::parse('2026-09-14');

        $component = Livewire::test(Calendar::class)
            ->call('setViewMode', 'week')
            ->call('jumpToDate', $wednesday->toDateString());

        $this->assertTrue($monday->isSameDay($component->instance()->weekWindowStart()));

        $component->call('jumpToDate', $monday->toDateString());

        $this->assertTrue($monday->isSameDay($component->instance()->weekWindowStart()));
    }

    #[Test]
    public function it_lists_and_renders_distinct_badge_codes_on_merged_blocks(): void
    {
        $pairs = [
            // Distinct codes.
            ['EGKK_DEL', Position::TYPE_DELIVERY, 'EGKK_GND', Position::TYPE_GROUND],
            // Duplicate codes are listed once.
            ['EGLL_DEL', Position::TYPE_DELIVERY, 'EGLL_B_DEL', Position::TYPE_DELIVERY],
            // Unbadged position types have no codes.
            ['EGCC_ATIS', Position::TYPE_ATIS, 'EGCC_B_ATIS', Position::TYPE_ATIS],
            // Neither do CTR and FSS positions.
            ['EGTT_CTR', Position::TYPE_ENROUTE, 'EGTT_FSS', Position::TYPE_FSS],
        ];

        foreach ($pairs as [$firstCallsign, $firstType, $secondCallsign, $secondType]) {
            Booking::factory()->create([
                'position_id' => Position::factory()->create(['callsign' => $firstCallsign, 'type' => $firstType])->id,
                'starts_at' => Carbon::today()->setHour(9),
                'ends_at' => Carbon::today()->setHour(11),
            ]);
            Booking::factory()->create([
                'position_id' => Position::factory()->create(['callsign' => $secondCallsign, 'type' => $secondType])->id,
                'starts_at' => Carbon::today()->setHour(10),
                'ends_at' => Carbon::today()->setHour(12),
            ]);
        }

        $component = Livewire::test(Calendar::class)
            ->call('setViewMode', 'week')
            ->assertSeeHtml('bg-[#458CFF]')
            ->assertSeeHtml('bg-[#4A9C25]');

        $blocks = collect($component->instance()->buildWeekDayBlocks(Carbon::today()->toDateString()))->keyBy('label');

        $this->assertSame(['DEL', 'GND'], $blocks['EGKK']['positionCodes']);
        $this->assertSame(['DEL'], $blocks['EGLL']['positionCodes']);
        $this->assertSame([], $blocks['EGCC']['positionCodes']);
        $this->assertSame([], $blocks['EGTT']['positionCodes']);
    }

    #[Test]
    public function it_shows_the_type_icon_for_a_non_standard_booking_in_the_week_grid(): void
    {
        // Freeze "now" so the 9-10 slot below never counts as an ended session.
        $this->travelTo(Carbon::parse('2026-09-16 08:00:00'));

        $position = Position::factory()->create(['callsign' => 'EGKK_APP', 'type' => Position::TYPE_APPROACH]);

        Booking::factory()->create([
            'position_id' => $position->id,
            'type' => Booking::TYPE_MENTORING,
            'starts_at' => Carbon::today()->setHour(9),
            'ends_at' => Carbon::today()->setHour(10),
        ]);

        Livewire::test(Calendar::class)
            ->call('setViewMode', 'week')
            ->assertSeeHtml('rounded shrink-0 flex items-center justify-center text-white w-4 h-4');
    }

    #[Test]
    public function it_highlights_the_current_members_own_booking_in_the_week_grid(): void
    {
        $member = Account::factory()->create();
        $position = Position::factory()->create(['callsign' => 'EGKK_APP', 'type' => Position::TYPE_APPROACH]);

        Booking::factory()->create([
            'position_id' => $position->id,
            'member_id' => $member->id,
            'starts_at' => Carbon::today()->setHour(9),
            'ends_at' => Carbon::today()->setHour(10),
        ]);

        Livewire::actingAs($member)
            ->test(Calendar::class)
            ->call('setViewMode', 'week')
            ->assertSeeHtml('py-1.5 ring-2 ring-yellow-300 ring-inset');
    }

    #[Test]
    public function it_does_not_highlight_blocks_without_the_current_members_booking(): void
    {
        $member = Account::factory()->createQuietly();
        $other = Account::factory()->createQuietly();

        // An unmerged booking belonging to someone else.
        Booking::factory()->create([
            'position_id' => Position::factory()->create(['callsign' => 'EGKK_APP', 'type' => Position::TYPE_APPROACH])->id,
            'member_id' => $other->id,
            'starts_at' => Carbon::today()->setHour(9),
            'ends_at' => Carbon::today()->setHour(10),
        ]);

        // A merged block made up only of someone else's bookings.
        Booking::factory()->create([
            'position_id' => Position::factory()->create(['callsign' => 'EGLL_DEL', 'type' => Position::TYPE_DELIVERY])->id,
            'member_id' => $other->id,
            'starts_at' => Carbon::today()->setHour(9),
            'ends_at' => Carbon::today()->setHour(11),
        ]);
        Booking::factory()->create([
            'position_id' => Position::factory()->create(['callsign' => 'EGLL_GND', 'type' => Position::TYPE_GROUND])->id,
            'member_id' => $other->id,
            'starts_at' => Carbon::today()->setHour(10),
            'ends_at' => Carbon::today()->setHour(12),
        ]);

        Livewire::actingAs($member)
            ->test(Calendar::class)
            ->call('setViewMode', 'week')
            ->assertDontSeeHtml('py-1.5 ring-2 ring-yellow-300 ring-inset');
    }

    #[Test]
    public function it_highlights_a_merged_block_containing_the_current_members_booking(): void
    {
        $member = Account::factory()->create();
        $other = Account::factory()->create();
        $del = Position::factory()->create(['callsign' => 'EGLL_DEL', 'type' => Position::TYPE_DELIVERY]);
        $gnd = Position::factory()->create(['callsign' => 'EGLL_GND', 'type' => Position::TYPE_GROUND]);

        Booking::factory()->create([
            'position_id' => $del->id,
            'member_id' => $other->id,
            'starts_at' => Carbon::today()->setHour(9),
            'ends_at' => Carbon::today()->setHour(11),
        ]);
        Booking::factory()->create([
            'position_id' => $gnd->id,
            'member_id' => $member->id,
            'starts_at' => Carbon::today()->setHour(10),
            'ends_at' => Carbon::today()->setHour(12),
        ]);

        Livewire::actingAs($member)
            ->test(Calendar::class)
            ->call('setViewMode', 'week')
            ->assertSeeHtml('py-1.5 ring-2 ring-yellow-300 ring-inset');
    }
}
