<?php

namespace Tests\Unit\Command;

use App\Models\Cts\Member;
use App\Models\Cts\PracticalResult;
use App\Models\Mship\Account;
use App\Models\Mship\State;
use App\Models\Roster;
use Illuminate\Support\Facades\Artisan;
use Tests\TestCase;

class AddNewS1ToRosterCommandTest extends TestCase
{
    private function accountWithRecentS1Pass(int $id, string $state): Account
    {
        $account = Account::factory()->create(['id' => $id]);
        $account->addState(State::findByCode($state));

        $ctsMember = Member::Factory()->create(['cid' => $account->id]);
        PracticalResult::factory()->create(['student_id' => $ctsMember->id, 'result' => PracticalResult::PASSED, 'exam' => 'OBS', 'date' => now()->subDays(1)]);

        return $account;
    }

    public function test_adds_home_members_with_recent_s1_exams_to_the_roster()
    {
        $homeMember = $this->accountWithRecentS1Pass(1111111, 'DIVISION');

        $alreadyOnRoster = $this->accountWithRecentS1Pass(1111112, 'DIVISION');
        Roster::create(['account_id' => $alreadyOnRoster->id]);

        $visitor = $this->accountWithRecentS1Pass(1111113, 'VISITING');

        Artisan::call('roster:check-new-s1-exams');

        $this->assertDatabaseHas('roster', [
            'account_id' => $homeMember->id,
        ]);

        $this->assertDatabaseHas('roster', [
            'account_id' => $alreadyOnRoster->id,
        ]);

        $this->assertDatabaseMissing('roster', [
            'account_id' => $visitor->id,
        ]);
    }
}
