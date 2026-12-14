<?php

declare(strict_types=1);

namespace Tests\Feature\Bookings;

use App\Livewire\Bookings\Calendar;
use App\Models\Atc\Position;
use App\Models\Booking;
use App\Models\Cts\Booking as CtsBooking;
use App\Models\Cts\Member as CtsMember;
use App\Models\Mship\Account;
use App\Repositories\Cts\BookingRepository;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Livewire\Livewire;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

class MyBookingsTest extends TestCase
{
    use DatabaseTransactions;

    #[Test]
    public function it_lists_only_a_members_own_future_standard_bookings(): void
    {
        $member = Account::factory()->createQuietly();
        $other = Account::factory()->createQuietly();
        $ctsMember = CtsMember::factory()->forAccount($member)->create();
        $position = Position::factory()->create(['callsign' => 'EGKK_APP']);

        // Included: a future core standard booking and a future CTS standard booking.
        Booking::create([
            'position_id' => $position->id,
            'member_id' => $member->id,
            'type' => Booking::TYPE_STANDARD,
            'starts_at' => Carbon::tomorrow()->setHour(10),
            'ends_at' => Carbon::tomorrow()->setHour(12),
        ]);
        CtsBooking::factory()->create([
            'position' => 'EGXX_FSS',
            'member_id' => $ctsMember->id,
            'type' => 'BK',
            'date' => Carbon::tomorrow()->addDay()->toDateString(),
            'from' => '10:00:00',
            'to' => '12:00:00',
        ]);

        // Excluded: past core bookings.
        Booking::create([
            'position_id' => $position->id,
            'member_id' => $member->id,
            'type' => Booking::TYPE_STANDARD,
            'starts_at' => Carbon::yesterday()->setHour(10),
            'ends_at' => Carbon::yesterday()->setHour(12),
        ]);

        // Excluded: event, exam and mentoring core bookings.
        foreach ([Booking::TYPE_EVENT, Booking::TYPE_EXAM, Booking::TYPE_MENTORING] as $type) {
            Booking::create([
                'position_id' => $position->id,
                'member_id' => $member->id,
                'type' => $type,
                'starts_at' => Carbon::tomorrow()->addDays(2)->setHour(10),
                'ends_at' => Carbon::tomorrow()->addDays(2)->setHour(12),
            ]);
        }

        // Excluded: CTS exam, mentoring and event bookings.
        foreach (['EX', 'ME', 'EV'] as $type) {
            CtsBooking::factory()->create([
                'position' => 'EGXX_FSS',
                'member_id' => $ctsMember->id,
                'type' => $type,
                'date' => Carbon::tomorrow()->addDays(3)->toDateString(),
                'from' => '10:00:00',
                'to' => '12:00:00',
            ]);
        }

        // Excluded: another member's booking.
        Booking::create([
            'position_id' => $position->id,
            'member_id' => $other->id,
            'type' => Booking::TYPE_STANDARD,
            'starts_at' => Carbon::tomorrow()->addDays(4)->setHour(10),
            'ends_at' => Carbon::tomorrow()->addDays(4)->setHour(12),
        ]);

        $bookings = app(BookingRepository::class)->getMemberUpcomingBookings($member)->values();

        $this->assertCount(2, $bookings);

        $this->assertSame('EGKK_APP', $bookings[0]->position);
        $this->assertSame('10:00', $bookings[0]->from);
        $this->assertSame('12:00', $bookings[0]->to);

        $this->assertSame('cts', $bookings[1]->source);
        $this->assertSame('EGXX_FSS', $bookings[1]->position);
    }

    #[Test]
    public function it_renders_the_future_bookings_table_for_a_member(): void
    {
        $member = Account::factory()->create();
        $position = Position::factory()->create(['callsign' => 'EGKK_APP']);

        Booking::create([
            'position_id' => $position->id,
            'member_id' => $member->id,
            'type' => Booking::TYPE_STANDARD,
            'starts_at' => Carbon::tomorrow()->setHour(10),
            'ends_at' => Carbon::tomorrow()->setHour(12),
        ]);

        Livewire::actingAs($member)
            ->test(Calendar::class)
            ->assertSee('My future bookings')
            ->assertSee('EGKK_APP');
    }

    #[Test]
    public function it_shows_an_empty_state_when_there_are_no_future_bookings(): void
    {
        $member = Account::factory()->create();

        Livewire::actingAs($member)
            ->test(Calendar::class)
            ->assertSee('No upcoming bookings');
    }
}
