<?php

namespace Tests\Feature\Roster;

use App\Libraries\UKCP;
use App\Livewire\Roster\Renew;
use App\Models\Mship\Account;
use App\Models\Mship\Qualification;
use App\Models\Mship\State;
use App\Models\NetworkData\Atc;
use App\Models\Roster;
use App\Models\RosterHistory;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Livewire\Livewire;
use Tests\TestCase;

class RenewTest extends TestCase
{
    use DatabaseTransactions;

    private function createEligibleAccount(): Account
    {
        $account = Account::factory()->create();
        $account->addState(State::findByCode('DIVISION'));
        $account->addQualification(Qualification::code('S2')->first());

        return $account;
    }

    private function mockUkcp(): void
    {
        $this->mock(UKCP::class)
            ->shouldReceive('getUnreadNotificationsForUser')
            ->andReturn([]);
    }

    private function createAtcSession(Account $account, Carbon $disconnectedAt, int $minutesDuration = 30): Atc
    {
        $atc = Atc::create([
            'account_id' => $account->id,
            'callsign' => 'EGLL_TWR',
            'connected_at' => $disconnectedAt->copy()->subMinutes($minutesDuration),
            'disconnected_at' => $disconnectedAt,
            'qualification_id' => 1,
            'facility_type' => 4,
        ]);

        $atc->minutes_online = $minutesDuration;
        $atc->save();

        return $atc;
    }

    public function test_redirects_when_already_on_roster_not_division_state_or_no_controller_rating()
    {
        $this->mockUkcp();

        $onRoster = $this->createEligibleAccount();
        Roster::create(['account_id' => $onRoster->id]);

        $visiting = Account::factory()->create();
        $visiting->addState(State::findByCode('VISITING'));
        $visiting->addQualification(Qualification::code('S2')->first());

        $unrated = Account::factory()->create();
        $unrated->addState(State::findByCode('DIVISION'));

        foreach ([$onRoster, $visiting, $unrated] as $account) {
            Livewire::actingAs($account)
                ->test(Renew::class)
                ->assertRedirect(route('site.roster.index'));
        }
    }

    public function test_mounts_with_page_one_but_cannot_proceed_with_no_connection_history()
    {
        $account = $this->createEligibleAccount();

        $this->mockUkcp();

        Livewire::actingAs($account)
            ->test(Renew::class)
            ->assertSet('page', 1)
            ->call('nextPage')
            ->assertForbidden();
    }

    public function test_first_time_joiner_sees_last_logon_proceeds_and_reactivates()
    {
        $account = $this->createEligibleAccount();

        $this->mockUkcp();

        $this->createAtcSession($account, Carbon::now()->subMonths(6));

        Livewire::actingAs($account)
            ->test(Renew::class)
            ->assertSee('last controlling session was')
            ->call('nextPage')
            ->assertSet('page', 2)
            ->call('reactivate')
            ->assertRedirect(route('site.roster.index'));

        $this->assertDatabaseHas('roster', ['account_id' => $account->id]);
    }

    public function test_shows_cannot_reactivate_message_when_connection_too_old()
    {
        $account = $this->createEligibleAccount();

        $this->mock(UKCP::class)
            ->shouldReceive('getUnreadNotificationsForUser')
            ->andReturn([]);

        $this->createAtcSession($account, Carbon::now()->subMonths(19));

        Livewire::actingAs($account)
            ->test(Renew::class)
            ->assertSee('cannot automatically reactivate');
    }

    public function test_shows_notification_count_and_marking_one_read_removes_it()
    {
        $account = $this->createEligibleAccount();
        $this->createAtcSession($account, Carbon::now()->subMonths(6));

        $this->mock(UKCP::class, function ($mock) {
            $mock->shouldReceive('getUnreadNotificationsForUser')->andReturn([
                ['id' => 7, 'title' => 'Change 1', 'body' => 'Body 1', 'link' => null],
            ]);
            $mock->shouldReceive('markNotificationReadForUser')->once()->andReturn(true);
        });

        Livewire::actingAs($account)
            ->test(Renew::class)
            ->assertSee('You have 1 notifications to read.')
            ->assertSet('notifications', fn ($notifications) => $notifications->has(7))
            ->call('markNotificationRead', 7)
            ->assertSet('notifications', fn ($notifications) => ! $notifications->has(7));
    }

    public function test_shows_quarter_failure_and_cannot_proceed_when_previous_removal_and_no_hours_in_last_two_quarters()
    {
        $account = $this->createEligibleAccount();

        RosterHistory::create([
            'account_id' => $account->id,
            'original_created_at' => Carbon::now()->subMonths(12),
            'original_updated_at' => Carbon::now()->subMonths(12),
            'created_at' => Carbon::now()->subMonths(9),
        ]);

        $this->mockUkcp();

        $this->createAtcSession($account, Carbon::now()->subMonths(15));

        Livewire::actingAs($account)
            ->test(Renew::class)
            ->assertSee('minimum controlling requirements')
            ->call('nextPage')
            ->assertForbidden();
    }

    public function test_can_proceed_when_previous_removal_and_met_hours_in_either_of_the_last_two_quarters()
    {
        $this->mockUkcp();

        $currentQuarterStart = Carbon::now()->copy()->startOfQuarter();

        $sessionTimes = [
            // Last quarter.
            $currentQuarterStart->copy()->subMonths(3)->addWeeks(4)->addHours(12),
            // Prior quarter only.
            $currentQuarterStart->copy()->subMonths(5)->addWeeks(2)->addHours(12),
        ];

        foreach ($sessionTimes as $sessionTime) {
            $account = $this->createEligibleAccount();

            RosterHistory::create([
                'account_id' => $account->id,
                'original_created_at' => Carbon::now()->subMonths(12),
                'original_updated_at' => Carbon::now()->subMonths(12),
            ]);

            $this->createAtcSession($account, $sessionTime, 180);

            Livewire::actingAs($account)
                ->test(Renew::class)
                ->call('nextPage')
                ->assertSet('page', 2);
        }
    }

    public function test_can_proceed_when_the_latest_session_is_still_open()
    {
        $account = $this->createEligibleAccount();

        RosterHistory::create([
            'account_id' => $account->id,
            'original_created_at' => Carbon::now()->subMonths(12),
            'original_updated_at' => Carbon::now()->subMonths(12),
        ]);

        $lastQuarterStart = Carbon::now()->copy()->startOfQuarter()->subMonths(3);
        $this->createAtcSession($account, $lastQuarterStart->copy()->addWeeks(4)->addHours(12), 180);

        $openSession = Atc::create([
            'account_id' => $account->id,
            'callsign' => 'EGCC_TWR',
            'connected_at' => Carbon::now()->subMinutes(5),
            'qualification_id' => 1,
            'facility_type' => 4,
        ]);
        $openSession->created_at = Carbon::now()->addMinute();
        $openSession->saveQuietly();

        $this->mock(UKCP::class)
            ->shouldReceive('getUnreadNotificationsForUser')
            ->andReturn([]);

        Livewire::actingAs($account)
            ->test(Renew::class)
            ->call('nextPage')
            ->assertSet('page', 2);
    }
}
