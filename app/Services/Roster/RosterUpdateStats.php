<?php

namespace App\Services\Roster;

use App\Models\RosterHistory;
use App\Models\RosterUpdate;
use App\Models\Training\WaitingList;
use App\Models\Training\WaitingList\RemovalReason;
use Carbon\Carbon;
use Carbon\CarbonInterface;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

class RosterUpdateStats
{
    /**
     * State code of a home member.
     */
    public const HOME_STATE_CODE = 'DIVISION';

    /**
     * State codes of visiting and transferring members.
     */
    public const VISITING_STATE_CODES = ['VISITING', 'TRANSFERRING'];

    public function __construct(private readonly RosterUpdate $rosterUpdate) {}

    /**
     * Return all derived statistics for this roster update.
     */
    public function summary(): array
    {
        $at = $this->referenceTime();

        $removedAccountIds = $this->removedAccountIds();

        $states = $this->statesAt($at, $removedAccountIds);

        $home = 0;
        $visitingOrTransferring = 0;

        foreach ($removedAccountIds as $accountId) {
            $codes = $states->get($accountId, collect());

            if ($codes->contains(self::HOME_STATE_CODE)) {
                $home++;
            } elseif ($codes->intersect(self::VISITING_STATE_CODES)->isNotEmpty()) {
                $visitingOrTransferring++;
            } else {
                Log::warning('Removed roster account had no home or visiting/transferring state', [
                    'account_id' => $accountId,
                    'roster_update_id' => $this->rosterUpdate->getKey(),
                    'states' => $codes->all(),
                ]);
            }
        }

        $rosterAfter = $this->rosterSizeAfterUpdate();

        return [
            'removed_from_roster' => $removedAccountIds->count(),
            'home_members_removed' => $home,
            'visiting_and_transferring_removed' => $visitingOrTransferring,
            'roster_size_before_removal' => $rosterAfter + $removedAccountIds->count(),
            'roster_size_after_removal' => $rosterAfter,
            'removed_from_waiting_lists' => $this->waitingListRemovalsForUpdate(),
        ];
    }

    /**
     * Waiting list removals made by this update.
     */
    private function waitingListRemovalsForUpdate(): array
    {
        $from = $this->rosterUpdate->created_at ?? now();

        $nextUpdateCreatedAt = RosterUpdate::query()
            ->where('id', '>', $this->rosterUpdate->getKey())
            ->orderBy('id')
            ->value('created_at');

        $query = DB::table('training_waiting_list_account')
            ->whereNotNull('deleted_at')
            ->where('removal_type', RemovalReason::Inactivity->value)
            ->where('deleted_at', '>=', $from);

        if ($nextUpdateCreatedAt !== null) {
            $query->where('deleted_at', '<', $nextUpdateCreatedAt);
        }

        $counts = $query
            ->groupBy('list_id')
            ->select('list_id', DB::raw('count(*) as total'))
            ->pluck('total', 'list_id')
            ->all();

        if ($counts === []) {
            return WaitingList::query()
                ->where('department', WaitingList::ATC_DEPARTMENT)
                ->orderBy('name')
                ->pluck('name', 'id')
                ->map(fn () => 0)
                ->all();
        }

        return $counts;
    }

    /**
     * How many accounts were on the roster when this update finished.
     */
    private function rosterSizeAfterUpdate(): int
    {
        $at = $this->updateEndTime();
        $onRoster = [];

        foreach (DB::table('roster')->get(['account_id', 'created_at']) as $row) {
            if ($this->membershipStartedBy($row->created_at, $at)) {
                $onRoster[$row->account_id] = true;
            }
        }

        foreach (DB::table('roster_history')->get(['account_id', 'original_created_at', 'created_at', 'roster_update_id']) as $row) {
            if ((int) $row->roster_update_id === (int) $this->rosterUpdate->getKey()) {
                continue;
            }

            if ($this->membershipStartedBy($row->original_created_at, $at) && ! $this->membershipEndedBy($row->created_at, $at)) {
                $onRoster[$row->account_id] = true;
            }
        }

        return count($onRoster);
    }

    /**
     * How many accounts were on the roster at a point in time.
     */
    public function rosterSizeAt(CarbonInterface $at): int
    {
        $onRoster = [];

        // 1. Open memberships: rows that are still in the roster table.
        foreach (DB::table('roster')->get(['account_id', 'created_at']) as $row) {
            if ($this->membershipStartedBy($row->created_at, $at)) {
                $onRoster[$row->account_id] = true;
            }
        }

        // 2. Ended memberships: rows in the roster history table.
        foreach (DB::table('roster_history')->get(['account_id', 'original_created_at', 'created_at']) as $row) {
            $started = $this->membershipStartedBy($row->original_created_at, $at);
            $ended = $this->membershipEndedBy($row->created_at, $at);

            if ($started && ! $ended) {
                $onRoster[$row->account_id] = true;
            }
        }

        return count($onRoster);
    }

    /**
     * The moment the update finished. Falls back to the creation time (or now)
     * when the update has not been saved a second time.
     */
    private function updateEndTime(): CarbonInterface
    {
        return $this->rosterUpdate->updated_at ?? $this->rosterUpdate->created_at ?? now();
    }

    /**
     * The point in time used for the removed accounts and their states: the
     * end of the audited period.
     */
    private function referenceTime(): CarbonInterface
    {
        return $this->rosterUpdate->period_end ?? $this->rosterUpdate->created_at ?? now();
    }

    /**
     * Account IDs removed by this roster update, from the roster history.
     */
    private function removedAccountIds(): Collection
    {
        return RosterHistory::query()
            ->where('roster_update_id', $this->rosterUpdate->getKey())
            ->pluck('account_id')
            ->unique()
            ->values();
    }

    /**
     * The state codes each account held at a point in time.
     */
    private function statesAt(CarbonInterface $at, Collection $accountIds): Collection
    {
        if ($accountIds->isEmpty()) {
            return collect();
        }

        return DB::table('mship_account_state')
            ->join('mship_state', 'mship_state.id', '=', 'mship_account_state.state_id')
            ->whereIn('mship_account_state.account_id', $accountIds->all())
            ->where(function ($query) use ($at) {
                $query->whereNull('mship_account_state.start_at')
                    ->orWhere('mship_account_state.start_at', '<=', $at);
            })
            ->where(function ($query) use ($at) {
                $query->whereNull('mship_account_state.end_at')
                    ->orWhere('mship_account_state.end_at', '>', $at);
            })
            ->get(['mship_account_state.account_id', 'mship_state.code'])
            ->groupBy('account_id')
            ->map(fn (Collection $rows) => $rows->pluck('code')->unique()->values());
    }

    /**
     * Did a membership start at or before a point in time? A null start date
     * is treated as already started.
     */
    private function membershipStartedBy(?string $startedAt, CarbonInterface $at): bool
    {
        return $startedAt === null || Carbon::parse($startedAt)->lte($at);
    }

    /**
     * Had a membership ended at or before a point in time? A null end date
     * means the membership has not ended.
     */
    private function membershipEndedBy(?string $endedAt, CarbonInterface $at): bool
    {
        return $endedAt !== null && Carbon::parse($endedAt)->lte($at);
    }
}
