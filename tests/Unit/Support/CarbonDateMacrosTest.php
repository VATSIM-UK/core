<?php

namespace Tests\Unit\Support;

use Carbon\CarbonImmutable;
use Illuminate\Support\Carbon;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

class CarbonDateMacrosTest extends TestCase
{
    #[Test]
    public function the_panel_macros_format_with_the_standard_formats(): void
    {
        // to panel date formats with the standard date format
        $this->assertSame('12. 09. 2026', Carbon::parse('2026-09-12 14:30:00')->toPanelDate());

        // to panel time formats with the standard time format
        $this->assertSame('14:30', Carbon::parse('2026-09-12 14:30:00')->toPanelTime());

        // to panel date time formats with the standard datetime format
        $this->assertSame('12. 09. 2026 14:30', Carbon::parse('2026-09-12 14:30:00')->toPanelDateTime());

        // the macros are available on carbon immutable
        $this->assertSame('12. 09. 2026 14:30', CarbonImmutable::parse('2026-09-12 14:30:00')->toPanelDateTime());

        // to panel date with weekday formats with the day of week
        $this->assertSame('Sat, 12. 09. 2026', Carbon::parse('2026-09-12 14:30:00')->toPanelDateWithWeekday());
    }
}
