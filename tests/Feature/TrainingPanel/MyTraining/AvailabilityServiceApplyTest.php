<?php

declare(strict_types=1);

namespace Tests\Feature\TrainingPanel\MyTraining;

use App\Models\Cts\Member;
use App\Models\Mship\Account;
use App\Models\Training\Availability;
use App\Models\Training\TrainingPlace\AvailabilityLogEntry;
use App\Models\Training\TrainingPlace\TrainingPlace;
use App\Services\Training\Availability\AvailabilityChange;
use App\Services\Training\Availability\AvailabilityChangeType;
use App\Services\Training\AvailabilityService;
use Carbon\Carbon;
use Illuminate\Support\Facades\Log;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

class AvailabilityServiceApplyTest extends TestCase
{
    protected Account $studentAccount;

    protected Member $studentMember;

    protected TrainingPlace $place;

    protected function setUp(): void
    {
        parent::setUp();

        $this->travelTo(Carbon::create(2026, 5, 13, 12, 0, 0));

        $this->studentAccount = Account::factory()->createQuietly();
        $this->studentMember = Member::factory()->forAccount($this->studentAccount)->create();

        $this->place = TrainingPlace::factory()->createQuietly([
            'account_id' => $this->studentAccount->id,
        ]);
    }

    #[Test]
    public function it_ignores_unchanged_changes_entirely(): void
    {
        $row = Availability::factory()->forAccount($this->studentAccount->id)->onDate('2026-05-11')->timeRange('18:00:00', '21:00:00')->create();
        $current = AvailabilityLogEntry::factory()->create(['training_place_id' => $this->place->id, 'event' => 'added', 'slot_from' => '2026-05-11 18:00:00', 'slot_to' => '2026-05-11 21:00:00', 'superseded_at' => null]);

        $change = new AvailabilityChange(AvailabilityChangeType::Unchanged, $row, Carbon::parse('2026-05-11 18:00', 'UTC'), Carbon::parse('2026-05-11 21:00', 'UTC'), Carbon::parse('2026-05-11 18:00', 'UTC'), Carbon::parse('2026-05-11 21:00', 'UTC'));

        $result = app(AvailabilityService::class)->applyChanges($this->studentAccount->id, [$change]);

        $this->assertSame(0, $result['added']);
        $this->assertSame(0, $result['edited']);
        $this->assertSame(0, $result['merged']);
        $this->assertSame(0, $result['removed']);
        $this->assertFalse($result['refused']);
        $this->assertSame(1, Availability::where('account_id', $this->studentAccount->id)->count());
        $this->assertNull($current->fresh()->superseded_at);
        $this->assertSame(1, AvailabilityLogEntry::where('training_place_id', $this->place->id)->count());
    }

    #[Test]
    public function it_writes_nothing_and_refuses_when_the_result_would_overlap_a_row_it_was_not_given(): void
    {
        Availability::factory()->forAccount($this->studentAccount->id)->onDate('2026-05-11')->timeRange('19:00:00', '20:00:00')->create();

        Log::spy();

        $change = new AvailabilityChange(AvailabilityChangeType::Added, null, null, null, Carbon::parse('2026-05-11 18:00', 'UTC'), Carbon::parse('2026-05-11 21:00', 'UTC'));

        $result = app(AvailabilityService::class)->applyChanges($this->studentAccount->id, [$change]);

        $this->assertTrue($result['refused']);
        $this->assertSame(0, $result['added']);
        $this->assertSame(0, $result['edited']);
        $this->assertSame(0, $result['merged']);
        $this->assertSame(0, $result['removed']);
        $this->assertSame(1, Availability::where('account_id', $this->studentAccount->id)->count());
        $this->assertSame(0, AvailabilityLogEntry::where('training_place_id', $this->place->id)->count());
        Log::shouldHaveReceived('warning')->once();
    }

    #[Test]
    public function it_reads_saved_rows_for_a_date_range(): void
    {
        Availability::factory()->forAccount($this->studentAccount->id)->onDate('2026-05-10')->timeRange('18:00:00', '19:00:00')->create();
        Availability::factory()->forAccount($this->studentAccount->id)->onDate('2026-05-11')->timeRange('20:00:00', '21:00:00')->create();
        Availability::factory()->forAccount($this->studentAccount->id)->onDate('2026-05-11')->timeRange('18:00:00', '19:00:00')->create();
        Availability::factory()->forAccount($this->studentAccount->id)->onDate('2026-05-13')->timeRange('18:00:00', '19:00:00')->create();

        $rows = app(AvailabilityService::class)->availabilityRowsFor(
            $this->studentAccount->id,
            Carbon::parse('2026-05-11', 'UTC'),
            Carbon::parse('2026-05-12', 'UTC'),
        );

        $this->assertCount(2, $rows);
        $this->assertSame(['2026-05-11', '2026-05-11'], $rows->map(fn (Availability $row) => $row->starts_at->format('Y-m-d'))->all());
        $this->assertSame(['18:00:00', '20:00:00'], $rows->map(fn (Availability $row) => $row->starts_at->format('H:i:s'))->all());
    }

    #[Test]
    public function it_only_refuses_overlaps_with_rows_it_changes(): void
    {
        // Two untouched rows that already overlap must not block an unrelated change.
        Availability::factory()->forAccount($this->studentAccount->id)->onDate('2026-05-11')->timeRange('09:00:00', '12:00:00')->create();
        Availability::factory()->forAccount($this->studentAccount->id)->onDate('2026-05-11')->timeRange('11:00:00', '14:00:00')->create();

        $change = new AvailabilityChange(AvailabilityChangeType::Added, null, null, null, Carbon::parse('2026-05-12 18:00', 'UTC'), Carbon::parse('2026-05-12 21:00', 'UTC'));

        $result = app(AvailabilityService::class)->applyChanges($this->studentAccount->id, [$change]);

        $this->assertFalse($result['refused']);
        $this->assertSame(1, $result['added']);
        $this->assertSame(3, Availability::where('account_id', $this->studentAccount->id)->count());

        // Abutting ranges pass the overlap guard.
        Availability::factory()->forAccount($this->studentAccount->id)->onDate('2026-05-14')->timeRange('18:00:00', '19:00:00')->create();

        $change = new AvailabilityChange(AvailabilityChangeType::Added, null, null, null, Carbon::parse('2026-05-14 19:00', 'UTC'), Carbon::parse('2026-05-14 20:00', 'UTC'));

        $result = app(AvailabilityService::class)->applyChanges($this->studentAccount->id, [$change]);

        $this->assertFalse($result['refused']);
        $this->assertSame(1, $result['added']);
        $this->assertSame(5, Availability::where('account_id', $this->studentAccount->id)->count());
    }

    #[Test]
    public function it_enforces_the_future_window(): void
    {
        $service = app(AvailabilityService::class);

        $change = new AvailabilityChange(AvailabilityChangeType::Added, null, null, null, Carbon::parse('2026-06-14 18:00', 'UTC'), Carbon::parse('2026-06-14 21:00', 'UTC'));

        $result = $service->applyChanges($this->studentAccount->id, [$change]);

        $this->assertTrue($result['refused'], 'A change beyond the window must be refused.');
        $this->assertSame(0, Availability::where('account_id', $this->studentAccount->id)->count());

        $result = $service->addSlots($this->studentAccount->id, [
            [Carbon::parse('2026-06-13 18:00', 'UTC'), Carbon::parse('2026-06-13 21:00', 'UTC')],
            [Carbon::parse('2026-06-14 18:00', 'UTC'), Carbon::parse('2026-06-14 21:00', 'UTC')],
        ]);

        $this->assertTrue($result['refused'], 'addSlots must refuse when any range ends past the window.');
        $this->assertSame(0, Availability::where('account_id', $this->studentAccount->id)->count());

        $result = $service->addSlots($this->studentAccount->id, [
            [Carbon::parse('2026-06-13 18:00', 'UTC'), Carbon::parse('2026-06-13 21:00', 'UTC')],
        ]);

        $this->assertFalse($result['refused'], 'A slot on the last day of the window must be accepted.');
        $this->assertSame(1, Availability::where('account_id', $this->studentAccount->id)->count());
    }
}
