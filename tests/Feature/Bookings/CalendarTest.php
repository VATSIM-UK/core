<?php

declare(strict_types=1);

namespace Tests\Feature\Bookings;

use App\Livewire\Bookings\Calendar;
use App\Models\Atc\Position;
use App\Models\Booking;
use App\Models\Events\Event;
use App\Models\Mship\Account;
use App\Models\Mship\Account\Ban;
use App\Models\Mship\Qualification;
use App\Models\Mship\State;
use App\Models\Roster;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Livewire\Features\SupportTesting\Testable;
use Livewire\Livewire;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

class CalendarTest extends TestCase
{
    use DatabaseTransactions;

    private function placeOnRoster(Account $member): Roster
    {
        $member->addState(State::findByCode('DIVISION'));

        return Roster::create(['account_id' => $member->id]);
    }

    #[Test]
    public function it_loads_today_for_guests_by_default(): void
    {
        Livewire::test(Calendar::class)
            ->assertSet('selectedDate', Carbon::today())
            ->assertSee('"isToday":true', false)
            ->assertNotDispatched('scroll-to-booking')
            ->assertSee('Search callsign...')
            ->assertDontSee('Filter callsign')
            ->assertSee('Drag across an empty slot to book')
            ->assertDontSee('Click an empty slot to book');
    }

    #[Test]
    public function it_loads_with_specified_year_and_month(): void
    {
        Livewire::test(Calendar::class, ['year' => 2026, 'month' => 7])
            ->assertSet('selectedDate', Carbon::create(2026, 7, 1))
            ->assertSee('Wednesday, 01. 07. 2026', false);
    }

    #[Test]
    public function it_jumps_to_and_scrolls_to_a_booking_id_without_needing_a_date(): void
    {
        $booking = Booking::factory()->create(['starts_at' => Carbon::create(2026, 9, 3, 10), 'ends_at' => Carbon::create(2026, 9, 3, 12)]);

        Livewire::withQueryParams(['booking_id' => (string) $booking->id])
            ->test(Calendar::class)
            ->assertSet('selectedDate', Carbon::create(2026, 9, 3))
            ->assertDispatched('scroll-to-booking', source: 'core', id: $booking->id, ctsBookingId: null, instant: true);
    }

    #[Test]
    public function it_does_not_dispatch_scroll_to_booking_for_an_invalid_or_unknown_booking_id(): void
    {
        Livewire::withQueryParams(['booking_id' => 'abc'])
            ->test(Calendar::class)
            ->assertNotDispatched('scroll-to-booking');

        Livewire::withQueryParams(['booking_id' => '999999999'])
            ->test(Calendar::class)
            ->assertSet('selectedDate', Carbon::today())
            ->assertNotDispatched('scroll-to-booking');
    }

    #[Test]
    public function it_shows_error_when_not_authenticated(): void
    {
        Livewire::test(Calendar::class)
            ->call('createBooking', [
                'starts_at' => Carbon::tomorrow()->setHour(10)->format('Y-m-d H:i:s'),
                'ends_at' => Carbon::tomorrow()->setHour(12)->format('Y-m-d H:i:s'),
                'position_id' => 1,
            ])
            ->assertDispatched('booking-error');
    }

    #[Test]
    public function it_rejects_invalid_booking_payloads(): void
    {
        $member = Account::factory()->withQualification()->create();
        $this->placeOnRoster($member);
        $position = Position::factory()->create(['type' => Position::TYPE_ENROUTE]);
        $time = Carbon::tomorrow()->setHour(10)->format('Y-m-d H:i:s');

        $payloads = [
            'no position' => [
                'starts_at' => Carbon::tomorrow()->setHour(10)->format('Y-m-d H:i:s'),
                'ends_at' => Carbon::tomorrow()->setHour(12)->format('Y-m-d H:i:s'),
            ],
            // A booking accepted without a position_id would skip every
            // qualification and limit check in BookingService::create().
            'arbitrary callsign instead of a position' => [
                'custom_callsign' => 'EGKK_APP',
                'starts_at' => Carbon::tomorrow()->setHour(10)->format('Y-m-d H:i:s'),
                'ends_at' => Carbon::tomorrow()->setHour(12)->format('Y-m-d H:i:s'),
            ],
            'missing end time' => [
                'position_id' => $position->id,
                'starts_at' => Carbon::tomorrow()->setHour(10)->format('Y-m-d H:i:s'),
            ],
            'start in the past' => [
                'starts_at' => Carbon::yesterday()->setHour(10)->format('Y-m-d H:i:s'),
                'ends_at' => Carbon::yesterday()->setHour(12)->format('Y-m-d H:i:s'),
                'position_id' => 1,
            ],
            'start equals end' => [
                'starts_at' => $time,
                'ends_at' => $time,
                'position_id' => 1,
            ],
            'end before start' => [
                'starts_at' => Carbon::tomorrow()->setTime(12, 0)->format('Y-m-d H:i:s'),
                'ends_at' => Carbon::tomorrow()->setTime(10, 0)->format('Y-m-d H:i:s'),
                'position_id' => (string) $position->id,
            ],
            'start off a fifteen minute boundary' => [
                'starts_at' => Carbon::tomorrow()->setTime(10, 7)->format('Y-m-d H:i:s'),
                'ends_at' => Carbon::tomorrow()->setTime(12, 0)->format('Y-m-d H:i:s'),
                'position_id' => (string) $position->id,
            ],
            'end off a fifteen minute boundary' => [
                'starts_at' => Carbon::tomorrow()->setTime(10, 0)->format('Y-m-d H:i:s'),
                'ends_at' => Carbon::tomorrow()->setTime(12, 10)->format('Y-m-d H:i:s'),
                'position_id' => (string) $position->id,
            ],
        ];

        foreach ($payloads as $payload) {
            Livewire::actingAs($member)
                ->test(Calendar::class)
                ->call('createBooking', $payload)
                ->assertDispatched('booking-error');
        }

        $this->assertDatabaseMissing('bookings', ['member_id' => $member->id]);
    }

    #[Test]
    public function it_warns_and_links_to_the_event_when_the_position_is_rostered(): void
    {
        $member = Account::factory()->withQualification()->create();
        $qual = Qualification::factory()->atc()->create(['vatsim' => 5]);
        $member->qualifications()->sync([$qual->id]);
        $member = $member->fresh();
        $this->placeOnRoster($member);

        $position = Position::factory()->create(['type' => Position::TYPE_ENROUTE]);
        $event = Event::factory()->published()->create([
            'name' => 'Manchester Madness',
            'rostered' => true,
            'start' => Carbon::tomorrow()->setTime(18, 0),
            'end' => Carbon::tomorrow()->setTime(21, 0),
        ]);
        $event->positions()->attach($position);

        Livewire::actingAs($member)
            ->test(Calendar::class)
            ->call('createBooking', [
                'starts_at' => Carbon::tomorrow()->setTime(19, 0)->format('Y-m-d H:i:s'),
                'ends_at' => Carbon::tomorrow()->setTime(20, 0)->format('Y-m-d H:i:s'),
                'position_id' => (string) $position->id,
            ])
            ->assertDispatched(
                'booking-warning',
                message: 'This position is rostered for Manchester Madness and cannot be booked.',
                eventUrl: route('site.events.show', $event),
            );

        $this->assertDatabaseMissing('bookings', ['member_id' => $member->id]);
    }

    #[Test]
    public function it_creates_a_booking_on_fifteen_minute_boundaries_and_increments_the_data_version(): void
    {
        $member = $this->qualifiedMember();
        $position = Position::factory()->create(['type' => Position::TYPE_ENROUTE]);

        Livewire::actingAs($member)
            ->test(Calendar::class)
            ->assertSet('dataVersion', 1)
            ->call('createBooking', [
                'starts_at' => Carbon::tomorrow()->setTime(10, 15)->format('Y-m-d H:i:s'),
                'ends_at' => Carbon::tomorrow()->setTime(11, 45)->format('Y-m-d H:i:s'),
                'position_id' => (string) $position->id,
            ])
            ->assertDispatched('booking-created')
            ->assertSet('dataVersion', 2);

        $this->assertDatabaseHas('bookings', [
            'member_id' => $member->id,
            'position_id' => $position->id,
        ]);
    }

    #[Test]
    public function it_shows_warning_on_position_or_member_overlap(): void
    {
        $member = Account::factory()->withQualification()->create();
        $qual = Qualification::factory()->atc()->create(['vatsim' => 5]);
        $member->qualifications()->sync([$qual->id]);
        $member = $member->fresh();

        $positionA = Position::factory()->create(['type' => Position::TYPE_ENROUTE]);
        $positionB = Position::factory()->create(['type' => Position::TYPE_ENROUTE]);

        Booking::create([
            'position_id' => $positionA->id,
            'member_id' => $member->id,
            'type' => Booking::TYPE_STANDARD,
            'starts_at' => Carbon::tomorrow()->setHour(10),
            'ends_at' => Carbon::tomorrow()->setHour(12),
        ]);

        foreach ([$positionA, $positionB] as $position) {
            Livewire::actingAs($member)
                ->test(Calendar::class)
                ->call('createBooking', [
                    'starts_at' => Carbon::tomorrow()->setHour(11)->format('Y-m-d H:i:s'),
                    'ends_at' => Carbon::tomorrow()->setHour(13)->format('Y-m-d H:i:s'),
                    'position_id' => (string) $position->id,
                ])
                ->assertDispatched('booking-warning');
        }
    }

    #[Test]
    public function it_shows_warning_when_not_qualified(): void
    {
        $member = Account::factory()->withQualification()->create();
        $qual = Qualification::factory()->atc()->create(['vatsim' => 1]);
        $member->qualifications()->sync([$qual->id]);
        $member = $member->fresh();

        $position = Position::factory()->create(['type' => Position::TYPE_TOWER]);

        Livewire::actingAs($member)
            ->test(Calendar::class)
            ->call('createBooking', [
                'starts_at' => Carbon::tomorrow()->setHour(10)->format('Y-m-d H:i:s'),
                'ends_at' => Carbon::tomorrow()->setHour(12)->format('Y-m-d H:i:s'),
                'position_id' => (string) $position->id,
            ])
            ->assertDispatched('booking-warning');
    }

    #[Test]
    public function it_allows_deleting_own_booking_and_increments_the_data_version(): void
    {
        $member = Account::factory()->withQualification()->create();
        $position = Position::factory()->create();

        $booking = Booking::create([
            'position_id' => $position->id,
            'member_id' => $member->id,
            'type' => Booking::TYPE_STANDARD,
            'starts_at' => Carbon::tomorrow()->setHour(10),
            'ends_at' => Carbon::tomorrow()->setHour(12),
        ]);

        Livewire::actingAs($member)
            ->test(Calendar::class)
            ->assertSet('dataVersion', 1)
            ->call('cancelBooking', ['id' => (string) $booking->id])
            ->assertDispatched('booking-deleted')
            ->assertSet('dataVersion', 2);

        $this->assertDatabaseMissing('bookings', ['id' => $booking->id]);
    }

    #[Test]
    public function it_shows_error_when_deleting_someone_elses_booking(): void
    {
        $owner = Account::factory()->create();
        $other = Account::factory()->withQualification()->create();
        $position = Position::factory()->create();

        $booking = Booking::create([
            'position_id' => $position->id,
            'member_id' => $owner->id,
            'type' => Booking::TYPE_STANDARD,
            'starts_at' => Carbon::tomorrow()->setHour(10),
            'ends_at' => Carbon::tomorrow()->setHour(12),
        ]);

        Livewire::actingAs($other)
            ->test(Calendar::class)
            ->call('cancelBooking', ['id' => (string) $booking->id])
            ->assertDispatched('booking-error');

        $this->assertDatabaseHas('bookings', ['id' => $booking->id]);
    }

    #[Test]
    public function it_prevents_deleting_a_booking_that_has_already_ended(): void
    {
        $member = Account::factory()->withQualification()->create();
        $position = Position::factory()->create();

        $booking = Booking::create([
            'position_id' => $position->id,
            'member_id' => $member->id,
            'type' => Booking::TYPE_STANDARD,
            'starts_at' => Carbon::now()->subHours(3),
            'ends_at' => Carbon::now()->subHour(),
        ]);

        Livewire::actingAs($member)
            ->test(Calendar::class)
            ->call('cancelBooking', ['id' => (string) $booking->id])
            ->assertDispatched('booking-error');

        $this->assertDatabaseHas('bookings', ['id' => $booking->id]);
    }

    #[Test]
    public function it_renders_the_member_controls(): void
    {
        $member = $this->qualifiedMember();
        Position::factory()->create(['callsign' => 'EGKK_APP', 'type' => Position::TYPE_APPROACH]);

        Livewire::actingAs($member)
            ->test(Calendar::class)
            ->assertSee('</i> Book', false)
            ->assertDontSee('</i> New', false)
            ->assertSee('Bookings must adhere to Division Policy 2.4')
            ->assertSee('href="'.route('site.policy.division').'#24-bookings-and-reservations"', false)
            ->assertDontSee('qualifiedPositionsData');
    }

    #[Test]
    public function it_allows_guests_members_and_staff_to_view(): void
    {
        $this->get(route('site.bookings.calendar'))
            ->assertOk();

        $this->get('/calendar')->assertOk();

        $this->actingAs($this->user)
            ->get(route('site.bookings.calendar'))
            ->assertOk();

        $this->actingAs($this->privacc)
            ->get(route('site.bookings.calendar'))
            ->assertOk();
    }

    #[Test]
    public function it_permanently_redirects_the_legacy_calendar_url(): void
    {
        $this->get('/atc/bookings/calendar/2026/10?day=5')
            ->assertStatus(301)
            ->assertRedirect('/calendar/2026/10?day=5');
    }

    #[Test]
    public function it_prevents_a_banned_user_from_creating_or_deleting_a_booking(): void
    {
        $banned = Account::factory()->has(Ban::factory())->create();
        $position = Position::factory()->create(['type' => Position::TYPE_ENROUTE]);

        $booking = Booking::create([
            'position_id' => $position->id,
            'member_id' => $banned->id,
            'type' => Booking::TYPE_STANDARD,
            'starts_at' => Carbon::tomorrow()->setHour(14),
            'ends_at' => Carbon::tomorrow()->setHour(16),
        ]);

        Livewire::actingAs($banned)
            ->test(Calendar::class)
            ->call('createBooking', [
                'starts_at' => Carbon::tomorrow()->setHour(10)->format('Y-m-d H:i:s'),
                'ends_at' => Carbon::tomorrow()->setHour(12)->format('Y-m-d H:i:s'),
                'position_id' => (string) $position->id,
            ])
            ->assertDispatched('booking-error');

        $this->assertSame(1, Booking::where('member_id', $banned->id)->count());

        Livewire::actingAs($banned)
            ->test(Calendar::class)
            ->call('cancelBooking', ['id' => (string) $booking->id])
            ->assertDispatched('booking-error');

        $this->assertDatabaseHas('bookings', ['id' => $booking->id]);
    }

    /**
     * @return list<string>
     */
    private function bookingTypesOnRows(array $timelinePositions): array
    {
        $types = [];

        foreach ($timelinePositions as $row) {
            foreach ($row['positions'] ?? [$row] as $position) {
                foreach ($position['bookings'] ?? [] as $booking) {
                    $types[] = $booking['type'];
                }
            }
        }

        return $types;
    }

    #[Test]
    public function it_discards_event_bookings_that_have_a_position(): void
    {
        $position = Position::factory()->create(['callsign' => 'EGKK_APP', 'type' => Position::TYPE_APPROACH]);

        Booking::create([
            'position_id' => $position->id,
            'member_id' => Account::factory()->createQuietly()->id,
            'type' => Booking::TYPE_STANDARD,
            'starts_at' => Carbon::today()->setHour(10),
            'ends_at' => Carbon::today()->setHour(12),
        ]);
        // A booking on a real callsign made during an event: the controller's own
        // booking, not the event, so the calendar disregards it entirely.
        Booking::create([
            'position_id' => $position->id,
            'member_id' => Account::factory()->createQuietly()->id,
            'type' => Booking::TYPE_EVENT,
            'starts_at' => Carbon::today()->setHour(14),
            'ends_at' => Carbon::today()->setHour(16),
        ]);

        $component = Livewire::test(Calendar::class);

        $this->assertSame([], $component->get('events'), 'An event booking with a callsign is not an event');

        $types = $this->bookingTypesOnRows($component->get('timelinePositions'));
        $this->assertSame(['BK'], $types, 'Only the standard booking may remain on the position rows');
    }

    #[Test]
    public function it_ignores_discarded_event_bookings_when_scaling_the_timeline(): void
    {
        $position = Position::factory()->create(['callsign' => 'EGKK_APP', 'type' => Position::TYPE_APPROACH]);

        Booking::create([
            'position_id' => $position->id,
            'member_id' => Account::factory()->createQuietly()->id,
            'type' => Booking::TYPE_EVENT,
            'starts_at' => Carbon::today()->setHour(2),
            'ends_at' => Carbon::today()->setHour(5),
        ]);

        $hours = Livewire::test(Calendar::class)->instance()->getTimelineHours();
        $active = array_column(array_filter($hours, fn (array $h): bool => $h['type'] === 'hour'), 'hour');

        $this->assertSame([], $active, 'A discarded booking must not mark its hours as active');
    }

    #[Test]
    public function it_filters_timeline_rows_by_callsign(): void
    {
        $position = Position::factory()->create(['callsign' => 'EGKK_APP', 'type' => Position::TYPE_APPROACH]);

        Booking::create([
            'position_id' => $position->id,
            'member_id' => Account::factory()->createQuietly()->id,
            'type' => Booking::TYPE_STANDARD,
            'starts_at' => Carbon::today()->setHour(10),
            'ends_at' => Carbon::today()->setHour(12),
        ]);

        $component = Livewire::test(Calendar::class);

        $this->assertNotEmpty($component->get('timelinePositions'), 'Timeline should contain the EGKK booking before filtering');
        $this->assertSame('', $component->get('positionFilter'));
        $this->assertSame(0, $component->get('filterVersion'));

        // Applying a non-matching filter hides the row
        $component->set('positionFilter', 'EGLL');

        $this->assertSame('EGLL', $component->get('positionFilter'));
        $this->assertSame(1, $component->get('filterVersion'));
    }

    private function qualifiedMember(): Account
    {
        $member = Account::factory()->withQualification()->create();
        $qual = Qualification::factory()->atc()->create(['vatsim' => 5]);
        $member->qualifications()->sync([$qual->id]);
        $member = $member->fresh();
        $this->placeOnRoster($member);

        return $member;
    }

    #[Test]
    public function it_searches_qualified_non_virtual_positions_by_callsign(): void
    {
        $member = $this->qualifiedMember();
        $match = Position::factory()->create(['callsign' => 'EGKK_APP', 'type' => Position::TYPE_APPROACH]);
        Position::factory()->create(['callsign' => 'EGLL_APP', 'type' => Position::TYPE_APPROACH]);
        Position::factory()->create([
            'callsign' => 'EGCC_APP',
            'type' => Position::TYPE_APPROACH,
            'virtual' => true,
        ]);

        $component = Livewire::actingAs($member)->test(Calendar::class);

        $this->assertSame([], $component->instance()->searchPositions('EG'));
        $this->assertSame([], $component->instance()->searchPositions('  E  '));
        $this->assertSame([['id' => (string) $match->id, 'callsign' => 'EGKK_APP']], $component->instance()->searchPositions('egkk'));
        $this->assertSame([], $component->instance()->searchPositions('EGCC'));
    }

    #[Test]
    public function it_returns_no_search_results_to_guests_unqualified_or_unrostered_members(): void
    {
        Position::factory()->create(['callsign' => 'EGKK_APP', 'type' => Position::TYPE_APPROACH]);

        $this->assertSame([], Livewire::test(Calendar::class)->instance()->searchPositions('EGKK'));

        $unqualified = Account::factory()->withQualification()->create();
        $unqualified->qualifications()->sync([Qualification::factory()->atc()->create(['vatsim' => 1])->id]);
        $unqualified = $unqualified->fresh();
        $this->placeOnRoster($unqualified);

        $this->assertSame([], Livewire::actingAs($unqualified)->test(Calendar::class)->instance()->searchPositions('EGKK'));

        $notOnRoster = Account::factory()->withQualification()->create();

        $this->assertSame([], Livewire::actingAs($notOnRoster)->test(Calendar::class)->instance()->searchPositions('EGKK'));
    }

    private function bookOn(Position $position, string $from, string $to): Booking
    {
        $startsAt = Carbon::today()->setTimeFromTimeString($from);
        $endsAt = Carbon::today()->setTimeFromTimeString($to);

        if ($endsAt->lessThanOrEqualTo($startsAt)) {
            $endsAt->addDay();
        }

        return Booking::create([
            'position_id' => $position->id,
            'member_id' => Account::factory()->createQuietly()->id,
            'type' => Booking::TYPE_STANDARD,
            'starts_at' => $startsAt,
            'ends_at' => $endsAt,
        ]);
    }

    /**
     * @return array<string, mixed>
     */
    private function timelineRowFor(array $timelinePositions, string $callsign): array
    {
        foreach ($timelinePositions as $row) {
            foreach ($row['positions'] ?? [$row] as $position) {
                if (($position['callsign'] ?? null) === $callsign) {
                    return $position;
                }
            }
        }

        $this->fail("No timeline row rendered for {$callsign}");
    }

    /**
     * @return array<string, mixed>
     */
    private function rowForBookings(string $callsign, array $times): array
    {
        $position = Position::factory()->create(['callsign' => $callsign, 'type' => Position::TYPE_APPROACH]);

        foreach ($times as [$from, $to]) {
            $this->bookOn($position, $from, $to);
        }

        return $this->timelineRowFor(
            Livewire::test(Calendar::class)->get('timelinePositions'),
            $callsign
        );
    }

    #[Test]
    public function it_stacks_overlapping_bookings_into_the_fewest_lanes(): void
    {
        $scenarios = [
            'EGKK_APP' => [['08:00', '10:00'], ['12:00', '14:00']],
            'EGLL_APP' => [['10:00', '12:00'], ['12:00', '14:00']],
            'EGCC_APP' => [['10:00', '12:00'], ['11:00', '13:00']],
            // The first booking has finished by 13:00, so the last one reuses its lane.
            'EGPH_APP' => [['10:00', '12:00'], ['11:00', '15:00'], ['13:00', '16:00']],
            'EGPF_APP' => [['10:00', '13:00'], ['11:00', '14:00'], ['12:00', '15:00']],
            'EGGD_APP' => [['22:00', '02:00'], ['23:00', '23:30']],
            'EGBB_APP' => [['14:00', '15:00'], ['09:00', '10:00'], ['11:00', '12:00']],
        ];

        foreach ($scenarios as $callsign => $times) {
            $position = Position::factory()->create(['callsign' => $callsign, 'type' => Position::TYPE_APPROACH]);

            foreach ($times as [$from, $to]) {
                $this->bookOn($position, $from, $to);
            }
        }

        $timeline = Livewire::test(Calendar::class)->get('timelinePositions');

        $row = $this->timelineRowFor($timeline, 'EGKK_APP');
        $this->assertSame(1, $row['laneCount'], 'Rows without overlap must keep their original height');
        $this->assertSame([0, 0], array_column($row['bookings'], 'lane'));

        $row = $this->timelineRowFor($timeline, 'EGLL_APP');
        $this->assertSame(1, $row['laneCount'], 'A booking starting exactly when another ends does not overlap');
        $this->assertSame([0, 0], array_column($row['bookings'], 'lane'));

        $row = $this->timelineRowFor($timeline, 'EGCC_APP');
        $this->assertSame(2, $row['laneCount']);
        $this->assertSame([0, 1], array_column($row['bookings'], 'lane'));

        $row = $this->timelineRowFor($timeline, 'EGPH_APP');
        $this->assertSame(2, $row['laneCount']);
        $this->assertSame([0, 1, 0], array_column($row['bookings'], 'lane'));

        $row = $this->timelineRowFor($timeline, 'EGPF_APP');
        $this->assertSame(3, $row['laneCount']);
        $this->assertSame([0, 1, 2], array_column($row['bookings'], 'lane'));

        $row = $this->timelineRowFor($timeline, 'EGGD_APP');
        $this->assertSame(2, $row['laneCount'], 'The overnight booking must not read as a zero-length span');
        $this->assertSame([0, 1], array_column($row['bookings'], 'lane'));

        $row = $this->timelineRowFor($timeline, 'EGBB_APP');
        $this->assertSame(['09:00', '11:00', '14:00'], array_column($row['bookings'], 'from'));
    }

    /**
     * @return array<string, mixed>
     */
    private function timelineHeader(string $callsign, array $times): array
    {
        $position = Position::factory()->create(['callsign' => $callsign, 'type' => Position::TYPE_APPROACH]);

        foreach ($times as [$from, $to]) {
            $this->bookOn($position, $from, $to);
        }

        $markers = Livewire::test(Calendar::class)->instance()->getTimelineHours();

        $indexed = ['hour' => [], 'gap' => []];

        foreach ($markers as $marker) {
            $indexed[$marker['type']][$marker['hour']] = $marker;
        }

        return $indexed;
    }

    #[Test]
    public function it_bands_a_single_compressed_hour(): void
    {
        // 09:00 is a lone inactive hour. The scale squeezes it to a sixth of a
        // normal hour, so it has to be shaded as a gap rather than left looking
        // like an ordinary, slightly narrow hour.
        $header = $this->timelineHeader('EGKK_APP', [['08:00', '09:00'], ['10:00', '18:00']]);

        $this->assertArrayHasKey(9, $header['gap'], 'Even one compressed hour must render as a band');
        $this->assertSame(1, $header['gap'][9]['hours']);
        $this->assertArrayNotHasKey(9, $header['hour'], 'It must not also appear as a plain hour tick');

        $this->assertArrayHasKey(8, $header['hour']);
        $this->assertArrayHasKey(10, $header['hour']);

        // It still states the compressed time.
        $band = $header['gap'][9];
        $this->assertFalse($band['show_label']);
        $this->assertTrue($band['show_short_label']);
        $this->assertSame('1h', $band['short_label']);
    }

    #[Test]
    public function it_bands_every_inactive_stretch(): void
    {
        $header = $this->timelineHeader('EGKK_APP', [['08:00', '10:00'], ['12:00', '14:00']]);

        $this->assertArrayHasKey(10, $header['gap'], 'A two hour gap is banded like any other');
        $this->assertSame(2, $header['gap'][10]['hours']);
        $this->assertArrayNotHasKey(10, $header['hour']);
        $this->assertArrayNotHasKey(11, $header['hour']);
    }

    #[Test]
    public function it_falls_back_to_the_duration_when_a_band_is_too_narrow_for_the_range(): void
    {
        $header = $this->timelineHeader('EGKK_APP', [['06:00', '13:00'], ['16:00', '23:00']]);

        $band = $header['gap'][13];
        $this->assertSame(3, $band['hours']);
        $this->assertFalse($band['show_label'], 'A narrow band cannot fit "13:00 - 16:00"');
        $this->assertTrue($band['show_short_label'], 'It must still state the compressed time');
        $this->assertSame('3h', $band['short_label']);

        $this->assertTrue($header['gap'][0]['show_label'], 'The wider overnight band still fits the full range');
    }

    #[Test]
    public function it_sets_is_today_false_when_viewing_another_date(): void
    {
        Livewire::test(Calendar::class, ['year' => 2025, 'month' => 1])
            ->assertSet('selectedDate', Carbon::create(2025, 1, 1))
            ->assertSee('"isToday":false', false);
    }

    #[Test]
    public function it_orders_positions_within_an_aerodrome_by_atc_hierarchy_then_alphabetically(): void
    {
        $positions = [
            Position::factory()->create(['callsign' => 'EGLL_APP', 'type' => Position::TYPE_APPROACH]),
            Position::factory()->create(['callsign' => 'EGLL_TWR', 'type' => Position::TYPE_TOWER]),
            Position::factory()->create(['callsign' => 'EGLL_GND', 'type' => Position::TYPE_GROUND]),
            Position::factory()->create(['callsign' => 'EGLL_B_DEL', 'type' => Position::TYPE_DELIVERY]),
            Position::factory()->create(['callsign' => 'EGLL_A_DEL', 'type' => Position::TYPE_DELIVERY]),
        ];

        foreach ($positions as $position) {
            Booking::factory()->create([
                'position_id' => $position->id,
                'starts_at' => Carbon::today()->setHour(9),
                'ends_at' => Carbon::today()->setHour(10),
            ]);
        }

        $timelinePositions = Livewire::test(Calendar::class)->get('timelinePositions');
        $group = collect($timelinePositions)->firstWhere('icao', 'EGLL');

        $this->assertSame(['EGLL_A_DEL', 'EGLL_B_DEL', 'EGLL_GND', 'EGLL_TWR', 'EGLL_APP'], array_column($group['positions'], 'callsign'));
    }

    #[Test]
    public function it_starts_in_week_mode_when_the_week_query_param_is_present(): void
    {
        Livewire::withQueryParams(['week' => '14'])
            ->test(Calendar::class)
            ->assertSet('viewMode', 'week');
    }

    #[Test]
    public function it_builds_and_pushes_the_history_url_for_day_mode(): void
    {
        $component = Livewire::test(Calendar::class)->call('jumpToDate', '2026-09-16');

        $url = $component->instance()->historyUrl();

        $this->assertStringContainsString('/calendar/2026/9', $url);
        $this->assertStringContainsString('day=16', $url);
        $this->assertStringNotContainsString('week=', $url);

        $this->assertHistory($component, 'pushState', '/calendar/2026/9?day=16');
    }

    #[Test]
    public function it_builds_the_history_url_for_week_mode(): void
    {
        // 2026-09-16 is a Wednesday, ISO week 38 of 2026.
        $component = Livewire::test(Calendar::class)
            ->call('setViewMode', 'week')
            ->call('jumpToDate', '2026-09-16');

        $url = $component->instance()->historyUrl();

        $this->assertStringContainsString('/calendar/2026', $url);
        $this->assertStringNotContainsString('/calendar/2026/', $url);
        $this->assertStringContainsString('week=38', $url);
        $this->assertStringNotContainsString('day=', $url);

        // 2027-01-01 falls in ISO week 53 of 2026, not calendar year 2027.
        $url = $component->call('jumpToDate', '2027-01-01')->instance()->historyUrl();

        $this->assertStringContainsString('/calendar/2026', $url);
        $this->assertStringContainsString('week=53', $url);
    }

    #[Test]
    public function it_replaces_the_url_with_the_booking_url_when_a_booking_is_focused(): void
    {
        $booking = Booking::factory()->create([
            'starts_at' => Carbon::today()->addDays(2)->setHour(9),
            'ends_at' => Carbon::today()->addDays(2)->setHour(10),
        ]);

        $component = Livewire::test(Calendar::class)
            ->call('jumpToDate', $booking->starts_at->toDateString())
            ->call('focusBooking', 'core', $booking->id)
            ->assertSet('focusBookingId', $booking->id);

        $this->assertHistory($component, 'replaceState', '/calendar?booking_id='.$booking->id);
    }

    #[Test]
    public function it_keeps_week_mode_in_the_history_url_when_a_booking_is_focused(): void
    {
        $booking = Booking::factory()->create([
            'starts_at' => Carbon::today()->addDays(2)->setHour(9),
            'ends_at' => Carbon::today()->addDays(2)->setHour(10),
        ]);

        $url = Livewire::test(Calendar::class)
            ->call('setViewMode', 'week')
            ->call('focusBooking', 'core', $booking->id)
            ->instance()
            ->historyUrl();

        $this->assertStringEndsWith('/calendar?week='.Carbon::today()->isoWeek().'&booking_id='.$booking->id, $url);

        Livewire::withQueryParams(['week' => (string) Carbon::today()->isoWeek(), 'booking_id' => (string) $booking->id])
            ->test(Calendar::class)
            ->assertSet('viewMode', 'week')
            ->assertSet('focusBookingId', $booking->id)
            ->assertSet('selectedDate', $booking->starts_at->copy()->startOfDay());
    }

    #[Test]
    public function it_keeps_the_date_url_when_a_cts_booking_is_focused(): void
    {
        $component = Livewire::test(Calendar::class)
            ->call('jumpToDate', '2026-09-16')
            ->call('focusBooking', 'cts', null)
            ->assertSet('focusBookingId', null);

        $this->assertStringNotContainsString('booking_id', $component->instance()->historyUrl());
    }

    #[Test]
    public function it_pushes_history_when_jumping_to_a_booking_on_another_date(): void
    {
        $booking = Booking::factory()->create([
            'starts_at' => Carbon::today()->addDays(3)->setHour(9),
            'ends_at' => Carbon::today()->addDays(3)->setHour(10),
        ]);

        $component = Livewire::test(Calendar::class)
            ->call('jumpToBooking', $booking->starts_at->toDateString(), 'core', $booking->id, null)
            ->assertSet('selectedDate', $booking->starts_at->copy()->startOfDay());

        $this->assertHistory($component, 'pushState', 'booking_id='.$booking->id);
    }

    #[Test]
    public function it_replaces_history_when_jumping_to_a_booking_on_the_selected_date(): void
    {
        $booking = Booking::factory()->create([
            'starts_at' => Carbon::today()->addDays(3)->setHour(9),
            'ends_at' => Carbon::today()->addDays(3)->setHour(10),
        ]);

        $component = Livewire::test(Calendar::class)
            ->call('jumpToDate', $booking->starts_at->toDateString())
            ->call('jumpToBooking', $booking->starts_at->toDateString(), 'core', $booking->id, null);

        $this->assertHistory($component, 'replaceState', 'booking_id='.$booking->id);
    }

    #[Test]
    public function it_drops_the_booking_id_when_navigating_away_from_a_focused_booking(): void
    {
        $booking = Booking::factory()->create([
            'starts_at' => Carbon::today()->addDays(3)->setHour(9),
            'ends_at' => Carbon::today()->addDays(3)->setHour(10),
        ]);

        $url = Livewire::test(Calendar::class)
            ->call('focusBooking', 'core', $booking->id)
            ->call('jumpToDate', Carbon::today()->addDays(4)->toDateString())
            ->instance()
            ->historyUrl();

        $this->assertStringNotContainsString('booking_id', $url);
    }

    #[Test]
    public function it_restores_and_scrolls_to_the_booking_when_restoring_a_booking_url(): void
    {
        $booking = Booking::factory()->create([
            'starts_at' => Carbon::today()->addDays(4)->setHour(9),
            'ends_at' => Carbon::today()->addDays(4)->setHour(10),
        ]);

        Livewire::test(Calendar::class)
            ->call('syncFromLocation', null, null, null, null, $booking->id)
            ->assertSet('selectedDate', $booking->starts_at->copy()->startOfDay())
            ->assertSet('focusBookingId', $booking->id)
            ->assertDispatched('scroll-to-booking', source: 'core', id: $booking->id, ctsBookingId: null, instant: true);
    }

    #[Test]
    public function it_restores_the_view_from_location_params(): void
    {
        Livewire::test(Calendar::class)
            ->call('syncFromLocation', 2026, 3, 15, null, null)
            ->assertSet('viewMode', 'day')
            ->assertSet('selectedDate', Carbon::create(2026, 3, 15))
            ->call('syncFromLocation', 2026, null, null, 15, null)
            ->assertSet('viewMode', 'week')
            ->assertSet('selectedDate', Carbon::today()->setISODate(2026, 15))
            ->call('syncFromLocation', null, null, null, null, null)
            ->assertSet('selectedDate', Carbon::today())
            ->assertSet('viewMode', 'day');
    }

    #[Test]
    public function it_lists_distinct_badge_codes_on_a_collapsed_group_cluster(): void
    {
        $pairs = [
            // Distinct codes.
            ['EGLL_DEL', Position::TYPE_DELIVERY, 'EGLL_GND', Position::TYPE_GROUND],
            // Duplicate codes are listed once.
            ['EGKK_DEL', Position::TYPE_DELIVERY, 'EGKK_B_DEL', Position::TYPE_DELIVERY],
            // Unbadged position types have no codes.
            ['EGCC_ATIS', Position::TYPE_ATIS, 'EGCC_B_ATIS', Position::TYPE_ATIS],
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

        $groups = collect(Livewire::test(Calendar::class)->get('timelinePositions'))->keyBy('icao');

        $this->assertSame(['DEL', 'GND'], $groups['EGLL']['clusters'][0]['positionCodes']);
        $this->assertSame(['DEL'], $groups['EGKK']['clusters'][0]['positionCodes']);
        $this->assertSame([], $groups['EGCC']['clusters'][0]['positionCodes']);
    }

    private function assertHistory(Testable $component, string $method, string $urlFragment): void
    {
        $script = collect($component->effects['xjs'] ?? [])->last()['expression'] ?? '';

        $this->assertStringContainsString('history.'.$method, $script);
        $this->assertStringContainsString(str_replace('/', '\\/', $urlFragment), $script);

        if ($method === 'replaceState') {
            $this->assertStringNotContainsString('pushState', $script);
        }
    }
}
