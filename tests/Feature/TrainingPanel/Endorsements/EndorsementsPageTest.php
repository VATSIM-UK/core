<?php

namespace Tests\Feature\TrainingPanel\Endorsements;

use App\Filament\Training\Pages\Endorsements;
use App\Filament\Training\Pages\Endorsements\Tables\ResourceTable;
use App\Filament\Training\Resources\EndorsementRequests\EndorsementRequestResource;
use App\Filament\Training\Resources\EndorsementRequests\Pages\CreateEndorsementRequest;
use App\Filament\Training\Resources\EndorsementRequests\Pages\ListEndorsementRequests;
use App\Filament\Training\Resources\PositionGroups\Pages\ViewPositionGroup;
use App\Filament\Training\Resources\PositionGroups\PositionGroupResource;
use App\Filament\Training\Resources\SoloEndorsements\SoloEndorsementResource;
use App\Models\Atc\Position;
use App\Models\Atc\PositionGroup;
use App\Models\Cts\Member;
use App\Models\Mship\Account;
use App\Models\Mship\Account\Endorsement;
use App\Models\Mship\Account\EndorsementRequest;
use Livewire\Livewire;
use Tests\Feature\TrainingPanel\BaseTrainingPanelTestCase;

use function Livewire\invade;

class EndorsementsPageTest extends BaseTrainingPanelTestCase
{
    protected function createUser(array $permissions = []): Account
    {
        $account = Account::factory()->createQuietly();

        Member::factory()->forAccount($account)->create();

        $account->givePermissionTo('training.access');

        if (filled($permissions)) {
            $account->givePermissionTo($permissions);
        }

        return $account;
    }

    public function test_page_is_forbidden_without_any_endorsement_permission(): void
    {
        $user = $this->createUser();

        Livewire::actingAs($user);
        Livewire::test(Endorsements::class)
            ->assertForbidden();
    }

    public function test_old_endorsement_requests_list_url_is_inaccessible(): void
    {
        $user = $this->createUser(['endorsement-request.access', 'endorsement-request.create.*']);

        Livewire::actingAs($user);
        Livewire::test(ListEndorsementRequests::class)
            ->assertForbidden();
    }

    public function test_tabs_are_visible_according_to_endorsement_permissions(): void
    {
        $tabs = [
            'requests' => 'Endorsement Requests',
            'solo' => 'Solo Endorsements',
            'tiers' => 'Tier Endorsements',
        ];

        $cases = [
            [['endorsement-request.access', 'endorsement.view.*', 'position-group.view.*'], ['requests', 'solo', 'tiers']],
            [['endorsement-request.access'], ['requests']],
            [['endorsement.view.*'], ['solo']],
            [['position-group.view.*'], ['tiers']],
            [['endorsement-request.access', 'endorsement.view.*'], ['requests', 'solo']],
            [['endorsement-request.access', 'position-group.view.*'], ['requests', 'tiers']],
        ];

        foreach ($cases as [$permissions, $visibleTabs]) {
            $component = Livewire::actingAs($this->createUser($permissions))
                ->test(Endorsements::class)
                ->assertSuccessful()
                ->assertSet('activeTab', $visibleTabs[0]);

            foreach ($tabs as $tab => $label) {
                in_array($tab, $visibleTabs, true)
                    ? $component->assertSee($label)
                    : $component->assertDontSee($label);
            }
        }
    }

    public function test_resource_table_forbids_a_tab_resource_the_user_cannot_access(): void
    {
        $user = $this->createUser(['endorsement-request.access']);

        Livewire::actingAs($user);
        Livewire::test(ResourceTable::class, ['resource' => PositionGroupResource::class])
            ->assertForbidden();
    }

    public function test_active_tab_can_be_set_to_solo_and_falls_back_to_it_when_requested_tab_not_visible(): void
    {
        $user = $this->createUser(['endorsement.view.*']);

        Livewire::actingAs($user);
        Livewire::test(Endorsements::class, ['activeTab' => 'solo'])
            ->assertSet('activeTab', 'solo')
            ->assertSee('Solo Endorsements');

        Livewire::test(Endorsements::class, ['activeTab' => 'requests'])
            ->assertSet('activeTab', 'solo');
    }

    public function test_active_tab_can_be_set_to_tiers_and_falls_back_to_it_when_active_tab_hidden(): void
    {
        $user = $this->createUser(['position-group.view.*']);

        Livewire::actingAs($user);
        Livewire::test(Endorsements::class, ['activeTab' => 'tiers'])
            ->assertSet('activeTab', 'tiers')
            ->assertSee('Tier Endorsements');

        Livewire::test(Endorsements::class, ['activeTab' => 'solo'])
            ->assertSet('activeTab', 'tiers');
    }

    public function test_url_for_points_each_resource_to_its_tab(): void
    {
        $this->assertSame(
            Endorsements::getUrl(['activeTab' => 'requests']),
            Endorsements::urlFor(EndorsementRequestResource::class),
        );

        $this->assertSame(
            Endorsements::getUrl(['activeTab' => 'solo']),
            Endorsements::urlFor(SoloEndorsementResource::class),
        );

        $this->assertSame(
            Endorsements::getUrl(['activeTab' => 'tiers']),
            Endorsements::urlFor(PositionGroupResource::class),
        );

        // Unknown resources fall back to the requests tab.
        $this->assertSame(
            Endorsements::getUrl(['activeTab' => 'requests']),
            Endorsements::urlFor(\stdClass::class),
        );
    }

    public function test_requests_tab_renders_endorsement_requests(): void
    {
        $user = $this->createUser(['endorsement-request.access']);
        $endorsementRequest = EndorsementRequest::factory()->create(['requested_by' => $user->id]);

        Livewire::actingAs($user);
        Livewire::test(Endorsements::class)
            ->assertSuccessful()
            ->assertSee($endorsementRequest->account->name);
    }

    public function test_solo_tab_renders_solo_endorsements(): void
    {
        $user = $this->createUser(['endorsement.view.*']);
        $soloEndorsement = Endorsement::factory()->create([
            'endorsable_type' => Position::class,
            'endorsable_id' => Position::factory(),
            'expires_at' => now()->addDays(1),
        ]);

        Livewire::actingAs($user);
        Livewire::test(Endorsements::class, ['activeTab' => 'solo'])
            ->assertSuccessful()
            ->assertSee($soloEndorsement->account->name);
    }

    public function test_create_action_url_points_to_create_page(): void
    {
        $this->panelUser->givePermissionTo('endorsement-request.access');
        $this->panelUser->givePermissionTo('endorsement-request.create.*');

        Livewire::actingAs($this->panelUser);
        Livewire::test(ResourceTable::class, ['resource' => EndorsementRequestResource::class])
            ->assertTableActionHasUrl('create', EndorsementRequestResource::getUrl('create'));
    }

    public function test_reject_action_hidden_on_pending_request_without_permission(): void
    {
        $user = $this->createUser(['endorsement-request.access']);

        $endorsementRequest = EndorsementRequest::factory()->create([
            'requested_by' => $user->id,
            'endorsable_type' => PositionGroup::class,
            'endorsable_id' => PositionGroup::factory()->create()->id,
        ]);

        Livewire::actingAs($user);
        Livewire::test(ResourceTable::class, ['resource' => EndorsementRequestResource::class])
            ->assertTableActionHidden('reject', $endorsementRequest->id);
    }

    public function test_reject_action_hidden_on_approved_request_even_with_permission(): void
    {
        $this->panelUser->givePermissionTo('endorsement-request.access');
        $this->panelUser->givePermissionTo('endorsement-request.approve.*');

        $endorsementRequest = EndorsementRequest::factory()->create([
            'endorsable_type' => PositionGroup::class,
            'endorsable_id' => PositionGroup::factory()->create()->id,
            'actioned_at' => now(),
            'actioned_type' => EndorsementRequest::STATUS_APPROVED,
        ]);

        Livewire::actingAs($this->panelUser);
        Livewire::test(ResourceTable::class, ['resource' => EndorsementRequestResource::class])
            ->assertTableActionHidden('reject', $endorsementRequest->id);
    }

    public function test_can_reject_request_from_requests_tab(): void
    {
        $this->panelUser->givePermissionTo('endorsement-request.access');
        $this->panelUser->givePermissionTo('endorsement-request.approve.*');
        $this->panelUser->givePermissionTo('endorsement-request.reject.*');

        $endorsementRequest = EndorsementRequest::factory()->create([
            'endorsable_type' => PositionGroup::class,
            'endorsable_id' => PositionGroup::factory()->create()->id,
        ]);

        Livewire::actingAs($this->panelUser);
        Livewire::test(ResourceTable::class, ['resource' => EndorsementRequestResource::class])
            ->assertCanSeeTableRecords([$endorsementRequest])
            ->mountTableAction('reject', record: $endorsementRequest->id)
            ->callMountedTableAction();

        $this->assertDatabaseHas('endorsement_requests', [
            'id' => $endorsementRequest->id,
            'actioned_type' => EndorsementRequest::STATUS_REJECTED,
        ]);
    }

    public function test_tiers_table_displays_position_groups_with_view_action(): void
    {
        $user = $this->createUser(['position-group.view.*']);
        $positionGroup = PositionGroup::factory()->create();

        Livewire::actingAs($user);
        Livewire::test(ResourceTable::class, ['resource' => PositionGroupResource::class])
            ->assertCanSeeTableRecords([$positionGroup])
            ->assertTableActionVisible('view', $positionGroup->id)
            ->assertTableActionHasUrl('view', PositionGroupResource::getUrl('view', ['record' => $positionGroup]), $positionGroup->getRouteKey());
    }

    public function test_view_position_group_has_back_to_endorsements_action(): void
    {
        $user = $this->createUser(['position-group.view.*']);
        $positionGroup = PositionGroup::factory()->create();

        Livewire::actingAs($user);
        Livewire::test(ViewPositionGroup::class, ['record' => $positionGroup->getRouteKey()])
            ->assertActionHasUrl('back', Endorsements::urlFor(PositionGroupResource::class));
    }

    public function test_create_page_cancel_and_redirect_urls_point_to_requests_tab(): void
    {
        $accountRequestingFor = Account::factory()->createQuietly();
        $positionGroup = PositionGroup::factory()->create();

        $this->panelUser->givePermissionTo('endorsement-request.access');
        $this->panelUser->givePermissionTo('endorsement-request.create.*');

        $component = Livewire::actingAs($this->panelUser)
            ->test(CreateEndorsementRequest::class);

        $this->assertSame(
            Endorsements::urlFor(EndorsementRequestResource::class),
            invade($component->instance())->getCancelFormAction()->getUrl(),
        );

        $component
            ->set('data.endorsable_type', 'App\Models\Atc\PositionGroup')
            ->set('data.account_id', $accountRequestingFor->id)
            ->set('data.endorsable_id', $positionGroup->id)
            ->call('create');

        $this->assertSame(
            Endorsements::urlFor(EndorsementRequestResource::class),
            invade($component->instance())->getRedirectUrl(),
        );
    }
}
