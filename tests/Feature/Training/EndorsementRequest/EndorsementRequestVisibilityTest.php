<?php

namespace Tests\Feature\Training\EndorsementRequest;

use App\Filament\Training\Pages\Endorsements\Tables\ResourceTable;
use App\Filament\Training\Resources\EndorsementRequests\EndorsementRequestResource;
use App\Models\Atc\PositionGroup;
use App\Models\Cts\Member;
use App\Models\Mship\Account;
use App\Models\Mship\Account\EndorsementRequest;
use App\Models\Training\Mentoring\MentorTrainingPosition;
use App\Models\Training\TrainingPlace\TrainingPlace;
use App\Models\Training\TrainingPosition\TrainingPosition;
use Livewire\Livewire;
use Tests\Feature\TrainingPanel\BaseTrainingPanelTestCase;

class EndorsementRequestVisibilityTest extends BaseTrainingPanelTestCase
{
    protected TrainingPosition $mentoredPosition;

    protected TrainingPosition $otherTrainingGroupPosition;

    protected Account $mentor;

    private ?Account $otherRequester = null;

    private ?PositionGroup $positionGroup = null;

    protected function setUp(): void
    {
        parent::setUp();

        $this->mentoredPosition = $this->createTrainingPosition('EGLL_APP', 'S3 Training');
        $this->otherTrainingGroupPosition = $this->createTrainingPosition('EGTT_CTR', 'C1 Training');

        $this->mentor = $this->createMemberAccount([
            'training.access',
            'endorsement-request.access',
            'endorsement-request.create.*',
            'endorsement-request.view.*',
        ]);

        MentorTrainingPosition::query()->create([
            'account_id' => $this->mentor->id,
            'mentorable_type' => TrainingPosition::class,
            'mentorable_id' => $this->mentoredPosition->id,
            'created_by' => $this->mentor->id,
        ]);
    }

    public function test_mentor_only_sees_requests_in_their_scope(): void
    {
        $inTrainingGroup = $this->createRequestFor($this->createStudentOn($this->mentoredPosition));
        $outsideTrainingGroup = $this->createRequestFor($this->createStudentOn($this->otherTrainingGroupPosition));
        $raisedOutsideTrainingGroup = $this->createRequestFor(
            $this->createStudentOn($this->otherTrainingGroupPosition),
            $this->mentor,
        );
        $withoutTrainingPlace = $this->createRequestFor($this->createMemberAccount());
        $raisedWithoutTrainingPlace = $this->createRequestFor($this->createMemberAccount(), $this->mentor);

        Livewire::actingAs($this->mentor);
        Livewire::test(ResourceTable::class, ['resource' => EndorsementRequestResource::class])
            ->assertSuccessful()
            ->assertCanSeeTableRecords([$inTrainingGroup, $raisedOutsideTrainingGroup, $raisedWithoutTrainingPlace])
            ->assertCanNotSeeTableRecords([$outsideTrainingGroup, $withoutTrainingPlace]);

        $visibleIds = EndorsementRequestResource::getEloquentQuery()->pluck('id')->all();

        $this->assertContains($inTrainingGroup->id, $visibleIds);
        $this->assertNotContains($outsideTrainingGroup->id, $visibleIds);
    }

    public function test_mentor_without_a_training_group_sees_only_their_own_requests(): void
    {
        $mentorWithoutPositions = $this->createMemberAccount([
            'training.access',
            'endorsement-request.access',
            'endorsement-request.create.*',
            'endorsement-request.view.*',
        ]);

        $student = $this->createStudentOn($this->mentoredPosition);
        $requestFromSomeoneElse = $this->createRequestFor($student, $this->mentor);
        $ownRequest = $this->createRequestFor($student, $mentorWithoutPositions);

        Livewire::actingAs($mentorWithoutPositions);
        Livewire::test(ResourceTable::class, ['resource' => EndorsementRequestResource::class])
            ->assertSuccessful()
            ->assertCanSeeTableRecords([$ownRequest])
            ->assertCanNotSeeTableRecords([$requestFromSomeoneElse]);
    }

    public function test_approvers_see_requests_from_every_training_group(): void
    {
        $approver = $this->createMemberAccount([
            'training.access',
            'endorsement-request.access',
            'endorsement-request.approve.*',
        ]);

        $requestWithoutTrainingPlace = $this->createRequestFor($this->createMemberAccount());
        $requestOutsideTheirTrainingGroup = $this->createRequestFor($this->createStudentOn($this->otherTrainingGroupPosition));

        Livewire::actingAs($approver);
        Livewire::test(ResourceTable::class, ['resource' => EndorsementRequestResource::class])
            ->assertSuccessful()
            ->assertCanSeeTableRecords([$requestWithoutTrainingPlace, $requestOutsideTheirTrainingGroup]);
    }

    public function test_policy_scopes_viewing_requests(): void
    {
        $inScope = $this->createRequestFor($this->createStudentOn($this->mentoredPosition));
        $outOfScope = $this->createRequestFor($this->createStudentOn($this->otherTrainingGroupPosition));

        $this->assertTrue($this->mentor->can('view', $inScope));
        $this->assertFalse($this->mentor->can('view', $outOfScope));

        $approver = $this->createMemberAccount([
            'endorsement-request.access',
            'endorsement-request.view.*',
            'endorsement-request.approve.*',
        ]);

        $this->assertTrue($approver->can('view', $outOfScope));
    }

    private function createMemberAccount(array $permissions = []): Account
    {
        $account = Account::factory()->create();
        Member::factory()->forAccount($account)->create();

        if (filled($permissions)) {
            $account->givePermissionTo($permissions);
        }

        return $account;
    }

    private function createTrainingPosition(string $callsign, string $category): TrainingPosition
    {
        return TrainingPosition::factory()->create([
            'category' => $category,
            'cts_positions' => [$callsign],
            'cts_primary_position' => $callsign,
        ]);
    }

    private function createStudentOn(TrainingPosition $trainingPosition): Account
    {
        $student = $this->createMemberAccount();

        TrainingPlace::withoutEvents(function () use ($student, $trainingPosition): void {
            TrainingPlace::factory()->forTrainingPosition($trainingPosition)->create([
                'account_id' => $student->id,
            ]);
        });

        return $student;
    }

    private function createRequestFor(Account $student, ?Account $requester = null): EndorsementRequest
    {
        $this->otherRequester ??= $this->createMemberAccount();
        $this->positionGroup ??= PositionGroup::factory()->create();

        return EndorsementRequest::factory()->create([
            'account_id' => $student->id,
            'requested_by' => $requester?->id ?? $this->otherRequester->id,
            'endorsable_type' => PositionGroup::class,
            'endorsable_id' => $this->positionGroup->id,
        ]);
    }
}
