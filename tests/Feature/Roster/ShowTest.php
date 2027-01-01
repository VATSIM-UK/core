<?php

namespace Tests\Feature\Roster;

use App\Livewire\Roster\Show;
use App\Models\Atc\Position;
use App\Models\Mship\Account;
use App\Models\Mship\Qualification;
use App\Models\Mship\State;
use App\Models\Roster;
use Livewire\Livewire;
use Tests\TestCase;

class ShowTest extends TestCase
{
    public function test_shows_position_as_not_controllable_whether_or_not_the_account_is_on_the_roster()
    {
        // S2 qualification for these home members would not make any APP position controllable
        $qualification = Qualification::code('S2')->first();

        $position = Position::factory()->create([
            'callsign' => 'EGKK_APP',
            'type' => Position::TYPE_APPROACH,
        ]);

        $onRoster = Account::factory()->create();
        $onRoster->addState(State::findByCode('DIVISION'));
        $onRoster->addQualification($qualification);

        Roster::create([
            'account_id' => $onRoster->id,
        ]);

        $notOnRoster = Account::factory()->create();
        $notOnRoster->addState(State::findByCode('DIVISION'));
        $notOnRoster->addQualification($qualification);

        foreach ([$onRoster, $notOnRoster] as $account) {
            Livewire::test(Show::class, ['account' => $account])
                ->set('searchTerm', 'EGKK_APP')
                ->call('search')
                ->assertSee("{$account->id} cannot control {$position->callsign}");
        }
    }

    public function test_clears_position_and_can_control_when_new_search()
    {
        $account = Account::factory()->create();
        $qualification = Qualification::code('S2')->first();
        $account->addState(State::findByCode('DIVISION'));
        $account->addQualification($qualification);

        Roster::create([
            'account_id' => $account->id,
        ]);

        $controllablePosition = Position::factory()->create([
            'callsign' => 'EGKK_TWR',
            'type' => Position::TYPE_TOWER,
        ]);

        $uncontrollablePosition = Position::factory()->create([
            'callsign' => 'EGKK_APP',
            'type' => Position::TYPE_APPROACH,
        ]);

        Livewire::test(Show::class, ['account' => $account])
            ->set('searchTerm', 'EGKK_TWR')
            ->call('search')
            ->assertSee("{$account->id} can control {$controllablePosition->callsign}")
            ->set('searchTerm', 'EGKK_APP')
            ->call('search')
            ->assertDontSee("{$account->id} can control {$uncontrollablePosition->callsign}")
            ->set('searchTerm', 'EGKK_DEP')
            ->call('search')
            ->assertNotified('Position cannot be found.')
            ->assertDontSee("{$account->id} can control {$uncontrollablePosition->callsign}")
            ->assertSet('position', null)
            // ensure the positions are cleared from any previous searches
            ->assertSet('positions', null)
            ->assertSet('searchTerm', null);
    }

    public function test_shows_multiple_search_results()
    {
        $account = Account::factory()->create();
        $qualification = Qualification::code('S2')->first();
        $account->addState(State::findByCode('DIVISION'));
        $account->addQualification($qualification);

        Roster::create([
            'account_id' => $account->id,
        ]);

        Position::factory()->create([
            'callsign' => 'EGKK_TWR',
            'type' => Position::TYPE_TOWER,
        ]);

        Position::factory()->create([
            'callsign' => 'EGKK_APP',
            'type' => Position::TYPE_APPROACH,
        ]);

        Livewire::test(Show::class, ['account' => $account])
            ->set('searchTerm', 'EGKK')
            ->call('search')
            ->assertSeeTextInOrder(['EGKK_TWR', 'Can control', 'EGKK_APP', 'Cannot control']);
    }

    public function test_orders_search_results_by_can_control_then_alphabetically()
    {
        $account = Account::factory()->create();
        $qualification = Qualification::code('S2')->first();
        $account->addState(State::findByCode('DIVISION'));
        $account->addQualification($qualification);

        Roster::create([
            'account_id' => $account->id,
        ]);

        Position::factory()->create(['callsign' => 'EGKK_2_TWR', 'type' => Position::TYPE_TOWER]);
        Position::factory()->create(['callsign' => 'EGKK_1_APP', 'type' => Position::TYPE_APPROACH]);
        Position::factory()->create(['callsign' => 'EGKK_1_TWR', 'type' => Position::TYPE_TOWER]);
        Position::factory()->create(['callsign' => 'EGKK_2_APP', 'type' => Position::TYPE_APPROACH]);

        Livewire::test(Show::class, ['account' => $account])
            ->set('searchTerm', 'EGKK')
            ->call('search')
            ->assertSeeTextInOrder([
                'EGKK_1_TWR', 'Can control',
                'EGKK_2_TWR', 'Can control',
                'EGKK_1_APP', 'Cannot control',
                'EGKK_2_APP', 'Cannot control',
            ]);
    }

    public function test_requires_at_least_four_characters_to_search()
    {
        $account = Account::factory()->create();
        $account->addState(State::findByCode('DIVISION'));
        $account->addQualification(Qualification::code('S2')->first());

        Roster::create([
            'account_id' => $account->id,
        ]);

        Position::factory()->create(['callsign' => 'EGKK_TWR', 'type' => Position::TYPE_TOWER]);

        Livewire::test(Show::class, ['account' => $account])
            ->set('searchTerm', 'EGK')
            ->call('search')
            ->assertHasErrors(['searchTerm' => 'min'])
            ->assertSet('positions', null);
    }

    public function test_shows_roster_restriction_only_when_exists()
    {
        $account = Account::factory()->create();
        $qualification = Qualification::code('S2')->first();
        $account->addState(State::findByCode('DIVISION'));
        $account->addQualification($qualification);
        $restrictionNote = $account->addNote(
            \App\Models\Mship\Note\Type::isShortCode('roster')->first(),
            'Test restriction',
            auth()->user()
        );

        Roster::create([
            'account_id' => $account->id,
            'restriction_note_id' => $restrictionNote->id,
        ]);

        Livewire::test(Show::class, ['account' => $account])
            ->assertDontSee('Search')
            ->assertSee('Test restriction');
    }
}
