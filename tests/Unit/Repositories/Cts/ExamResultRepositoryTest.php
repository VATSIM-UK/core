<?php

namespace Tests\Unit\Repositories\Cts;

use App\Models\Cts\ExamBooking;
use App\Models\Cts\Member;
use App\Models\Cts\PracticalResult;
use App\Models\Mship\Account;
use App\Models\Mship\Qualification;
use App\Repositories\Cts\ExamResultRepository;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

class ExamResultRepositoryTest extends TestCase
{
    use DatabaseTransactions;

    protected ExamResultRepository $repository;

    protected Account $user;

    protected array $examBookings = [];

    protected array $practicalResults = [];

    protected function setUp(): void
    {
        parent::setUp();

        $this->repository = app(ExamResultRepository::class);
        $this->user = Account::factory()->create(['id' => 9000000]);
        Member::factory()->forAccount($this->user)->create();

        // Create exam data for all levels
        $this->createExamData();
    }

    private function createExamData(): void
    {
        $examLevels = ['OBS', 'TWR', 'APP', 'CTR'];

        foreach ($examLevels as $level) {
            // Create a student account and member
            $student = Account::factory()->create();
            $studentMember = Member::factory()->forAccount($student)->create();

            // Create an exam booking
            $examBooking = ExamBooking::factory()->create([
                'taken' => 1,
                'finished' => ExamBooking::FINISHED_FLAG,
                'exam' => $level,
                'student_id' => $studentMember->id,
                'student_rating' => Qualification::code('S1')->first()->vatsim,
                'position_1' => 'EGKK_'.$level,
            ]);

            // Create examiners
            $examBooking->examiners()->create([
                'examid' => $examBooking->id,
                'senior' => $this->user->member->id,
            ]);

            // Create a practical result
            $practicalResult = PracticalResult::factory()->create([
                'examid' => $examBooking->id,
                'student_id' => $studentMember->id,
                'result' => PracticalResult::PASSED,
                'exam' => $level,
                'date' => now()->subDays(rand(1, 30)),
            ]);

            $this->examBookings[$level] = $examBooking;
            $this->practicalResults[$level] = $practicalResult;
        }
    }

    #[Test]
    public function it_filters_exam_history_by_levels()
    {
        // Subset of levels
        $query = $this->repository->getExamHistoryQueryForLevels(collect(['OBS', 'TWR']));
        $results = $query->get();

        $this->assertGreaterThanOrEqual(1, $results->where('exam', 'OBS')->count(), 'Should contain at least 1 OBS result');
        $this->assertGreaterThanOrEqual(1, $results->where('exam', 'TWR')->count(), 'Should contain at least 1 TWR result');
        $this->assertEquals(0, $results->where('exam', 'APP')->count(), 'Should contain no APP results');
        $this->assertEquals(0, $results->where('exam', 'CTR')->count(), 'Should contain no CTR results');

        // No levels
        $this->assertCount(0, $this->repository->getExamHistoryQueryForLevels(collect([]))->get());

        // All levels
        $results = $this->repository->getExamHistoryQueryForLevels(collect(['OBS', 'TWR', 'APP', 'CTR']))->get();
        $this->assertTrue($results->contains('exam', 'OBS'), 'Should contain OBS results');
        $this->assertTrue($results->contains('exam', 'TWR'), 'Should contain TWR results');
        $this->assertTrue($results->contains('exam', 'APP'), 'Should contain APP results');
        $this->assertTrue($results->contains('exam', 'CTR'), 'Should contain CTR results');
        $this->assertGreaterThanOrEqual(4, $results->count(), 'Should contain at least 4 results');

        // Single level
        $results = $this->repository->getExamHistoryQueryForLevels(collect(['CTR']))->get();
        $this->assertEquals(0, $results->where('exam', 'OBS')->count(), 'Should contain no OBS results');
        $this->assertEquals(0, $results->where('exam', 'TWR')->count(), 'Should contain no TWR results');
        $this->assertEquals(0, $results->where('exam', 'APP')->count(), 'Should contain no APP results');
        $this->assertGreaterThanOrEqual(1, $results->where('exam', 'CTR')->count(), 'Should contain at least 1 CTR result');

        // Invalid levels
        $this->assertCount(0, $this->repository->getExamHistoryQueryForLevels(collect(['INVALID', 'NONEXISTENT']))->get());

        // Eager loads
        $eagerLoads = $this->repository->getExamHistoryQueryForLevels(collect(['TWR']))->getEagerLoads();
        $this->assertArrayHasKey('student', $eagerLoads);
        $this->assertArrayHasKey('examBooking', $eagerLoads);
    }
}
