<?php

namespace Tests\Unit\Training\TrainingPlace;

use App\Models\Atc\Position;
use App\Models\Cts\ExamBooking;
use App\Models\Cts\ExamSetup;
use App\Models\Cts\Member;
use App\Models\Mship\Account;
use App\Models\Training\TrainingPosition\TrainingPosition;
use App\Services\Training\ExamForwardingService;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

class ExamForwardingServiceTest extends TestCase
{
    use DatabaseTransactions;

    private ExamForwardingService $service;

    protected function setUp(): void
    {
        parent::setUp();
        $this->service = new ExamForwardingService;
    }

    private function createTestMember(): Member
    {
        $account = Account::factory()->withQualification()->create();

        return Member::factory()->forAccount($account)->create();
    }

    #[Test]
    public function it_creates_linked_exam_setup_and_booking_records_using_exam_callsign_override()
    {
        $member = $this->createTestMember();
        $position = Position::factory()->create(['callsign' => 'EGCC_S_APP']);
        $trainingPosition = TrainingPosition::factory()->create([
            'position_id' => $position->id,
            'exam_callsign' => 'EGCC_APP',
        ]);
        $userId = Account::factory()->create()->id;

        $result = $this->service->forwardForExam($member, $trainingPosition, $userId);

        $this->assertInstanceOf(ExamSetup::class, $result['setup']);
        $this->assertInstanceOf(ExamBooking::class, $result['examBooking']);
        $this->assertEquals($result['examBooking']->id, $result['setup']->bookid);
        $this->assertEquals(ExamBooking::NOT_FINISHED_FLAG, $result['examBooking']->finished);
        $this->assertEquals($member->account->qualification_atc->vatsim, $result['examBooking']->student_rating);
        $this->assertEquals('EGCC_APP', $result['setup']->position_1);
        $this->assertEquals('EGCC_APP', $result['examBooking']->position_1);
    }

    #[Test]
    public function it_sets_exam_details_falling_back_to_position_callsign_when_exam_callsign_is_null()
    {
        $member = $this->createTestMember();
        $position = Position::factory()->create(['callsign' => 'EGKK_APP']);
        $trainingPosition = TrainingPosition::factory()->create([
            'position_id' => $position->id,
            'exam_callsign' => null,
        ]);
        $userId = Account::factory()->create()->id;

        $result = $this->service->forwardForExam($member, $trainingPosition, $userId);

        $this->assertEquals('EGKK_APP', $result['setup']->position_1);
        $this->assertEquals('EGKK_APP', $result['examBooking']->position_1);
        $this->assertEquals($position->examLevel, $result['setup']->exam);
        $this->assertNull($result['setup']->position_2);
    }

    #[Test]
    public function it_uses_exam_callsign_override_for_obs_exam()
    {
        $member = $this->createTestMember();
        $position = Position::factory()->create(['callsign' => 'SC_GND']);
        $trainingPosition = TrainingPosition::factory()->create([
            'position_id' => $position->id,
            'exam_callsign' => 'OBS_SC_PT3',
        ]);

        $result = $this->service->forwardForObsExam($member, $trainingPosition);

        $this->assertInstanceOf(ExamSetup::class, $result['setup']);
        $this->assertInstanceOf(ExamBooking::class, $result['examBooking']);
        $this->assertEquals($result['examBooking']->id, $result['setup']->bookid);
        $this->assertEquals('OBS_SC_PT3', $result['setup']->position_1);
        $this->assertEquals('OBS_SC_PT3', $result['examBooking']->position_1);
        $this->assertEquals('OBS', $result['setup']->exam);
        $this->assertEquals(14, $result['setup']->rts_id);
    }

    #[Test]
    public function it_falls_back_to_position_callsign_for_obs_when_exam_callsign_is_null()
    {
        $member = $this->createTestMember();
        $position = Position::factory()->create(['callsign' => 'SC_GND']);
        $trainingPosition = TrainingPosition::factory()->create([
            'position_id' => $position->id,
            'exam_callsign' => null,
        ]);

        $result = $this->service->forwardForObsExam($member, $trainingPosition);

        $this->assertEquals('SC_GND', $result['setup']->position_1);
        $this->assertEquals('SC_GND', $result['examBooking']->position_1);
    }
}
