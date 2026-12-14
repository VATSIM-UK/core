<?php

namespace Tests\Feature\Training\EndorsementRequest;

use App\Filament\Training\Pages\Endorsements\Tables\ResourceTable;
use App\Filament\Training\Resources\EndorsementRequests\EndorsementRequestResource;
use App\Models\Atc\Position;
use App\Models\Atc\PositionGroup;
use App\Models\Cts\Member;
use App\Models\Mship\Account;
use App\Models\Mship\Account\EndorsementRequest;
use App\Models\Mship\State;
use App\Notifications\Mship\Endorsement\SoloEndorsementNotification;
use App\Notifications\Mship\Endorsement\TierEndorsementNotification;
use Illuminate\Support\Facades\Notification;
use Livewire\Livewire;
use Tests\Feature\TrainingPanel\BaseTrainingPanelTestCase;

class EndorsementRequestApprovalTest extends BaseTrainingPanelTestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        $this->panelUser->givePermissionTo('endorsement-request.access');
    }

    public function test_can_approve_permanent_endorsement_request_with_permission_and_notifies_the_member()
    {
        $endorsementRequest = EndorsementRequest::factory()->create([
            'endorsable_type' => PositionGroup::class,
            'endorsable_id' => PositionGroup::factory()->create()->id,
        ]);

        $this->panelUser->givePermissionTo('endorsement-request.approve.*');

        Livewire::actingAs($this->panelUser);
        Livewire::test(ResourceTable::class, ['resource' => EndorsementRequestResource::class])
            ->assertCanSeeTableRecords([$endorsementRequest])
            ->mountTableAction('approve', record: $endorsementRequest->id)
            ->set('mountedActions.0.data.type', 'Permanent')
            ->callMountedTableAction()
            ->assertTableActionHidden('approve', $endorsementRequest->id);

        $this->assertDatabaseHas('endorsement_requests', [
            'id' => $endorsementRequest->id,
            'actioned_at' => now(),
            'actioned_type' => EndorsementRequest::STATUS_APPROVED,
        ]);

        $this->assertDatabaseHas('mship_account_endorsement', [
            'account_id' => $endorsementRequest->account_id,
            'endorsable_id' => $endorsementRequest->endorsable_id,
            'endorsable_type' => $endorsementRequest->endorsable_type,
        ]);

        Notification::assertSentTo($endorsementRequest->account, TierEndorsementNotification::class, function ($notification) use ($endorsementRequest) {
            return $notification->endorsement->endorsable->id === $endorsementRequest->endorsable_id;
        });

        Notification::assertNotSentTo($endorsementRequest->account, SoloEndorsementNotification::class);
    }

    public function test_cannot_approve_permanent_or_temporary_endorsement_request_without_permission()
    {
        $userWithoutPermission = Account::factory()->create();
        Member::factory()->forAccount($userWithoutPermission)->create();
        $userWithoutPermission->givePermissionTo('endorsement-request.access');

        $permanentRequest = EndorsementRequest::factory()->create([
            'requested_by' => $userWithoutPermission->id,
            'endorsable_type' => PositionGroup::class,
            'endorsable_id' => PositionGroup::factory()->create()->id,
        ]);

        $temporaryRequest = EndorsementRequest::factory()->create([
            'requested_by' => $userWithoutPermission->id,
            'endorsable_type' => Position::class,
            'endorsable_id' => Position::factory()->create()->id,
        ]);

        Livewire::actingAs($userWithoutPermission);
        Livewire::test(ResourceTable::class, ['resource' => EndorsementRequestResource::class])
            ->assertCanSeeTableRecords([$permanentRequest, $temporaryRequest])
            ->assertTableActionHidden('approve', $permanentRequest->id)
            ->assertTableActionHidden('approve', $temporaryRequest->id);
    }

    public function test_can_approve_temporary_endorsement_with_days_input_for_home_and_non_home_members()
    {
        $homeMember = Account::factory()->create();
        $homeMember->addState(State::findByCode('DIVISION'));

        $nonHomeMember = Account::factory()->create();
        $nonHomeMember->addState(State::findByCode('VISITING'));

        $homeRequest = EndorsementRequest::factory()->create([
            'account_id' => $homeMember,
            'endorsable_type' => Position::class,
            'endorsable_id' => Position::factory()->create()->id,
        ]);

        $nonHomeRequest = EndorsementRequest::factory()->create([
            'account_id' => $nonHomeMember,
            'endorsable_type' => Position::class,
            'endorsable_id' => Position::factory()->create()->id,
        ]);

        $this->panelUser->givePermissionTo('endorsement-request.approve.*');

        Livewire::actingAs($this->panelUser);
        $component = Livewire::test(ResourceTable::class, ['resource' => EndorsementRequestResource::class])
            ->assertCanSeeTableRecords([$homeRequest, $nonHomeRequest]);

        foreach ([$homeRequest, $nonHomeRequest] as $endorsementRequest) {
            $component
                ->assertTableActionVisible('approve', $endorsementRequest->id)
                ->mountTableAction('approve', $endorsementRequest->id)
                ->set('mountedActions.0.data.type', 'Temporary')
                ->set('mountedActions.0.data.days', 7)
                ->callMountedTableAction()
                ->assertTableActionHidden('approve', $endorsementRequest->id);

            $this->assertDatabaseHas('endorsement_requests', [
                'id' => $endorsementRequest->id,
                'actioned_at' => now(),
                'actioned_type' => EndorsementRequest::STATUS_APPROVED,
            ]);
        }

        Notification::assertSentTo($homeRequest->account, SoloEndorsementNotification::class);
        Notification::assertNotSentTo($nonHomeRequest->account, SoloEndorsementNotification::class);
    }

    public function test_cannot_approve_permanent_solo_endorsement_without_bypass_permission()
    {
        $endorsementRequest = EndorsementRequest::factory()->create([
            'endorsable_type' => Position::class,
            'endorsable_id' => Position::factory()->create()->id,
        ]);

        $this->panelUser->givePermissionTo('endorsement-request.approve.*');

        Livewire::actingAs($this->panelUser);
        Livewire::test(ResourceTable::class, ['resource' => EndorsementRequestResource::class])
            ->assertTableActionVisible('approve', $endorsementRequest->id)
            ->mountTableAction('approve', $endorsementRequest)
            ->set('mountedActions.0.data.type', 'Permanent')
            ->callMountedTableAction()
            ->assertHasErrors('type');

        $this->assertDatabaseMissing('mship_account_endorsement', [
            'account_id' => $endorsementRequest->account_id,
            'endorsable_id' => $endorsementRequest->endorsable_id,
            'endorsable_type' => Position::class,
        ]);

        $this->assertDatabaseHas('endorsement_requests', [
            'id' => $endorsementRequest->id,
            'actioned_at' => null,
        ]);
    }

    public function test_can_approve_permanent_solo_endorsement_with_bypass_permission()
    {
        $endorsementRequest = EndorsementRequest::factory()->create([
            'endorsable_type' => Position::class,
            'endorsable_id' => Position::factory()->create()->id,
        ]);

        $this->panelUser->givePermissionTo('endorsement-request.approve.*');
        $this->panelUser->givePermissionTo('endorsement.bypass.maximumdays');

        Livewire::actingAs($this->panelUser);
        Livewire::test(ResourceTable::class, ['resource' => EndorsementRequestResource::class])
            ->mountTableAction('approve', $endorsementRequest)
            ->set('mountedActions.0.data.type', 'Permanent')
            ->callMountedTableAction();

        $this->assertDatabaseHas('mship_account_endorsement', [
            'account_id' => $endorsementRequest->account_id,
            'endorsable_id' => $endorsementRequest->endorsable_id,
            'endorsable_type' => Position::class,
            'expires_at' => null,
        ]);
    }

    public function test_cannot_approve_temporary_endorsement_without_days_input_with_permission()
    {
        $endorsementRequest = EndorsementRequest::factory()->create([
            'endorsable_type' => Position::class,
            'endorsable_id' => Position::factory()->create()->id,
        ]);

        $this->panelUser->givePermissionTo('endorsement-request.approve.*');

        Livewire::actingAs($this->panelUser);
        Livewire::test(ResourceTable::class, ['resource' => EndorsementRequestResource::class])
            ->assertCanSeeTableRecords([$endorsementRequest])
            ->assertTableActionVisible('approve', record: $endorsementRequest)
            ->mountTableAction('approve', record: $endorsementRequest)
            ->callMountedTableAction()
            ->assertHasTableActionErrors(['days']);

        $this->assertDatabaseHas('endorsement_requests', [
            'id' => $endorsementRequest->id,
            'actioned_at' => null,
            'actioned_type' => null,
        ]);
    }
}
