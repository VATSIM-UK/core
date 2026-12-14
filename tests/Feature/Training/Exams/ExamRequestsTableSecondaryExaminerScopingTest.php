<?php

namespace Tests\Feature\Training\Exams;

use App\Models\Cts\Member;
use App\Models\Mship\Account;
use App\Repositories\Cts\ExaminerRepository;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

class ExamRequestsTableSecondaryExaminerScopingTest extends TestCase
{
    #[Test]
    public function it_gets_examiners_for_each_scope()
    {
        $obsExaminer = $this->createExaminerWithSettings(['OBS' => 1]);
        $twrExaminer = $this->createExaminerWithSettings(['S1' => 1]);
        $appExaminer = $this->createExaminerWithSettings(['S2' => 1]);
        $ctrExaminer = $this->createExaminerWithSettings(['S3' => 1]);

        $repository = new ExaminerRepository;
        $idsFor = fn (string $scope) => $repository->getExaminerDetailsByScope($scope)->pluck('id')->toArray();

        $obsIds = $idsFor('obs');
        $this->assertContains($obsExaminer->id, $obsIds, 'OBS examiner should be in OBS scope');
        $this->assertNotContains($twrExaminer->id, $obsIds, 'TWR examiner should not be in OBS scope');
        $this->assertNotContains($appExaminer->id, $obsIds, 'APP examiner should not be in OBS scope');

        $twrIds = $idsFor('twr');
        $this->assertNotContains($obsExaminer->id, $twrIds, 'OBS examiner should not be in TWR scope');
        $this->assertContains($twrExaminer->id, $twrIds, 'TWR examiner should be in TWR scope');
        $this->assertNotContains($appExaminer->id, $twrIds, 'APP examiner should not be in TWR scope');

        $appIds = $idsFor('app');
        $this->assertNotContains($twrExaminer->id, $appIds, 'TWR examiner should not be in APP scope');
        $this->assertContains($appExaminer->id, $appIds, 'APP examiner should be in APP scope');
        $this->assertNotContains($ctrExaminer->id, $appIds, 'CTR examiner should not be in APP scope');

        $ctrIds = $idsFor('ctr');
        $this->assertNotContains($appExaminer->id, $ctrIds, 'APP examiner should not be in CTR scope');
        $this->assertContains($ctrExaminer->id, $ctrIds, 'CTR examiner should be in CTR scope');
    }

    /**
     * Helper method to create an examiner with specific settings
     */
    private function createExaminerWithSettings(array $settings): Member
    {
        $examinerAccount = Account::factory()->create();
        $examinerMember = Member::factory()->forAccount($examinerAccount)->create(['examiner' => true]);

        $scopeColumn = array_key_first($settings);
        $roleName = [
            'OBS' => 'ATC Examiner (OBS)',
            'S1' => 'ATC Examiner (TWR)',
            'S2' => 'ATC Examiner (APP)',
            'S3' => 'ATC Examiner (CTR)',
            'P1' => 'Pilot Examiner (P1)',
            'P2' => 'Pilot Examiner (P2)',
            'P3' => 'Pilot Examiner (P3)',
        ][$scopeColumn] ?? throw new \InvalidArgumentException("Unknown test scope '{$scopeColumn}'.");

        $examinerAccount->assignRole($roleName);

        return $examinerMember;
    }
}
