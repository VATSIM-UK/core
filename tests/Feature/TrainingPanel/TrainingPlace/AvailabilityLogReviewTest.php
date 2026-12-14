<?php

declare(strict_types=1);

namespace Tests\Feature\TrainingPanel\TrainingPlace;

use App\Livewire\Training\AvailabilityLogReview;
use App\Livewire\Training\AvailabilityLogTable;
use App\Models\Training\TrainingPlace\AvailabilityLogEntry;
use App\Models\Training\TrainingPlace\TrainingPlace;
use Livewire\Livewire;
use PHPUnit\Framework\Attributes\Test;
use Tests\Feature\TrainingPanel\BaseTrainingPanelTestCase;

class AvailabilityLogReviewTest extends BaseTrainingPanelTestCase
{
    protected TrainingPlace $place;

    protected function setUp(): void
    {
        parent::setUp();

        $this->panelUser->givePermissionTo('training.training-places.view.*');

        $this->place = TrainingPlace::factory()->createQuietly();
    }

    private function seedChain(): void
    {
        $added = AvailabilityLogEntry::factory()->create([
            'training_place_id' => $this->place->id,
            'event' => 'added',
            'slot_from' => '2026-05-15 18:00:00',
            'slot_to' => '2026-05-15 21:00:00',
            'created_at' => '2026-05-10 09:00:00',
            'superseded_at' => null,
        ]);

        $edited = AvailabilityLogEntry::factory()->create([
            'training_place_id' => $this->place->id,
            'event' => 'edited',
            'slot_from' => '2026-05-15 18:00:00',
            'slot_to' => '2026-05-15 22:00:00',
            'created_at' => '2026-05-11 10:00:00',
            'superseded_at' => null,
        ]);

        $added->update(['superseded_at' => '2026-05-11 10:00:00']);
        $edited->update(['superseded_at' => '2026-05-18 12:00:00']);
    }

    #[Test]
    public function snapshot_reconstructs_the_active_slot_at_each_point_in_time(): void
    {
        $component = Livewire::actingAs($this->panelUser)
            ->test(AvailabilityLogReview::class, ['trainingPlace' => $this->place])
            ->assertSuccessful();

        $component->set('data.asOf', '2026-05-13 12:00');
        $this->assertCount(0, $component->instance()->getTable()->getRecords(), 'An empty log yields an empty snapshot.');

        $this->seedChain();

        $component->set('data.asOf', '2026-05-09 12:00');
        $this->assertCount(0, $component->instance()->getTable()->getRecords(), 'No entries exist before the as-of time.');

        $component->set('data.asOf', '2026-05-10 12:00');
        $records = $component->instance()->getTable()->getRecords();
        $this->assertCount(1, $records);
        $this->assertSame('2026-05-15 21:00:00', $records->first()->slot_to->format('Y-m-d H:i:s'));

        $component->set('data.asOf', '2026-05-11 10:00');
        $records = $component->instance()->getTable()->getRecords();
        $this->assertCount(1, $records, 'At the shared timestamp exactly one version must be active (no double count).');
        $this->assertSame('edited', $records->first()->event->value);

        $component->set('data.asOf', '2026-05-12 12:00');
        $records = $component->instance()->getTable()->getRecords();
        $this->assertCount(1, $records);
        $this->assertSame('2026-05-15 22:00:00', $records->first()->slot_to->format('Y-m-d H:i:s'));

        $component->set('data.asOf', '2026-05-15 19:00');
        $this->assertCount(1, $component->instance()->getTable()->getRecords());

        $component->set('data.asOf', '2026-05-15 23:00');
        $this->assertCount(0, $component->instance()->getTable()->getRecords());

        $component->set('data.asOf', '2026-05-19 12:00');
        $this->assertCount(0, $component->instance()->getTable()->getRecords());
    }

    #[Test]
    public function narrative_table_lists_versions_newest_first_and_marks_the_removed_one(): void
    {
        $this->seedChain();

        $component = Livewire::actingAs($this->panelUser)
            ->test(AvailabilityLogTable::class, ['trainingPlace' => $this->place]);

        $records = $this->tableRecords($component);

        $this->assertSame(['edited', 'added'], $records->pluck('event.value')->all());

        $statuses = $records
            ->mapWithKeys(fn (AvailabilityLogEntry $entry) => [$entry->event->value => $entry]);

        $this->assertSame('Changed', $component->instance()->logEntryStatus($statuses['added']));
        $this->assertSame('Removed', $component->instance()->logEntryStatus($statuses['edited']));
    }

    #[Test]
    public function snapshot_hides_slots_that_have_already_ended_at_the_as_of_time(): void
    {
        AvailabilityLogEntry::factory()->create([
            'training_place_id' => $this->place->id,
            'event' => 'added',
            'slot_from' => '2026-05-15 18:00:00',
            'slot_to' => '2026-05-15 21:00:00',
            'created_at' => '2026-05-14 09:00:00',
            'superseded_at' => null,
        ]);

        $component = Livewire::actingAs($this->panelUser)
            ->test(AvailabilityLogReview::class, ['trainingPlace' => $this->place]);

        $component->set('data.asOf', '2026-05-15 12:00');
        $this->assertCount(1, $component->instance()->getTable()->getRecords(), 'An upcoming slot should be visible.');

        $component->set('data.asOf', '2026-05-15 19:00');
        $this->assertCount(1, $component->instance()->getTable()->getRecords(), 'A slot in progress should be visible.');

        $component->set('data.asOf', '2026-05-15 21:00');
        $this->assertCount(0, $component->instance()->getTable()->getRecords(), 'A slot that has ended should be hidden.');

        $component->set('data.asOf', '2026-05-15 22:00');
        $this->assertCount(0, $component->instance()->getTable()->getRecords(), 'A slot that has ended should be hidden.');
    }

    private function tableRecords($component): \Illuminate\Support\Collection
    {
        $records = $component->instance()->getTable()->getRecords();

        if ($records instanceof \Illuminate\Contracts\Pagination\Paginator) {
            return $records->getCollection();
        }

        return collect($records);
    }
}
