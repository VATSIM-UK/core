<?php

namespace Tests\Unit\Mship;

use App\Jobs\UpdateMember;
use App\Models\Mship\Account;
use App\Models\Mship\Qualification;
use App\Models\Mship\State;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class UpdateMemberJobTest extends TestCase
{
    private function makeDivisionMember(): Account
    {
        $member = Account::factory()->create();
        $member->cert_checked_at = Carbon::now()->subDay();
        $member->addState(State::findByCode('DIVISION'));
        $member->addQualification(Qualification::code('S2')->first());
        $member->save();

        return $member;
    }

    private function memberUrl(Account $member): string
    {
        return config('services.vatsim-net.api.base')."members/{$member->id}";
    }

    public function test_updates_members_from_the_vatsim_api(): void
    {
        $homeMember = $this->makeDivisionMember();
        $homeMember->addQualification(Qualification::code('PPL')->first());
        $tfp = Qualification::firstWhere('code', 'TFP')
            ?? Qualification::factory()->pilotVirtual()->create([
                'code' => 'TFP',
                'name_small' => 'TFP',
                'name_long' => 'The Flying Programme',
                'name_grp' => 'The Flying Programme',
            ]);
        $homeMember->addQualification($tfp);

        $nonHomeMember = $this->makeDivisionMember();
        $deletedMember = $this->makeDivisionMember();

        Http::fake([
            $this->memberUrl($homeMember) => Http::response([
                'id' => $homeMember->id,
                'name_first' => 'Test',
                'name_last' => 'User',
                'rating' => Qualification::code('S3')->first()->vatsim,
                'pilotrating' => 0,
                'militaryrating' => 0,
                'division_id' => 'GBR',
                'region_id' => 'EMEA',
                'subdivision_id' => null,
                'reg_date' => '2018-02-04T09:22:20Z',
            ]),
            $this->memberUrl($nonHomeMember) => Http::response([
                'id' => $nonHomeMember->id,
                'rating' => Qualification::code('S3')->first()->vatsim,
                'pilotrating' => 0,
                'militaryrating' => 0,
                'division_id' => 'SEA',
                'region_id' => 'APAC',
                'subdivision_id' => null,
                'reg_date' => '2018-02-04T09:22:20Z',
            ]),
            $this->memberUrl($deletedMember) => Http::response('', 404),
        ]);

        // Home member
        UpdateMember::dispatchSync($homeMember->id);

        $homeMember = $homeMember->refresh();

        // test has updated the qualification of the member.
        $this->assertTrue($homeMember->hasQualification(Qualification::code('S3')->first()));

        // test updates name attributes.
        $this->assertEquals('Test', $homeMember->name_first);
        $this->assertEquals('User', $homeMember->name_last);

        // network pilot ratings are synced, virtual pilot qualifications are kept
        $this->assertFalse($homeMember->hasQualification(Qualification::code('PPL')->first()));
        $this->assertTrue($homeMember->hasQualification($tfp));

        $this->assertDatabaseHas('mship_account', [
            'id' => $homeMember->id,
            'cert_checked_at' => Carbon::now()->toDateTimeString(),
        ]);

        // Non-home member
        UpdateMember::dispatchSync($nonHomeMember->id);

        $updatedMember = $nonHomeMember->fresh();

        $this->assertTrue($updatedMember->hasQualification(Qualification::code('S3')->first()));

        $this->assertTrue($updatedMember->hasState(State::findByCode('INTERNATIONAL')));
        $this->assertFalse($updatedMember->hasState(State::findByCode('DIVISION')));

        $this->assertEquals('APAC', $updatedMember->primary_permanent_state->pivot->region);
        $this->assertEquals('SEA', $updatedMember->primary_permanent_state->pivot->division);

        // check we have not set the names or emails to null
        $this->assertEquals($nonHomeMember->name_first, $updatedMember->name_first);
        $this->assertEquals($nonHomeMember->name_last, $updatedMember->name_last);
        $this->assertEquals($nonHomeMember->email, $updatedMember->email);

        $this->assertDatabaseHas('mship_account', [
            'id' => $updatedMember->id,
            'cert_checked_at' => Carbon::now()->toDateTimeString(),
        ]);

        // Member no longer known to the API
        UpdateMember::dispatchSync($deletedMember->id);

        $this->assertSoftDeleted('mship_account', [
            'id' => $deletedMember->id,
        ]);
    }
}
