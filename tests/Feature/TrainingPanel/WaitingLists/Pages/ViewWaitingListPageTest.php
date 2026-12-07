<?php

namespace Tests\Feature\TrainingPanel\WaitingLists;

use App\Filament\Training\Resources\WaitingLists\Pages\ViewWaitingList;
use App\Filament\Training\Resources\WaitingLists\RelationManagers\AccountsRelationManager;
use App\Models\Atc\PositionGroup;
use App\Models\Mship\Account;
use App\Models\Mship\State;
use App\Models\Training\WaitingList;
use App\Models\Training\WaitingList\WaitingListFlag;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Livewire\Livewire;
use Tests\Feature\TrainingPanel\BaseTrainingPanelTestCase;

class ViewWaitingListPageTest extends BaseTrainingPanelTestCase
{
    use DatabaseTransactions;

    protected function setUp(): void
    {
        parent::setUp();

        Livewire::actingAs($this->panelUser);
    }

    public function test_one_relation_manager_tables_are_present()
    {
        $waitingList = WaitingList::factory()->create(['department' => 'atc']);
        $this->panelUser->givePermissionTo('training.waiting-lists.view.atc');
        $this->panelUser->givePermissionTo('training.waiting-lists.access');

        Livewire::test(ViewWaitingList::class, ['record' => $waitingList->id])
            ->assertStatus(200);
    }

    public function test_admin_user_cant_add_student_without_permission()
    {
        $waitingList = WaitingList::factory()->create(['department' => 'atc']);

        $this->panelUser->givePermissionTo('training.waiting-lists.view.atc');
        $this->panelUser->givePermissionTo('training.waiting-lists.access');

        Livewire::actingAs($this->panelUser);
        Livewire::test(ViewWaitingList::class, ['record' => $waitingList->id])
            ->assertDontSee('Add student');
    }

    public function test_home_student_can_be_added()
    {
        $waitingList = WaitingList::factory()->create(['department' => 'atc']);
        $accountToAdd = Account::factory()->create();
        $accountToAdd->addState(State::findByCode('DIVISION'));

        $this->panelUser->givePermissionTo('training.waiting-lists.view.atc');
        $this->panelUser->givePermissionTo('training.waiting-lists.access');
        $this->panelUser->givePermissionTo('training.waiting-lists.add-accounts.*');

        Livewire::actingAs($this->panelUser);
        Livewire::test(ViewWaitingList::class, ['record' => $waitingList->id])
            ->callAction('add_student', data: [
                'account_id' => (string) $accountToAdd->id,
            ]);

        $this->assertDatabaseHas('training_waiting_list_account', [
            'list_id' => $waitingList->id,
            'account_id' => $accountToAdd->id,
        ]);
    }

    public function test_student_cant_be_added_twice()
    {
        Livewire::actingAs($this->panelUser);

        $waitingList = WaitingList::factory()->create(['department' => 'atc']);
        $accountToAdd = Account::factory()->create();
        $accountToAdd->addState(State::findByCode('DIVISION'));

        $waitingList->addToWaitingList($accountToAdd, $this->panelUser);

        $this->panelUser->givePermissionTo('training.waiting-lists.view.atc');
        $this->panelUser->givePermissionTo('training.waiting-lists.access');
        $this->panelUser->givePermissionTo('training.waiting-lists.add-accounts.*');

        Livewire::test(ViewWaitingList::class, ['record' => $waitingList->id])
            ->callAction('add_student', data: [
                'account_id' => (string) $accountToAdd->id,
            ])
            ->assertHasActionErrors(['account_id']);
    }

    public function test_non_home_student_cant_be_added()
    {
        $waitingList = WaitingList::factory()->create(['department' => 'atc']);
        $accountToAdd = Account::factory()->create();
        $accountToAdd->addState(State::findByCode('INTERNATIONAL'));

        $this->panelUser->givePermissionTo('training.waiting-lists.view.atc');
        $this->panelUser->givePermissionTo('training.waiting-lists.access');
        $this->panelUser->givePermissionTo('training.waiting-lists.add-accounts.*');

        Livewire::actingAs($this->panelUser);
        Livewire::test(ViewWaitingList::class, ['record' => $waitingList->id])
            ->callAction('add_student', data: [
                'account_id' => (string) $accountToAdd->id,
            ])
            ->assertHasActionErrors(['account_id']);

        $this->assertNotContains($accountToAdd->id, $waitingList->fresh()->waitingListAccounts->pluck('account_id'));

        $this->assertDatabaseMissing('training_waiting_list_account', [
            'list_id' => $waitingList->id,
            'account_id' => $accountToAdd->id,
        ]);
    }

    public function test_cannot_see_join_date_field_without_permission()
    {
        $waitingList = WaitingList::factory()->create(['department' => 'atc']);
        $accountToAdd = Account::factory()->create();
        $accountToAdd->addState(State::findByCode('DIVISION'));

        $this->panelUser->givePermissionTo('training.waiting-lists.view.atc');
        $this->panelUser->givePermissionTo('training.waiting-lists.access');
        $this->panelUser->givePermissionTo('training.waiting-lists.add-accounts.*');

        Livewire::actingAs($this->panelUser);
        Livewire::test(ViewWaitingList::class, ['record' => $waitingList->id])
            ->mountAction('add_student')
            ->assertDontSee('Join date');
    }

    public function test_admin_can_add_student_with_join_date_if_specified()
    {
        /** @var WaitingList $waitingList */
        $waitingList = WaitingList::factory()->create(['department' => 'atc']);
        $accountToAdd = Account::factory()->create();
        $accountToAdd->addState(State::findByCode('DIVISION'));

        $this->panelUser->givePermissionTo('training.waiting-lists.view.atc');
        $this->panelUser->givePermissionTo('training.waiting-lists.access');
        $this->panelUser->givePermissionTo('training.waiting-lists.add-accounts.*');
        $this->panelUser->givePermissionTo('training.waiting-lists.add-accounts-admin.*');

        Livewire::actingAs($this->panelUser);
        Livewire::test(ViewWaitingList::class, ['record' => $waitingList->id])
            ->callAction('add_student', data: [
                'account_id' => (string) $accountToAdd->id,
                'join_date' => '2020-01-01',
            ]);

        $this->assertTrue($waitingList->includesAccount($accountToAdd->id));

        $this->assertDatabaseHas('training_waiting_list_account', [
            'list_id' => $waitingList->id,
            'account_id' => $accountToAdd->id,
            'created_at' => '2020-01-01 00:00:00',
        ]);
    }

    public function test_admin_can_add_student_without_join_date()
    {
        /** @var WaitingList $waitingList */
        $waitingList = WaitingList::factory()->create(['department' => 'atc']);
        $accountToAdd = Account::factory()->create();
        $accountToAdd->addState(State::findByCode('DIVISION'));

        $this->panelUser->givePermissionTo('training.waiting-lists.view.atc');
        $this->panelUser->givePermissionTo('training.waiting-lists.access');
        $this->panelUser->givePermissionTo('training.waiting-lists.add-accounts.*');
        $this->panelUser->givePermissionTo('training.waiting-lists.add-accounts-admin.*');

        Livewire::actingAs($this->panelUser);
        Livewire::test(ViewWaitingList::class, ['record' => $waitingList->id])
            ->callAction('add_student', data: [
                'account_id' => (string) $accountToAdd->id,
            ]);

        $this->assertTrue($waitingList->includesAccount($accountToAdd->id));

        $this->assertDatabaseHas('training_waiting_list_account', [
            'list_id' => $waitingList->id,
            'account_id' => $accountToAdd->id,
            'created_at' => $this->knownDate,
        ]);
    }

    public function test_admin_cannot_add_student_with_epoch_join_date()
    {
        /** @var WaitingList $waitingList */
        $waitingList = WaitingList::factory()->create(['department' => 'atc']);
        $accountToAdd = Account::factory()->create();
        $accountToAdd->addState(State::findByCode('DIVISION'));

        $this->panelUser->givePermissionTo('training.waiting-lists.view.atc');
        $this->panelUser->givePermissionTo('training.waiting-lists.access');
        $this->panelUser->givePermissionTo('training.waiting-lists.add-accounts.*');
        $this->panelUser->givePermissionTo('training.waiting-lists.add-accounts-admin.*');

        Livewire::actingAs($this->panelUser);
        Livewire::test(ViewWaitingList::class, ['record' => $waitingList->id])
            ->callAction('add_student', data: [
                'account_id' => (string) $accountToAdd->id,
                'join_date' => '1970-01-01',
            ])
            ->assertHasActionErrors(['join_date']);

        $this->assertFalse($waitingList->includesAccount($accountToAdd->id));

        $this->assertDatabaseMissing('training_waiting_list_account', [
            'list_id' => $waitingList->id,
            'account_id' => $accountToAdd->id,
        ]);
    }

    public function test_admin_can_add_manual_flag_to_waiting_list()
    {
        $waitingList = WaitingList::factory()->create(['department' => 'atc']);

        $this->panelUser->givePermissionTo('training.waiting-lists.view.atc');
        $this->panelUser->givePermissionTo('training.waiting-lists.access');
        $this->panelUser->givePermissionTo('training.waiting-lists.add-flags.*');

        Livewire::actingAs($this->panelUser);
        Livewire::test(ViewWaitingList::class, ['record' => $waitingList->id])
            ->callAction('add_flag', data: [
                'name' => 'My Test Flag',
            ]);

        $this->assertDatabaseHas('training_waiting_list_flags', [
            'list_id' => $waitingList->id,
            'name' => 'My Test Flag',
            'position_group_id' => null,
        ]);
    }

    public function test_admin_cant_add_duplicate_named_flag_in_list()
    {
        $waitingList = WaitingList::factory()->create(['department' => 'atc']);

        $this->panelUser->givePermissionTo('training.waiting-lists.view.atc');
        $this->panelUser->givePermissionTo('training.waiting-lists.access');
        $this->panelUser->givePermissionTo('training.waiting-lists.add-flags.*');

        $flag = WaitingListFlag::factory()->create([
            'list_id' => $waitingList->id,
            'name' => 'test',
        ]);
        $waitingList->addFlag($flag);

        Livewire::actingAs($this->panelUser);
        Livewire::test(ViewWaitingList::class, ['record' => $waitingList->fresh()->id])
            ->callAction('add_flag', data: [
                'name' => 'test',
            ])
            ->assertHasActionErrors(['name']);
    }

    public function test_admin_can_create_flag_with_linked_endorsement()
    {
        $waitingList = WaitingList::factory()->create(['department' => 'atc']);
        $positionGroup = factory(PositionGroup::class)->create();

        $this->panelUser->givePermissionTo('training.waiting-lists.view.atc');
        $this->panelUser->givePermissionTo('training.waiting-lists.access');
        $this->panelUser->givePermissionTo('training.waiting-lists.add-flags.*');

        Livewire::actingAs($this->panelUser);
        Livewire::test(ViewWaitingList::class, ['record' => $waitingList->id])
            ->callAction('add_flag', data: [
                'name' => 'My Test Flag',
                'position_group_id' => $positionGroup->id,
            ])
            ->assertHasNoActionErrors();

        $this->assertDatabaseHas('training_waiting_list_flags', [
            'list_id' => $waitingList->id,
            'name' => 'My Test Flag',
            'position_group_id' => $positionGroup->id,
        ]);
    }

    public function test_flag_cannot_be_added_without_permission()
    {
        $waitingList = WaitingList::factory()->create(['department' => 'atc']);

        $this->panelUser->givePermissionTo('training.waiting-lists.view.atc');
        $this->panelUser->givePermissionTo('training.waiting-lists.access');

        Livewire::actingAs($this->panelUser);
        Livewire::test(ViewWaitingList::class, ['record' => $waitingList->id])
            ->assertActionHidden('add_flag');
    }

    public function test_can_view_account_in_waiting_list()
    {
        Livewire::actingAs($this->panelUser);

        /** @var WaitingList $waitingList */
        $waitingList = WaitingList::factory()->create(['department' => 'atc']);
        $account = Account::factory()->create();
        $account->addState(State::findByCode('DIVISION'));
        $waitingList->addToWaitingList($account, $this->panelUser);

        $this->panelUser->givePermissionTo('training.waiting-lists.view.atc');
        $this->panelUser->givePermissionTo('training.waiting-lists.access');

        Livewire::test(AccountsRelationManager::class, ['ownerRecord' => $waitingList, 'pageClass' => ViewWaitingList::class])
            ->assertCanSeeTableRecords([$waitingList->waitingListAccounts()->first()])
            ->assertTableActionVisible('view', record: $waitingList->waitingListAccounts()->first());
    }

    public function test_cannot_edit_account_in_waiting_list_without_permission()
    {
        Livewire::actingAs($this->panelUser);

        /** @var WaitingList $waitingList */
        $waitingList = WaitingList::factory()->create(['department' => 'atc']);
        $account = Account::factory()->create();
        $account->addState(State::findByCode('DIVISION'));
        $waitingList->addToWaitingList($account, $this->panelUser);

        $this->panelUser->givePermissionTo('training.waiting-lists.view.atc');
        $this->panelUser->givePermissionTo('training.waiting-lists.access');

        Livewire::test(AccountsRelationManager::class, ['ownerRecord' => $waitingList, 'pageClass' => ViewWaitingList::class])
            ->assertCanSeeTableRecords([$waitingList->waitingListAccounts->first()])
            ->assertTableActionHidden('edit', record: $waitingList->waitingListAccounts->first());
    }

    public function test_can_open_edit_action_with_permission()
    {
        Livewire::actingAs($this->panelUser);

        /** @var WaitingList $waitingList */
        $waitingList = WaitingList::factory()->create(['department' => 'atc']);
        $account = Account::factory()->create();
        $account->addState(State::findByCode('DIVISION'));
        $waitingList->addToWaitingList($account, $this->panelUser);

        $this->panelUser->givePermissionTo('training.waiting-lists.view.atc');
        $this->panelUser->givePermissionTo('training.waiting-lists.access');
        $this->panelUser->givePermissionTo('training.waiting-lists.update-accounts.*');

        Livewire::test(AccountsRelationManager::class, ['ownerRecord' => $waitingList, 'pageClass' => ViewWaitingList::class])
            ->assertCanSeeTableRecords([$waitingList->waitingListAccounts->first()])
            ->assertTableActionVisible('edit', record: $waitingList->waitingListAccounts->first());
    }

    public function test_notes_can_be_added_to_waiting_list_account()
    {
        $waitingList = WaitingList::factory()->create(['department' => 'atc']);
        $account = Account::factory()->create();
        $account->addState(State::findByCode('DIVISION'));
        $waitingList->addToWaitingList($account, $this->panelUser);

        $this->panelUser->givePermissionTo('training.waiting-lists.view.atc');
        $this->panelUser->givePermissionTo('training.waiting-lists.access');
        $this->panelUser->givePermissionTo('training.waiting-lists.update-accounts.*');

        Livewire::test(AccountsRelationManager::class, ['ownerRecord' => $waitingList->refresh(), 'pageClass' => ViewWaitingList::class])
            ->assertCanSeeTableRecords([$waitingList->waitingListAccounts->first()])
            ->mountTableAction('edit', record: $waitingList->waitingListAccounts->first())
            ->setTableActionData(['notes' => 'test'])
            ->callMountedTableAction()
            ->assertHasNoTableActionErrors();

        $this->assertDatabaseHas('training_waiting_list_account', [
            'list_id' => $waitingList->id,
            'account_id' => $account->id,
            'notes' => 'test',
            'deleted_at' => null,
        ]);
    }

    public function test_can_modify_manual_flag_to_true()
    {
        $waitingList = WaitingList::factory()->create(['department' => 'atc']);
        $account = Account::factory()->create();
        $account->addState(State::findByCode('DIVISION'));
        $manualFlag = WaitingListFlag::factory()->create([
            'list_id' => $waitingList->id,
            'name' => 'Test Manual Flag',
        ]);
        $waitingList->addToWaitingList($account, $this->panelUser);

        $this->panelUser->givePermissionTo('training.waiting-lists.view.atc');
        $this->panelUser->givePermissionTo('training.waiting-lists.access');
        $this->panelUser->givePermissionTo('training.waiting-lists.update-accounts.*');

        $waitingListAccount = $waitingList->waitingListAccounts->first();

        Livewire::test(AccountsRelationManager::class, ['ownerRecord' => $waitingList->refresh(), 'pageClass' => ViewWaitingList::class])
            ->assertCanSeeTableRecords([$waitingListAccount])
            ->mountTableAction('edit', record: $waitingListAccount)
            ->setTableActionData(["flags.{$manualFlag->id}" => true])
            ->callMountedTableAction()
            ->assertHasNoTableActionErrors();

        $this->assertDatabaseHas('training_waiting_list_account_flag', [
            'waiting_list_account_id' => $waitingListAccount->id,
            'flag_id' => $manualFlag->id,
            'marked_at' => now(),
        ]);
    }

    public function test_can_modify_manual_flag_to_false()
    {
        /** @var WaitingList $waitingList */
        $waitingList = WaitingList::factory()->create(['department' => 'atc']);
        $account = Account::factory()->create();
        $account->addState(State::findByCode('DIVISION'));
        $manualFlag = WaitingListFlag::factory()->create([
            'list_id' => $waitingList->id,
            'name' => 'Test Manual Flag',
        ]);
        $waitingListAccount = $waitingList->addToWaitingList($account, $this->panelUser);

        $this->panelUser->givePermissionTo('training.waiting-lists.view.atc');
        $this->panelUser->givePermissionTo('training.waiting-lists.access');
        $this->panelUser->givePermissionTo('training.waiting-lists.update-accounts.*');

        // set flag to true
        $waitingListAccount->flags()->sync($manualFlag->id, [
            'marked_at' => now(),
        ]);

        $waitingListAccount = $waitingList->waitingListAccounts->first();

        Livewire::test(AccountsRelationManager::class, ['ownerRecord' => $waitingList->refresh(), 'pageClass' => ViewWaitingList::class])
            ->assertCanSeeTableRecords([$waitingListAccount])
            ->mountTableAction('edit', record: $waitingListAccount)
            ->assertTableActionDataSet([
                "flags.{$manualFlag->id}" => true,
            ])
            ->setTableActionData(["flags.{$manualFlag->id}" => false])
            ->callMountedTableAction()
            ->assertHasNoTableActionErrors();

        $this->assertDatabaseHas('training_waiting_list_account_flag', [
            'waiting_list_account_id' => $waitingListAccount->id,
            'flag_id' => $manualFlag->id,
            'marked_at' => null,
        ]);
    }

    public function test_account_can_be_removed()
    {
        $waitingList = WaitingList::factory()->create(['department' => 'atc']);
        $account = Account::factory()->create();
        $account->addState(State::findByCode('DIVISION'));
        $waitingList->addToWaitingList($account, $this->panelUser);

        $this->panelUser->givePermissionTo('training.waiting-lists.view.atc');
        $this->panelUser->givePermissionTo('training.waiting-lists.remove-accounts.*');
        $this->panelUser->givePermissionTo('training.waiting-lists.access');

        $removal_type = WaitingList\RemovalReason::Request->value;

        Livewire::test(AccountsRelationManager::class, ['ownerRecord' => $waitingList->refresh(), 'pageClass' => ViewWaitingList::class])
            ->assertCanSeeTableRecords([$waitingList->waitingListAccounts->first()])
            ->assertTableActionVisible('detachWithReason', record: $waitingList->waitingListAccounts->first())
            ->mountTableAction('detachWithReason', record: $waitingList->waitingListAccounts->first())
            ->setTableActionData(['reason_type' => $removal_type])
            ->callMountedTableAction()
            ->assertHasNoTableActionErrors();

        $this->assertDatabaseHas('training_waiting_list_account', [
            'list_id' => $waitingList->id,
            'account_id' => $account->id,
            'deleted_at' => now(),
            'removed_by' => $this->panelUser->id,
            'removal_type' => $removal_type,
        ]);
    }

    public function test_account_cannot_be_removed_without_permission()
    {
        $waitingList = WaitingList::factory()->create(['department' => 'atc']);
        $account = Account::factory()->create();
        $account->addState(State::findByCode('DIVISION'));
        $waitingList->addToWaitingList($account, $this->panelUser);

        $this->panelUser->givePermissionTo('training.waiting-lists.view.atc');
        $this->panelUser->givePermissionTo('training.waiting-lists.access');

        Livewire::test(AccountsRelationManager::class, ['ownerRecord' => $waitingList->refresh(), 'pageClass' => ViewWaitingList::class])
            ->assertCanSeeTableRecords([$waitingList->waitingListAccounts->first()])
            ->assertTableActionHidden('detachWithReason', record: $waitingList->waitingListAccounts->first());
    }

    public function test_account_can_be_removed_with_other_reason()
    {
        $waitingList = WaitingList::factory()->create(['department' => 'atc']);
        $account = Account::factory()->create();
        $account->addState(State::findByCode('DIVISION'));
        $waitingList->addToWaitingList($account, $this->panelUser);

        $this->panelUser->givePermissionTo('training.waiting-lists.view.atc');
        $this->panelUser->givePermissionTo('training.waiting-lists.remove-accounts.*');
        $this->panelUser->givePermissionTo('training.waiting-lists.access');

        $removal_type = WaitingList\RemovalReason::Other->value;
        $other_reason = 'for testing';

        Livewire::test(AccountsRelationManager::class, ['ownerRecord' => $waitingList->refresh(), 'pageClass' => ViewWaitingList::class])
            ->assertCanSeeTableRecords([$waitingList->waitingListAccounts->first()])
            ->mountTableAction('detachWithReason', record: $waitingList->waitingListAccounts->first())
            ->setTableActionData(['reason_type' => $removal_type, 'custom_reason' => $other_reason])
            ->callMountedTableAction()
            ->assertHasNoTableActionErrors();

        $this->assertDatabaseHas('training_waiting_list_account', [
            'list_id' => $waitingList->id,
            'account_id' => $account->id,
            'deleted_at' => now(),
            'removed_by' => $this->panelUser->id,
            'removal_type' => $removal_type,
            'removal_comment' => $other_reason,
        ]);
    }

    public function test_cannot_see_edit_button_when_not_admin()
    {
        $userWithoutPermission = Account::factory()->create();

        $waitingList = WaitingList::factory()->create(['department' => 'atc']);

        $userWithoutPermission->givePermissionTo('training.waiting-lists.view.atc');
        $userWithoutPermission->givePermissionTo('training.waiting-lists.access');

        Livewire::actingAs($userWithoutPermission)->test(ViewWaitingList::class, ['record' => $waitingList->id])
            ->assertDontSee('Edit settings');
    }

    public function test_can_see_edit_button_when_admin()
    {
        $userWithPermission = Account::factory()->create();
        $waitingList = WaitingList::factory()->create(['department' => 'atc']);

        $userWithPermission->givePermissionTo('training.waiting-lists.view.atc');
        $userWithPermission->givePermissionTo('training.waiting-lists.access');
        $userWithPermission->givePermissionTo('training.waiting-lists.admin.atc');

        Livewire::actingAs($userWithPermission)->test(ViewWaitingList::class, ['record' => $waitingList->id])
            ->assertSee('Edit settings');
    }

    public function test_user_with_delete_atc_permission_can_delete_atc_waiting_list()
    {
        $userWithPermission = Account::factory()->create();
        $waitingList = WaitingList::factory()->create(['department' => 'atc']);

        $userWithPermission->givePermissionTo('training.waiting-lists.access');
        $userWithPermission->givePermissionTo('training.waiting-lists.view.atc');
        $userWithPermission->givePermissionTo('training.waiting-lists.admin.atc');
        $userWithPermission->givePermissionTo('training.waiting-lists.delete.atc');

        Livewire::actingAs($userWithPermission)->test(ViewWaitingList::class, ['record' => $waitingList->id])
            ->assertSee('Delete Waiting List');
    }

    public function test_user_with_delete_atc_permission_cannot_delete_pilot_waiting_list()
    {
        $userWithPermission = Account::factory()->create();
        $waitingList = WaitingList::factory()->create(['department' => 'pilot']);

        $userWithPermission->givePermissionTo('training.waiting-lists.access');
        $userWithPermission->givePermissionTo('training.waiting-lists.view.atc');
        $userWithPermission->givePermissionTo('training.waiting-lists.admin.atc');
        $userWithPermission->givePermissionTo('training.waiting-lists.delete.atc');

        Livewire::actingAs($this->panelUser)->test(ViewWaitingList::class, ['record' => $waitingList->id])
            ->assertDontSee('Delete Waiting List');
    }
}
