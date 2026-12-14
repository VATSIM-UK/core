<?php

namespace Tests\Unit\Training\TrainingPlace;

use App\Enums\PositionValidationStatusEnum;
use App\Models\Cts\Member;
use App\Models\Cts\Position as CtsPosition;
use App\Models\Cts\PositionValidation;
use App\Models\Mship\Account;
use App\Models\Training\TrainingPlace\TrainingPlace;
use App\Models\Training\TrainingPosition\TrainingPosition;
use App\Models\Training\WaitingList;
use App\Services\Training\TrainingPlaceService;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

class MentoringPermissionAssignmentTest extends TestCase
{
    use DatabaseTransactions;

    #[Test]
    public function it_only_deletes_student_status_position_validations()
    {
        $ctsPositionForStudent = CtsPosition::factory()->create();
        $ctsPositionForMentor = CtsPosition::factory()->create();
        $trainingPosition = TrainingPosition::factory()->create([
            'cts_positions' => [$ctsPositionForStudent->callsign],
        ]);

        $waitingList = WaitingList::factory()->create();
        $student = Account::factory()->create();
        Member::factory()->create(['cid' => $student->id]);

        $waitingListAccount = $waitingList->addToWaitingList($student, $this->privacc);

        $trainingPlace = TrainingPlace::factory()->createQuietly([
            'waiting_list_account_id' => $waitingListAccount->id,
            'training_position_id' => $trainingPosition->id,
        ]);

        // Create a mentor validation for a different position that should NOT be deleted
        $mentorValidation = PositionValidation::create([
            'member_id' => $student->member->id,
            'position_id' => $ctsPositionForMentor->id,
            'status' => PositionValidationStatusEnum::Mentor->value,
            'changed_by' => $student->id,
            'date_changed' => now(),
        ]);

        // Create a student validation that SHOULD be deleted
        $studentValidation = PositionValidation::create([
            'member_id' => $student->member->id,
            'position_id' => $ctsPositionForStudent->id,
            'status' => PositionValidationStatusEnum::Student->value,
            'changed_by' => $student->id,
            'date_changed' => now(),
        ]);

        $service = new TrainingPlaceService;
        $service->revokeMentoringPermissions($trainingPlace);

        // Mentor validation should still exist
        $this->assertDatabaseHas('position_validations', [
            'member_id' => $student->member->id,
            'position_id' => $ctsPositionForMentor->id,
            'status' => PositionValidationStatusEnum::Mentor->value,
        ], 'cts');

        // Student validation should be deleted
        $this->assertDatabaseMissing('position_validations', [
            'member_id' => $student->member->id,
            'position_id' => $ctsPositionForStudent->id,
            'status' => PositionValidationStatusEnum::Student->value,
        ], 'cts');
    }
}
