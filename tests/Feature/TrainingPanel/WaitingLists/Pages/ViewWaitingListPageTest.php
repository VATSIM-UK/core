<?php

namespace Tests\Feature\TrainingPanel\WaitingLists;

use App\Filament\Training\Resources\WaitingLists\Pages\ViewWaitingList;
use App\Filament\Training\Resources\WaitingLists\RelationManagers\AccountsRelationManager;
use App\Models\Atc\PositionGroup;
use App\Models\Mship\Account;
use App\Models\Mship\State;
use App\Models\Training\WaitingList;
use App\Models\Training\WaitingList\WaitingListFlag;
use Livewire\Livewire;
use Tests\Feature\TrainingPanel\BaseTrainingPanelTestCase;

class ViewWaitingListPageTest extends BaseTrainingPanelTestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        $this->panelUser->givePermissionTo('training.waiting-lists.view.atc');
        $this->panelUser->givePermissionTo('training.waiting-lists.access');

        Livewire::actingAs($this->panelUser);
    }

    public function test_view_only_user_cannot_add_students_or_flags_or_edit_settings()
    {
        $waitingList = WaitingList::factory()->create(['department' => 'atc']);

        Livewire::test(ViewWaitingList::class, ['record' => $waitingList->id])
            ->assertSuccessful()
            ->assertDontSee('Add student')
            ->assertActionHidden('add_flag')
            ->assertDontSee('Edit settings');
    }

    public function test_home_student_can_be_added()
    {
        $waitingList = WaitingList::factory()->create(['department' => 'atc']);
        $accountToAdd = Account::factory()->create();
        $accountToAdd->addState(State::findByCode('DIVISION'));

        $this->panelUser->givePermissionTo('training.waiting-lists.add-accounts.*');

        Livewire::test(ViewWaitingList::class, ['record' => $waitingList->id])
            ->assertSuccessful()
            ->callAction('add_student', data: [
                'account_id' => (string) $accountToAdd->id,
            ]);

        $this->assertDatabaseHas('training_waiting_list_account', [
            'list_id' => $waitingList->id,
            'account_id' => $accountToAdd->id,
        ]);
    }

    public function test_existing_or_non_home_student_cant_be_added()
    {
        $waitingList = WaitingList::factory()->create(['department' => 'atc']);

        $existingStudent = Account::factory()->create();
        $existingStudent->addState(State::findByCode('DIVISION'));
        $waitingList->addToWaitingList($existingStudent, $this->panelUser);

        $nonHomeStudent = Account::factory()->create();
        $nonHomeStudent->addState(State::findByCode('INTERNATIONAL'));

        $this->panelUser->givePermissionTo('training.waiting-lists.add-accounts.*');

        Livewire::test(ViewWaitingList::class, ['record' => $waitingList->id])
            ->callAction('add_student', data: [
                'account_id' => (string) $existingStudent->id,
            ])
            ->assertHasActionErrors(['account_id']);

        Livewire::test(ViewWaitingList::class, ['record' => $waitingList->id])
            ->callAction('add_student', data: [
                'account_id' => (string) $nonHomeStudent->id,
            ])
            ->assertHasActionErrors(['account_id']);

        $this->assertNotContains($nonHomeStudent->id, $waitingList->fresh()->waitingListAccounts->pluck('account_id'));

        $this->assertDatabaseMissing('training_waiting_list_account', [
            'list_id' => $waitingList->id,
            'account_id' => $nonHomeStudent->id,
        ]);
    }

    public function test_cannot_see_join_date_field_without_permission()
    {
        $waitingList = WaitingList::factory()->create(['department' => 'atc']);
        $accountToAdd = Account::factory()->create();
        $accountToAdd->addState(State::findByCode('DIVISION'));

        $this->panelUser->givePermissionTo('training.waiting-lists.add-accounts.*');

        Livewire::test(ViewWaitingList::class, ['record' => $waitingList->id])
            ->assertSuccessful()
            ->mountAction('add_student')
            ->assertDontSee('Join date');
    }

    public function test_admin_can_add_student_with_or_without_join_date()
    {
        /** @var WaitingList $waitingList */
        $waitingList = WaitingList::factory()->create(['department' => 'atc']);
        $accountWithJoinDate = Account::factory()->create();
        $accountWithJoinDate->addState(State::findByCode('DIVISION'));
        $accountWithoutJoinDate = Account::factory()->create();
        $accountWithoutJoinDate->addState(State::findByCode('DIVISION'));

        $this->panelUser->givePermissionTo('training.waiting-lists.add-accounts.*');
        $this->panelUser->givePermissionTo('training.waiting-lists.add-accounts-admin.*');

        Livewire::test(ViewWaitingList::class, ['record' => $waitingList->id])
            ->callAction('add_student', data: [
                'account_id' => (string) $accountWithJoinDate->id,
                'join_date' => '2020-01-01',
            ])
            ->callAction('add_student', data: [
                'account_id' => (string) $accountWithoutJoinDate->id,
            ]);

        $this->assertTrue($waitingList->includesAccount($accountWithJoinDate->id));
        $this->assertTrue($waitingList->includesAccount($accountWithoutJoinDate->id));

        $this->assertDatabaseHas('training_waiting_list_account', [
            'list_id' => $waitingList->id,
            'account_id' => $accountWithJoinDate->id,
            'created_at' => '2020-01-01 00:00:00',
        ]);

        $this->assertDatabaseHas('training_waiting_list_account', [
            'list_id' => $waitingList->id,
            'account_id' => $accountWithoutJoinDate->id,
            'created_at' => $this->knownDate,
        ]);
    }

    public function test_admin_cannot_add_student_with_epoch_join_date()
    {
        /** @var WaitingList $waitingList */
        $waitingList = WaitingList::factory()->create(['department' => 'atc']);
        $accountToAdd = Account::factory()->create();
        $accountToAdd->addState(State::findByCode('DIVISION'));

        $this->panelUser->givePermissionTo('training.waiting-lists.add-accounts.*');
        $this->panelUser->givePermissionTo('training.waiting-lists.add-accounts-admin.*');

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

    public function test_admin_can_add_manual_flag_with_or_without_linked_endorsement()
    {
        $waitingList = WaitingList::factory()->create(['department' => 'atc']);
        $positionGroup = factory(PositionGroup::class)->create();

        $this->panelUser->givePermissionTo('training.waiting-lists.add-flags.*');

        Livewire::test(ViewWaitingList::class, ['record' => $waitingList->id])
            ->callAction('add_flag', data: [
                'name' => 'My Test Flag',
            ])
            ->assertHasNoActionErrors()
            ->callAction('add_flag', data: [
                'name' => 'My Linked Flag',
                'position_group_id' => $positionGroup->id,
            ])
            ->assertHasNoActionErrors();

        $this->assertDatabaseHas('training_waiting_list_flags', [
            'list_id' => $waitingList->id,
            'name' => 'My Test Flag',
            'position_group_id' => null,
        ]);

        $this->assertDatabaseHas('training_waiting_list_flags', [
            'list_id' => $waitingList->id,
            'name' => 'My Linked Flag',
            'position_group_id' => $positionGroup->id,
        ]);
    }

    public function test_admin_cant_add_duplicate_named_flag_in_list()
    {
        $waitingList = WaitingList::factory()->create(['department' => 'atc']);

        $this->panelUser->givePermissionTo('training.waiting-lists.add-flags.*');

        $flag = WaitingListFlag::factory()->create([
            'list_id' => $waitingList->id,
            'name' => 'test',
        ]);
        $waitingList->addFlag($flag);

        Livewire::test(ViewWaitingList::class, ['record' => $waitingList->fresh()->id])
            ->callAction('add_flag', data: [
                'name' => 'test',
            ])
            ->assertHasActionErrors(['name']);
    }

    public function test_view_only_user_can_view_but_not_edit_or_remove_account_in_waiting_list()
    {
        /** @var WaitingList $waitingList */
        $waitingList = WaitingList::factory()->create(['department' => 'atc']);
        $account = Account::factory()->create();
        $account->addState(State::findByCode('DIVISION'));
        $waitingListAccount = $waitingList->addToWaitingList($account, $this->panelUser);

        Livewire::test(AccountsRelationManager::class, ['ownerRecord' => $waitingList->refresh(), 'pageClass' => ViewWaitingList::class])
            ->assertCanSeeTableRecords([$waitingListAccount])
            ->assertTableActionVisible('view', record: $waitingListAccount)
            ->assertTableActionHidden('edit', record: $waitingListAccount)
            ->assertTableActionHidden('detachWithReason', record: $waitingListAccount);
    }

    public function test_notes_can_be_added_to_waiting_list_account()
    {
        $waitingList = WaitingList::factory()->create(['department' => 'atc']);
        $account = Account::factory()->create();
        $account->addState(State::findByCode('DIVISION'));
        $waitingList->addToWaitingList($account, $this->panelUser);

        $this->panelUser->givePermissionTo('training.waiting-lists.update-accounts.*');

        Livewire::test(AccountsRelationManager::class, ['ownerRecord' => $waitingList->refresh(), 'pageClass' => ViewWaitingList::class])
            ->assertCanSeeTableRecords([$waitingList->waitingListAccounts->first()])
            ->assertTableActionVisible('edit', record: $waitingList->waitingListAccounts->first())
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

    public function test_can_modify_manual_flag_to_true_and_back_to_false()
    {
        /** @var WaitingList $waitingList */
        $waitingList = WaitingList::factory()->create(['department' => 'atc']);
        $account = Account::factory()->create();
        $account->addState(State::findByCode('DIVISION'));
        $manualFlag = WaitingListFlag::factory()->create([
            'list_id' => $waitingList->id,
            'name' => 'Test Manual Flag',
        ]);
        $waitingList->addToWaitingList($account, $this->panelUser);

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

    public function test_account_can_be_removed_with_standard_or_other_reason()
    {
        $waitingList = WaitingList::factory()->create(['department' => 'atc']);
        $requestAccount = Account::factory()->create();
        $requestAccount->addState(State::findByCode('DIVISION'));
        $otherAccount = Account::factory()->create();
        $otherAccount->addState(State::findByCode('DIVISION'));
        $requestWaitingListAccount = $waitingList->addToWaitingList($requestAccount, $this->panelUser);
        $otherWaitingListAccount = $waitingList->addToWaitingList($otherAccount, $this->panelUser);

        $this->panelUser->givePermissionTo('training.waiting-lists.remove-accounts.*');

        $requestType = WaitingList\RemovalReason::Request->value;
        $otherType = WaitingList\RemovalReason::Other->value;
        $otherReason = 'for testing';

        Livewire::test(AccountsRelationManager::class, ['ownerRecord' => $waitingList->refresh(), 'pageClass' => ViewWaitingList::class])
            ->assertCanSeeTableRecords([$requestWaitingListAccount, $otherWaitingListAccount])
            ->assertTableActionVisible('detachWithReason', record: $requestWaitingListAccount)
            ->mountTableAction('detachWithReason', record: $requestWaitingListAccount)
            ->setTableActionData(['reason_type' => $requestType])
            ->callMountedTableAction()
            ->assertHasNoTableActionErrors()
            ->mountTableAction('detachWithReason', record: $otherWaitingListAccount)
            ->setTableActionData(['reason_type' => $otherType, 'custom_reason' => $otherReason])
            ->callMountedTableAction()
            ->assertHasNoTableActionErrors();

        $this->assertDatabaseHas('training_waiting_list_account', [
            'list_id' => $waitingList->id,
            'account_id' => $requestAccount->id,
            'deleted_at' => now(),
            'removed_by' => $this->panelUser->id,
            'removal_type' => $requestType,
        ]);

        $this->assertDatabaseHas('training_waiting_list_account', [
            'list_id' => $waitingList->id,
            'account_id' => $otherAccount->id,
            'deleted_at' => now(),
            'removed_by' => $this->panelUser->id,
            'removal_type' => $otherType,
            'removal_comment' => $otherReason,
        ]);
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

    public function test_delete_atc_permission_only_allows_deleting_atc_waiting_lists()
    {
        $userWithPermission = Account::factory()->create();
        $atcWaitingList = WaitingList::factory()->create(['department' => 'atc']);
        $pilotWaitingList = WaitingList::factory()->create(['department' => 'pilot']);

        $userWithPermission->givePermissionTo('training.waiting-lists.access');
        $userWithPermission->givePermissionTo('training.waiting-lists.view.atc');
        // Allows the pilot list page to render, so the missing delete action is meaningful.
        $userWithPermission->givePermissionTo('training.waiting-lists.view.pilot');
        $userWithPermission->givePermissionTo('training.waiting-lists.admin.atc');
        $userWithPermission->givePermissionTo('training.waiting-lists.delete.atc');

        Livewire::actingAs($userWithPermission)->test(ViewWaitingList::class, ['record' => $atcWaitingList->id])
            ->assertSee('Delete Waiting List');

        Livewire::actingAs($userWithPermission)->test(ViewWaitingList::class, ['record' => $pilotWaitingList->id])
            ->assertSuccessful()
            ->assertDontSee('Delete Waiting List');
    }
}
