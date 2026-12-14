<?php

namespace Tests\Unit\Training\WaitingList;

use App\Models\Mship\Account;
use App\Models\Mship\Qualification;
use App\Models\Mship\State;
use App\Models\NetworkData\Atc;
use App\Models\Roster;
use App\Models\Training\TrainingPlace\TrainingPlace;
use App\Models\Training\TrainingPosition\TrainingPosition;
use App\Models\Training\WaitingList;
use App\Services\Training\WaitingListSelfEnrolment;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class WaitingListSelfEnrolmentServiceTest extends TestCase
{
    use DatabaseTransactions;

    protected function setUp(): void
    {
        parent::setUp();

        // reset roster between tests.
        DB::table('roster')->delete();
    }

    private function assertEnrolment(bool $expected, Account $account, WaitingList $waitingList, string $case): void
    {
        $this->assertSame($expected, WaitingListSelfEnrolment::canAccountEnrolOnList($account, $waitingList), $case);
    }

    public function test_membership_and_roster_requirements()
    {
        $account = Account::factory()->create();
        WaitingList::factory()->create([
            'self_enrolment_enabled' => false,
        ]);

        $this->assertEmpty(WaitingListSelfEnrolment::getListsAccountCanSelfEnrol($account));

        // Cannot enrol if already on the list.
        $account = Account::factory()->create();
        $waitingList = WaitingList::factory()->create([
            'self_enrolment_enabled' => true,
        ]);
        $waitingList->addToWaitingList($account, $this->privacc);

        $this->assertEnrolment(false, $account, $waitingList, 'already on list');

        // Can enrol when only home membership is required.
        $account = Account::factory()->create();
        $account->addState(State::findByCode('DIVISION'));
        $waitingList = WaitingList::factory()->create([
            'self_enrolment_enabled' => true,
            'home_members_only' => true,
            'requires_roster_membership' => false,
        ]);

        $this->assertEnrolment(true, $account, $waitingList, 'home member only');

        // Can enrol on a home member list when on the roster if configured.
        $account = Account::factory()->create();
        $account->addState(State::findByCode('DIVISION'));
        Roster::create(['account_id' => $account->id]);
        $waitingList = WaitingList::factory()->create([
            'self_enrolment_enabled' => true,
            'home_members_only' => true,
            'requires_roster_membership' => true,
        ]);

        $this->assertEnrolment(true, $account, $waitingList, 'home member on roster');

        // Cannot enrol on a home member list when not on the roster if configured.
        $account = Account::factory()->create();
        $account->addState(State::findByCode('VISITING'));

        $this->assertEnrolment(false, $account, $waitingList, 'visiting member not on roster');

        // Cannot enrol when home membership is required.
        $account = Account::factory()->create();
        $account->addState(State::findByCode('VISITING'));
        $waitingList = WaitingList::factory()->create([
            'self_enrolment_enabled' => true,
            'home_members_only' => true,
        ]);

        $this->assertEnrolment(false, $account, $waitingList, 'home membership required');

        // Can enrol if no requirements are set but enabled.
        $account = Account::factory()->create();
        $waitingList = WaitingList::factory()->create([
            'self_enrolment_enabled' => true,
            'home_members_only' => false,
            'self_enrolment_maximum_qualification_id' => null,
        ]);

        $this->assertEnrolment(true, $account, $waitingList, 'no requirements');
    }

    public function test_qualification_requirements()
    {
        // Home membership and maximum qualification met.
        $account = Account::factory()->create();
        $account->addState(State::findByCode('DIVISION'));
        $account->addQualification(Qualification::code('OBS')->first());
        $waitingList = WaitingList::factory()->create([
            'self_enrolment_enabled' => true,
            'home_members_only' => true,
            'self_enrolment_maximum_qualification_id' => Qualification::code('OBS')->first()->id,
        ]);

        $this->assertEnrolment(true, $account, $waitingList, 'home member with qualification');

        // Home member but above the maximum qualification.
        $account = Account::factory()->create();
        $account->addState(State::findByCode('DIVISION'));
        $account->addQualification(Qualification::code('S2')->first());
        $waitingList = WaitingList::factory()->create([
            'self_enrolment_enabled' => true,
            'home_members_only' => true,
            'self_enrolment_maximum_qualification_id' => Qualification::code('S1')->first()->id,
        ]);

        $this->assertEnrolment(false, $account, $waitingList, 'home member above maximum qualification');

        // Active qualification is not the maximum.
        $account = Account::factory()->create();
        $account->addState(State::findByCode('DIVISION'));
        $account->addQualification(Qualification::code('OBS')->first());
        $account->addQualification(Qualification::code('S1')->first());
        $waitingList = WaitingList::factory()->create([
            'self_enrolment_enabled' => true,
            'home_members_only' => false,
            'self_enrolment_maximum_qualification_id' => Qualification::code('OBS')->first()->id,
        ]);

        $this->assertEnrolment(false, $account, $waitingList, 'active qualification above maximum');

        // Between the minimum and maximum qualification.
        $account = Account::factory()->create();
        $account->addQualification(Qualification::code('S1')->first());
        $waitingList = WaitingList::factory()->create([
            'department' => WaitingList::ATC_DEPARTMENT,
            'self_enrolment_enabled' => true,
            'self_enrolment_minimum_qualification_id' => Qualification::code('S1')->first()->id,
            'self_enrolment_maximum_qualification_id' => Qualification::code('S2')->first()->id,
        ]);

        $this->assertEnrolment(true, $account, $waitingList, 'between minimum and maximum');

        // Minimum qualification without a maximum.
        $waitingList = WaitingList::factory()->create([
            'department' => WaitingList::ATC_DEPARTMENT,
            'self_enrolment_enabled' => true,
            'self_enrolment_minimum_qualification_id' => Qualification::code('S1')->first()->id,
            'self_enrolment_maximum_qualification_id' => null,
        ]);

        $this->assertEnrolment(true, $account, $waitingList, 'minimum without maximum');
    }

    public function test_hours_at_qualification_requirements()
    {
        $hoursList = WaitingList::factory()->create([
            'self_enrolment_enabled' => true,
            'self_enrolment_hours_at_qualification_id' => Qualification::code('S1')->first()->id,
            'self_enrolment_hours_at_qualification_minimum_hours' => 10,
        ]);

        $cases = [
            'minimum hours met' => [true, 'S1', 10 * 60, $hoursList],
            'minimum hours not met' => [false, 'S1', 5 * 60, $hoursList],
            'hours only at another qualification' => [false, 'OBS', 5 * 60, $hoursList],
            'hours at the next qualification' => [false, 'S2', 5 * 60, WaitingList::factory()->create([
                'self_enrolment_enabled' => true,
                'self_enrolment_hours_at_qualification_id' => Qualification::code('S1')->first()->id,
                'self_enrolment_hours_at_qualification_minimum_hours' => 10,
                'self_enrolment_maximum_qualification_id' => Qualification::code('S1')->first()->id,
            ])],
        ];

        foreach ($cases as $case => [$expected, $qualificationCode, $minutes, $waitingList]) {
            $account = Account::factory()->create();

            factory(Atc::class)->create([
                'account_id' => $account->id,
                'qualification_id' => Qualification::code($qualificationCode)->first()->id,
                'minutes_online' => $minutes,
            ]);

            $this->assertEnrolment($expected, $account, $waitingList, $case);
        }
    }

    public function test_active_training_place_requirements()
    {
        $enrolmentAttributes = [
            'self_enrolment_enabled' => true,
            'home_members_only' => false,
            'requires_roster_membership' => false,
        ];

        // Holding a training place when the list has no trainables attached.
        $account = Account::factory()->create();
        TrainingPlace::factory()->create([
            'account_id' => $account->id,
        ]);
        $waitingList = WaitingList::factory()->create($enrolmentAttributes);

        $this->assertEnrolment(true, $account, $waitingList, 'list without trainables');

        // Training places on positions.
        $listPosition = TrainingPosition::factory()->create();
        $otherPosition = TrainingPosition::factory()->create();
        $positionList = WaitingList::factory()->create($enrolmentAttributes);
        $positionList->trainingPositions()->attach($listPosition->id);

        $account = Account::factory()->create();
        TrainingPlace::factory()->create([
            'account_id' => $account->id,
            'trainable_type' => TrainingPosition::class,
            'trainable_id' => $listPosition->id,
        ]);

        $this->assertEnrolment(false, $account, $positionList, 'place on position attached to list');

        $account = Account::factory()->create();
        TrainingPlace::factory()->create([
            'account_id' => $account->id,
            'trainable_type' => TrainingPosition::class,
            'trainable_id' => $otherPosition->id,
        ]);

        $this->assertEnrolment(true, $account, $positionList, 'place on position not attached to list');

        $account = Account::factory()->create();
        TrainingPlace::factory()->create([
            'account_id' => $account->id,
            'trainable_type' => Qualification::class,
            'trainable_id' => Qualification::code('S1')->first()->id,
        ]);

        $this->assertEnrolment(true, $account, $positionList, 'place on qualification when list only has positions');

        // Training places on qualifications.
        $listQualification = Qualification::code('S1')->first();
        $otherQualification = Qualification::code('S2')->first();
        $qualificationList = WaitingList::factory()->create(array_merge($enrolmentAttributes, [
            'department' => WaitingList::PILOT_DEPARTMENT,
        ]));
        $qualificationList->qualifications()->attach($listQualification->id);

        $account = Account::factory()->create();
        TrainingPlace::factory()->create([
            'account_id' => $account->id,
            'trainable_type' => Qualification::class,
            'trainable_id' => $listQualification->id,
        ]);

        $this->assertEnrolment(false, $account, $qualificationList, 'place on qualification attached to list');

        $account = Account::factory()->create();
        TrainingPlace::factory()->create([
            'account_id' => $account->id,
            'trainable_type' => Qualification::class,
            'trainable_id' => $otherQualification->id,
        ]);

        $this->assertEnrolment(true, $account, $qualificationList, 'place on qualification not attached to list');
    }
}
