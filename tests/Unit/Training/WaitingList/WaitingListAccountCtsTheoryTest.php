<?php

namespace Tests\Unit\Training\WaitingList;

use App\Models\Mship\Account;
use App\Models\Mship\State;
use App\Models\Training\TheoryExamResult;
use App\Models\Training\WaitingList;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

class WaitingListAccountCtsTheoryTest extends TestCase
{
    use DatabaseTransactions;

    private Account $account;

    private int $theoryResultCount = 0;

    protected function setUp(): void
    {
        parent::setUp();

        $this->account = Account::factory()->create();
        $this->account->addState(State::findByCode('DIVISION'));

        $this->actingAs($this->privacc);
    }

    private function setupWaitingList(?string $ctsLevel, ?string $department = WaitingList::ATC_DEPARTMENT): WaitingList\WaitingListAccount
    {
        $waitingList = WaitingList::factory()->create(['cts_theory_exam_level' => $ctsLevel, 'department' => $department]);

        return $waitingList->addToWaitingList($this->account->fresh(), $this->privacc);
    }

    private function createTheoryResult(string $examLevel, bool $pass)
    {
        TheoryExamResult::createQuietly([
            'account_id' => $this->account->id,
            'exam' => $examLevel,
            'exam_datetime' => now()->subMinutes(++$this->theoryResultCount),
            'result' => $pass ? TheoryExamResult::PASS : TheoryExamResult::FAIL,
        ]);
    }

    #[Test]
    public function it_should_only_detect_a_pass_at_the_configured_exam_level()
    {
        $waitingListAccount = $this->setupWaitingList('S3');
        $unconfiguredWaitingListAccount = $this->setupWaitingList(null);

        // No theory result found.
        $this->assertFalse($waitingListAccount->fresh()->theoryExamPassed);

        // Passes at other levels are ignored.
        $this->createTheoryResult('S2', true);
        $this->assertFalse($waitingListAccount->fresh()->theoryExamPassed);

        // Failures (including multiple) at the configured level do not count.
        $this->createTheoryResult('S3', false);
        $this->assertFalse($waitingListAccount->fresh()->theoryExamPassed);

        $this->createTheoryResult('S3', false);
        $this->assertFalse($waitingListAccount->fresh()->theoryExamPassed);

        // A pass after previous failures is detected.
        $this->createTheoryResult('S3', true);
        $this->assertTrue($waitingListAccount->fresh()->theoryExamPassed);

        // No exam configured.
        $this->assertFalse($unconfiguredWaitingListAccount->fresh()->theoryExamPassed);
    }

    #[Test]
    public function a_standard_s2_pass_does_not_satisfy_heathrow_ground(): void
    {
        $ground = $this->setupWaitingList('EGLL_GMC');

        $this->createTheoryResult('S2', true);
        $this->assertFalse($ground->fresh()->theoryExamPassed);

        $this->createTheoryResult('EGLL_GMC', true);
        $this->assertTrue($ground->fresh()->theoryExamPassed);
    }

    #[Test]
    public function it_should_detect_when_theory_exam_passed_on_a_pilot_waiting_list()
    {
        $waitingListAccount = $this->setupWaitingList('P1', WaitingList::PILOT_DEPARTMENT);
        $this->createTheoryResult('P1', true);

        $this->assertTrue($waitingListAccount->theoryExamPassed);
    }
}
