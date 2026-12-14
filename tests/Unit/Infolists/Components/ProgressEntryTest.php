<?php

namespace Tests\Unit\Infolists\Components;

use App\Enums\FieldScore;
use App\Infolists\Components\ProgressEntry;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

class ProgressEntryTest extends TestCase
{
    #[Test]
    public function it_resolves_current_previous_and_best_scores_and_delta(): void
    {
        // Current score
        $this->assertSame(FieldScore::NOT_APPLICABLE, ProgressEntry::make('progress')->state(null)->getCurrentScore());
        $this->assertSame(FieldScore::NOT_APPLICABLE, ProgressEntry::make('progress')->state(FieldScore::NOT_APPLICABLE)->getCurrentScore());
        $this->assertSame(FieldScore::GOOD, ProgressEntry::make('progress')->state(FieldScore::GOOD)->getCurrentScore());

        // Previous score
        $this->assertSame(FieldScore::NOT_APPLICABLE, ProgressEntry::make('progress')->getPreviousScore());
        $this->assertSame(FieldScore::COVERED, ProgressEntry::make('progress')->previous(FieldScore::COVERED)->getPreviousScore());

        // Best score
        $this->assertSame(FieldScore::NOT_APPLICABLE, ProgressEntry::make('progress')->getBestScore());
        $this->assertSame(FieldScore::TEST_STANDARD, ProgressEntry::make('progress')->best(FieldScore::TEST_STANDARD)->getBestScore());

        // Delta: improved, declined, unchanged
        $this->assertSame(2, ProgressEntry::make('progress')->state(FieldScore::GOOD)->previous(FieldScore::COVERED)->getDelta());
        $this->assertSame(-1, ProgressEntry::make('progress')->state(FieldScore::COVERED)->previous(FieldScore::DEVELOPING)->getDelta());
        $this->assertSame(0, ProgressEntry::make('progress')->state(FieldScore::DEVELOPING)->previous(FieldScore::DEVELOPING)->getDelta());
    }
}
