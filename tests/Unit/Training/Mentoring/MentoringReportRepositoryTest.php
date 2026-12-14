<?php

declare(strict_types=1);

namespace Tests\Unit\Training\Mentoring;

use App\Models\Training\TrainingPosition\TrainingPosition;
use App\Repositories\Cts\MentoringReportRepository;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

class MentoringReportRepositoryTest extends TestCase
{
    use DatabaseTransactions;

    private MentoringReportRepository $repository;

    protected function setUp(): void
    {
        parent::setUp();

        $this->repository = app(MentoringReportRepository::class);
    }

    #[Test]
    public function get_primary_position_resolves_cts_primary_position_or_falls_back_to_session_position(): void
    {
        // Falls back to the session position when no training position is found.
        $this->assertSame('EGKK_TWR', $this->repository->getPrimaryPosition('EGKK_TWR'));

        // Returns the CTS primary position, not the first related callsign.
        TrainingPosition::factory()->create([
            'cts_positions' => ['EGLL_S_APP', 'EGLL_N_APP'],
            'cts_primary_position' => 'EGLL_N_APP',
        ]);

        $this->assertSame('EGLL_N_APP', $this->repository->getPrimaryPosition('EGLL_S_APP'));
        $this->assertSame('EGLL_N_APP', $this->repository->getPrimaryPosition('EGLL_N_APP'));

        // Falls back to the session position when the CTS primary position is empty.
        TrainingPosition::factory()->create([
            'cts_positions' => ['EGLL_APP'],
            'cts_primary_position' => null,
        ]);

        $this->assertSame('EGLL_APP', $this->repository->getPrimaryPosition('EGLL_APP'));
    }
}
