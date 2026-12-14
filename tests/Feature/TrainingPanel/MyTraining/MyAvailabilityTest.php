<?php

namespace Tests\Feature\TrainingPanel\MyTraining;

use App\Filament\Training\Pages\MyTraining\MyAvailability;
use App\Models\Cts\Member;
use App\Models\Cts\Position;
use App\Models\Cts\PositionValidation;
use App\Models\Mship\Account;
use App\Models\Training\Availability;
use App\Models\Training\TrainingPlace\TrainingPlace;
use Carbon\Carbon;
use Livewire\Livewire;
use PHPUnit\Framework\Attributes\Test;
use Tests\Feature\TrainingPanel\BaseTrainingPanelTestCase;

class MyAvailabilityTest extends BaseTrainingPanelTestCase
{
    protected Account $studentAccount;

    protected Member $studentMember;

    protected function setUp(): void
    {
        parent::setUp();

        $this->travelTo(Carbon::create(2026, 5, 13, 12, 0, 0));

        $this->studentAccount = Account::factory()->create();
        $this->studentMember = Member::factory()->recycle($this->studentAccount)->create([
            'cid' => $this->studentAccount->id,
        ]);

        $this->studentAccount->givePermissionTo('training.access');

        TrainingPlace::factory()->createQuietly([
            'account_id' => $this->studentAccount->id,
        ]);
    }

    #[Test]
    public function it_does_not_load_without_training_access(): void
    {
        $noAccessAccount = Account::factory()->create();
        Member::factory()->recycle($noAccessAccount)->create(['cid' => $noAccessAccount->id]);

        $this->actingAs($noAccessAccount)
            ->get('/training/my-training/availability')
            ->assertNotFound();
    }

    #[Test]
    public function it_does_not_load_with_training_access_but_no_training_place(): void
    {
        $accountWithPermission = Account::factory()->create();
        Member::factory()->recycle($accountWithPermission)->create(['cid' => $accountWithPermission->id]);
        $accountWithPermission->givePermissionTo('training.access');

        $this->actingAs($accountWithPermission)
            ->get('/training/my-training/availability')
            ->assertForbidden();
    }

    #[Test]
    public function it_loads_with_training_access_and_pilot_position_validation_but_no_training_place(): void
    {
        $accountWithValidation = Account::factory()->create();
        $member = Member::factory()->recycle($accountWithValidation)->create(['cid' => $accountWithValidation->id]);
        $accountWithValidation->givePermissionTo('training.access');

        $pilotPosition = Position::factory()->create([
            'callsign' => 'P1_PPL(A)',
        ]);

        PositionValidation::factory()->create([
            'member_id' => $member->id,
            'position_id' => $pilotPosition->id,
        ]);

        $this->actingAs($accountWithValidation)
            ->get('/training/my-training/availability')
            ->assertSuccessful();
    }

    #[Test]
    public function it_does_not_load_with_training_access_and_non_pilot_position_validation_only(): void
    {
        $accountWithNonPilot = Account::factory()->create();
        $member = Member::factory()->recycle($accountWithNonPilot)->create(['cid' => $accountWithNonPilot->id]);
        $accountWithNonPilot->givePermissionTo('training.access');

        $atcPosition = Position::factory()->create([
            'callsign' => 'EGKK_APP',
        ]);

        PositionValidation::factory()->create([
            'member_id' => $member->id,
            'position_id' => $atcPosition->id,
        ]);

        $this->actingAs($accountWithNonPilot)
            ->get('/training/my-training/availability')
            ->assertForbidden();
    }

    #[Test]
    public function it_seeds_the_current_week_with_saved_slots(): void
    {
        $tomorrow = now()->addDay()->toDateString();
        Availability::factory()->forAccount($this->studentAccount->id)->onDate($tomorrow)->timeRange('18:00:00', '21:00:00')->create();

        $component = Livewire::actingAs($this->studentAccount)->test(MyAvailability::class)->assertSuccessful();

        $seeded = $component->get('data.availability');
        $this->assertCount(12, $seeded);
        $this->assertContains("{$tomorrow} 18:00", $seeded);
        $this->assertContains("{$tomorrow} 20:45", $seeded);
    }

    #[Test]
    public function it_seeds_only_its_own_members_slots_for_the_opened_week(): void
    {
        $other = Account::factory()->create();
        Member::factory()->recycle($other)->create(['cid' => $other->id]);
        Availability::factory()->forAccount($other->id)->onDate(now()->addDay()->toDateString())->timeRange('18:00:00', '21:00:00')->create();

        // The member's own slot in a week the page has not opened.
        Availability::factory()->forAccount($this->studentAccount->id)->onDate(now()->addWeeks(3)->toDateString())->timeRange('18:00:00', '21:00:00')->create();

        $component = Livewire::actingAs($this->studentAccount)->test(MyAvailability::class)->assertSuccessful();

        $this->assertSame([], $component->get('data.availability'));
    }

    #[Test]
    public function it_renders_the_calendar_by_default_and_the_form_when_toggled(): void
    {
        $tomorrow = now()->addDay()->toDateString();

        Livewire::actingAs($this->studentAccount)
            ->test(MyAvailability::class)
            ->assertSuccessful()
            ->assertSeeHtml("data-slot=\"{$tomorrow} 06:00\"")
            ->assertSeeHtml("data-slot=\"{$tomorrow} 23:45\"")
            ->assertSeeHtml('Show overnight')
            ->assertSeeHtml('data-overnight="0"')
            ->assertDontSeeHtml('data-slot="2026-05-18 06:00"')
            ->assertSee('Outside the window')
            ->assertSee('All changes saved')
            ->assertDontSee('Date(s)')
            ->assertDontSee('No availability added yet')
            ->set('mode', 'form')
            ->assertSee('Date(s)')
            ->assertSee('Change default times')
            ->assertSee('No availability added yet')
            ->assertDontSee('All changes saved');
    }

    #[Test]
    public function it_opens_overnight_when_a_saved_slot_starts_before_the_window(): void
    {
        $tomorrow = now()->addDay()->toDateString();
        Availability::factory()->forAccount($this->studentAccount->id)->onDate($tomorrow)->timeRange('06:00:00', '09:00:00')->create();

        $component = Livewire::actingAs($this->studentAccount)->test(MyAvailability::class)->assertSuccessful();

        $component->assertSeeHtml('data-overnight="1"');
        $this->assertTrue($component->instance()->hasOvernightSlots());
    }

    #[Test]
    public function it_opens_overnight_when_a_saved_slot_runs_past_the_window(): void
    {
        $tomorrow = now()->addDay()->toDateString();
        Availability::factory()->forAccount($this->studentAccount->id)->onDate($tomorrow)->timeRange('20:00:00', '22:30:00')->create();

        $component = Livewire::actingAs($this->studentAccount)->test(MyAvailability::class)->assertSuccessful();

        $component->assertSeeHtml('data-overnight="1"');
        $this->assertTrue($component->instance()->hasOvernightSlots());
    }

    #[Test]
    public function it_hides_a_saved_row_that_cannot_be_reproduced_on_the_grid(): void
    {
        $tomorrow = now()->addDay()->toDateString();
        Availability::factory()->forAccount($this->studentAccount->id)->onDate($tomorrow)->timeRange('18:05:00', '21:00:00')->create();

        $component = Livewire::actingAs($this->studentAccount)->test(MyAvailability::class)->assertSuccessful();

        $this->assertSame([], $component->get('data.availability'));
        $this->assertContains("{$tomorrow} 18:00", $component->instance()->lockedCells());
    }

    #[Test]
    public function it_stops_forward_navigation_at_the_future_window_and_locks_days_beyond_it(): void
    {
        $component = Livewire::actingAs($this->studentAccount)->test(MyAvailability::class);

        $this->assertSame(4, $component->instance()->maxWeekOffset());

        $component->call('nextWeek')->call('nextWeek')->call('nextWeek')->call('nextWeek')
            ->assertSet('weekOffset', 4)
            ->assertSeeHtml('title="Outside the window"');

        preg_match('/<div data-slot="2026-06-14 18:00"[^>]*>/', $component->html(), $matches);

        $this->assertNotEmpty($matches, 'The beyond-window cell should render.');
        $this->assertStringNotContainsString('cursor-pointer', $matches[0]);

        $component->call('nextWeek')
            ->assertSet('weekOffset', 4);
    }
}
