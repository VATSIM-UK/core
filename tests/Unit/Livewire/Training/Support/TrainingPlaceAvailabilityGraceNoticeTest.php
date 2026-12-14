<?php

declare(strict_types=1);

namespace Tests\Unit\Livewire\Training\Support;

use App\Livewire\Training\Support\TrainingPlaceAvailabilityGraceNotice;
use App\Models\Training\TrainingPlace\TrainingPlace;
use Carbon\Carbon;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

class TrainingPlaceAvailabilityGraceNoticeTest extends TestCase
{
    #[Test]
    public function it_returns_notice_only_while_within_grace_period_for_active_places(): void
    {
        Carbon::setTestNow('2026-04-01 12:00:00');

        $place = TrainingPlace::withoutEvents(fn () => TrainingPlace::factory()->create([
            'created_at' => Carbon::parse('2026-04-01 00:00:00'),
        ]));

        $notice = TrainingPlaceAvailabilityGraceNotice::message($place);

        $this->assertNotNull($notice);
        $this->assertStringContainsString('48', $notice);
        $this->assertStringContainsString('availability', $notice);
        $this->assertStringNotContainsString('session request', $notice);
        $this->assertStringContainsString(Carbon::parse('2026-04-03 00:00')->toPanelDateTime(), $notice);

        // A trashed place only gets a notice when inactive places are allowed.
        $place->deleteQuietly();

        $this->assertNull(TrainingPlaceAvailabilityGraceNotice::message($place, onlyForActivePlace: true));
        $this->assertNotNull(TrainingPlaceAvailabilityGraceNotice::message($place, onlyForActivePlace: false));

        $place->restoreQuietly();

        // After the grace period there is no notice.
        Carbon::setTestNow('2026-04-03 00:00:00');

        $this->assertNull(TrainingPlaceAvailabilityGraceNotice::message($place->fresh()));

        Carbon::setTestNow();
    }
}
