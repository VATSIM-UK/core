<?php

namespace Tests\Feature\Training\TrainingPlace;

use App\Enums\PositionValidationStatusEnum;
use App\Models\Cts\Member;
use App\Models\Cts\Membership;
use App\Models\Cts\Position as CtsPosition;
use App\Models\Cts\PositionValidation;
use App\Models\Mship\Account;
use App\Models\Training\TrainingPlace\TrainingPlace;
use App\Models\Training\TrainingPosition\TrainingPosition;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

class TrainingPlaceObserverTest extends TestCase
{
    #[Test]
    public function it_assigns_and_revokes_mentoring_permissions_over_the_training_place_lifecycle(): void
    {
        $ctsPosition1 = CtsPosition::factory()->create(['callsign' => 'O1_'.substr(uniqid(), -5)]);
        $ctsPosition2 = CtsPosition::factory()->create(['callsign' => 'O2_'.substr(uniqid(), -5)]);

        $trainingPosition = TrainingPosition::factory()->create([
            'cts_positions' => [$ctsPosition1->callsign, $ctsPosition2->callsign],
        ]);

        $student = $this->studentWithCtsMember();

        $beforeCreation = now();

        $trainingPlace = $this->createTrainingPlace($student, $trainingPosition);

        $afterCreation = now();

        foreach ([$ctsPosition1, $ctsPosition2] as $ctsPosition) {
            $this->assertDatabaseHas('position_validations', [
                'member_id' => $student->member->id,
                'position_id' => $ctsPosition->id,
                'status' => PositionValidationStatusEnum::Student->value,
                'changed_by' => $student->id,
            ], 'cts');

            $validation = PositionValidation::where('member_id', $student->member->id)
                ->where('position_id', $ctsPosition->id)
                ->first();

            $this->assertNotNull($validation);
            $this->assertTrue(
                $validation->date_changed >= $beforeCreation &&
                $validation->date_changed <= $afterCreation,
                'date_changed should be set to the current timestamp'
            );
        }

        $trainingPlace->delete();

        foreach ([$ctsPosition1, $ctsPosition2] as $ctsPosition) {
            $this->assertDatabaseMissing('position_validations', [
                'member_id' => $student->member->id,
                'position_id' => $ctsPosition->id,
            ], 'cts');
        }
    }

    #[Test]
    public function it_handles_creation_and_deletion_when_student_has_no_cts_member(): void
    {
        $ctsPosition = CtsPosition::factory()->create(['callsign' => 'ONM_'.substr(uniqid(), -5)]);
        $trainingPosition = TrainingPosition::factory()->create([
            'cts_positions' => [$ctsPosition->callsign],
        ]);

        // Do NOT create a CTS member for the student
        $student = Account::factory()->createQuietly();

        // Creating and deleting the training place should not throw an exception
        $trainingPlace = $this->createTrainingPlace($student, $trainingPosition);

        $this->assertDatabaseMissing('position_validations', [
            'position_id' => $ctsPosition->id,
        ], 'cts');

        $trainingPlace->delete();

        $this->assertDatabaseMissing('position_validations', [
            'position_id' => $ctsPosition->id,
        ], 'cts');
    }

    #[Test]
    public function it_only_revokes_permissions_for_the_specific_student_and_positions(): void
    {
        $ctsPosition1 = CtsPosition::factory()->create(['callsign' => 'OS1_'.substr(uniqid(), -5)]);
        $ctsPosition2 = CtsPosition::factory()->create(['callsign' => 'OS2_'.substr(uniqid(), -5)]);

        $trainingPosition1 = TrainingPosition::factory()->create([
            'cts_positions' => [$ctsPosition1->callsign],
        ]);

        $trainingPosition2 = TrainingPosition::factory()->create([
            'cts_positions' => [$ctsPosition2->callsign],
        ]);

        $student1 = $this->studentWithCtsMember();
        $trainingPlace1 = $this->createTrainingPlace($student1, $trainingPosition1);

        $student2 = $this->studentWithCtsMember();
        $this->createTrainingPlace($student2, $trainingPosition2);

        // Verify both students have permissions
        $this->assertDatabaseHas('position_validations', [
            'member_id' => $student1->member->id,
            'position_id' => $ctsPosition1->id,
        ], 'cts');

        $this->assertDatabaseHas('position_validations', [
            'member_id' => $student2->member->id,
            'position_id' => $ctsPosition2->id,
        ], 'cts');

        // Act: Delete only student1's training place
        $trainingPlace1->delete();

        // Assert: Only student1's permissions should be revoked
        $this->assertDatabaseMissing('position_validations', [
            'member_id' => $student1->member->id,
            'position_id' => $ctsPosition1->id,
        ], 'cts');

        // Student2's permissions should still exist
        $this->assertDatabaseHas('position_validations', [
            'member_id' => $student2->member->id,
            'position_id' => $ctsPosition2->id,
        ], 'cts');
    }

    #[Test]
    public function it_removes_h_and_v_cts_memberships_for_each_rts_id_when_training_place_is_deleted(): void
    {
        $ctsPositionTower = CtsPosition::factory()->create([
            'callsign' => 'EGMULTI_TWR',
            'rts_id' => 91,
        ]);
        $ctsPositionApp = CtsPosition::factory()->create([
            'callsign' => 'EGMULTI_APP',
            'rts_id' => 92,
        ]);

        $trainingPosition = TrainingPosition::factory()->create([
            'cts_positions' => [$ctsPositionTower->callsign, $ctsPositionApp->callsign],
        ]);

        $student = $this->studentWithCtsMember();

        $trainingPlace = $this->createTrainingPlace($student, $trainingPosition);

        foreach ([[91, 'H'], [91, 'V'], [91, 'A'], [91, ''], [92, 'V']] as [$rtsId, $type]) {
            Membership::factory()->create([
                'member_id' => $student->member->id,
                'rts_id' => $rtsId,
                'type' => $type,
            ]);
        }

        $trainingPlace->delete();

        foreach ([[91, 'H'], [91, 'V'], [92, 'V']] as [$rtsId, $type]) {
            $this->assertDatabaseMissing('memberships', [
                'member_id' => $student->member->id,
                'rts_id' => $rtsId,
                'type' => $type,
            ], 'cts');
        }

        foreach ([[91, 'A'], [91, '']] as [$rtsId, $type]) {
            $this->assertDatabaseHas('memberships', [
                'member_id' => $student->member->id,
                'rts_id' => $rtsId,
                'type' => $type,
            ], 'cts');
        }
    }

    private function studentWithCtsMember(): Account
    {
        $student = Account::factory()->createQuietly();
        Member::factory()->create(['cid' => $student->id]);

        return $student;
    }

    private function createTrainingPlace(Account $student, TrainingPosition $trainingPosition): TrainingPlace
    {
        return TrainingPlace::factory()
            ->forTrainingPosition($trainingPosition)
            ->create(['account_id' => $student->id]);
    }
}
