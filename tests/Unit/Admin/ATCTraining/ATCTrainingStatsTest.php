<?php

namespace Tests\Unit\Admin\ATCTraining;

use App\Models\Atc\PositionGroup;
use App\Models\Cts\PracticalResult;
use App\Models\Cts\Session;
use App\Models\Mship\Account;
use App\Models\Mship\Account\Endorsement;
use App\Models\Training\TrainingPosition\TrainingPosition;
use App\Models\Training\WaitingList;
use App\Models\Training\WaitingList\RemovalReason;
use App\Services\Admin\ATCTrainingStats;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

class ATCTrainingStatsTest extends TestCase
{
    private Carbon $startDate;

    private Carbon $endDate;

    protected function setUp(): void
    {
        parent::setUp();
        $this->startDate = Carbon::parse('2026-01-01');
        $this->endDate = Carbon::parse('2026-04-01');
    }

    #[Test]
    public function it_counts_completed_mentoring_sessions_by_tg()
    {
        TrainingPosition::factory()->create([
            'category' => 'S2 Training',
            'cts_positions' => ['EGKK_TWR', 'EGBB_TWR'],
        ]);
        TrainingPosition::factory()->create([
            'category' => 'S3 Training',
            'cts_positions' => ['EGLL_N_APP'],
        ]);

        // Multiple sessions on the same position aggregate into one TG.
        foreach (['2026-01-10', '2026-02-14', '2026-03-20'] as $takenDate) {
            Session::factory()->accepted()->create(['position' => 'EGKK_TWR', 'taken_date' => $takenDate]);
        }
        // Multiple positions are grouped under the same TG.
        Session::factory()->accepted()->create(['position' => 'EGBB_TWR', 'taken_date' => '2026-02-14']);
        Session::factory()->accepted()->create(['position' => 'EGLL_N_APP', 'taken_date' => '2026-02-15']);

        // Excluded: cancelled, no-show, outside the date range.
        Session::factory()->accepted()->create([
            'position' => 'EGKK_TWR',
            'taken_date' => '2026-02-14',
            'cancelled_datetime' => '2026-02-10 12:00:00',
        ]);
        Session::factory()->accepted()->create(['position' => 'EGKK_TWR', 'taken_date' => '2026-02-14', 'noShow' => 1]);
        Session::factory()->accepted()->create(['position' => 'EGKK_TWR', 'taken_date' => '2026-05-01']);
        // Excluded: pilot training sessions live in the same CTS table, booked against pilot callsigns.
        Session::factory()->accepted()->create(['position' => 'P1_PPL(A)', 'taken_date' => '2026-02-01']);
        // Excluded: mentoring on a position that is not one of our training positions.
        Session::factory()->accepted()->create(['position' => 'EGLL_APP', 'taken_date' => '2026-02-01']);

        $this->assertSame([
            ['name' => 'S2 Training', 'value' => 4],
            ['name' => 'S3 Training', 'value' => 1],
            ['name' => 'Total', 'value' => 5],
        ], ATCTrainingStats::completedMentoringSessionsByTG($this->startDate, $this->endDate));
    }

    #[Test]
    public function it_returns_only_total_when_no_sessions_match()
    {
        $result = ATCTrainingStats::completedMentoringSessionsByTG($this->startDate, $this->endDate);

        $this->assertCount(1, $result);
        $this->assertContains(['name' => 'Total', 'value' => 0], $result);
    }

    #[Test]
    public function it_counts_exams_conducted_and_passed_by_tg()
    {
        $createResult = fn (string $exam, string $result, string $date = '2026-02-01') => PracticalResult::factory()->create([
            'exam' => $exam,
            'result' => $result,
            'date' => $date,
        ]);

        // Each ATC exam type maps to its TG.
        foreach (['OBS', 'TWR', 'APP', 'CTR'] as $exam) {
            $createResult($exam, 'P');
        }
        // Multiple passes of the same exam type aggregate.
        $createResult('TWR', 'P', '2026-01-10');
        $createResult('TWR', 'P', '2026-03-20');
        // Fails and partial passes are conducted but not passed (partial passes are a pilot result).
        $createResult('TWR', 'F');
        $createResult('TWR', 'N');
        $createResult('APP', 'S');
        // Excluded: pilot exams, legacy/unmapped exam codes, outside the date range.
        foreach (['P1', 'P2', 'P3', 'P4', 'P5', 'P6', 'P7', 'P8', 'P9', 'S3', 'C1', 'C3'] as $exam) {
            $createResult($exam, 'P');
        }
        $createResult('TWR', 'P', '2026-05-01');

        $this->assertSame([
            ['name' => 'C1 Training', 'value' => 1],
            ['name' => 'OBS to S1 Training', 'value' => 1],
            ['name' => 'S2 Training', 'value' => 5],
            ['name' => 'S3 Training', 'value' => 2],
            ['name' => 'Total', 'value' => 9],
        ], ATCTrainingStats::examsConductedByTG($this->startDate, $this->endDate));

        $this->assertSame([
            ['name' => 'C1 Training', 'value' => 1],
            ['name' => 'OBS to S1 Training', 'value' => 1],
            ['name' => 'S2 Training', 'value' => 3],
            ['name' => 'S3 Training', 'value' => 1],
            ['name' => 'Total', 'value' => 6],
        ], ATCTrainingStats::examPassesByTG($this->startDate, $this->endDate));
    }

    #[Test]
    public function it_counts_heathrow_endorsements_by_type()
    {
        $account1 = Account::factory()->createQuietly();
        $account2 = Account::factory()->createQuietly();
        $twr = PositionGroup::factory()->create(['name' => 'Heathrow (TWR)']);
        $app = PositionGroup::factory()->create(['name' => 'Heathrow (APP)']);
        $gnd = PositionGroup::factory()->create(['name' => 'Heathrow (GND)']);
        $military = PositionGroup::factory()->create(['name' => 'Military (TWR)']);

        $endorse = fn (Account $account, PositionGroup $group, string $createdAt) => Endorsement::factory()->createQuietly([
            'account_id' => $account->id,
            'endorsable_type' => PositionGroup::class,
            'endorsable_id' => $group->id,
            'created_at' => $createdAt,
        ]);

        // Multiple issuances of the same type are counted.
        $endorse($account1, $twr, '2026-02-01');
        $endorse($account2, $twr, '2026-02-15');
        $endorse($account1, $app, '2026-02-01');
        $endorse($account1, $gnd, '2026-02-01');
        // Excluded: not a Heathrow endorsement, outside the date range.
        $endorse($account1, $military, '2026-02-01');
        $endorse($account2, $app, '2026-05-01');

        $result = ATCTrainingStats::heathrowEndorsementsIssued($this->startDate, $this->endDate);

        $this->assertContains(['name' => 'Heathrow (TWR)', 'value' => 2], $result);
        $this->assertContains(['name' => 'Heathrow (APP)', 'value' => 1], $result);
        $this->assertContains(['name' => 'Heathrow (GND)', 'value' => 1], $result);
        $this->assertNotContains(['name' => 'Military (TWR)', 'value' => 1], $result);
        $this->assertContains(['name' => 'Total', 'value' => 4], $result);

        // Only the total is returned when no Heathrow endorsements were issued in the range.
        $result = ATCTrainingStats::heathrowEndorsementsIssued(Carbon::parse('2025-01-01'), Carbon::parse('2025-04-01'));

        $this->assertCount(1, $result);
        $this->assertContains(['name' => 'Total', 'value' => 0], $result);
    }

    #[Test]
    public function it_counts_active_members_on_each_atc_waiting_list()
    {
        $listA = WaitingList::factory()->create(['name' => 'ATC List A', 'department' => 'atc']);
        $listB = WaitingList::factory()->create(['name' => 'ATC List B', 'department' => 'atc']);
        WaitingList::factory()->create(['name' => 'Pilot List', 'department' => 'pilot']);

        $acc1 = Account::factory()->create();
        $acc2 = Account::factory()->create();
        $acc3 = Account::factory()->create();
        $removed = Account::factory()->create();

        $listA->addToWaitingList($acc1, $this->privacc);
        $listA->addToWaitingList($acc2, $this->privacc);
        $listA->addToWaitingList($removed, $this->privacc);
        $listB->addToWaitingList($acc3, $this->privacc);

        // Removed members are excluded.
        $listA->waitingListAccounts()->where('account_id', $removed->id)->first()->delete();

        $result = ATCTrainingStats::atcWaitingListCounts();

        $this->assertContains(['name' => 'ATC List A', 'value' => 2], $result);
        $this->assertContains(['name' => 'ATC List B', 'value' => 1], $result);
        $this->assertContains(['name' => 'Total', 'value' => 3], $result);
        // Pilot waiting lists are excluded.
        $this->assertNotContains('Pilot List', array_column($result, 'name'));
    }

    #[Test]
    public function it_counts_inactivity_removals_per_atc_list()
    {
        $listA = WaitingList::factory()->create(['name' => 'ATC List A', 'department' => 'atc']);
        $listB = WaitingList::factory()->create(['name' => 'ATC List B', 'department' => 'atc']);
        $pilotList = WaitingList::factory()->create(['name' => 'Pilot List', 'department' => 'pilot']);
        $accounts = Account::factory()->count(6)->createQuietly();

        $removal = fn (WaitingList $list, Account $account, RemovalReason $reason, string $deletedAt) => [
            'list_id' => $list->id,
            'account_id' => $account->id,
            'removal_type' => $reason->value,
            'deleted_at' => $deletedAt,
            'created_at' => '2026-01-01',
            'updated_at' => $deletedAt,
        ];

        DB::table('training_waiting_list_account')->insert([
            $removal($listA, $accounts[0], RemovalReason::Inactivity, '2026-02-01'),
            $removal($listA, $accounts[1], RemovalReason::Inactivity, '2026-02-01'),
            $removal($listB, $accounts[2], RemovalReason::Inactivity, '2026-02-01'),
            // Excluded: other removal types, outside the date range, pilot lists.
            $removal($listA, $accounts[3], RemovalReason::FailedRetention, '2026-02-01'),
            $removal($listA, $accounts[4], RemovalReason::Inactivity, '2026-06-01'),
            $removal($pilotList, $accounts[5], RemovalReason::Inactivity, '2026-02-15'),
        ]);

        $result = ATCTrainingStats::atcWaitingListRemovals(Carbon::parse('2026-01-01'), Carbon::parse('2026-04-01'));

        $this->assertContains(['name' => 'ATC List A', 'value' => 2], $result, 'Result: '.json_encode($result));
        $this->assertContains(['name' => 'ATC List B', 'value' => 1], $result, 'Result: '.json_encode($result));
        $this->assertContains(['name' => 'Total', 'value' => 3], $result, 'Result: '.json_encode($result));
        $this->assertNotContains('Pilot List', array_column($result, 'name'));
    }

    #[Test]
    public function it_counts_distinct_mentors_per_tg()
    {
        TrainingPosition::factory()->create(['category' => 'S2 Training', 'cts_positions' => ['EGKK_TWR']]);
        TrainingPosition::factory()->create(['category' => 'S3 Training', 'cts_positions' => ['EGLL_N_APP']]);

        // Mentor 100001 is counted once per TG despite multiple sessions, and in both TGs.
        foreach (['2026-01-10', '2026-02-14', '2026-03-20'] as $takenDate) {
            Session::factory()->accepted()->create(['mentor_id' => 100001, 'position' => 'EGKK_TWR', 'taken_date' => $takenDate]);
        }
        Session::factory()->accepted()->create(['mentor_id' => 100001, 'position' => 'EGLL_N_APP', 'taken_date' => '2026-02-15']);
        Session::factory()->accepted()->create(['mentor_id' => 100002, 'position' => 'EGLL_N_APP', 'taken_date' => '2026-02-15']);

        // Excluded: sessions outside the date range, cancelled and no-show sessions.
        Session::factory()->accepted()->create(['mentor_id' => 100003, 'position' => 'EGKK_TWR', 'taken_date' => '2026-05-01']);
        Session::factory()->accepted()->create([
            'mentor_id' => 100004,
            'position' => 'EGKK_TWR',
            'taken_date' => '2026-02-01',
            'cancelled_datetime' => '2026-01-15 12:00:00',
        ]);
        Session::factory()->accepted()->create(['mentor_id' => 100005, 'position' => 'EGKK_TWR', 'taken_date' => '2026-02-01', 'noShow' => 1]);

        $this->assertSame([
            ['name' => 'S2 Training', 'value' => 1],
            ['name' => 'S3 Training', 'value' => 2],
            ['name' => 'Total', 'value' => 3],
        ], ATCTrainingStats::mentorsByTG($this->startDate, $this->endDate));
    }
}
