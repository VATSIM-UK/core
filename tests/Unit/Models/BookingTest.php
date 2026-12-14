<?php

declare(strict_types=1);

namespace Tests\Unit\Models;

use App\Models\Atc\Position;
use App\Models\Booking;
use App\Models\Cts\Booking as CtsBooking;
use App\Models\Cts\ExamBooking;
use App\Models\Cts\Member;
use App\Models\Cts\Session;
use App\Models\Mship\Account;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

class BookingTest extends TestCase
{
    use DatabaseTransactions;

    #[Test]
    public function scopes_filter_correctly(): void
    {
        // ofType
        Booking::factory()->create(['type' => Booking::TYPE_STANDARD]);
        Booking::factory()->forExam()->create();

        $this->assertCount(1, Booking::ofType(Booking::TYPE_STANDARD)->get());
        $this->assertCount(1, Booking::ofType(Booking::TYPE_EXAM)->get());

        // notEvent
        Booking::factory()->create(['type' => Booking::TYPE_EVENT]);

        $notEvents = Booking::notEvent()->get();
        $this->assertCount(2, $notEvents);
        $this->assertNotContains(Booking::TYPE_EVENT, $notEvents->pluck('type'));

        // liveAtc
        Booking::query()->delete();
        $position = Position::factory()->create(['type' => Position::TYPE_TOWER]);
        Booking::factory()->create(['position_id' => $position->id]);
        Booking::factory()->create(['position_id' => null, 'type' => Booking::TYPE_EVENT]);

        $this->assertCount(1, Booking::liveAtc()->get());

        // memberOverlapping does not match a different member
        $memberA = Account::factory()->create();
        $memberB = Account::factory()->create();

        Booking::create([
            'position_id' => $position->id,
            'member_id' => $memberA->id,
            'type' => Booking::TYPE_STANDARD,
            'starts_at' => Carbon::tomorrow()->setHour(10),
            'ends_at' => Carbon::tomorrow()->setHour(12),
        ]);

        $this->assertFalse(Booking::memberOverlapping(
            Carbon::tomorrow()->setHour(11),
            Carbon::tomorrow()->setHour(13),
            $memberB->id
        )->exists());
    }

    #[Test]
    public function it_resolves_bookable_morphs_and_cts_booking_relation(): void
    {
        $account = Account::factory()->create();
        $member = Member::factory()->forAccount($account)->create();
        $examBooking = ExamBooking::factory()->create([
            'student_id' => $member->id,
            'exam' => 'TWR',
            'taken' => 1,
            'finished' => ExamBooking::NOT_FINISHED_FLAG,
            'taken_date' => '2026-08-01',
            'taken_from' => '10:00:00',
            'taken_to' => '12:00:00',
        ]);

        $booking = Booking::create([
            'position_id' => null,
            'member_id' => $account->id,
            'type' => Booking::TYPE_EXAM,
            'starts_at' => '2026-08-01 10:00:00',
            'ends_at' => '2026-08-01 12:00:00',
            'bookable_type' => ExamBooking::class,
            'bookable_id' => $examBooking->id,
        ]);

        $this->assertInstanceOf(ExamBooking::class, $booking->bookable);
        $this->assertEquals($examBooking->id, $booking->bookable->id);

        $session = Session::factory()->create([
            'taken' => 1,
            'taken_date' => '2026-08-01',
            'taken_from' => '10:00:00',
            'taken_to' => '12:00:00',
        ]);

        $booking = Booking::create([
            'type' => Booking::TYPE_MENTORING,
            'starts_at' => '2026-08-01 10:00:00',
            'ends_at' => '2026-08-01 12:00:00',
            'bookable_type' => Session::class,
            'bookable_id' => $session->id,
        ]);

        $this->assertInstanceOf(Session::class, $booking->bookable);
        $this->assertEquals($session->id, $booking->bookable->id);

        $ctsBooking = CtsBooking::factory()->create([
            'date' => '2026-08-01',
            'from' => '10:00:00',
            'to' => '12:00:00',
        ]);

        $booking = Booking::create([
            'type' => Booking::TYPE_STANDARD,
            'starts_at' => '2026-08-01 10:00:00',
            'ends_at' => '2026-08-01 12:00:00',
            'bookable_type' => CtsBooking::class,
            'bookable_id' => $ctsBooking->id,
            'cts_booking_id' => $ctsBooking->id,
        ]);

        $this->assertInstanceOf(CtsBooking::class, $booking->bookable);
        $this->assertEquals($ctsBooking->id, $booking->bookable->id);
        $this->assertInstanceOf(CtsBooking::class, $booking->ctsBooking);
        $this->assertEquals($ctsBooking->id, $booking->ctsBooking->id);
    }
}
