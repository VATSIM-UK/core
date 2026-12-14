<?php

namespace Tests\Unit\Mship;

use App\Enums\QualificationTypeEnum;
use App\Models\Mship\Account;
use App\Models\Mship\Qualification;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

class PilotVirtualQualificationTest extends TestCase
{
    use DatabaseTransactions;

    private function tfpQualification(): Qualification
    {
        return Qualification::firstWhere('code', 'TFP')
            ?? Qualification::factory()->pilotVirtual()->create([
                'code' => 'TFP',
                'name_small' => 'TFP',
                'name_long' => 'The Flying Programme',
                'name_grp' => 'The Flying Programme',
            ]);
    }

    #[Test]
    public function it_has_a_tfp_pilot_virtual_catalog_row(): void
    {
        $qualification = $this->tfpQualification();

        $this->assertSame(QualificationTypeEnum::PilotVirtual->value, $qualification->type);
        $this->assertSame(0, $qualification->vatsim);
        $this->assertTrue(Qualification::pilotTrainable()->whereKey($qualification->id)->exists());
        $this->assertTrue($qualification->isPilotTrainable());
    }

    #[Test]
    public function it_can_grant_and_revoke_a_virtual_pilot_qualification_locally(): void
    {
        $account = Account::factory()->create();
        $qualification = $this->tfpQualification();

        $account->addQualification($qualification);

        $this->assertTrue($account->fresh()->hasQualification($qualification));
        $this->assertTrue($account->fresh()->qualifications_pilot_virtual->contains('id', $qualification->id));
        $this->assertTrue($account->fresh()->active_qualifications->contains('id', $qualification->id));

        $account->removeQualification($qualification);

        $this->assertFalse($account->fresh()->hasQualification($qualification));
        $this->assertFalse($account->fresh()->qualifications_pilot_virtual->contains('id', $qualification->id));
    }
}
