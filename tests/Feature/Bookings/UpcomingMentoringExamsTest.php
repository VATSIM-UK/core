<?php

declare(strict_types=1);

namespace Tests\Feature\Bookings;

use App\Livewire\Bookings\Calendar;
use App\Models\Booking;
use App\Models\Cts\Booking as CtsBooking;
use App\Models\Cts\ExamBooking;
use App\Models\Cts\Member as CtsMember;
use App\Models\Cts\PracticalExaminers;
use App\Models\Cts\Session;
use App\Models\Mship\Account;
use App\Repositories\Cts\BookingRepository;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Livewire\Livewire;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

class UpcomingMentoringExamsTest extends TestCase
{
    use DatabaseTransactions;

    /** The abbreviated label the calendar shows: preferred first name, last initial. */
    private function expectedDisplayName(Account $account): string
    {
        return $account->name_preferred.' '.mb_substr($account->name_last, 0, 1).'.';
    }

    /**
     * Builds a mentoring booking the way MentoringSessionsService::createCoreBooking()
     * does in production: a CTS session, a mirrored CTS booking row for the callsign,
     * and a core Booking linked to both.
     *
     * @return array{booking: Booking, mentorAccount: Account, studentAccount: Account}
     */
    private function createMentoringBooking(Carbon $startsAt, string $callsign = 'EGLL_APP'): array
    {
        $studentAccount = Account::factory()->createQuietly();
        $mentorAccount = Account::factory()->createQuietly();
        $student = CtsMember::factory()->forAccount($studentAccount)->create();
        $mentor = CtsMember::factory()->forAccount($mentorAccount)->create();
        $endsAt = $startsAt->clone()->addHours(2);

        $session = Session::factory()->create([
            'student_id' => $student->id,
            'mentor_id' => $mentor->id,
            'position' => $callsign,
            'taken' => 1,
            'taken_date' => $startsAt->toDateString(),
            'taken_from' => $startsAt->format('H:i:s'),
            'taken_to' => $endsAt->format('H:i:s'),
        ]);

        $cts = CtsBooking::factory()->create([
            'type' => 'ME',
            'member_id' => $student->id,
            'position' => $callsign,
            'date' => $startsAt->toDateString(),
            'from' => $startsAt->format('H:i:s'),
            'to' => $endsAt->format('H:i:s'),
        ]);

        $booking = Booking::create([
            'position_id' => null,
            'member_id' => $studentAccount->id,
            'type' => Booking::TYPE_MENTORING,
            'starts_at' => $startsAt,
            'ends_at' => $endsAt,
            'cts_booking_id' => $cts->id,
            'bookable_type' => Session::class,
            'bookable_id' => $session->id,
        ]);

        return ['booking' => $booking, 'mentorAccount' => $mentorAccount, 'studentAccount' => $studentAccount];
    }

    /**
     * Builds an exam booking the way CreateCtsBookingEntry does in production: a CTS
     * exam with its leading examiner, a mirrored CTS booking row, and a linked core
     * Booking.
     *
     * @return array{booking: Booking, examinerAccount: Account, studentAccount: Account}
     */
    private function createExamBooking(Carbon $startsAt, string $callsign = 'EGKK_TWR'): array
    {
        $studentAccount = Account::factory()->createQuietly();
        $examinerAccount = Account::factory()->createQuietly();
        $student = CtsMember::factory()->forAccount($studentAccount)->create();
        $examiner = CtsMember::factory()->forAccount($examinerAccount)->create();
        $endsAt = $startsAt->clone()->addHours(2);

        $exam = ExamBooking::factory()->create([
            'student_id' => $student->id,
            'position_1' => $callsign,
            'taken_date' => $startsAt->toDateString(),
            'taken_from' => $startsAt->format('H:i:s'),
            'taken_to' => $endsAt->format('H:i:s'),
        ]);

        PracticalExaminers::create([
            'examid' => $exam->id,
            'senior' => $examiner->id,
            'other' => null,
            'trainee' => null,
        ]);

        $cts = CtsBooking::factory()->create([
            'type' => 'EX',
            'member_id' => $student->id,
            'position' => $callsign,
            'date' => $startsAt->toDateString(),
            'from' => $startsAt->format('H:i:s'),
            'to' => $endsAt->format('H:i:s'),
        ]);

        $booking = Booking::create([
            'position_id' => null,
            'member_id' => $studentAccount->id,
            'type' => Booking::TYPE_EXAM,
            'starts_at' => $startsAt,
            'ends_at' => $endsAt,
            'cts_booking_id' => $cts->id,
            'bookable_type' => ExamBooking::class,
            'bookable_id' => $exam->id,
        ]);

        return ['booking' => $booking, 'examinerAccount' => $examinerAccount, 'studentAccount' => $studentAccount];
    }

    #[Test]
    public function it_returns_upcoming_mentoring_and_exam_bookings_in_chronological_order(): void
    {
        $exam = $this->createExamBooking(Carbon::tomorrow()->setTime(9, 0));
        $mentoring = $this->createMentoringBooking(Carbon::tomorrow()->addDay()->setTime(10, 0), 'EGLL_APP');

        // Excluded: in the past.
        $this->createMentoringBooking(Carbon::yesterday()->setTime(10, 0));

        // Excluded: standard booking, not mentoring/exam.
        Booking::create([
            'position_id' => null,
            'member_id' => Account::factory()->createQuietly()->id,
            'type' => Booking::TYPE_STANDARD,
            'starts_at' => Carbon::tomorrow()->setTime(11, 0),
            'ends_at' => Carbon::tomorrow()->setTime(12, 0),
        ]);

        $results = app(BookingRepository::class)->getUpcomingMentoringAndExamBookings();

        $this->assertCount(2, $results);
        $this->assertSame('EX', $results[0]->type);
        $this->assertSame((string) $exam['booking']->id, $results[0]->id);
        $this->assertSame('ME', $results[1]->type);
        $this->assertSame((string) $mentoring['booking']->id, $results[1]->id);

        // The examiner, not the student, is shown for exams.
        $this->assertSame((string) $exam['examinerAccount']->id, $results[0]->member['cid']);
        $this->assertSame($this->expectedDisplayName($exam['examinerAccount']), $results[0]->member['display_name']);

        // The mentor, not the student, is shown for mentoring sessions; the callsign
        // comes from the linked CTS booking and only a CID and name reach the frontend.
        $this->assertSame('EGLL_APP', $results[1]->position);
        $this->assertSame((string) $mentoring['mentorAccount']->id, $results[1]->member['cid']);
        $this->assertSame($this->expectedDisplayName($mentoring['mentorAccount']), $results[1]->member['display_name']);
        $this->assertSame(['cid', 'display_name'], array_keys($results[1]->member));
    }

    #[Test]
    public function it_caps_results_at_the_default_or_a_custom_limit(): void
    {
        for ($i = 0; $i < 11; $i++) {
            $this->createMentoringBooking(Carbon::tomorrow()->addDays($i)->setTime(10, 0));
        }

        $results = app(BookingRepository::class)->getUpcomingMentoringAndExamBookings();

        $this->assertCount(10, $results);
        $this->assertSame(Carbon::tomorrow()->toDateString(), $results[0]->date, 'Must keep the earliest sessions');
        $this->assertSame(Carbon::tomorrow()->addDays(9)->toDateString(), $results[9]->date);

        $this->assertCount(3, app(BookingRepository::class)->getUpcomingMentoringAndExamBookings(3));
    }

    #[Test]
    public function it_falls_back_to_unknown_when_there_is_no_mentor_or_examiner(): void
    {
        $studentAccount = Account::factory()->createQuietly();
        $student = CtsMember::factory()->forAccount($studentAccount)->create();

        // Accepted exam with no PracticalExaminers record (no leading examiner).
        $examStartsAt = Carbon::tomorrow()->setTime(9, 0);
        $exam = ExamBooking::factory()->create([
            'student_id' => $student->id,
            'position_1' => 'EGKK_TWR',
            'taken_date' => $examStartsAt->toDateString(),
            'taken_from' => $examStartsAt->format('H:i:s'),
            'taken_to' => $examStartsAt->clone()->addHours(2)->format('H:i:s'),
        ]);

        Booking::create([
            'position_id' => null,
            'member_id' => $studentAccount->id,
            'type' => Booking::TYPE_EXAM,
            'starts_at' => $examStartsAt,
            'ends_at' => $examStartsAt->clone()->addHours(2),
            'bookable_type' => ExamBooking::class,
            'bookable_id' => $exam->id,
        ]);

        // Accepted session with no mentor.
        $sessionStartsAt = Carbon::tomorrow()->setTime(12, 0);
        $session = Session::factory()->create([
            'student_id' => $student->id,
            'mentor_id' => null,
            'position' => 'EGLL_APP',
            'taken' => 1,
            'taken_date' => $sessionStartsAt->toDateString(),
            'taken_from' => $sessionStartsAt->format('H:i:s'),
            'taken_to' => $sessionStartsAt->clone()->addHours(2)->format('H:i:s'),
        ]);

        Booking::create([
            'position_id' => null,
            'member_id' => $studentAccount->id,
            'type' => Booking::TYPE_MENTORING,
            'starts_at' => $sessionStartsAt,
            'ends_at' => $sessionStartsAt->clone()->addHours(2),
            'bookable_type' => Session::class,
            'bookable_id' => $session->id,
        ]);

        $results = app(BookingRepository::class)->getUpcomingMentoringAndExamBookings();

        $this->assertCount(2, $results);

        foreach ($results as $result) {
            $this->assertSame('Unknown', $result->member['display_name'], 'Must not fall back to the student');
            $this->assertSame('', $result->member['cid']);
        }
    }

    #[Test]
    public function it_includes_sessions_still_running_today_but_not_ones_that_already_ended(): void
    {
        $running = $this->createMentoringBooking(Carbon::now()->subHour());
        $ended = $this->createMentoringBooking(Carbon::now()->subHours(3));

        $results = app(BookingRepository::class)->getUpcomingMentoringAndExamBookings();

        $this->assertTrue($results->contains(fn (object $b) => $b->id === (string) $running['booking']->id));
        $this->assertFalse($results->contains(fn (object $b) => $b->id === (string) $ended['booking']->id));
    }

    #[Test]
    public function it_shows_the_table_to_guests_with_the_mentor_display_name_but_never_the_full_last_name(): void
    {
        $data = $this->createMentoringBooking(Carbon::tomorrow()->setTime(10, 0), 'EGLL_APP');

        // Pinned to distinctive values: the factory's default random last name
        // (e.g. "Li", "Ho") could coincidentally appear elsewhere on the ~440-line
        // rendered page and make these assertions flaky.
        $data['mentorAccount']->update(['name_last' => 'Featherstonehaugh']);
        $data['studentAccount']->update(['name_last' => 'Cholmondeley']);

        Livewire::test(Calendar::class)
            ->assertSee('Upcoming mentoring')
            ->assertSee('EGLL_APP')
            ->assertSee($this->expectedDisplayName($data['mentorAccount']), false)
            ->assertDontSee($data['mentorAccount']->name_last)
            ->assertDontSee($data['studentAccount']->name_last)
            ->assertDontSee((string) $data['studentAccount']->id);
    }

    #[Test]
    public function guests_see_the_empty_upcoming_state_and_no_future_bookings_table(): void
    {
        Livewire::test(Calendar::class)
            ->assertSee('No upcoming mentoring sessions or exams.')
            ->assertDontSee('My future bookings');
    }
}
