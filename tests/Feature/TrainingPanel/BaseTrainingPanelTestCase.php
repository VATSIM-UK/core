<?php

namespace Tests\Feature\TrainingPanel;

use App\Models\Cts\Member;
use App\Models\Mship\Account;
use Filament\Facades\Filament;
use Tests\TestCase;

abstract class BaseTrainingPanelTestCase extends TestCase
{
    /**
     * Created lazily on first access (see __get) so tests that never use it skip the inserts.
     */
    protected Account $panelUser;

    protected function setUp(): void
    {
        parent::setUp();

        Filament::setCurrentPanel(
            Filament::getPanel('training')
        );

        // Unset so the first read goes through __get and creates the account on demand.
        unset($this->panelUser);
    }

    public function __get($name)
    {
        if ($name === 'panelUser') {
            return $this->panelUser = $this->makePanelUser();
        }

        return parent::__get($name);
    }

    private function makePanelUser(): Account
    {
        $account = Account::factory()->create();

        Member::factory()->forAccount($account)->create();

        $account->givePermissionTo('training.access');

        return $account;
    }
}
