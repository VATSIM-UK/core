<?php

namespace Tests\Unit\Training;

use App\Models\Mship\Account;
use App\Repositories\Cts\ExamResultRepository;
use App\Services\Training\ExamHistoryService;
use Mockery;
use Mockery\Adapter\Phpunit\MockeryPHPUnitIntegration;
use PHPUnit\Framework\TestCase;

class ExamHistoryServiceTest extends TestCase
{
    use MockeryPHPUnitIntegration;

    public function test_types_to_show_and_result_badge_colors(): void
    {
        $repository = Mockery::mock(ExamResultRepository::class);
        $service = new ExamHistoryService($repository);

        $user = Mockery::mock(Account::class);
        $user->shouldReceive('can')->with('training.exams.conduct.obs')->andReturn(true);
        $user->shouldReceive('can')->with('training.exams.conduct.twr')->andReturn(false);
        $user->shouldReceive('can')->with('training.exams.conduct.app')->andReturn(true);
        $user->shouldReceive('can')->with('training.exams.conduct.ctr')->andReturn(false);
        $user->shouldReceive('can')->with('training.exams.conduct.p1')->andReturn(false);
        $user->shouldReceive('can')->with('training.exams.conduct.p2')->andReturn(false);
        $user->shouldReceive('can')->with('training.exams.conduct.p3')->andReturn(false);

        $this->assertSame(['obs', 'app'], $service->getTypesToShow($user)->all());

        $this->assertSame('success', $service->getResultBadgeColor('Passed'));
        $this->assertSame('danger', $service->getResultBadgeColor('Failed'));
        $this->assertSame('warning', $service->getResultBadgeColor('Incomplete'));
        $this->assertSame('warning', $service->getResultBadgeColor('Partial Pass'));
        $this->assertSame('gray', $service->getResultBadgeColor('Unknown'));
    }
}
