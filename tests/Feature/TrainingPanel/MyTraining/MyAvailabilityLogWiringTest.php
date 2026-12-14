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

class MyAvailabilityLogWiringTest extends BaseTrainingPanelTestCase
{
    protected Account $studentAccount;

    protected Member $studentMember;

    protected TrainingPlace $place;

    protected function setUp(): void
    {
        parent::setUp();

        $this->travelTo(Carbon::create(2026, 5, 13, 12, 0, 0));

        $this->studentAccount = Account::factory()->create();
        $this->studentMember = Member::factory()->forAccount($this->studentAccount)->create();
        $this->studentAccount->givePermissionTo('training.access');

        $this->place = TrainingPlace::factory()->createQuietly([
            'account_id' => $this->studentAccount->id,
        ]);
    }

    /**
     * A run of $count consecutive 15-minute cell keys starting at $from.
     *
     * @return array<int, string>
     */
    private function cells(string $date, string $from, int $count): array
    {
        $out = [];
        $start = Carbon::parse("{$date} {$from}", 'UTC');
        for ($i = 0; $i < $count; $i++) {
            $out[] = $start->copy()->addMinutes(15 * $i)->format('Y-m-d H:i');
        }

        return $out;
    }

    #[Test]
    public function editing_availability_writes_an_edited_version(): void
    {
        $date = now()->addDay()->toDateString();

        Availability::factory()->forAccount($this->studentAccount->id)->onDate($date)->timeRange('18:00:00', '21:00:00')->create();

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
            ->set('data.availability', $this->cells($date, '17:00', 16))
            ->call('save');

        $edited = AvailabilityLogEntry::where('training_place_id', $this->place->id)
            ->where('event', 'edited')
            ->sole();

        $this->assertNotNull($added->fresh()->superseded_at, 'Editing must supersede the previous version.');
        $this->assertSame("{$date} 17:00:00", $edited->slot_from->format('Y-m-d H:i:s'));
        $this->assertSame("{$date} 21:00:00", $edited->slot_to->format('Y-m-d H:i:s'));
        $this->assertSame(
            '17:00:00',
            Availability::where('account_id', $this->studentAccount->id)->whereDate('starts_at', $date)->sole()->starts_at->format('H:i:s'),
            'The stored row must keep the earlier start.',
        );
        $this->assertSame(
            $added->fresh()->superseded_at->format('Y-m-d H:i:s'),
            $edited->created_at->format('Y-m-d H:i:s'),
            'Shared timestamp invariant broken.',
        );
    }

    #[Test]
    public function erasing_a_saved_slot_writes_a_removed_event(): void
    {
        $date = now()->addDay()->toDateString();

        Availability::factory()->forAccount($this->studentAccount->id)->onDate($date)->timeRange('18:00:00', '21:00:00')->create();

        $current = AvailabilityLogEntry::factory()->create([
            'training_place_id' => $this->place->id,
            'event' => 'added',
            'slot_from' => "{$date} 18:00:00",
            'slot_to' => "{$date} 21:00:00",
            'created_at' => now()->subDay(),
            'superseded_at' => null,
        ]);

        Livewire::actingAs($this->studentAccount)
            ->test(MyAvailability::class)
            ->set('data.availability', [])
            ->call('save');

        $this->assertSame(0, Availability::where('account_id', $this->studentAccount->id)->count());
        $this->assertNotNull($current->fresh()->superseded_at);
        $this->assertSame(1, AvailabilityLogEntry::where('training_place_id', $this->place->id)->count());
    }
}
