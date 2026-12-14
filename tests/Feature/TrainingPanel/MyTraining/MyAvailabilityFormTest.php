<?php

namespace Tests\Feature\TrainingPanel\MyTraining;

use App\Filament\Training\Pages\MyTraining\MyAvailability;
use App\Models\Cts\Member;
use App\Models\Mship\Account;
use App\Models\Training\Availability;
use App\Models\Training\TrainingPlace\AvailabilityLogEntry;
use App\Models\Training\TrainingPlace\TrainingPlace;
use Carbon\Carbon;
use Livewire\Livewire;
use PHPUnit\Framework\Attributes\Test;
use Tests\Feature\TrainingPanel\BaseTrainingPanelTestCase;

class MyAvailabilityFormTest extends BaseTrainingPanelTestCase
{
    protected Account $studentAccount;

    protected Member $studentMember;

    protected TrainingPlace $place;

    protected function setUp(): void
    {
        parent::setUp();

        $this->travelTo(Carbon::create(2026, 5, 10, 12, 0, 0));

        $this->studentAccount = Account::factory()->create();
        $this->studentMember = Member::factory()->recycle($this->studentAccount)->create([
            'cid' => $this->studentAccount->id,
        ]);

        $this->studentAccount->givePermissionTo('training.access');

        $this->place = TrainingPlace::factory()->createQuietly([
            'account_id' => $this->studentAccount->id,
        ]);
    }

    #[Test]
    public function it_only_shows_future_availability_for_the_authenticated_member(): void
    {
        Availability::factory()->forAccount($this->studentAccount->id)->onDate(now()->subDay()->toDateString())->timeRange('19:00:00', '21:00:00')->create();

        Availability::factory()->forAccount($this->studentAccount->id)->onDate(now()->toDateString())->timeRange('09:00:00', '11:00:00')->create();

        Availability::factory()->forAccount($this->studentAccount->id)->onDate(now()->addDay()->toDateString())->timeRange('19:00:00', '21:00:00')->create();

        $otherAccount = Account::factory()->create();
        Member::factory()->recycle($otherAccount)->create(['cid' => $otherAccount->id]);

        Availability::factory()->forAccount($otherAccount->id)->onDate(now()->addDays(2)->toDateString())->timeRange('19:30:00', '21:30:00')->create();

        $component = Livewire::actingAs($this->studentAccount)
            ->test(MyAvailability::class)
            ->set('mode', 'form')
            ->assertSuccessful();

        $records = $component->instance()->getTable()->getRecords();

        $this->assertCount(1, $records);
        $this->assertEquals(now()->addDay()->toDateString(), $records->first()->starts_at->toDateString());
    }

    #[Test]
    public function it_adds_a_single_availability_slot_and_logs_it_to_every_active_training_place(): void
    {
        $secondPlace = TrainingPlace::factory()->createQuietly([
            'account_id' => $this->studentAccount->id,
        ]);

        $tomorrow = now()->addDay()->toDateString();

        Livewire::actingAs($this->studentAccount)
            ->test(MyAvailability::class)
            ->set('mode', 'form')
            ->set('slotData.date_range', ['start' => $tomorrow, 'end' => $tomorrow])
            ->set('slotData.from', '18:00')
            ->set('slotData.to', '21:00')
            ->call('create');

        $availability = Availability::where('account_id', $this->studentAccount->id)->sole();

        $this->assertEquals("{$tomorrow} 18:00:00", $availability->getRawOriginal('starts_at'));
        $this->assertEquals("{$tomorrow} 21:00:00", $availability->getRawOriginal('ends_at'));

        $entry = AvailabilityLogEntry::where('training_place_id', $this->place->id)->sole();

        $this->assertSame('added', $entry->event->value);
        $this->assertSame("{$tomorrow} 18:00:00", $entry->slot_from->format('Y-m-d H:i:s'));
        $this->assertSame("{$tomorrow} 21:00:00", $entry->slot_to->format('Y-m-d H:i:s'));
        $this->assertNull($entry->superseded_at);

        $this->assertSame(2, AvailabilityLogEntry::where('slot_from', "{$tomorrow} 18:00:00")->count());
        $this->assertSame(1, AvailabilityLogEntry::where('training_place_id', $secondPlace->id)->count());
    }

    #[Test]
    public function it_shows_notification_when_slot_is_shorter_than_minimum_duration(): void
    {
        $tomorrow = now()->addDay()->toDateString();

        Livewire::actingAs($this->studentAccount)
            ->test(MyAvailability::class)
            ->set('mode', 'form')
            ->set('slotData.date_range', ['start' => $tomorrow, 'end' => $tomorrow])
            ->set('slotData.from', '18:00')
            ->set('slotData.to', '18:30')
            ->call('create')
            ->assertNotified();

        $this->assertCount(0, Availability::where('account_id', $this->studentAccount->id)->get());
    }

    #[Test]
    public function it_adds_multiple_slots_across_a_date_range(): void
    {
        $start = now()->addDay()->toDateString();
        $end = now()->addDays(5)->toDateString();

        Livewire::actingAs($this->studentAccount)
            ->test(MyAvailability::class)
            ->set('mode', 'form')
            ->set('slotData.date_range', ['start' => $start, 'end' => $end])
            ->set('slotData.from', '18:00')
            ->set('slotData.to', '21:00')
            ->call('create');

        $this->assertCount(5, Availability::where('account_id', $this->studentAccount->id)->get());
    }

    #[Test]
    public function it_merges_a_new_slot_that_overlaps_an_existing_one_and_logs_a_merged_version(): void
    {
        $date = now()->addDay()->toDateString();

        Availability::factory()->forAccount($this->studentAccount->id)->onDate($date)->timeRange('18:00:00', '20:00:00')->create();

        $added = AvailabilityLogEntry::factory()->create([
            'training_place_id' => $this->place->id,
            'event' => 'added',
            'slot_from' => "{$date} 18:00:00",
            'slot_to' => "{$date} 20:00:00",
            'created_at' => now()->subDay(),
            'superseded_at' => null,
        ]);

        Livewire::actingAs($this->studentAccount)
            ->test(MyAvailability::class)
            ->set('mode', 'form')
            ->set('slotData.date_range', ['start' => $date, 'end' => $date])
            ->set('slotData.from', '19:00')
            ->set('slotData.to', '21:00')
            ->call('create');

        $slots = Availability::where('account_id', $this->studentAccount->id)->get();

        $this->assertCount(1, $slots, 'Should have merged into one slot, not created a second');
        $this->assertEquals("{$date} 18:00:00", $slots->first()->getRawOriginal('starts_at'));
        $this->assertEquals("{$date} 21:00:00", $slots->first()->getRawOriginal('ends_at'));

        $merged = AvailabilityLogEntry::where('training_place_id', $this->place->id)
            ->where('event', 'merged')
            ->sole();

        $this->assertNotNull($added->fresh()->superseded_at);
        $this->assertSame("{$date} 18:00:00", $merged->slot_from->format('Y-m-d H:i:s'));
        $this->assertSame("{$date} 21:00:00", $merged->slot_to->format('Y-m-d H:i:s'));
        $this->assertSame(
            $added->fresh()->superseded_at->format('Y-m-d H:i:s'),
            $merged->created_at->format('Y-m-d H:i:s'),
            'Shared timestamp invariant broken.',
        );
    }

    #[Test]
    public function it_merges_overlapping_form_input(): void
    {
        $startsEarlier = now()->addDay()->toDateString();
        $endsLater = now()->addDays(2)->toDateString();
        $contained = now()->addDays(3)->toDateString();
        $bridging = now()->addDays(4)->toDateString();

        Availability::factory()->forAccount($this->studentAccount->id)->onDate($startsEarlier)->timeRange('19:00:00', '21:00:00')->create();
        Availability::factory()->forAccount($this->studentAccount->id)->onDate($endsLater)->timeRange('17:00:00', '19:00:00')->create();
        Availability::factory()->forAccount($this->studentAccount->id)->onDate($contained)->timeRange('17:00:00', '22:00:00')->create();
        foreach ([['17:00:00', '18:30:00'], ['20:00:00', '22:00:00']] as [$from, $to]) {
            Availability::factory()->forAccount($this->studentAccount->id)->onDate($bridging)->timeRange($from, $to)->create();
        }

        $component = Livewire::actingAs($this->studentAccount)
            ->test(MyAvailability::class)
            ->set('mode', 'form');

        $cases = [
            'starts earlier' => [$startsEarlier, '17:00', '20:00', '17:00:00', '21:00:00'],
            'ends later' => [$endsLater, '18:00', '22:00', '17:00:00', '22:00:00'],
            'fully contained' => [$contained, '18:00', '21:00', '17:00:00', '22:00:00'],
            'bridges two slots' => [$bridging, '18:00', '21:00', '17:00:00', '22:00:00'],
        ];

        foreach ($cases as $case => [$date, $from, $to, $expectedStart, $expectedEnd]) {
            $component
                ->set('slotData.date_range', ['start' => $date, 'end' => $date])
                ->set('slotData.from', $from)
                ->set('slotData.to', $to)
                ->call('create');

            $slots = Availability::where('account_id', $this->studentAccount->id)->whereDate('starts_at', $date)->get();

            $this->assertCount(1, $slots, $case);
            $this->assertEquals("{$date} {$expectedStart}", $slots->first()->getRawOriginal('starts_at'), $case);
            $this->assertEquals("{$date} {$expectedEnd}", $slots->first()->getRawOriginal('ends_at'), $case);
        }
    }

    #[Test]
    public function it_does_not_merge_slots_belonging_to_other_members(): void
    {
        $date = now()->addDay()->toDateString();

        $otherAccount = Account::factory()->create();
        $otherMember = Member::factory()->recycle($otherAccount)->create(['cid' => $otherAccount->id]);

        Availability::factory()->forAccount($otherAccount->id)->onDate($date)->timeRange('18:00:00', '20:00:00')->create();

        Livewire::actingAs($this->studentAccount)
            ->test(MyAvailability::class)
            ->set('mode', 'form')
            ->set('slotData.date_range', ['start' => $date, 'end' => $date])
            ->set('slotData.from', '19:00')
            ->set('slotData.to', '21:00')
            ->call('create');

        $this->assertCount(1, Availability::where('account_id', $this->studentAccount->id)->get());
        $this->assertCount(1, Availability::where('account_id', $otherAccount->id)->get());
    }

    #[Test]
    public function it_refuses_adding_a_slot_beyond_the_future_window(): void
    {
        $beyond = now()->addDays(32)->toDateString();

        Livewire::actingAs($this->studentAccount)
            ->test(MyAvailability::class)
            ->set('mode', 'form')
            ->set('slotData.date_range', ['start' => $beyond, 'end' => $beyond])
            ->set('slotData.from', '18:00')
            ->set('slotData.to', '21:00')
            ->call('create')
            ->assertNotified('You can only add availability up to 31 days ahead.');

        $this->assertCount(0, Availability::where('account_id', $this->studentAccount->id)->get());
    }
}
