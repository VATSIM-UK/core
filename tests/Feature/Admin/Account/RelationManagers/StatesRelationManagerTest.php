<?php

namespace Tests\Feature\Admin\Account\RelationManagers;

use App\Filament\Admin\Resources\Accounts\Pages\ViewAccount;
use App\Filament\Admin\Resources\Accounts\RelationManagers\StatesRelationManager;
use App\Models\Mship\State;
use Livewire\Livewire;
use Tests\Feature\Admin\BaseAdminTestCase;

class StatesRelationManagerTest extends BaseAdminTestCase
{
    public function test_it_renders_with_active_and_ended_states()
    {
        $this->actingAsSuperUser();

        $visiting = State::findByCode('VISITING');
        $this->privacc->addState($visiting);
        $this->privacc->removeState($visiting->fresh());
        $this->privacc->addState(State::findByCode('INTERNATIONAL'));

        $account = $this->privacc->fresh();
        $this->assertDatabaseHas('mship_account_state', ['account_id' => $account->id, 'state_id' => $visiting->id, ['end_at', '!=', null]]);
        $this->assertDatabaseHas('mship_account_state', ['account_id' => $account->id, 'end_at' => null]);

        Livewire::test(StatesRelationManager::class, [
            'ownerRecord' => $account,
            'pageClass' => ViewAccount::class,
        ])->assertSuccessful();
    }
}
