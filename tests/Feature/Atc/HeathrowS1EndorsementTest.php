<?php

namespace Tests\Feature\Atc;

use App\Models\Mship\Account;
use App\Models\Mship\Qualification;
use App\Models\Mship\State;
use App\Models\NetworkData\Atc;
use App\Models\Roster;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Tests\TestCase;

class HeathrowS1EndorsementTest extends TestCase
{
    use DatabaseTransactions;

    private const ROUTE = 'controllers.endorsements.heathrow_ground_s1';

    public function test_it_passes_when_all_hour_requirements_met()
    {
        $account = $this->getS1Account();

        factory(Atc::class)->create([
            'account_id' => $account->id,
            'callsign' => 'EGKK_GND',
            'minutes_online' => 30 * 60,
            'facility_type' => Atc::TYPE_GND,
        ]);
        factory(Atc::class)->create([
            'account_id' => $account->id,
            'callsign' => 'EGCC_DEL',
            'minutes_online' => 30 * 60,
            'facility_type' => Atc::TYPE_DEL,
        ]);
        factory(Atc::class)->create([
            'account_id' => $account->id,
            'callsign' => 'EGPH_GND',
            'minutes_online' => 40 * 60,
            'facility_type' => Atc::TYPE_GND,
        ]);

        $this->actingAs($account->fresh())
            ->get(route(self::ROUTE))
            ->assertStatus(200)
            ->assertViewHas('gatwickMet', true)
            ->assertViewHas('manchesterMet', true)
            ->assertViewHas('totalMet', true)
            ->assertViewHas('hoursMet', true)
            ->assertViewHas('onRoster', true)
            ->assertViewHas('conditionsMet', true);
    }

    public function test_it_fails_when_hours_are_insufficient_non_uk_or_not_on_roster()
    {
        // Total hours insufficient.
        $account = $this->getS1Account();
        $this->createSessions($account, ['EGKK_GND' => 30, 'EGCC_GND' => 30, 'EGPH_GND' => 10]);

        $this->actingAs($account->fresh())
            ->get(route(self::ROUTE))
            ->assertStatus(200)
            ->assertViewHas('totalMet', false)
            ->assertViewHas('hoursMet', false)
            ->assertViewHas('conditionsMet', false);

        // Gatwick hours insufficient.
        $account = $this->getS1Account();
        $this->createSessions($account, ['EGKK_GND' => 29, 'EGCC_GND' => 30, 'EGPH_GND' => 41]);

        $this->actingAs($account->fresh())
            ->get(route(self::ROUTE))
            ->assertStatus(200)
            ->assertViewHas('gatwickMet', false)
            ->assertViewHas('hoursMet', false)
            ->assertViewHas('conditionsMet', false);

        // Non-UK hours do not count.
        $account = $this->getS1Account();
        $this->createSessions($account, ['EGKK_GND' => 30, 'EGCC_GND' => 30, 'LFPG_GND' => 500]);

        $this->actingAs($account->fresh())
            ->get(route(self::ROUTE))
            ->assertStatus(200)
            ->assertViewHas('hoursMet', false);

        // Not on the roster.
        $account = $this->getS1AccountNotOnRoster();
        $this->createSessions($account, ['EGKK_GND' => 30, 'EGCC_GND' => 30, 'EGPH_GND' => 40]);

        $this->actingAs($account->fresh())
            ->get(route(self::ROUTE))
            ->assertStatus(200)
            ->assertViewHas('onRoster', false)
            ->assertViewHas('conditionsMet', false);
    }

    public function test_it_redirects_for_non_s1_and_s2()
    {
        $nonS1 = Account::factory()->create();

        $this->actingAs($nonS1->fresh())
            ->get(route(self::ROUTE))
            ->assertRedirect(route('mship.manage.dashboard'));

        $s2 = Account::factory()->create();
        $s2->addQualification(Qualification::code('S2')->first());
        $s2->save();

        $this->actingAs($s2->fresh())
            ->get(route(self::ROUTE))
            ->assertRedirect(route('mship.manage.dashboard'));
    }

    /**
     * @param  array<string, int>  $hoursByCallsign
     */
    private function createSessions(Account $account, array $hoursByCallsign): void
    {
        foreach ($hoursByCallsign as $callsign => $hours) {
            factory(Atc::class)->create([
                'account_id' => $account->id,
                'callsign' => $callsign,
                'minutes_online' => $hours * 60,
                'facility_type' => Atc::TYPE_GND,
            ]);
        }
    }

    private function getS1Account(): Account
    {
        $account = Account::factory()->create();

        $qualification = Qualification::code('S1')->first();
        $account->addQualification($qualification);
        $account->save();

        $divisionState = State::findByCode('DIVISION')->firstOrFail();
        $account->addState($divisionState, 'EUR', 'GBR');
        Roster::create(['account_id' => $account->id])->save();

        return $account;
    }

    private function getS1AccountNotOnRoster(): Account
    {
        $account = Account::factory()->create();

        $qualification = Qualification::code('S1')->first();
        $account->addQualification($qualification);
        $account->save();

        $divisionState = State::findByCode('DIVISION')->firstOrFail();
        $account->addState($divisionState, 'EUR', 'GBR');

        return $account;
    }
}
