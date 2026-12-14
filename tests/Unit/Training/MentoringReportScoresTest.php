<?php

declare(strict_types=1);

namespace Tests\Unit\Training;

use App\Enums\FieldScore;
use App\Filament\Training\Support\MentoringReportScores;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

class MentoringReportScoresTest extends TestCase
{
    #[Test]
    public function best_score_and_session_id_only_consider_eligible_sessions(): void
    {
        // Session 20 is a later, higher-scoring session not eligible for session 10's report.
        $ineligibleMap = [
            1 => [
                10 => FieldScore::DEVELOPING,
                20 => FieldScore::TEST_STANDARD,
            ],
        ];

        $this->assertSame(FieldScore::DEVELOPING, MentoringReportScores::bestScore($ineligibleMap, 1, [10]));
        $this->assertSame(10, MentoringReportScores::bestScoreSessionId($ineligibleMap, 1, [10]));

        $scoreMap = [
            1 => [
                10 => FieldScore::COVERED,
                20 => FieldScore::GOOD,
                30 => FieldScore::TEST_STANDARD,
            ],
        ];

        $this->assertSame(FieldScore::GOOD, MentoringReportScores::bestScore($scoreMap, 1, [10, 20]));
    }
}
