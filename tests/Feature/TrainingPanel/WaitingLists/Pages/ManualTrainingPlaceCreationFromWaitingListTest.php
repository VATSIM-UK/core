<?php

namespace Tests\Feature\TrainingPanel\WaitingLists\Pages;

use App\Filament\Training\Resources\WaitingLists\RelationManagers\AccountsRelationManager;
use App\Models\Cts\Member;
use App\Models\Mship\Account;
use App\Models\Training\TrainingPosition\TrainingPosition;
use App\Models\Training\WaitingList;
use Filament\Resources\Pages\ViewRecord;
use Livewire\Livewire;
use PHPUnit\Framework\Attributes\Test;
use Tests\Feature\TrainingPanel\BaseTrainingPanelTestCase;

class ManualTrainingPlaceCreationFromWaitingListTest extends BaseTrainingPanelTestCase
{
    #[Test]
    public function it_can_manual_setup_training_places_with_multiple_linked_positions()
    {
        // Arrange - Create multiple training positions linked to the waiting list
        $ctsPosition1 = \App\Models\Cts\Position::factory()->create(['callsign' => 'EGLL_TWR']);
        $ctsPosition2 = \App\Models\Cts\Position::factory()->create(['callsign' => 'EGLL_APP']);
        $position1 = TrainingPosition::factory()->withCtsPositions([$ctsPosition1->callsign])->create();
        $position2 = TrainingPosition::factory()->withCtsPositions([$ctsPosition2->callsign])->create();

        $waitingList = WaitingList::factory()->create();
        $waitingList->trainingPositions()->attach([$position1->id, $position2->id]);

        $student1 = Account::factory()->create();
        $student2 = Account::factory()->create();
        Member::factory()->create(['cid' => $student1->id]);
        Member::factory()->create(['cid' => $student2->id]);

        $waitingListAccount1 = $waitingList->addToWaitingList($student1, $this->privacc);
        $waitingListAccount2 = $waitingList->addToWaitingList($student2, $this->privacc);

        // Act - Offer first position to first student
        Livewire::actingAs($this->privacc)
            ->test(AccountsRelationManager::class, [
                'ownerRecord' => $waitingList,
                'pageClass' => ViewRecord::class,
            ])
            ->assertSuccessful()
            ->callTableAction('manualSetupTrainingPlace', $waitingListAccount1, [
                'trainable' => TrainingPosition::class.'|'.$position1->id,
            ])
            ->assertHasNoTableActionErrors()
            ->assertNotified();

        // Act - Offer second position to second student
        Livewire::actingAs($this->privacc)
            ->test(AccountsRelationManager::class, [
                'ownerRecord' => $waitingList,
                'pageClass' => ViewRecord::class,
            ])
            ->callTableAction('manualSetupTrainingPlace', $waitingListAccount2, [
                'trainable' => TrainingPosition::class.'|'.$position2->id,
            ])
            ->assertHasNoTableActionErrors()
            ->assertNotified();

        // Assert: Both training places should be created with correct positions
        $this->assertDatabaseHas('training_places', [
            'waiting_list_account_id' => $waitingListAccount1->id,
            'trainable_type' => TrainingPosition::class,
            'trainable_id' => $position1->id,
        ]);

        $this->assertDatabaseHas('training_places', [
            'waiting_list_account_id' => $waitingListAccount2->id,
            'trainable_type' => TrainingPosition::class,
            'trainable_id' => $position2->id,
        ]);

        // Assert: Users should be removed from waiting list (soft deleted)
        $this->assertNotNull($waitingListAccount1->fresh()->deleted_at);
        $this->assertNotNull($waitingListAccount2->fresh()->deleted_at);
    }

    #[Test]
    public function it_requires_trainable_to_be_selected()
    {
        // Arrange
        $trainingPosition = TrainingPosition::factory()->create();
        $waitingList = WaitingList::factory()->create();
        $waitingList->trainingPositions()->attach($trainingPosition);

        $student = Account::factory()->create();
        Member::factory()->create(['cid' => $student->id]);

        $waitingListAccount = $waitingList->addToWaitingList($student, $this->privacc);

        // Act & Assert
        Livewire::actingAs($this->privacc)
            ->test(AccountsRelationManager::class, [
                'ownerRecord' => $waitingList,
                'pageClass' => ViewRecord::class,
            ])
            ->callTableAction('manualSetupTrainingPlace', $waitingListAccount, [
                'trainable' => null,
            ])
            ->assertHasTableActionErrors(['trainable' => 'required']);
    }

    #[Test]
    public function it_shows_manual_setup_training_place_action_only_with_permission()
    {
        // Arrange
        $waitingList = WaitingList::factory()->create();
        $student = Account::factory()->create();
        Member::factory()->create(['cid' => $student->id]);
        $waitingListAccount = $waitingList->addToWaitingList($student, $this->privacc);

        // User who can view the waiting list (required to mount the relation
        // manager), but who cannot manually set up training places.
        $userWithoutPermission = Account::factory()->create();
        $userWithoutPermission->givePermissionTo('training.waiting-lists.view.atc');

        // Act & Assert - Action should be hidden without permission
        Livewire::actingAs($userWithoutPermission)
            ->test(AccountsRelationManager::class, [
                'ownerRecord' => $waitingList,
                'pageClass' => ViewRecord::class,
            ])
            ->assertTableActionHidden('manualSetupTrainingPlace', $waitingListAccount);

        // Act & Assert - Action should be visible with permission (privacc has all permissions)
        Livewire::actingAs($this->privacc)
            ->test(AccountsRelationManager::class, [
                'ownerRecord' => $waitingList,
                'pageClass' => ViewRecord::class,
            ])
            ->assertTableActionVisible('manualSetupTrainingPlace', $waitingListAccount);
    }
}
