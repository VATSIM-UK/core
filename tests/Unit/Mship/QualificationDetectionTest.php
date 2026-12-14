<?php

namespace Tests\Unit\Mship;

use App\Models\Mship\Qualification;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Metadata\DataProvider;
use Tests\TestCase;

class QualificationDetectionTest extends TestCase
{
    #[Test]
    public function it_parses_special_pilot_and_military_ratings()
    {
        // -1 assigns no pilot ratings
        $this->assertEmpty(Qualification::parseVatsimPilotQualifications(-1));

        // Flight instructor and examiner ratings
        foreach (['FI', 'FE'] as $code) {
            $qualification = Qualification::where('code', $code)->first();

            $qualifications = Qualification::parseVatsimPilotQualifications($qualification->vatsim);

            $this->assertTrue(collect($qualifications)->pluck('code')->contains($qualification->code));
        }

        // Military pilot ratings: [Bitmask, Expected Code]
        foreach ([[0, 'M0'], [1, 'M1'], [3, 'M2'], [7, 'M3'], [15, 'M4']] as [$networkBitmask, $expectedCode]) {
            $qualifications = Qualification::parseVatsimMilitaryPilotQualifications($networkBitmask);

            $this->assertTrue(collect($qualifications)->pluck('code')->contains($expectedCode), "Bitmask {$networkBitmask} should map to {$expectedCode}");
        }
    }

    #[DataProvider('pilotRatingsTestData')]
    public function itHandlesNormalPilotRatings($networkBitmask, $expectedCode)
    {
        $qualifications = Qualification::parseVatsimPilotQualifications($networkBitmask);

        $this->assertTrue(collect($qualifications)->pluck('code')->contains($expectedCode));
    }

    public static function pilotRatingsTestData()
    {
        return [
            // [Bitmask, Expected Code]
            [1, 'PPL'],
            [3, 'IR'],
            [7, 'CMEL'],
            [15, 'ATPL'],
        ];
    }
}
