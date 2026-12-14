<?php

namespace Tests\Feature\Training\EndorsementRequest;

use App\Filament\Training\Pages\Endorsements\Tables\ResourceTable;
use App\Filament\Training\Resources\EndorsementRequests\EndorsementRequestResource;
use App\Filament\Training\Resources\EndorsementRequests\Pages\CreateEndorsementRequest;
use App\Models\Atc\Position;
use App\Models\Atc\PositionGroup;
use App\Models\Cts\Member;
use App\Models\Mship\Account;
use App\Models\Mship\Account\EndorsementRequest;
use App\Notifications\Mship\Endorsement\EndorsementRequestCreated;
use Illuminate\Support\Facades\Notification;
use Livewire\Livewire;
use Tests\Feature\TrainingPanel\BaseTrainingPanelTestCase;

class EndorsementRequestCreateTest extends BaseTrainingPanelTestCase
{
    public function test_list_page_loads_when_many_accounts_exist_without_endorsement_requests(): void
    {
        Account::factory()->count(50)->createQuietly();

        $accountWithRequest = Account::factory()->create();
        $positionGroup = PositionGroup::factory()->create();
        $endorsementRequest = EndorsementRequest::factory()->create([
            'account_id' => $accountWithRequest->id,
            'requested_by' => $this->panelUser->id,
            'endorsable_id' => $positionGroup->id,
            'endorsable_type' => PositionGroup::class,
        ]);

        $this->actingAs($this->panelUser);
        $this->panelUser->givePermissionTo('endorsement-request.access');

        Livewire::test(ResourceTable::class, ['resource' => EndorsementRequestResource::class])
            ->assertSuccessful()
            ->filterTable('account', [$accountWithRequest->id])
            ->assertCanSeeTableRecords([$endorsementRequest]);
    }

    public function test_create_only_visible_with_create_permission()
    {
        $userWithoutPermission = Account::factory()->createQuietly();
        $userWithoutPermission->givePermissionTo('endorsement-request.access');

        Livewire::actingAs($userWithoutPermission);
        Livewire::test(ResourceTable::class, ['resource' => EndorsementRequestResource::class])
            ->assertDontSee('New endorsement request');

        $this->panelUser->givePermissionTo('endorsement-request.access');
        $this->panelUser->givePermissionTo('endorsement-request.create.*');

        Livewire::actingAs($this->panelUser->fresh());
        Livewire::test(ResourceTable::class, ['resource' => EndorsementRequestResource::class])
            ->assertSee('New endorsement request');
    }

    public function test_cannot_create_endorsement_request_for_position_group_without_permission()
    {
        $userWithoutPermission = Account::factory()->createQuietly();
        Member::factory()->forAccount($userWithoutPermission)->create();
        $userWithoutPermission->givePermissionTo('training.access');
        $userWithoutPermission->givePermissionTo('endorsement-request.access');

        Livewire::actingAs($userWithoutPermission);
        Livewire::test(CreateEndorsementRequest::class)
            ->assertForbidden();
    }

    public function test_can_create_endorsement_request_for_temporarily_endorsable_position()
    {
        $accountRequestingFor = Account::factory()->create();
        $position = Position::factory()->temporarilyEndorsable()->create();
        $nonTemporarilyEndorsablePosition = Position::factory()->create();

        $this->panelUser->givePermissionTo('endorsement-request.access');
        $this->panelUser->givePermissionTo('endorsement-request.create.*');

        Livewire::actingAs($this->panelUser);
        Livewire::test(CreateEndorsementRequest::class)
            ->set('data.endorsable_type', 'App\Models\Atc\Position')
            ->set('data.account_id', $accountRequestingFor->id)
            ->set('data.endorsable_id', $position->id)
            ->assertSee($position->callsign)
            ->assertDontSee($nonTemporarilyEndorsablePosition->name)
            ->set('data.notes', 'This is a test note')
            ->call('create');

        $this->assertDatabaseHas('endorsement_requests', [
            'account_id' => $accountRequestingFor->id,
            'endorsable_id' => $position->id,
            'endorsable_type' => 'App\Models\Atc\Position',
            'notes' => 'This is a test note',
        ]);
    }

    public function test_can_create_endorsement_request_for_position_group_and_notifies_all_with_permission()
    {
        $accountRequestingFor = Account::factory()->create();
        $positionGroup = PositionGroup::factory()->create();

        $otherUserWithPermission = Account::factory()->create();
        $otherUserWithPermission->givePermissionTo('endorsement-request.access');
        $otherUserWithPermission->givePermissionTo('endorsement-request.approve.*');

        $userWithoutPermission = Account::factory()->create();

        $this->actingAs($this->panelUser);
        $this->panelUser->givePermissionTo('endorsement-request.access');
        $this->panelUser->givePermissionTo('endorsement-request.create.*');
        $this->panelUser->givePermissionTo('endorsement-request.approve.*');

        Livewire::test(CreateEndorsementRequest::class)
            // check if the position group is visible
            ->set('data.endorsable_type', 'App\Models\Atc\PositionGroup')
            ->set('data.account_id', $accountRequestingFor->id)
            ->set('data.endorsable_id', $positionGroup->id)
            ->assertSee($positionGroup->name)
            ->set('data.notes', 'This is a test note')
            ->call('create');

        $this->assertDatabaseHas('endorsement_requests', [
            'account_id' => $accountRequestingFor->id,
            'endorsable_id' => $positionGroup->id,
            'endorsable_type' => 'App\Models\Atc\PositionGroup',
            'notes' => 'This is a test note',
        ]);

        Notification::assertSentTo($otherUserWithPermission, EndorsementRequestCreated::class);
        Notification::assertSentTo($this->panelUser, EndorsementRequestCreated::class);
        Notification::assertNotSentTo($userWithoutPermission, EndorsementRequestCreated::class);
    }
}
