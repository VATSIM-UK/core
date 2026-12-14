<?php

namespace Tests\Feature\TrainingPanel\WaitingLists\Pages;

use App\Filament\Training\Resources\WaitingLists\RelationManagers\AccountsRelationManager;
use App\Models\Cts\Member;
use App\Models\Mship\Account;
use App\Models\Training\TrainingPosition\TrainingPosition;
use App\Models\Training\WaitingList;
use App\Models\Training\WaitingList\WaitingListAccount;
use Filament\Resources\Pages\ViewRecord;
use Livewire\Livewire;
use PHPUnit\Framework\Attributes\Test;
use Tests\Feature\TrainingPanel\BaseTrainingPanelTestCase;

class TrainableSelectionTest extends BaseTrainingPanelTestCase
{
    #[Test]
    public function it_selects_a_trainable_by_default_only_when_exactly_one_is_linked(): void
    {
        $onlyPosition = TrainingPosition::factory()->create();
        $singleList = WaitingList::factory()->create();
        $singleList->trainingPositions()->attach($onlyPosition);
        $singleListAccount = $this->addStudentToWaitingList($singleList);

        $multipleList = WaitingList::factory()->create();
        $multipleList->trainingPositions()->attach(TrainingPosition::factory()->count(2)->create());
        $multipleListAccount = $this->addStudentToWaitingList($multipleList);

        foreach (['offerTrainingPlace', 'manualSetupTrainingPlace'] as $action) {
            Livewire::actingAs($this->privacc)
                ->test(AccountsRelationManager::class, [
                    'ownerRecord' => $singleList,
                    'pageClass' => ViewRecord::class,
                ])
                ->mountTableAction($action, $singleListAccount)
                ->assertTableActionDataSet([
                    'trainable' => TrainingPosition::class.'|'.$onlyPosition->id,
                ]);

            Livewire::actingAs($this->privacc)
                ->test(AccountsRelationManager::class, [
                    'ownerRecord' => $multipleList,
                    'pageClass' => ViewRecord::class,
                ])
                ->mountTableAction($action, $multipleListAccount)
                ->assertTableActionDataSet([
                    'trainable' => null,
                ]);
        }
    }

    private function addStudentToWaitingList(WaitingList $waitingList): WaitingListAccount
    {
        $student = Account::factory()->create();
        Member::factory()->create(['cid' => $student->id]);

        return $waitingList->addToWaitingList($student, $this->privacc);
    }
}
