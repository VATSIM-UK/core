<?php

namespace Tests\Feature\Site;

use App\Models\Atc\Position;
use App\Models\Atc\PositionGroup;
use App\Models\Mship\Account;
use App\Models\Mship\Account\Endorsement;
use App\Models\Mship\Qualification;
use App\Models\Mship\State;
use App\Models\NetworkData\Atc;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

class HeathrowEndorsementProgressTest extends TestCase
{
    use DatabaseTransactions;

    private const ROUTE = 'site.atc.heathrow';

    #[Test]
    public function test_progress_panel_is_hidden_when_no_endorsement_can_be_worked_towards()
    {
        $positionGroups = $this->createPositionGroups(['Heathrow (GND)', 'Heathrow (TWR)', 'Heathrow (APP)']);

        // Guests see the page without a progress panel.
        $this->get(route(self::ROUTE))
            ->assertOk()
            ->assertDontSee('Your Progress');

        foreach (['OBS', 'S1'] as $code) {
            $this->actingAs($this->createAccountWithQualification($code))
                ->get(route(self::ROUTE))
                ->assertOk()
                ->assertDontSee('Your Progress');
        }

        foreach (['S3', 'S2'] as $code) {
            $account = $this->createAccountWithQualification($code);
            $this->createEndorsement($account, $positionGroups['Heathrow (GND)']);
            $this->createEndorsement($account, $positionGroups['Heathrow (TWR)']);
            $this->createEndorsement($account, $positionGroups['Heathrow (APP)']);

            $this->actingAs($account)
                ->get(route(self::ROUTE))
                ->assertOk()
                ->assertDontSee('Your Progress');
        }

        $s2OnlyTwr = $this->createAccountWithQualification('S2');
        $this->createEndorsement($s2OnlyTwr, $positionGroups['Heathrow (TWR)']);

        $this->actingAs($s2OnlyTwr)
            ->get(route(self::ROUTE))
            ->assertOk()
            ->assertDontSee('Your Progress');
    }

    #[Test]
    public function test_users_without_a_gnd_endorsement_see_gnd_bars()
    {
        $this->createPositionGroups(['Heathrow (GND)', 'Heathrow (TWR)']);

        $s2 = $this->createAccountWithQualification('S2');
        $this->seedGndSessions($s2, Qualification::code('S2')->firstOrFail());

        $this->actingAs($s2)
            ->get(route(self::ROUTE))
            ->assertOk()
            ->assertSee('Your Progress')
            ->assertSee('Total UK DEL/GND/TWR')
            ->assertSee('Gatwick DEL/GND/TWR')
            ->assertSee('Manchester DEL/GND/TWR')
            ->assertDontSee('Total UK TWR')
            ->assertDontSee('Total UK APP');

        $s3 = $this->createAccountWithQualification('S3');
        $this->seedGndSessions($s3, Qualification::code('S3')->firstOrFail());

        $this->actingAs($s3)
            ->get(route(self::ROUTE))
            ->assertOk()
            ->assertSee('Total UK DEL/GND/TWR')
            ->assertDontSee('Total UK TWR');

        // An S2 without the GND endorsement cannot skip ahead to TWR.
        $this->actingAs($this->createAccountWithQualification('S2'))
            ->get(route(self::ROUTE))
            ->assertOk()
            ->assertSee('Total UK DEL/GND/TWR')
            ->assertDontSee('Total UK TWR');
    }

    #[Test]
    public function test_users_with_only_a_gnd_endorsement_see_twr_bars()
    {
        $positionGroups = $this->createPositionGroups(['Heathrow (GND)', 'Heathrow (TWR)', 'Heathrow (APP)']);

        $s2 = $this->createAccountWithQualification('S2');
        $this->createEndorsement($s2, $positionGroups['Heathrow (GND)']);
        $this->seedTwrSessions($s2, Qualification::code('S2')->firstOrFail());

        $this->actingAs($s2)
            ->get(route(self::ROUTE))
            ->assertOk()
            ->assertSee('Your Progress')
            ->assertSee('Heathrow GND/DEL (last 3 months)')
            ->assertSee('Total UK TWR')
            ->assertSee('Manchester TWR')
            ->assertSee('Gatwick TWR')
            ->assertDontSee('Total UK DEL/GND/TWR')
            ->assertDontSee('Total UK APP');

        $s3 = $this->createAccountWithQualification('S3');
        $this->createEndorsement($s3, $positionGroups['Heathrow (GND)']);
        $this->seedTwrSessions($s3, Qualification::code('S3')->firstOrFail());

        $this->actingAs($s3)
            ->get(route(self::ROUTE))
            ->assertOk()
            ->assertSee('Total UK TWR')
            ->assertDontSee('Total UK DEL/GND/TWR')
            ->assertDontSee('Total UK APP');
    }

    #[Test]
    public function test_s3_users_with_a_twr_endorsement_see_app_bars()
    {
        $positionGroups = $this->createPositionGroups(['Heathrow (GND)', 'Heathrow (TWR)', 'Heathrow (APP)']);
        $s3Qual = Qualification::code('S3')->firstOrFail();

        $gndAndTwr = $this->createAccountWithQualification('S3');
        $this->createEndorsement($gndAndTwr, $positionGroups['Heathrow (GND)']);
        $this->createEndorsement($gndAndTwr, $positionGroups['Heathrow (TWR)']);
        $this->seedAppSessions($gndAndTwr, $s3Qual);

        $this->actingAs($gndAndTwr)
            ->get(route(self::ROUTE))
            ->assertOk()
            ->assertSee('Your Progress')
            ->assertSee('Heathrow APP (S3+)')
            ->assertSee('Heathrow TWR (last 3 months)')
            ->assertSee('Total UK APP')
            ->assertSee('Manchester APP')
            ->assertSee('Gatwick APP')
            ->assertDontSee('Total UK DEL/GND/TWR')
            ->assertDontSee('Total UK TWR');

        $onlyTwr = $this->createAccountWithQualification('S3');
        $this->createEndorsement($onlyTwr, $positionGroups['Heathrow (TWR)']);
        $this->seedAppSessions($onlyTwr, $s3Qual);

        $this->actingAs($onlyTwr)
            ->get(route(self::ROUTE))
            ->assertOk()
            ->assertSee('Your Progress')
            ->assertSee('Heathrow APP (S3+)')
            ->assertSee('Total UK APP')
            ->assertDontSee('Total UK DEL/GND/TWR')
            ->assertDontSee('Total UK TWR');
    }

    #[Test]
    public function test_gnd_bars_count_uk_del_gnd_and_twr_per_airfield()
    {
        $account = $this->createAccountWithQualification('S2');
        PositionGroup::factory()->create(['name' => 'Heathrow (GND)']);
        $s2Qual = Qualification::code('S2')->firstOrFail();

        $this->createSession($account, 'EGKK_DEL', 600, Atc::TYPE_DEL, $s2Qual->id);
        $this->createSession($account, 'EGCC_GND', 600, Atc::TYPE_GND, $s2Qual->id);
        $this->createSession($account, 'EGPH_TWR', 600, Atc::TYPE_TWR, $s2Qual->id);

        $this->actingAs($account)
            ->get(route(self::ROUTE))
            ->assertOk()
            ->assertSeeInOrder([
                'Total UK DEL/GND/TWR', '30 / 40 Hrs',
                'Gatwick DEL/GND/TWR', '10 / 10 Hrs',
                'Manchester DEL/GND/TWR', '10 / 10 Hrs',
            ]);
    }

    #[Test]
    public function test_gnd_bars_exclude_ineligible_sessions()
    {
        $account = $this->createAccountWithQualification('S2');
        PositionGroup::factory()->create(['name' => 'Heathrow (GND)']);
        $this->createAfisPosition('EGFH_I_TWR');
        $this->createMilitaryPosition('Military (TWR)', 'EGVA_TWR');
        $s2Qual = Qualification::code('S2')->firstOrFail();

        // No sessions yet: every bar starts at zero.
        $this->actingAs($account)
            ->get(route(self::ROUTE))
            ->assertOk()
            ->assertSee('0 / 40 Hrs')
            ->assertSee('0 / 10 Hrs');

        $this->createSession($account, 'EGKK_APP', 9999, Atc::TYPE_APP, $s2Qual->id);
        $this->createSession($account, 'EGKK_CTR', 9999, Atc::TYPE_CTR, $s2Qual->id);
        $this->createSession($account, 'LFPG_GND', 9999, Atc::TYPE_GND, $s2Qual->id);
        $this->createSession($account, 'EGKK_GND', 2400, Atc::TYPE_GND, 0);
        $this->createSession($account, 'EGFH_I_TWR', 9999, Atc::TYPE_TWR, $s2Qual->id);
        $this->createSession($account, 'EGVA_TWR', 9999, Atc::TYPE_TWR, $s2Qual->id);

        $this->actingAs($account)
            ->get(route(self::ROUTE))
            ->assertOk()
            ->assertSeeInOrder([
                'Total UK DEL/GND/TWR', '0 / 40 Hrs',
                'Gatwick DEL/GND/TWR', '0 / 10 Hrs',
                'Manchester DEL/GND/TWR', '0 / 10 Hrs',
            ]);
    }

    #[Test]
    public function test_twr_bars_count_uk_twr_per_airfield_and_recent_heathrow_gnd()
    {
        $account = $this->createAccountWithQualification('S2');
        $positionGroups = $this->createPositionGroups(['Heathrow (GND)', 'Heathrow (TWR)']);
        $this->createEndorsement($account, $positionGroups['Heathrow (GND)']);
        $s2Qual = Qualification::code('S2')->firstOrFail();

        $this->createSession($account, 'EGKK_TWR', 1800, Atc::TYPE_TWR, $s2Qual->id);
        $this->createSession($account, 'EGCC_TWR', 1800, Atc::TYPE_TWR, $s2Qual->id);
        $this->createSession($account, 'EGBB_TWR', 2400, Atc::TYPE_TWR, $s2Qual->id);

        // Only EGLL GND/DEL in the last three months counts towards the recent bar.
        $this->createSession($account, 'EGLL_GND', 600, Atc::TYPE_GND, $s2Qual->id, Carbon::now()->subMonth());
        $this->createSession($account, 'EGLL_DEL', 600, Atc::TYPE_DEL, $s2Qual->id, Carbon::now()->subMonth());
        $this->createSession($account, 'EGLL_GND', 9999, Atc::TYPE_GND, $s2Qual->id, Carbon::now()->subMonths(6));

        $this->actingAs($account)
            ->get(route(self::ROUTE))
            ->assertOk()
            ->assertSeeInOrder([
                'Heathrow GND/DEL (last 3 months)', '20 / 10 Hrs',
                'Total UK TWR', '100 / 100 Hrs',
                'Manchester TWR', '30 / 30 Hrs',
                'Gatwick TWR', '30 / 30 Hrs',
            ]);

        // A TWR session does not count towards the recent GND/DEL bar.
        $this->createSession($account, 'EGLL_TWR', 600, Atc::TYPE_TWR, $s2Qual->id, Carbon::now()->subMonth());

        $this->actingAs($account)
            ->get(route(self::ROUTE))
            ->assertOk()
            ->assertSeeInOrder([
                'Heathrow GND/DEL (last 3 months)', '20 / 10 Hrs',
                'Total UK TWR', '110 / 100 Hrs',
            ]);
    }

    #[Test]
    public function test_twr_bars_exclude_ineligible_sessions()
    {
        $account = $this->createAccountWithQualification('S2');
        $positionGroups = $this->createPositionGroups(['Heathrow (GND)', 'Heathrow (TWR)']);
        $this->createEndorsement($account, $positionGroups['Heathrow (GND)']);
        $this->createAfisPosition('EGFH_I_TWR');
        $this->createAfisPosition('EGFH_I__TWR');
        $this->createAfisPosition('EGKK_R_TWR');
        $this->createMilitaryPosition('Military (TWR)', 'EGDL_TWR');
        $s2Qual = Qualification::code('S2')->firstOrFail();

        $this->createSession($account, 'EGKK_GND', 9999, Atc::TYPE_GND, $s2Qual->id);
        $this->createSession($account, 'LFPG_TWR', 9999, Atc::TYPE_TWR, $s2Qual->id);
        $this->createSession($account, 'EGFH_I_TWR', 9999, Atc::TYPE_TWR, $s2Qual->id);
        $this->createSession($account, 'EGFH_I__TWR', 9999, Atc::TYPE_TWR, $s2Qual->id);
        $this->createSession($account, 'EGKK_R_TWR', 9999, Atc::TYPE_TWR, $s2Qual->id);
        $this->createSession($account, 'EGDL_TWR', 9999, Atc::TYPE_TWR, $s2Qual->id);

        $this->actingAs($account)
            ->get(route(self::ROUTE))
            ->assertOk()
            ->assertSeeInOrder(['Total UK TWR', '0 / 100 Hrs', 'Gatwick TWR', '0 / 30 Hrs']);
    }

    #[Test]
    public function test_app_bars_count_s3_and_c1_uk_app_per_airfield_and_recent_heathrow_twr()
    {
        $account = $this->createAccountWithQualification('S3');
        $positionGroups = $this->createPositionGroups(['Heathrow (GND)', 'Heathrow (TWR)', 'Heathrow (APP)']);
        $this->createEndorsement($account, $positionGroups['Heathrow (GND)']);
        $this->createEndorsement($account, $positionGroups['Heathrow (TWR)']);
        $s3Qual = Qualification::code('S3')->firstOrFail();
        $c1Qual = Qualification::code('C1')->firstOrFail();

        $this->createSession($account, 'EGKK_APP', 1800, Atc::TYPE_APP, $s3Qual->id);
        $this->createSession($account, 'EGCC_APP', 1800, Atc::TYPE_APP, $c1Qual->id);
        $this->createSession($account, 'EGBB_APP', 3600, Atc::TYPE_APP, $s3Qual->id);

        // Only EGLL TWR in the last three months counts towards the recent bar.
        $this->createSession($account, 'EGLL_TWR', 600, Atc::TYPE_TWR, $s3Qual->id, Carbon::now()->subMonth());
        $this->createSession($account, 'EGLL_GND', 9999, Atc::TYPE_GND, $s3Qual->id, Carbon::now()->subMonth());
        $this->createSession($account, 'EGLL_TWR', 9999, Atc::TYPE_TWR, $s3Qual->id, Carbon::now()->subMonths(6));

        $this->actingAs($account)
            ->get(route(self::ROUTE))
            ->assertOk()
            ->assertSeeInOrder([
                'Heathrow TWR (last 3 months)', '10 / 10 Hrs',
                'Total UK APP', '120 / 120 Hrs',
                'Manchester APP', '30 / 30 Hrs',
                'Gatwick APP', '30 / 30 Hrs',
            ]);
    }

    #[Test]
    public function test_app_bars_exclude_ineligible_sessions()
    {
        $account = $this->createAccountWithQualification('S3');
        $positionGroups = $this->createPositionGroups(['Heathrow (GND)', 'Heathrow (TWR)', 'Heathrow (APP)']);
        $this->createEndorsement($account, $positionGroups['Heathrow (GND)']);
        $this->createEndorsement($account, $positionGroups['Heathrow (TWR)']);
        $this->createMilitaryPosition('Military (APP)', 'EGQL_APP');
        $s2Qual = Qualification::code('S2')->firstOrFail();
        $s3Qual = Qualification::code('S3')->firstOrFail();

        $this->createSession($account, 'LFPG_APP', 9999, Atc::TYPE_APP, $s3Qual->id);
        $this->createSession($account, 'EGKK_APP', 9999, Atc::TYPE_APP, $s2Qual->id);
        $this->createSession($account, 'EGQL_APP', 9999, Atc::TYPE_APP, $s3Qual->id);

        $this->actingAs($account)
            ->get(route(self::ROUTE))
            ->assertOk()
            ->assertSeeInOrder(['Total UK APP', '0 / 120 Hrs', 'Gatwick APP', '0 / 30 Hrs']);
    }

    private function createSession(Account $account, string $callsign, int $minutes, int $facilityType, int $qualificationId, ?Carbon $connectedAt = null): void
    {
        factory(Atc::class)->create(array_filter([
            'account_id' => $account->id,
            'callsign' => $callsign,
            'minutes_online' => $minutes,
            'facility_type' => $facilityType,
            'qualification_id' => $qualificationId,
            'connected_at' => $connectedAt,
        ], fn ($value) => $value !== null));
    }

    private function createAccountWithQualification(string $code): Account
    {
        $account = Account::factory()->create();
        $account->addQualification(Qualification::code($code)->firstOrFail());
        $account->addState(State::findByCode('DIVISION')->firstOrFail(), 'EUR', 'GBR');

        return $account;
    }

    private function createPositionGroups(array $names): array
    {
        $groups = [];
        foreach ($names as $name) {
            $groups[$name] = PositionGroup::factory()->create(['name' => $name]);
        }

        return $groups;
    }

    private function createAfisPosition(string $callsign): void
    {
        $afisGroup = PositionGroup::firstOrCreate(['name' => 'AFISO / AGO (S1)']);
        $position = Position::factory()->create(['callsign' => $callsign]);
        $afisGroup->positions()->attach($position);
    }

    private function createMilitaryPosition(string $groupName, string $callsign): void
    {
        $group = PositionGroup::firstOrCreate(['name' => $groupName]);
        $position = Position::factory()->create(['callsign' => $callsign]);
        $group->positions()->attach($position);
    }

    private function createEndorsement(Account $account, PositionGroup $positionGroup): Endorsement
    {
        return Endorsement::factory()->create([
            'account_id' => $account->id,
            'endorsable_type' => PositionGroup::class,
            'endorsable_id' => $positionGroup->id,
        ]);
    }

    private function seedGndSessions(Account $account, Qualification $qualification): void
    {
        factory(Atc::class)->create([
            'account_id' => $account->id,
            'callsign' => 'EGKK_GND',
            'minutes_online' => 600,
            'facility_type' => Atc::TYPE_GND,
            'qualification_id' => $qualification->id,
        ]);
        factory(Atc::class)->create([
            'account_id' => $account->id,
            'callsign' => 'EGCC_DEL',
            'minutes_online' => 600,
            'facility_type' => Atc::TYPE_DEL,
            'qualification_id' => $qualification->id,
        ]);
        factory(Atc::class)->create([
            'account_id' => $account->id,
            'callsign' => 'EGPH_TWR',
            'minutes_online' => 1200,
            'facility_type' => Atc::TYPE_TWR,
            'qualification_id' => $qualification->id,
        ]);
    }

    private function seedTwrSessions(Account $account, Qualification $qualification): void
    {
        factory(Atc::class)->create([
            'account_id' => $account->id,
            'callsign' => 'EGLL_GND',
            'minutes_online' => 600,
            'facility_type' => Atc::TYPE_GND,
            'qualification_id' => $qualification->id,
            'connected_at' => Carbon::now()->subMonth(),
        ]);
        factory(Atc::class)->create([
            'account_id' => $account->id,
            'callsign' => 'EGKK_TWR',
            'minutes_online' => 3000,
            'facility_type' => Atc::TYPE_TWR,
            'qualification_id' => $qualification->id,
        ]);
        factory(Atc::class)->create([
            'account_id' => $account->id,
            'callsign' => 'EGCC_TWR',
            'minutes_online' => 1800,
            'facility_type' => Atc::TYPE_TWR,
            'qualification_id' => $qualification->id,
        ]);
        factory(Atc::class)->create([
            'account_id' => $account->id,
            'callsign' => 'EGBB_TWR',
            'minutes_online' => 1200,
            'facility_type' => Atc::TYPE_TWR,
            'qualification_id' => $qualification->id,
        ]);
    }

    private function seedAppSessions(Account $account, Qualification $qualification): void
    {
        factory(Atc::class)->create([
            'account_id' => $account->id,
            'callsign' => 'EGLL_TWR',
            'minutes_online' => 600,
            'facility_type' => Atc::TYPE_TWR,
            'qualification_id' => $qualification->id,
            'connected_at' => Carbon::now()->subMonth(),
        ]);
        factory(Atc::class)->create([
            'account_id' => $account->id,
            'callsign' => 'EGKK_APP',
            'minutes_online' => 3600,
            'facility_type' => Atc::TYPE_APP,
            'qualification_id' => $qualification->id,
        ]);
        factory(Atc::class)->create([
            'account_id' => $account->id,
            'callsign' => 'EGCC_APP',
            'minutes_online' => 1800,
            'facility_type' => Atc::TYPE_APP,
            'qualification_id' => $qualification->id,
        ]);
        factory(Atc::class)->create([
            'account_id' => $account->id,
            'callsign' => 'EGBB_APP',
            'minutes_online' => 1800,
            'facility_type' => Atc::TYPE_APP,
            'qualification_id' => $qualification->id,
        ]);
    }
}
