<?php

namespace Tests\Feature\Account;

use App\Libraries\UKCP;
use App\Models\Mship\State;
use App\Models\NetworkData\Atc;
use App\Models\Roster;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Mockery\MockInterface;
use PHPUnit\Framework\Attributes\TestWith;
use Tests\TestCase;

class BetaDashboardTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        $this->mock(UKCP::class, function (MockInterface $mock) {
            $mock->shouldReceive('getValidTokensFor')
                ->andReturn(Collection::make());
        });
    }

    public function test_authenticated_user_can_view_the_default_dashboard(): void
    {
        $this->actingAs($this->user)
            ->get(route('mship.manage.dashboard'))
            ->assertOk()
            ->assertSee($this->user->name)
            ->assertSee('Personal Details', false)
            ->assertDontSee('UK controlling time')
            ->assertViewMissing('quarterlyMinutes')
            ->assertViewMissing('quarterlySessions')
            ->assertSee('ATC rating', false)
            ->assertSee('Pilot rating', false)
            ->assertSee('Calendar subscription')
            ->assertSee(route('api.bookings.calendar.feed', [
                'token' => $this->user->fresh()->calendar_feed_token,
            ]))
            ->assertSee($this->user->qualification_atc->code, false)
            ->assertSee($this->user->qualification_atc->name_long, false)
            ->assertSee(route('two-factor.setup'), false)
            ->assertSee('Enable two-factor', false);
    }

    #[TestWith([0, '0h 00m', '3h 01m remaining'])]
    #[TestWith([90, '1h 30m', '1h 31m remaining'])]
    #[TestWith([180, '3h 00m', '1 minute remaining'])]
    #[TestWith([181, '3h 01m', 'Target met'])]
    #[TestWith([245, '4h 05m', 'Target met'])]
    public function test_rostered_member_sees_quarterly_progress(int $minutes, string $duration, string $status): void
    {
        $this->travelTo(Carbon::parse('2026-05-15 12:00:00'));
        $this->addUserToRoster();
        if ($minutes > 0) {
            $this->addSession($minutes, now());
        }

        $this->actingAs($this->user)
            ->get(route('mship.manage.dashboard'))
            ->assertOk()
            ->assertSeeTextInOrder([
                'UK controlling time',
                'Q2 2026',
                $duration,
                $status,
                'Division Policy 2.3.a(i)',
                'sets a minimum of 3 hours on UK positions per calendar quarter to maintain roster membership.',
                'You need to control more than 3 hours by Jun 30, 2026.',
            ])
            ->assertSee('href="'.route('site.policy.division').'#23-permission-to-control"', false)
            ->assertSee('aria-valuemax="181"', false)
            ->assertSee('aria-valuenow="'.min($minutes, 181).'"', false);
    }

    public function test_progress_counts_only_the_members_uk_sessions_ending_in_the_current_quarter(): void
    {
        $this->travelTo(Carbon::parse('2026-04-01 12:00:00'));
        $this->addUserToRoster();
        $start = now()->startOfQuarter();
        $this->addSession(40, $start->copy()->subSecond());
        $this->addSession(30, $start, callsign: 'EGKK_GND');
        $this->addSession(105, now(), callsign: 'LON_S_CTR');
        $this->addSession(0, now(), callsign: 'EGCC_TWR');
        $this->addSession(20, now(), callsign: 'KJFK_TWR');
        $this->addSession(10, now(), accountId: $this->privacc->id);
        $this->addSession(15, null);
        $this->addSession(25, now()->addHour());
        $this->addSession(35, now(), deleted: true);

        $this->actingAs($this->user)
            ->get(route('mship.manage.dashboard'))
            ->assertOk()
            ->assertViewHas('quarterlyMinutes', 135)
            ->assertSeeTextInOrder([
                '2h 15m',
                'Qualifying sessions (2)',
                'LON_S_CTR',
                now()->toPanelDate(),
                '10:15Z – 12:00Z',
                '1h 45m',
                'EGKK_GND',
                $start->copy()->subDay()->toPanelDate().' 23:30Z –',
                $start->toPanelDate().' 00:00Z',
                '0h 30m',
            ])
            ->assertDontSeeText(['EGLL_TWR', 'KJFK_TWR', 'EGCC_TWR']);

        $this->travelTo(Carbon::parse('2026-07-01 00:00:00'));
        $this->get(route('mship.manage.dashboard'))
            ->assertOk()
            ->assertSeeTextInOrder(['Q3 2026', '0h 00m', 'Qualifying sessions (0)', 'No qualifying sessions this quarter.'])
            ->assertDontSeeText(['LON_S_CTR', 'EGKK_GND']);
    }

    public function test_qualifying_sessions_are_grouped_by_callsign_with_individual_times_and_durations(): void
    {
        $this->travelTo(Carbon::parse('2026-05-15 12:00:00'));
        $this->addUserToRoster();
        $this->addSession(25, now()->subHours(4), 'EGLL_TWR');
        $this->addSession(40, now()->subHours(2), 'EGLL_GND');
        $this->addSession(50, now(), 'EGLL_TWR');

        $this->actingAs($this->user)
            ->get(route('mship.manage.dashboard'))
            ->assertOk()
            ->assertSeeTextInOrder([
                '1h 55m',
                'Qualifying sessions (3)',
                'EGLL_TWR',
                '2 sessions',
                '1h 15m',
                '11:10Z – 12:00Z',
                '0h 50m',
                '07:35Z – 08:00Z',
                '0h 25m',
                'EGLL_GND',
                '1 session',
                '0h 40m',
                '09:20Z – 10:00Z',
                '0h 40m',
            ]);
    }

    public function test_session_with_no_recorded_start_still_shows_its_end_and_credited_minutes(): void
    {
        $this->travelTo(Carbon::parse('2026-05-15 12:00:00'));
        $this->addUserToRoster();
        $this->addSession(25, now());
        $this->user->networkDataAtc()->update(['connected_at' => null]);

        $this->actingAs($this->user)
            ->get(route('mship.manage.dashboard'))
            ->assertOk()
            ->assertSeeTextInOrder(['EGLL_TWR', 'Start not recorded', now()->toPanelDate().' 12:00Z', '0h 25m']);
    }

    private function addUserToRoster(): void
    {
        $this->user->states()->attach(State::findByCode('DIVISION'), ['start_at' => now()]);
        Roster::createQuietly(['account_id' => $this->user->id]);
    }

    private function addSession(int $minutes, ?Carbon $end, string $callsign = 'EGLL_TWR', ?int $accountId = null, bool $deleted = false): void
    {
        Atc::insert([
            'account_id' => $accountId ?? $this->user->id,
            'qualification_id' => $this->user->qualification_atc->id,
            'callsign' => $callsign,
            'facility_type' => Atc::TYPE_TWR,
            'connected_at' => ($end ?? now())->copy()->subMinutes($minutes),
            'disconnected_at' => $end,
            'minutes_online' => $minutes,
            'deleted_at' => $deleted ? now() : null,
        ]);
    }

    public function test_deprecated_classic_dashboard_is_still_accessible(): void
    {
        $this->addUserToRoster();

        $this->actingAs($this->user)
            ->get(route('mship.manage.dashboard.classic'))
            ->assertOk()
            ->assertSee($this->user->name)
            ->assertDontSee('UK controlling time')
            ->assertViewMissing('quarterlyMinutes')
            ->assertViewMissing('quarterlySessions')
            ->assertSee('Discord Registration', false)
            ->assertSee(route('two-factor.setup'), false)
            ->assertSee('Click to Enable', false);
    }

    public function test_legacy_beta_url_redirects_to_the_default_dashboard(): void
    {
        $this->actingAs($this->user)
            ->get(route('mship.manage.dashboard.beta'))
            ->assertRedirect(route('mship.manage.dashboard'));
    }
}
