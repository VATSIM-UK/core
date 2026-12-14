<?php

namespace Tests\Unit\CTS;

use App\Models\Cts\Member;
use App\Models\Mship\Account;
use App\Repositories\Cts\ExaminerRepository;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

class ExaminerRepositoryTest extends TestCase
{
    use DatabaseTransactions;

    /* @var ExaminerRepository */
    protected $subjectUnderTest;

    protected function setUp(): void
    {
        parent::setUp();

        $this->subjectUnderTest = resolve(ExaminerRepository::class);
    }

    #[Test]
    public function it_can_return_a_list_of_atc_examiners()
    {
        $account = Account::factory()->create();
        $account->assignRole('ATC Examiner (TWR)');
        $member = Member::factory()->forAccount($account)->create();

        $examiners = $this->subjectUnderTest->getAtcExaminers();

        $this->assertContains($account->id, $examiners->all());
        $this->assertNotEquals($member->id, $account->id);
    }

    #[Test]
    public function it_can_return_a_list_of_pilot_examiners()
    {
        $account = Account::factory()->create();
        $account->assignRole('Pilot Examiner (P1)');
        Member::factory()->forAccount($account)->create();

        $examiners = $this->subjectUnderTest->getPilotExaminers();

        $this->assertEquals($account->id, $examiners->first());
    }

    #[Test]
    public function it_returns_examiner_details_by_scope()
    {
        $account = Account::factory()->create();
        $account->assignRole('ATC Examiner (APP)');
        $member = Member::factory()->forAccount($account)->create();

        // An examiner without a CTS member is excluded
        $withoutMember = Account::factory()->create();
        $withoutMember->assignRole('ATC Examiner (APP)');

        $examiners = $this->subjectUnderTest->getExaminerDetailsByScope('app');

        $this->assertCount(1, $examiners);
        $this->assertSame([
            'cid' => $account->id,
            'name' => $account->name,
            'id' => $member->id,
        ], $examiners->first());

        $this->expectException(InvalidArgumentException::class);

        $this->subjectUnderTest->getExaminerDetailsByScope('unknown');
    }
}
