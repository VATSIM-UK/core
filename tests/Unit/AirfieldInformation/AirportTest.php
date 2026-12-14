<?php

namespace Tests\Unit\AirfieldInformation;

use App\Models\Airport;
use App\Models\Airport\Navaid;
use App\Models\Airport\Procedure;
use App\Models\Airport\Runway;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

class AirportTest extends TestCase
{
    use DatabaseTransactions;

    #[Test]
    public function airfield_information_accessors_return_labels()
    {
        $airport = factory(Airport::class)->create([
            'fir_type' => Airport::FIR_TYPE_EGTT,
            'departure_procedures' => null,
            'arrival_procedures' => null,
            'vfr_procedures' => null,
        ]);
        $this->assertEquals('EGTT', $airport->fir_type);

        $this->assertFalse($airport->hasProcedures());
        $airport->departure_procedures = 'Procedure here';
        $airport->save();

        $this->assertTrue($airport->fresh()->hasProcedures());

        $procedure = factory(Procedure::class)->create(['type' => Procedure::TYPE_SID]);
        $this->assertEquals('SID', $procedure->procedure_type);

        $runway = factory(Runway::class)->create(['surface_type' => Runway::SURFACE_TYPE_CONCRETE]);
        $this->assertEquals('Concrete', $runway->surface_type);

        $navaid = factory(Navaid::class)->create(['type' => Navaid::TYPE_ILS, 'frequency_band' => Navaid::FREQUENCY_BAND_KHZ]);
        $this->assertEquals('ILS', $navaid->type);
        $this->assertEquals('KHz', $navaid->frequency_band);
    }
}
