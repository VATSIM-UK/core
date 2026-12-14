<?php

namespace Tests\Unit\Services\Training;

use App\Models\Cts\Member;
use App\Models\Mship\Account;
use App\Models\Training\Availability;
use App\Services\Training\AvailabilityService;
use Carbon\Carbon;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

class AvailabilityServiceTest extends TestCase
{
    protected AvailabilityService $service;

    protected Member $member;

    protected Account $account;

    protected function setUp(): void
    {
        parent::setUp();

        $this->service = new AvailabilityService;
        $this->account = Account::factory()->createQuietly();
        $this->member = Member::factory()->forAccount($this->account)->create();

        $this->travelTo(Carbon::create(2026, 4, 18, 12, 0, 0, 'UTC'));
    }

    #[Test]
    public function it_rejects_invalid_slots(): void
    {
        $cases = [
            'end before start' => [
                Carbon::parse('2026-04-19 21:00:00'),
                Carbon::parse('2026-04-19 18:00:00'),
                'The availability end time must be after the start time.',
            ],
            'shorter than minimum duration' => [
                Carbon::parse('2026-04-19 18:00:00'),
                Carbon::parse('2026-04-19 18:30:00'),
                'Availability slots must be at least '.AvailabilityService::MINIMUM_SLOT_DURATION_MINUTES.' minutes long.',
            ],
            'in the past' => [
                Carbon::parse('2026-04-17 12:00:00'),
                Carbon::parse('2026-04-17 14:00:00'),
                'Availability cannot be in the past.',
            ],
            'after the window' => [
                Carbon::parse('2026-05-20 18:00:00', 'UTC'),
                Carbon::parse('2026-05-20 21:00:00', 'UTC'),
                'Availability cannot be more than '.AvailabilityService::MAX_FUTURE_DAYS.' days in the future.',
            ],
        ];

        foreach ($cases as $case => [$start, $end, $expectedMessage]) {
            [$valid, $message] = $this->service->isSlotValid($this->account->id, $start, $end);

            $this->assertFalse($valid, $case);
            $this->assertEquals($expectedMessage, $message, $case);
        }
    }

    #[Test]
    public function it_returns_true_if_slot_exactly_meets_minimum_duration()
    {
        $start = Carbon::parse('2026-04-19 18:00:00');
        $end = Carbon::parse('2026-04-19 18:45:00');

        [$valid] = $this->service->isSlotValid($this->account->id, $start, $end);

        $this->assertTrue($valid);
    }

    #[Test]
    public function it_detects_overlapping_slots()
    {
        Availability::factory()->forAccount($this->account->id)->onDate('2026-04-19')->timeRange('18:00:00', '20:00:00')->create();

        $start = Carbon::parse('2026-04-19 19:00:00');
        $end = Carbon::parse('2026-04-19 21:00:00');

        [$valid, $message] = $this->service->isSlotValid($this->account->id, $start, $end);

        $this->assertFalse($valid);
        $this->assertEquals('This availability slot overlaps with an existing entry.', $message);
    }

    #[Test]
    public function it_allows_perfectly_adjacent_slots()
    {
        Availability::factory()->forAccount($this->account->id)->onDate('2026-04-19')->timeRange('18:00:00', '19:00:00')->create();

        $start = Carbon::parse('2026-04-19 19:00:00');
        $end = Carbon::parse('2026-04-19 20:00:00');

        [$valid] = $this->service->isSlotValid($this->account->id, $start, $end);

        $this->assertTrue($valid);
    }

    #[Test]
    public function it_validates_correctly_across_timezones()
    {
        /** * Scenario: It is 12:00 UTC.
         * A user in New York (UTC-4) wants to add a slot for 09:00 AM local time.
         * 09:00 AM New York is 13:00 UTC.
         * This SHOULD be valid because 13:00 UTC is in the future.
         */
        $nyStart = Carbon::parse('2026-04-18 09:00:00', 'America/New_York')->utc();
        $nyEnd = Carbon::parse('2026-04-18 11:00:00', 'America/New_York')->utc();

        [$valid] = $this->service->isSlotValid($this->account->id, $nyStart, $nyEnd);

        $this->assertTrue($valid, 'Slot should be valid as the UTC conversion is in the future.');
    }

    #[Test]
    public function it_ends_the_future_window_on_the_last_allowed_date_regardless_of_time_of_day(): void
    {
        $this->assertSame('2026-05-19', AvailabilityService::lastAllowedDate(Carbon::parse('2026-04-18 12:00', 'UTC'))->toDateString());
        $this->assertFalse($this->service->isBeyondFutureWindow(Carbon::parse('2026-05-19 23:59', 'UTC')));
        $this->assertTrue($this->service->isBeyondFutureWindow(Carbon::parse('2026-05-20 00:00', 'UTC')));
    }

    #[Test]
    public function it_counts_student_availability_within_the_window(): void
    {
        Availability::factory()->forAccount($this->account->id)->onDate(now()->addDay())->create();

        $this->assertTrue($this->service->hasAvailabilityWithinWindow($this->account->id));
    }
}
