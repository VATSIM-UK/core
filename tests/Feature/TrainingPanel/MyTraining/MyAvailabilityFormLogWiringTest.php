<?php

declare(strict_types=1);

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

class MyAvailabilityFormLogWiringTest extends BaseTrainingPanelTestCase
{
    protected Account $studentAccount;

    protected Member $studentMember;

    protected TrainingPlace $place;

    protected function setUp(): void
    {
        parent::setUp();

        $this->travelTo(Carbon::create(2026, 5, 10, 12, 0, 0));

        $this->studentAccount = Account::factory()->create();
        $this->studentMember = Member::factory()->forAccount($this->studentAccount)->create();
        $this->studentAccount->givePermissionTo('training.access');

        $this->place = TrainingPlace::factory()->createQuietly([
            'account_id' => $this->studentAccount->id,
        ]);
    }

    #[Test]
    public function editing_availability_writes_an_edited_version(): void
    {
        $date = now()->addDay()->toDateString();

        $slot = Availability::factory()->forAccount($this->studentAccount->id)->onDate($date)->timeRange('18:00:00', '21:00:00')->create();

        $added = AvailabilityLogEntry::factory()->create([
            'training_place_id' => $this->place->id,
            'event' => 'added',
            'slot_from' => "{$date} 18:00:00",
            'slot_to' => "{$date} 21:00:00",
            'created_at' => now()->subDay(),
            'superseded_at' => null,
        ]);

        Livewire::actingAs($this->studentAccount)
            ->test(MyAvailability::class)
            ->set('mode', 'form')
            ->callTableAction('edit', $slot, [
                'date' => $date,
                'from' => '17:00',
                'to' => '20:00',
            ]);

        $edited = AvailabilityLogEntry::where('training_place_id', $this->place->id)
            ->where('event', 'edited')
            ->sole();

        $this->assertNotNull($added->fresh()->superseded_at, 'Editing must supersede the previous version.');
        $this->assertSame("{$date} 17:00:00", $edited->slot_from->format('Y-m-d H:i:s'));
        $this->assertSame("{$date} 20:00:00", $edited->slot_to->format('Y-m-d H:i:s'));
    }

    #[Test]
    public function deleting_and_bulk_deleting_supersede_current_versions_without_removed_events(): void
    {
        $date = now()->addDay()->toDateString();
        $bulkDate = now()->addDays(2)->toDateString();

        $slot = Availability::factory()->forAccount($this->studentAccount->id)->onDate($date)->timeRange('18:00:00', '21:00:00')->create();

        $current = AvailabilityLogEntry::factory()->create([
            'training_place_id' => $this->place->id,
            'event' => 'added',
            'slot_from' => "{$date} 18:00:00",
            'slot_to' => "{$date} 21:00:00",
            'created_at' => now()->subDay(),
            'superseded_at' => null,
        ]);

        $component = Livewire::actingAs($this->studentAccount)
            ->test(MyAvailability::class)
            ->set('mode', 'form')
            ->callTableAction('delete', $slot);

        $this->assertNotNull($current->fresh()->superseded_at);
        $this->assertSame(1, AvailabilityLogEntry::where('training_place_id', $this->place->id)->count());

        $slotA = Availability::factory()->forAccount($this->studentAccount->id)->onDate($bulkDate)->timeRange('18:00:00', '19:00:00')->create();

        $slotB = Availability::factory()->forAccount($this->studentAccount->id)->onDate($bulkDate)->timeRange('20:00:00', '21:00:00')->create();

        $entryA = AvailabilityLogEntry::factory()->create([
            'training_place_id' => $this->place->id,
            'event' => 'added',
            'slot_from' => "{$bulkDate} 18:00:00",
            'slot_to' => "{$bulkDate} 19:00:00",
            'created_at' => now()->subDay(),
            'superseded_at' => null,
        ]);

        $entryB = AvailabilityLogEntry::factory()->create([
            'training_place_id' => $this->place->id,
            'event' => 'added',
            'slot_from' => "{$bulkDate} 20:00:00",
            'slot_to' => "{$bulkDate} 21:00:00",
            'created_at' => now()->subDay(),
            'superseded_at' => null,
        ]);

        $component->callTableBulkAction('delete', [$slotA->id, $slotB->id]);

        $this->assertNotNull($entryA->fresh()->superseded_at);
        $this->assertNotNull($entryB->fresh()->superseded_at);
    }
}
