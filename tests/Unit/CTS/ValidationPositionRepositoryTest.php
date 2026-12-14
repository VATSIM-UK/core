<?php

namespace Tests\Unit\CTS;

use App\Models\Cts\Member;
use App\Models\Cts\Validation;
use App\Models\Cts\ValidationPosition;
use App\Repositories\Cts\ValidationPositionRepository;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

class ValidationPositionRepositoryTest extends TestCase
{
    use DatabaseTransactions;

    /* @var ValidationPositionRepository */
    protected $subjectUnderTest;

    protected function setUp(): void
    {
        parent::setUp();

        $this->subjectUnderTest = resolve(ValidationPositionRepository::class);
    }

    #[Test]
    public function it_can_find_a_position_by_id_or_callsign()
    {
        $position = ValidationPosition::Factory()->create([
            'position' => 'Shanwick (EGGX_FSS)',
        ]);

        $this->assertEquals($position->id, $this->subjectUnderTest->findByPositionId($position->id)->id);
        $this->assertEquals($position->id, $this->subjectUnderTest->findByPosition('EGGX_FSS')->id);
    }

    #[Test]
    public function it_formats_validated_members()
    {
        $position = ValidationPosition::Factory()->create();
        $member = Member::Factory()->create();

        Validation::Factory()->create([
            'position_id' => $position->id,
            'member_id' => $member->id,
        ]);

        $expected = [
            'id' => $member->cid,
            'name' => $member->name,
        ];

        $this->assertContains($expected, $this->subjectUnderTest->getValidatedMembersFor($position));
    }
}
