<?php

declare(strict_types=1);

namespace Tests\Feature\Bookings;

use App\Livewire\Bookings\Calendar;
use App\Models\Atc\Position;
use App\Models\Booking;
use App\Models\Cts\Booking as CtsBooking;
use App\Models\Cts\Event as CtsEvent;
use App\Models\Cts\ExamBooking;
use App\Models\Cts\Member as CtsMember;
use App\Models\Cts\PracticalExaminers;
use App\Models\Cts\Session;
use App\Models\Events\Event;
use App\Models\Mship\Account;
use App\Models\Mship\Qualification;
use App\Repositories\Cts\BookingRepository;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Livewire\Livewire;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

class CtsBookingsCalendarTest extends TestCase
{
    use DatabaseTransactions;

    /** The abbreviated label the calendar shows: preferred first name, last initial. */
    private function expectedDisplayName(Account $account): string
    {
        return $account->name_preferred.' '.mb_substr($account->name_last, 0, 1).'.';
    }

    #[Test]
    public function it_shows_cts_only_bookings_live(): void
    {
        $date = Carbon::parse('2026-08-01');
        $member = Account::factory()->create();
        // CTS members have an internal `id` distinct from the VATSIM CID (see MemberFactory::forAccount).
        $ctsMember = CtsMember::factory()->forAccount($member)->create();

        $cts = CtsBooking::factory()->create([
            // Deliberately absent from the core `positions` table.
            'position' => 'EGXX_FSS',
            'member_id' => $ctsMember->id,
            'type' => 'BK',
            'date' => $date->toDateString(),
            'from' => '10:00:00',
            'to' => '12:00:00',
        ]);

        $bookings = app(BookingRepository::class)->getBookings($date);

        $match = $bookings->firstWhere('cts_booking_id', (int) $cts->id);
        $this->assertNotNull($match, 'CTS-only booking should appear');
        $this->assertEquals('cts', $match->source);
        $this->assertEquals('10:00', $match->from);
        $this->assertEquals('12:00', $match->to);
        $this->assertSame('EGXX_FSS', $match->position);
        $this->assertNull($match->position_id);
        $this->assertNotSame($member->id, $ctsMember->id, 'Test relies on CTS member id differing from the CID');
        // Resolved by CID, and only a CID and an abbreviated name reach the frontend.
        $this->assertSame(['cid', 'display_name'], array_keys($match->member));
        $this->assertSame((string) $member->id, $match->member['cid']);
        $this->assertSame($this->expectedDisplayName($member), $match->member['display_name']);
    }

    #[Test]
    public function it_matches_cts_positions_in_the_positions_table_and_falls_back_to_the_raw_position(): void
    {
        $date = Carbon::parse('2026-08-01');
        $member = Account::factory()->createQuietly();
        $ctsMember = CtsMember::factory()->forAccount($member)->create();
        $position = Position::factory()->create(['callsign' => 'EGKK_APP']);

        $matched = CtsBooking::factory()->create([
            'position' => 'EGKK_APP',
            'member_id' => $ctsMember->id,
            'type' => 'BK',
            'date' => $date->toDateString(),
            'from' => '10:00:00',
            'to' => '12:00:00',
        ]);

        // A different callsign exists in core, proving the CTS position is not forced
        // through the core positions table when no exact match exists.
        $unmatched = CtsBooking::factory()->create([
            'position' => 'EGXX_FSS',
            'member_id' => $ctsMember->id,
            'type' => 'BK',
            'date' => $date->toDateString(),
            'from' => '13:00:00',
            'to' => '14:00:00',
        ]);

        $bookings = app(BookingRepository::class)->getBookings($date);

        $match = $bookings->firstWhere('cts_booking_id', (int) $matched->id);
        $this->assertNotNull($match, 'CTS-only booking should appear');
        $this->assertSame('EGKK_APP', $match->position);
        $this->assertSame($position->id, $match->position_id);

        $fallback = $bookings->firstWhere('cts_booking_id', (int) $unmatched->id);
        $this->assertNotNull($fallback, 'CTS-only booking should appear');
        $this->assertSame('EGXX_FSS', $fallback->position);
        $this->assertNull($fallback->position_id);
    }

    #[Test]
    public function owner_can_cancel_a_cts_only_standard_booking(): void
    {
        $member = Account::factory()->create();
        $ctsMember = CtsMember::factory()->forAccount($member)->create();
        $cts = CtsBooking::factory()->create([
            'member_id' => $ctsMember->id,
            'type' => 'BK',
            'date' => Carbon::tomorrow()->toDateString(),
            'from' => '10:00:00',
            'to' => '12:00:00',
        ]);

        Livewire::actingAs($member)
            ->test(Calendar::class)
            ->call('cancelBooking', ['cts_booking_id' => (int) $cts->id])
            ->assertDispatched('booking-deleted');

        $this->assertDatabaseMissing('bookings', ['id' => $cts->id], 'cts');
    }

    #[Test]
    public function cancelling_a_mirrored_cts_booking_removes_both_rows(): void
    {
        $member = Account::factory()->create();
        $ctsMember = CtsMember::factory()->forAccount($member)->create();
        $position = Position::factory()->create(['callsign' => 'EGKK_APP']);
        $cts = CtsBooking::factory()->create([
            'position' => 'EGKK_APP',
            'member_id' => $ctsMember->id,
            'type' => 'BK',
            'date' => Carbon::tomorrow()->toDateString(),
            'from' => '10:00:00',
            'to' => '12:00:00',
        ]);
        $core = Booking::create([
            'position_id' => $position->id,
            'member_id' => $member->id,
            'type' => Booking::TYPE_STANDARD,
            'starts_at' => Carbon::tomorrow()->setHour(10),
            'ends_at' => Carbon::tomorrow()->setHour(12),
            'cts_booking_id' => $cts->id,
            'bookable_type' => CtsBooking::class,
            'bookable_id' => $cts->id,
        ]);

        Livewire::actingAs($member)
            ->test(Calendar::class)
            ->call('cancelBooking', ['id' => (string) $core->id])
            ->assertDispatched('booking-deleted');

        $this->assertDatabaseMissing('bookings', ['id' => $core->id]);
        $this->assertDatabaseMissing('bookings', ['id' => $cts->id], 'cts');
    }

    #[Test]
    public function cancelling_a_mirrored_booking_by_cts_id_also_removes_the_core_mirror(): void
    {
        $member = Account::factory()->create();
        $ctsMember = CtsMember::factory()->forAccount($member)->create();
        $position = Position::factory()->create(['callsign' => 'EGKK_APP']);
        $cts = CtsBooking::factory()->create([
            'position' => 'EGKK_APP',
            'member_id' => $ctsMember->id,
            'type' => 'BK',
            'date' => Carbon::tomorrow()->toDateString(),
            'from' => '10:00:00',
            'to' => '12:00:00',
        ]);
        $core = Booking::create([
            'position_id' => $position->id,
            'member_id' => $member->id,
            'type' => Booking::TYPE_STANDARD,
            'starts_at' => Carbon::tomorrow()->setHour(10),
            'ends_at' => Carbon::tomorrow()->setHour(12),
            'cts_booking_id' => $cts->id,
            'bookable_type' => CtsBooking::class,
            'bookable_id' => $cts->id,
        ]);

        Livewire::actingAs($member)
            ->test(Calendar::class)
            ->call('cancelBooking', ['cts_booking_id' => (int) $cts->id])
            ->assertDispatched('booking-deleted');

        $this->assertDatabaseMissing('bookings', ['id' => $core->id]);
        $this->assertDatabaseMissing('bookings', ['id' => $cts->id], 'cts');
    }

    #[Test]
    public function it_rejects_cancelling_someone_elses_cts_booking(): void
    {
        $owner = Account::factory()->create();
        $other = Account::factory()->create();
        $ctsOwner = CtsMember::factory()->forAccount($owner)->create();
        CtsMember::factory()->forAccount($other)->create();
        $cts = CtsBooking::factory()->create([
            'member_id' => $ctsOwner->id,
            'type' => 'BK',
            'date' => Carbon::tomorrow()->toDateString(),
            'from' => '10:00:00',
            'to' => '12:00:00',
        ]);

        Livewire::actingAs($other)
            ->test(Calendar::class)
            ->call('cancelBooking', ['cts_booking_id' => (int) $cts->id])
            ->assertDispatched('booking-error');

        $this->assertDatabaseHas('bookings', ['id' => $cts->id], 'cts');
    }

    #[Test]
    public function it_rejects_cancelling_a_cts_booking_whose_internal_member_id_equals_the_callers_cid(): void
    {
        // CTS assigns member ids independently of the CID, so one member's
        // account id can equal another member's CTS-internal id.
        $victim = Account::factory()->create();
        $attacker = Account::factory()->create();

        $ctsVictim = CtsMember::factory()->create([
            'id' => $attacker->id,
            'cid' => $victim->id,
        ]);
        CtsMember::factory()->forAccount($attacker)->create();

        $cts = CtsBooking::factory()->create([
            'member_id' => $ctsVictim->id,
            'type' => 'BK',
            'date' => Carbon::tomorrow()->toDateString(),
            'from' => '10:00:00',
            'to' => '12:00:00',
        ]);

        Livewire::actingAs($attacker)
            ->test(Calendar::class)
            ->call('cancelBooking', ['cts_booking_id' => (int) $cts->id])
            ->assertDispatched('booking-error');

        $this->assertDatabaseHas('bookings', ['id' => $cts->id], 'cts');
    }

    #[Test]
    public function it_rejects_cancelling_a_non_standard_cts_booking(): void
    {
        $member = Account::factory()->create();
        $ctsMember = CtsMember::factory()->forAccount($member)->create();
        $cts = CtsBooking::factory()->create([
            'member_id' => $ctsMember->id,
            'type' => 'EX',
            'date' => Carbon::tomorrow()->toDateString(),
            'from' => '10:00:00',
            'to' => '12:00:00',
        ]);

        Livewire::actingAs($member)
            ->test(Calendar::class)
            ->call('cancelBooking', ['cts_booking_id' => (int) $cts->id])
            ->assertDispatched('booking-error');

        $this->assertDatabaseHas('bookings', ['id' => $cts->id], 'cts');
    }

    #[Test]
    public function creating_a_booking_that_overlaps_a_live_cts_booking_is_rejected(): void
    {
        $member = Account::factory()->withQualification()->create();
        $qual = Qualification::factory()->atc()->create(['vatsim' => 5]);
        $member->qualifications()->sync([$qual->id]);
        $member = $member->fresh();

        $position = Position::factory()->create(['type' => Position::TYPE_ENROUTE, 'callsign' => 'LON_CTR']);

        // CTS-only booking (not imported into core) on the same position/time.
        CtsBooking::factory()->create([
            'position' => 'LON_CTR',
            'member_id' => Account::factory()->create()->id,
            'type' => 'BK',
            'date' => Carbon::tomorrow()->toDateString(),
            'from' => '10:00:00',
            'to' => '12:00:00',
        ]);

        Livewire::actingAs($member)
            ->test(Calendar::class)
            ->call('createBooking', [
                'starts_at' => Carbon::tomorrow()->setHour(11)->format('Y-m-d H:i:s'),
                'ends_at' => Carbon::tomorrow()->setHour(13)->format('Y-m-d H:i:s'),
                'position_id' => (string) $position->id,
            ])
            ->assertDispatched('booking-warning');

        $this->assertDatabaseMissing('bookings', ['member_id' => $member->id]);
    }

    #[Test]
    public function it_shows_unknown_member_rather_than_falling_back_to_the_student(): void
    {
        $date = Carbon::parse('2026-08-01');

        // CTS member whose cid does not exist in core mship_account.
        $orphan = CtsMember::factory()->create(['cid' => 9999999]);
        $orphanBooking = CtsBooking::factory()->create([
            'member_id' => $orphan->id,
            'type' => 'BK',
            'date' => $date->toDateString(),
            'from' => '10:00:00',
            'to' => '12:00:00',
        ]);

        $studentAccount = Account::factory()->createQuietly();
        $student = CtsMember::factory()->forAccount($studentAccount)->create();

        // Accepted exam with no PracticalExaminers record (no leading examiner).
        $exam = ExamBooking::factory()->create([
            'student_id' => $student->id,
            'position_1' => 'EGKK_TWR',
            'taken_date' => $date->toDateString(),
            'taken_from' => '13:00:00',
            'taken_to' => '14:00:00',
        ]);
        $examBooking = Booking::create([
            'position_id' => null,
            'member_id' => $studentAccount->id,
            'type' => Booking::TYPE_EXAM,
            'starts_at' => $date->toDateString().' 13:00:00',
            'ends_at' => $date->toDateString().' 14:00:00',
            'bookable_type' => ExamBooking::class,
            'bookable_id' => $exam->id,
        ]);

        // Accepted session with no mentor assigned.
        $session = Session::factory()->create([
            'student_id' => $student->id,
            'mentor_id' => null,
            'position' => 'EGLL_APP',
            'taken' => 1,
            'taken_date' => $date->toDateString(),
            'taken_from' => '15:00:00',
            'taken_to' => '16:00:00',
        ]);
        $sessionBooking = Booking::create([
            'position_id' => null,
            'member_id' => $studentAccount->id,
            'type' => Booking::TYPE_MENTORING,
            'starts_at' => $date->toDateString().' 15:00:00',
            'ends_at' => $date->toDateString().' 16:00:00',
            'bookable_type' => Session::class,
            'bookable_id' => $session->id,
        ]);

        $bookings = app(BookingRepository::class)->getBookings($date);

        $orphanMatch = $bookings->firstWhere('cts_booking_id', (int) $orphanBooking->id);
        $this->assertNotNull($orphanMatch);
        $this->assertSame('Unknown', $orphanMatch->member['display_name']);
        $this->assertSame('', $orphanMatch->member['cid']);

        $examMatch = $bookings->firstWhere('id', (string) $examBooking->id);
        $this->assertSame('Unknown', $examMatch->member['display_name'], 'Exam booking must not fall back to the student');
        $this->assertSame('', $examMatch->member['cid']);

        $sessionMatch = $bookings->firstWhere('id', (string) $sessionBooking->id);
        $this->assertSame('Unknown', $sessionMatch->member['display_name'], 'Mentoring booking must not fall back to the student');
        $this->assertSame('', $sessionMatch->member['cid']);
    }

    #[Test]
    public function it_shows_the_leading_examiner_or_mentor_instead_of_the_student(): void
    {
        $date = Carbon::parse('2026-08-01');
        $studentAccount = Account::factory()->createQuietly();
        $examinerAccount = Account::factory()->createQuietly();
        $mentorAccount = Account::factory()->createQuietly();
        $student = CtsMember::factory()->forAccount($studentAccount)->create();
        $examiner = CtsMember::factory()->forAccount($examinerAccount)->create();
        $mentor = CtsMember::factory()->forAccount($mentorAccount)->create();

        // Exam mirrored into core.
        $coreExam = ExamBooking::factory()->create([
            'student_id' => $student->id,
            'position_1' => 'EGKK_TWR',
            'taken_date' => $date->toDateString(),
            'taken_from' => '08:00:00',
            'taken_to' => '09:00:00',
        ]);
        PracticalExaminers::create(['examid' => $coreExam->id, 'senior' => $examiner->id, 'other' => null, 'trainee' => null]);
        $coreExamBooking = Booking::create([
            'position_id' => null,
            'member_id' => $studentAccount->id,
            'type' => Booking::TYPE_EXAM,
            'starts_at' => $date->toDateString().' 08:00:00',
            'ends_at' => $date->toDateString().' 09:00:00',
            'bookable_type' => ExamBooking::class,
            'bookable_id' => $coreExam->id,
        ]);

        // Mentoring session mirrored into core.
        $coreSession = Session::factory()->create([
            'student_id' => $student->id,
            'mentor_id' => $mentor->id,
            'position' => 'EGLL_APP',
            'taken' => 1,
            'taken_date' => $date->toDateString(),
            'taken_from' => '10:00:00',
            'taken_to' => '11:00:00',
        ]);
        $coreSessionBooking = Booking::create([
            'position_id' => null,
            'member_id' => $studentAccount->id,
            'type' => Booking::TYPE_MENTORING,
            'starts_at' => $date->toDateString().' 10:00:00',
            'ends_at' => $date->toDateString().' 11:00:00',
            'bookable_type' => Session::class,
            'bookable_id' => $coreSession->id,
        ]);

        // CTS-only exam.
        $ctsExam = ExamBooking::factory()->create([
            'student_id' => $student->id,
            'position_1' => 'EGCC_TWR',
            'taken_date' => $date->toDateString(),
            'taken_from' => '12:00:00',
            'taken_to' => '13:00:00',
        ]);
        PracticalExaminers::create(['examid' => $ctsExam->id, 'senior' => $examiner->id, 'other' => null, 'trainee' => null]);
        $ctsExamBooking = CtsBooking::factory()->create([
            'type' => 'EX',
            'member_id' => $student->id,
            'position' => 'EGCC_TWR',
            'date' => $date->toDateString(),
            'from' => '12:00:00',
            'to' => '13:00:00',
        ]);

        // CTS-only mentoring session.
        Session::factory()->create([
            'student_id' => $student->id,
            'mentor_id' => $mentor->id,
            'position' => 'EGPH_APP',
            'taken' => 1,
            'taken_date' => $date->toDateString(),
            'taken_from' => '14:00:00',
            'taken_to' => '15:00:00',
        ]);
        $ctsSessionBooking = CtsBooking::factory()->create([
            'type' => 'ME',
            'member_id' => $student->id,
            'position' => 'EGPH_APP',
            'date' => $date->toDateString(),
            'from' => '14:00:00',
            'to' => '15:00:00',
        ]);

        $bookings = app(BookingRepository::class)->getBookings($date);

        $this->assertCount(4, $bookings);

        $exam = $bookings->firstWhere('id', (string) $coreExamBooking->id);
        $this->assertSame((string) $examinerAccount->id, $exam->member['cid'], 'Exam booking must show the leading examiner, not the student');
        $this->assertSame($this->expectedDisplayName($examinerAccount), $exam->member['display_name']);

        $mentoring = $bookings->firstWhere('id', (string) $coreSessionBooking->id);
        $this->assertSame((string) $mentorAccount->id, $mentoring->member['cid'], 'Mentoring booking must show the mentor, not the student');
        $this->assertSame($this->expectedDisplayName($mentorAccount), $mentoring->member['display_name']);

        $this->assertSame(
            (string) $examinerAccount->id,
            $bookings->firstWhere('cts_booking_id', (int) $ctsExamBooking->id)->member['cid'],
            'CTS-only exam booking must show the leading examiner, not the student'
        );
        $this->assertSame(
            (string) $mentorAccount->id,
            $bookings->firstWhere('cts_booking_id', (int) $ctsSessionBooking->id)->member['cid'],
            'CTS-only mentoring booking must show the mentor, not the student'
        );
    }

    #[Test]
    public function it_shows_events_from_the_cts_events_table_including_gone_events(): void
    {
        $date = Carbon::parse('2026-08-01');
        $member = Account::factory()->createQuietly();
        $addBy = CtsMember::factory()->forAccount($member)->create();

        CtsEvent::factory()->create([
            'event' => 'Test event',
            'date' => $date->toDateString(),
            'from' => '18:00:00',
            'to' => '22:00:00',
            'add_by' => $addBy->id,
            'gone' => 0,
        ]);

        $bookings = app(BookingRepository::class)->getBookings($date);

        $event = $bookings->firstWhere('type', 'EV');
        $this->assertNotNull($event, 'Events from the CTS events table must appear on the calendar');
        $this->assertSame('event', $event->source);
        $this->assertSame('18:00', $event->from);
        $this->assertSame('22:00', $event->to);
        $this->assertSame('Test event', $event->event_name, 'The event name must be carried through for display');
        $this->assertSame('Unknown', $event->member['display_name'], 'The event author must not be shown');
        $this->assertSame('', $event->member['cid']);

        $goneDate = Carbon::parse('2026-08-02');
        CtsEvent::factory()->create([
            'date' => $goneDate->toDateString(),
            'from' => '18:00:00',
            'to' => '22:00:00',
            'gone' => 1,
        ]);

        $this->assertNotEmpty(
            app(BookingRepository::class)->getBookings($goneDate)->where('type', 'EV'),
            'Gone events must still appear on the calendar'
        );
    }

    #[Test]
    public function it_discards_cts_event_bookings_that_have_a_position(): void
    {
        $date = Carbon::today();
        $member = Account::factory()->create();
        $ctsMember = CtsMember::factory()->forAccount($member)->create();

        // A controller booked on a real callsign for the event.
        CtsBooking::factory()->create([
            'position' => 'EGLL_TWR',
            'member_id' => $ctsMember->id,
            'date' => $date->toDateString(),
            'from' => '18:00:00',
            'to' => '22:00:00',
            'type' => 'EV',
        ]);

        // The event itself.
        Event::factory()->create([
            'name' => 'Test event',
            'start' => $date->copy()->setTime(18, 0),
            'end' => $date->copy()->setTime(22, 0),
            'published_at' => now(),
        ]);

        $component = Livewire::test(Calendar::class);
        $events = $component->get('events');

        $this->assertCount(1, $events, 'Only the core events row belongs on the events row');
        $this->assertSame('Test event', $events[0]['event_name']);

        $callsigns = [];
        foreach ($component->get('timelinePositions') as $row) {
            foreach ($row['positions'] ?? [$row] as $position) {
                if (isset($position['callsign'])) {
                    $callsigns[] = $position['callsign'];
                }
            }
        }
        $this->assertNotContains('EGLL_TWR', $callsigns, 'The discarded booking must not create a position row either');
    }

    #[Test]
    public function it_stacks_overlapping_events_into_separate_lanes(): void
    {
        $date = Carbon::today();

        Event::factory()->create([
            'name' => 'Test event',
            'start' => $date->copy()->setTime(18, 0),
            'end' => $date->copy()->setTime(21, 0),
            'published_at' => now(),
        ]);
        Event::factory()->create([
            'name' => 'Test event 2',
            'start' => $date->copy()->setTime(20, 0),
            'end' => $date->copy()->setTime(23, 0),
            'published_at' => now(),
        ]);

        $component = Livewire::test(Calendar::class);

        $this->assertSame(2, $component->get('eventLaneCount'), 'The events row must grow to fit both events');
        $this->assertSame([0, 1], array_column($component->get('events'), 'lane'));
    }

    #[Test]
    public function it_keeps_the_events_row_at_one_lane_when_events_do_not_overlap(): void
    {
        $date = Carbon::today();

        Event::factory()->create([
            'name' => 'Test event',
            'start' => $date->copy()->setTime(14, 0),
            'end' => $date->copy()->setTime(16, 0),
            'published_at' => now(),
        ]);
        Event::factory()->create([
            'name' => 'Test event 2',
            'start' => $date->copy()->setTime(18, 0),
            'end' => $date->copy()->setTime(21, 0),
            'published_at' => now(),
        ]);

        $this->assertSame(1, Livewire::test(Calendar::class)->get('eventLaneCount'));
    }

    #[Test]
    public function it_hides_events_when_a_callsign_filter_is_applied(): void
    {
        $date = Carbon::today();

        Event::factory()->create([
            'name' => 'Test event',
            'start' => $date->copy()->setTime(18, 0),
            'end' => $date->copy()->setTime(22, 0),
            'published_at' => now(),
        ]);

        $component = Livewire::test(Calendar::class);
        $this->assertCount(1, $component->get('events'));

        // "UN" used to match the "Unknown" callsign placeholder events are given.
        $component->set('positionFilter', 'UN');

        $this->assertSame([], $component->get('events'), 'Events have no callsign to match against');
    }
}
