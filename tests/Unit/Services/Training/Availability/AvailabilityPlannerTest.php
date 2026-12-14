<?php

declare(strict_types=1);

namespace Tests\Unit\Services\Training\Availability;

use App\Models\Training\Availability;
use App\Services\Training\Availability\AvailabilityChangeType;
use App\Services\Training\Availability\AvailabilityPlanner;
use Carbon\Carbon;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

class AvailabilityPlannerTest extends TestCase
{
    private function row(string $date, string $from, string $to): Availability
    {
        $start = Carbon::parse("{$date} {$from}", 'UTC');
        $end = Carbon::parse("{$date} {$to}", 'UTC');

        if ($end->lessThanOrEqualTo($start)) {
            $end->addDay();
        }

        return Availability::factory()->make([
            'starts_at' => $start, 'ends_at' => $end, 'account_id' => 1,
        ]);
    }

    /** $count consecutive 15-minute cells starting at $from on $date. */
    private function cells(string $date, string $from, int $count): array
    {
        $out = [];
        $cursor = Carbon::parse("{$date} {$from}", 'UTC');
        for ($i = 0; $i < $count; $i++) {
            $out[] = $cursor->copy()->addMinutes(15 * $i)->format('Y-m-d H:i');
        }

        return $out;
    }

    #[Test]
    public function it_seeds_and_locks_rows(): void
    {
        // it seeds a row into cells within the window
        $plan = (new AvailabilityPlanner)->seed(['2026-10-16'], collect([$this->row('2026-10-16', '18:00:00', '21:00:00')]), Carbon::parse('2026-10-16 00:00', 'UTC'));
        $this->assertSame($this->cells('2026-10-16', '18:00', 12), $plan['cells']);
        $this->assertSame([], $plan['lockedCells']);

        // it locks a row that is not on a fifteen minute boundary
        $plan = (new AvailabilityPlanner)->seed(['2026-10-16'], collect([$this->row('2026-10-16', '18:05:00', '21:00:00')]), Carbon::parse('2026-10-16 00:00', 'UTC'));
        $this->assertSame([], $plan['cells']);
        $this->assertContains('2026-10-16 18:00', $plan['lockedCells']);
        $this->assertCount(12, $plan['lockedCells']);

        // it locks a row shorter than the minimum
        $plan = (new AvailabilityPlanner)->seed(['2026-10-16'], collect([$this->row('2026-10-16', '18:00:00', '18:30:00')]), Carbon::parse('2026-10-16 00:00', 'UTC'));
        $this->assertSame([], $plan['cells']);
        $this->assertSame(['2026-10-16 18:00', '2026-10-16 18:15'], $plan['lockedCells']);

        // it locks a row that started with under the minimum left
        $plan = (new AvailabilityPlanner)->seed(['2026-10-16'], collect([$this->row('2026-10-16', '18:00:00', '21:00:00')]), Carbon::parse('2026-10-16 20:30', 'UTC'));
        $this->assertSame([], $plan['cells']);

        // it seeds only the editable remainder of a partly past row
        $plan = (new AvailabilityPlanner)->seed(['2026-10-16'], collect([$this->row('2026-10-16', '18:00:00', '21:00:00')]), Carbon::parse('2026-10-16 18:20', 'UTC'));
        $this->assertSame($this->cells('2026-10-16', '18:30', 10), $plan['cells']);
        $this->assertSame(['2026-10-16 18:00', '2026-10-16 18:15'], $plan['lockedCells']);

        // it locks the tail of a cross midnight row on the next date
        $rows = collect([$this->row('2026-10-16', '22:00:00', '02:00:00')]);
        $plan = (new AvailabilityPlanner)->seed(['2026-10-16', '2026-10-17'], $rows, Carbon::parse('2026-10-16 00:00', 'UTC'));
        $this->assertSame([], $plan['cells']);
        $this->assertContains('2026-10-16 22:00', $plan['lockedCells']);
        $this->assertContains('2026-10-17 00:00', $plan['lockedCells']);
        $this->assertContains('2026-10-17 01:45', $plan['lockedCells']);

        // it ignores rows outside the requested dates
        $plan = (new AvailabilityPlanner)->seed(['2026-10-16'], collect([$this->row('2026-10-18', '18:00:00', '21:00:00')]), Carbon::parse('2026-10-16 00:00', 'UTC'));
        $this->assertSame([], $plan['cells']);
        $this->assertSame([], $plan['lockedCells']);

        // it locks a stored row beyond the future window when seeding
        $plan = (new AvailabilityPlanner)->seed(['2026-12-16'], collect([$this->row('2026-12-16', '18:00:00', '21:00:00')]), Carbon::parse('2026-10-16 00:00', 'UTC'));
        $this->assertSame([], $plan['cells']);
        $this->assertContains('2026-12-16 18:00', $plan['lockedCells']);
    }

    #[Test]
    public function it_classifies_changes_to_rows(): void
    {
        // it reports an unpainted row as removed
        $row = $this->row('2026-10-16', '18:00:00', '21:00:00');
        $plan = (new AvailabilityPlanner)->plan(['2026-10-16'], collect([$row]), [], Carbon::parse('2026-10-16 00:00', 'UTC'));
        $this->assertCount(1, $plan->changes);
        $this->assertSame(AvailabilityChangeType::Removed, $plan->changes[0]->type);
        $this->assertSame('2026-10-16 18:00:00', $plan->changes[0]->oldFrom->format('Y-m-d H:i:s'));

        // it reports an untouched row as unchanged
        $row = $this->row('2026-10-16', '18:00:00', '21:00:00');
        $plan = (new AvailabilityPlanner)->plan(['2026-10-16'], collect([$row]), $this->cells('2026-10-16', '18:00', 12), Carbon::parse('2026-10-16 00:00', 'UTC'));
        $this->assertCount(1, $plan->changes);
        $this->assertSame(AvailabilityChangeType::Unchanged, $plan->changes[0]->type);

        // it reports an extended row as edited
        $row = $this->row('2026-10-16', '18:00:00', '21:00:00');
        $plan = (new AvailabilityPlanner)->plan(['2026-10-16'], collect([$row]), $this->cells('2026-10-16', '18:00', 14), Carbon::parse('2026-10-16 00:00', 'UTC'));
        $this->assertSame(AvailabilityChangeType::Edited, $plan->changes[0]->type);
        $this->assertSame('2026-10-16 21:30:00', $plan->changes[0]->newTo->format('Y-m-d H:i:s'));

        // it reports a shortened row as edited
        $row = $this->row('2026-10-16', '18:00:00', '21:00:00');
        $plan = (new AvailabilityPlanner)->plan(['2026-10-16'], collect([$row]), $this->cells('2026-10-16', '18:30', 10), Carbon::parse('2026-10-16 00:00', 'UTC'));
        $this->assertSame(AvailabilityChangeType::Edited, $plan->changes[0]->type);
        $this->assertSame('2026-10-16 18:30:00', $plan->changes[0]->newFrom->format('Y-m-d H:i:s'));

        // it reports a holed row as edited and added
        $row = $this->row('2026-10-16', '18:00:00', '21:00:00');
        $painted = array_merge($this->cells('2026-10-16', '18:00', 4), $this->cells('2026-10-16', '20:00', 4));
        $plan = (new AvailabilityPlanner)->plan(['2026-10-16'], collect([$row]), $painted, Carbon::parse('2026-10-16 00:00', 'UTC'));
        $this->assertSame([AvailabilityChangeType::Edited, AvailabilityChangeType::Added], array_map(fn ($c) => $c->type, $plan->changes));
        $this->assertSame('2026-10-16 19:00:00', $plan->changes[0]->newTo->format('Y-m-d H:i:s'));
        $this->assertSame('2026-10-16 20:00:00', $plan->changes[1]->newFrom->format('Y-m-d H:i:s'));

        // it merges two rows covered by one painted range
        $first = $this->row('2026-10-16', '18:00:00', '19:00:00');
        $second = $this->row('2026-10-16', '20:00:00', '21:00:00');
        $plan = (new AvailabilityPlanner)->plan(['2026-10-16'], collect([$first, $second]), $this->cells('2026-10-16', '18:00', 12), Carbon::parse('2026-10-16 00:00', 'UTC'));
        $this->assertCount(1, $plan->changes);
        $this->assertSame(AvailabilityChangeType::Merged, $plan->changes[0]->type);
        $this->assertSame($first, $plan->changes[0]->existing);
        $this->assertSame([$second], $plan->changes[0]->swallowed);
        $this->assertSame('2026-10-16 21:00:00', $plan->changes[0]->newTo->format('Y-m-d H:i:s'));

        // it merges abutting rows covered by one painted range
        $first = $this->row('2026-10-16', '18:00:00', '19:00:00');
        $second = $this->row('2026-10-16', '19:00:00', '21:00:00');
        $plan = (new AvailabilityPlanner)->plan(['2026-10-16'], collect([$first, $second]), $this->cells('2026-10-16', '18:00', 12), Carbon::parse('2026-10-16 00:00', 'UTC'));
        $this->assertSame(AvailabilityChangeType::Merged, $plan->changes[0]->type);
        $this->assertSame([$second], $plan->changes[0]->swallowed);

        // it adds a painted range that matches no row
        $plan = (new AvailabilityPlanner)->plan(['2026-10-16'], collect(), $this->cells('2026-10-16', '18:00', 4), Carbon::parse('2026-10-16 00:00', 'UTC'));
        $this->assertSame(AvailabilityChangeType::Added, $plan->changes[0]->type);
        $this->assertNull($plan->changes[0]->existing);

        // it merges two rows when the painted range starts before them
        $first = $this->row('2026-10-16', '18:00:00', '19:00:00');
        $second = $this->row('2026-10-16', '20:00:00', '21:00:00');
        $plan = (new AvailabilityPlanner)->plan(['2026-10-16'], collect([$first, $second]), $this->cells('2026-10-16', '17:00', 16), Carbon::parse('2026-10-16 00:00', 'UTC'));
        $this->assertSame(AvailabilityChangeType::Merged, $plan->changes[0]->type);
        $this->assertSame('2026-10-16 17:00:00', $plan->changes[0]->newFrom->format('Y-m-d H:i:s'));
        $this->assertSame([$second], $plan->changes[0]->swallowed);

        // it treats a midnight ending row as unchanged
        $row = $this->row('2026-10-16', '22:00:00', '00:00:00');
        $plan = (new AvailabilityPlanner)->plan(['2026-10-16'], collect([$row]), $this->cells('2026-10-16', '22:00', 8), Carbon::parse('2026-10-16 00:00', 'UTC'));
        $this->assertSame(AvailabilityChangeType::Unchanged, $plan->changes[0]->type);
    }

    #[Test]
    public function it_enforces_minimum_runs_and_drops_invalid_cells(): void
    {
        // it drops and counts painted runs under the minimum
        $plan = (new AvailabilityPlanner)->plan(['2026-10-16'], collect(), $this->cells('2026-10-16', '18:00', 2), Carbon::parse('2026-10-16 00:00', 'UTC'));
        $this->assertSame([], $plan->changes);
        $this->assertSame(1, $plan->skippedShortRuns);

        // it keeps a run of exactly the minimum
        $plan = (new AvailabilityPlanner)->plan(['2026-10-16'], collect(), $this->cells('2026-10-16', '18:00', 3), Carbon::parse('2026-10-16 00:00', 'UTC'));
        $this->assertSame(AvailabilityChangeType::Added, $plan->changes[0]->type);
        $this->assertSame(0, $plan->skippedShortRuns);
        $this->assertSame('2026-10-16 18:45:00', $plan->changes[0]->newTo->format('Y-m-d H:i:s'));

        // it drops malformed unaligned and past cells
        $cells = ['x', ['nested'], '2026-10-16 25:00', '2026-10-16 18:07', '2026-10-16 09:00', ...$this->cells('2026-10-16', '18:00', 4)];
        $plan = (new AvailabilityPlanner)->plan(['2026-10-16'], collect(), $cells, Carbon::parse('2026-10-16 10:00', 'UTC'));
        $this->assertCount(1, $plan->changes);
        $this->assertSame(AvailabilityChangeType::Added, $plan->changes[0]->type);
        $this->assertSame('2026-10-16 18:00', $plan->changes[0]->newFrom->format('Y-m-d H:i'));
        $this->assertSame('2026-10-16 19:00', $plan->changes[0]->newTo->format('Y-m-d H:i'));
        $this->assertSame(0, $plan->skippedShortRuns);
    }

    #[Test]
    public function it_handles_locked_and_started_rows(): void
    {
        // it leaves a locked row out of the plan
        $row = $this->row('2026-10-16', '18:05:00', '21:00:00');
        $plan = (new AvailabilityPlanner)->plan(['2026-10-16'], collect([$row]), [], Carbon::parse('2026-10-16 00:00', 'UTC'));
        $this->assertSame([], $plan->changes);

        // it extends a future row backwards
        $row = $this->row('2026-10-16', '18:00:00', '21:00:00');
        $plan = (new AvailabilityPlanner)->plan(['2026-10-16'], collect([$row]), $this->cells('2026-10-16', '17:00', 16), Carbon::parse('2026-10-16 00:00', 'UTC'));
        $this->assertSame(AvailabilityChangeType::Edited, $plan->changes[0]->type);
        $this->assertSame('2026-10-16 17:00:00', $plan->changes[0]->newFrom->format('Y-m-d H:i:s'));
        $this->assertSame('2026-10-16 21:00:00', $plan->changes[0]->newTo->format('Y-m-d H:i:s'));

        // it never moves a partly past row start backwards
        $row = $this->row('2026-10-16', '18:00:00', '21:00:00');
        $now = Carbon::parse('2026-10-16 18:20', 'UTC');
        $untouched = (new AvailabilityPlanner)->plan(['2026-10-16'], collect([$row]), $this->cells('2026-10-16', '18:30', 10), $now);
        $this->assertSame(AvailabilityChangeType::Unchanged, $untouched->changes[0]->type);

        $shortened = (new AvailabilityPlanner)->plan(['2026-10-16'], collect([$row]), $this->cells('2026-10-16', '18:30', 6), $now);
        $this->assertSame(AvailabilityChangeType::Edited, $shortened->changes[0]->type);
        $this->assertSame('2026-10-16 18:00:00', $shortened->changes[0]->newFrom->format('Y-m-d H:i:s'));
        $this->assertSame('2026-10-16 20:00:00', $shortened->changes[0]->newTo->format('Y-m-d H:i:s'));

        // it reports a started row as unchanged when the result equals its stored bounds
        $row = $this->row('2026-10-16', '16:00:00', '21:00:00');
        $plan = (new AvailabilityPlanner)->plan(['2026-10-16'], collect([$row]), $this->cells('2026-10-16', '17:30', 14), Carbon::parse('2026-10-16 17:20', 'UTC'));
        $this->assertCount(1, $plan->changes);
        $this->assertSame(AvailabilityChangeType::Unchanged, $plan->changes[0]->type);

        // it moves a started row start when its first editable cell is erased
        $row = $this->row('2026-10-16', '16:00:00', '21:00:00');
        $plan = (new AvailabilityPlanner)->plan(['2026-10-16'], collect([$row]), $this->cells('2026-10-16', '17:15', 15), Carbon::parse('2026-10-16 16:50', 'UTC'));
        $this->assertCount(1, $plan->changes);
        $this->assertSame(AvailabilityChangeType::Edited, $plan->changes[0]->type);
        $this->assertSame('2026-10-16 17:15', $plan->changes[0]->newFrom->format('Y-m-d H:i'));
        $this->assertSame('2026-10-16 21:00', $plan->changes[0]->newTo->format('Y-m-d H:i'));

        // it leaves a row that became uneditable since seeding untouched
        $row = $this->row('2026-10-16', '10:00:00', '11:00:00');
        $row->id = 7;
        $seed = (new AvailabilityPlanner)->seed(['2026-10-16'], collect([$row]), Carbon::parse('2026-10-16 09:50', 'UTC'));
        $plan = (new AvailabilityPlanner)->plan(['2026-10-16'], collect([$row]), $seed['cells'], Carbon::parse('2026-10-16 10:20', 'UTC'), [7]);
        $this->assertSame([], $plan->changes);

        // it never removes a row that was not seeded into the client state
        $seeded = $this->row('2026-10-16', '18:00:00', '21:00:00');
        $seeded->id = 1;

        $late = $this->row('2026-10-16', '22:00:00', '23:00:00');
        $late->id = 2;

        $plan = (new AvailabilityPlanner)->plan(
            ['2026-10-16'],
            collect([$seeded, $late]),
            $this->cells('2026-10-16', '18:00', 12),
            Carbon::parse('2026-10-16 00:00', 'UTC'),
            [1],
        );

        $this->assertCount(1, $plan->changes);
        $this->assertSame(AvailabilityChangeType::Unchanged, $plan->changes[0]->type);
        $this->assertSame($seeded, $plan->changes[0]->existing);

        // it makes no change for a cross midnight row with no paint
        $row = $this->row('2026-10-16', '22:00:00', '02:00:00');

        $plan = (new AvailabilityPlanner)->plan(
            ['2026-10-16', '2026-10-17'],
            collect([$row]),
            [],
            Carbon::parse('2026-10-16 00:00', 'UTC'),
        );

        $this->assertSame([], $plan->changes);
    }

    #[Test]
    public function it_plans_each_visited_date_independently(): void
    {
        // it plans each date independently
        $rows = collect([$this->row('2026-10-16', '18:00:00', '21:00:00'), $this->row('2026-10-17', '18:00:00', '21:00:00')]);
        $plan = (new AvailabilityPlanner)->plan(['2026-10-16', '2026-10-17'], $rows, $this->cells('2026-10-16', '18:00', 12), Carbon::parse('2026-10-16 00:00', 'UTC'));
        $this->assertSame([AvailabilityChangeType::Unchanged, AvailabilityChangeType::Removed], array_map(fn ($c) => $c->type, $plan->changes));

        // it writes nothing when nothing is painted on any visited date
        $plan = (new AvailabilityPlanner)->plan(['2026-10-16', '2026-10-17'], collect(), [], Carbon::parse('2026-10-16 00:00', 'UTC'));
        $this->assertSame([], $plan->changes);
        $this->assertSame(0, $plan->skippedShortRuns);
    }

    #[Test]
    public function it_respects_the_future_window(): void
    {
        // it drops painted cells beyond the future window
        $plan = (new AvailabilityPlanner)->plan(['2026-11-17'], collect(), $this->cells('2026-11-17', '18:00', 4), Carbon::parse('2026-10-16 00:00', 'UTC'));
        $this->assertSame([], $plan->changes);

        // it keeps a painted run on the last day of the window
        // $now 2026-10-16 => cap 2026-11-16.
        $plan = (new AvailabilityPlanner)->plan(['2026-11-16'], collect(), $this->cells('2026-11-16', '18:00', 4), Carbon::parse('2026-10-16 00:00', 'UTC'));
        $this->assertSame([AvailabilityChangeType::Added], array_map(fn ($c) => $c->type, $plan->changes));

        // it never removes a stored row beyond the future window
        $row = $this->row('2026-12-16', '18:00:00', '21:00:00');
        $plan = (new AvailabilityPlanner)->plan(['2026-12-16'], collect([$row]), [], Carbon::parse('2026-10-16 00:00', 'UTC'));
        $this->assertSame([], $plan->changes);

        // it keeps a cap day run that ends at midnight
        // The end rolls into 2026-11-17, but the cap binds the start date (2026-11-16).
        $plan = (new AvailabilityPlanner)->plan(['2026-11-16'], collect(), $this->cells('2026-11-16', '22:00', 8), Carbon::parse('2026-10-16 00:00', 'UTC'));
        $this->assertSame([AvailabilityChangeType::Added], array_map(fn ($c) => $c->type, $plan->changes));
    }
}
