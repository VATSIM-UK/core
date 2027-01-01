<?php

declare(strict_types=1);

namespace Tests\Unit\Training\Mentoring;

use App\Enums\PositionValidationStatusEnum;
use App\Models\Cts\Member;
use App\Models\Cts\Position as CtsPosition;
use App\Models\Cts\PositionValidation;
use App\Models\Mship\Account;
use App\Models\Mship\Qualification;
use App\Models\Training\Mentoring\MentorTrainingPosition;
use App\Models\Training\TrainingPlace\TrainingPlace;
use App\Models\Training\TrainingPosition\TrainingPosition;
use App\Services\Training\MentorPermissionService;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

class MentorPermissionServiceTest extends TestCase
{
    use DatabaseTransactions;

    private MentorPermissionService $service;

    protected function setUp(): void
    {
        parent::setUp();

        $this->service = app(MentorPermissionService::class);
    }

    #[Test]
    public function it_assigns_atc_permissions_and_syncs_cts_validations(): void
    {
        $actor = Account::factory()->create();
        $mentor = $this->createAccountWithMember();
        $category = 'OBS to S1 Training';

        $trainingPosition = $this->createTrainingPosition($category, ['EGLL_GND']);

        $this->service->assignToMentorable($mentor, $trainingPosition, $actor, $category);

        $this->assertDatabaseHas('mentor_training_positions', [
            'account_id' => $mentor->id,
            'mentorable_type' => TrainingPosition::class,
            'mentorable_id' => $trainingPosition->id,
            'created_by' => $actor->id,
        ]);

        $this->assertDatabaseHas('position_validations', [
            'member_id' => $mentor->member->id,
            'position_id' => CtsPosition::where('callsign', 'EGLL_GND')->firstOrFail()->id,
            'status' => PositionValidationStatusEnum::Mentor->value,
        ], 'cts');

        $this->assertTrue($mentor->fresh()->hasRole('ATC Mentor (OBS)'));
    }

    #[Test]
    public function it_assigns_pilot_permissions_and_syncs_cts_validations(): void
    {
        $actor = Account::factory()->create();
        $mentor = $this->createAccountWithMember();
        $category = 'P1 Training';

        CtsPosition::firstOrCreate(['callsign' => 'P1_PPL(A)']);
        $qualification = $this->getOrCreateQualification('PPL');

        $this->service->assignToMentorable($mentor, $qualification, $actor, $category);

        $this->assertDatabaseHas('mentor_training_positions', [
            'account_id' => $mentor->id,
            'mentorable_type' => Qualification::class,
            'mentorable_id' => $qualification->id,
            'created_by' => $actor->id,
        ]);

        $this->assertDatabaseHas('position_validations', [
            'member_id' => $mentor->member->id,
            'position_id' => CtsPosition::where('callsign', 'P1_PPL(A)')->firstOrFail()->id,
            'status' => PositionValidationStatusEnum::Mentor->value,
        ], 'cts');

        $this->assertTrue($mentor->fresh()->hasRole('P1 Mentor'));
    }

    #[Test]
    public function category_mentor_roles_are_independent_across_pilot_categories(): void
    {
        $mentor = $this->createAccountWithMember();
        CtsPosition::firstOrCreate(['callsign' => 'P3_CMEL(A)']);
        CtsPosition::firstOrCreate(['callsign' => 'P4_ATPL(A)']);
        CtsPosition::firstOrCreate(['callsign' => 'TFP']);
        CtsPosition::firstOrCreate(['callsign' => 'TFP_FLIGHT']);
        $atpl = $this->getOrCreateQualification('ATPL');

        $this->service->assignToMentorable($mentor, $this->getOrCreateQualification('CMEL'), $this->user, 'P3 Training');
        $this->assertTrue($mentor->fresh()->hasRole('P3 Mentor'));
        $this->assertFalse($mentor->fresh()->hasRole('P4 Mentor'));

        $this->service->syncPositionsInCategory($mentor, 'P4 Training', collect([$atpl->id]), $this->user);
        $this->assertTrue($mentor->fresh()->hasAllRoles(['P3 Mentor', 'P4 Mentor']));

        $this->service->syncPositionsInCategory($mentor, 'P4 Training', collect(), $this->user);
        $this->assertFalse($mentor->fresh()->hasRole('P4 Mentor'));
        $this->assertTrue($mentor->fresh()->hasRole('P3 Mentor'));

        $this->service->assignToMentorable($mentor, $this->getOrCreateQualification('TFP'), $this->user, 'TFP Training');
        $this->assertTrue($mentor->fresh()->hasAllRoles(['P3 Mentor', 'TFP Mentor']));
        $this->assertFalse($mentor->fresh()->hasAnyRole(['P1 Mentor', 'P2 Mentor', 'P4 Mentor']));

        $this->service->revokeFromCategory($mentor, 'P3 Training');
        $this->assertFalse($mentor->fresh()->hasRole('P3 Mentor'));
        $this->assertTrue($mentor->fresh()->hasRole('TFP Mentor'));

        $this->service->revokeFromCategory($mentor, 'TFP Training');
        $this->assertFalse($mentor->fresh()->hasRole('TFP Mentor'));
    }

    #[Test]
    public function it_assigns_tfp_mentor_permissions_using_the_mentor_cts_callsign(): void
    {
        $actor = Account::factory()->create();
        $mentor = $this->createAccountWithMember();
        $category = 'TFP Training';

        CtsPosition::firstOrCreate(['callsign' => 'TFP']);
        CtsPosition::firstOrCreate(['callsign' => 'TFP_FLIGHT']);
        $qualification = $this->getOrCreateQualification('TFP');

        $this->service->assignToMentorable($mentor, $qualification, $actor, $category);

        $this->assertDatabaseHas('mentor_training_positions', [
            'account_id' => $mentor->id,
            'mentorable_type' => Qualification::class,
            'mentorable_id' => $qualification->id,
            'created_by' => $actor->id,
        ]);

        $this->assertDatabaseHas('position_validations', [
            'member_id' => $mentor->member->id,
            'position_id' => CtsPosition::where('callsign', 'TFP')->firstOrFail()->id,
            'status' => PositionValidationStatusEnum::Mentor->value,
        ], 'cts');

        $this->assertDatabaseMissing('position_validations', [
            'member_id' => $mentor->member->id,
            'position_id' => CtsPosition::where('callsign', 'TFP_FLIGHT')->firstOrFail()->id,
            'status' => PositionValidationStatusEnum::Mentor->value,
        ], 'cts');

        $this->assertSame(['TFP_FLIGHT'], $this->service->getCtsCallsignsForMentorable($qualification));
        $this->assertSame(['TFP'], $this->service->getCtsMentorCallsignsForMentorable($qualification));
        $this->assertTrue($mentor->fresh()->hasRole('TFP Mentor'));
        $this->assertFalse($mentor->fresh()->hasAnyRole(['P1 Mentor', 'P2 Mentor', 'P3 Mentor', 'P4 Mentor']));
    }

    #[Test]
    public function it_resolves_qualification_codes_for_a_cts_callsign(): void
    {
        $this->assertSame(['PPL'], $this->service->qualificationCodesForCtsCallsign('P1_PPL(A)'));
        $this->assertSame(['IR'], $this->service->qualificationCodesForCtsCallsign('P2_SEIR(A)'));
        $this->assertSame(['CMEL'], $this->service->qualificationCodesForCtsCallsign('P3_CMEL(A)'));
        $this->assertSame(['ATPL'], $this->service->qualificationCodesForCtsCallsign('P4_ATPL(A)'));
        $this->assertSame(['TFP'], $this->service->qualificationCodesForCtsCallsign('TFP_FLIGHT'));
        $this->assertSame('P4 Training', MentorPermissionService::categoryForQualificationCode('ATPL'));

        $this->assertSame([], $this->service->qualificationCodesForCtsCallsign('EGKK_TWR'));
    }

    #[Test]
    public function it_does_not_create_duplicate_permissions_or_cts_validations(): void
    {
        $actor = Account::factory()->create();
        $mentor = $this->createAccountWithMember();

        $trainingPosition = $this->createTrainingPosition('S2 Training', ['EGPH_APP']);

        $this->service->assignToMentorable($mentor, $trainingPosition, $actor, 'S2 Training');
        $this->service->assignToMentorable($mentor, $trainingPosition, $actor, 'S2 Training');

        $this->assertSame(
            1,
            MentorTrainingPosition::where('account_id', $mentor->id)
                ->where('mentorable_type', TrainingPosition::class)
                ->where('mentorable_id', $trainingPosition->id)
                ->count()
        );

        $this->assertSame(
            1,
            PositionValidation::where('member_id', $mentor->member->id)
                ->where('position_id', CtsPosition::where('callsign', 'EGPH_APP')->firstOrFail()->id)
                ->where('status', PositionValidationStatusEnum::Mentor->value)
                ->count()
        );
    }

    #[Test]
    public function it_syncs_positions_only_within_the_selected_category(): void
    {
        $actor = Account::factory()->create();
        $mentor = $this->createAccountWithMember();

        $selectedCategory = 'S3 Training';

        $toRemove = $this->createTrainingPosition($selectedCategory, ['EGCC_GND']);
        $toKeep = $this->createTrainingPosition($selectedCategory, ['EGCC_TWR']);
        $toAdd = $this->createTrainingPosition($selectedCategory, ['EGCC_APP']);

        $otherCategoryPosition = $this->createTrainingPosition('Heathrow GMC', ['EGLL_GMC']);

        $this->service->assignToMentorable($mentor, $toRemove, $actor, $selectedCategory);
        $this->service->assignToMentorable($mentor, $toKeep, $actor, $selectedCategory);
        $this->service->assignToMentorable($mentor, $otherCategoryPosition, $actor, 'Heathrow GMC');

        $this->service->syncPositionsInCategory(
            $mentor,
            $selectedCategory,
            collect([$toKeep->id, $toAdd->id]),
            $actor
        );

        $this->assertDatabaseMissing('mentor_training_positions', [
            'account_id' => $mentor->id,
            'mentorable_id' => $toRemove->id,
        ]);
        $this->assertDatabaseHas('mentor_training_positions', [
            'account_id' => $mentor->id,
            'mentorable_id' => $toKeep->id,
        ]);
        $this->assertDatabaseHas('mentor_training_positions', [
            'account_id' => $mentor->id,
            'mentorable_id' => $toAdd->id,
        ]);
        $this->assertDatabaseHas('mentor_training_positions', [
            'account_id' => $mentor->id,
            'mentorable_id' => $otherCategoryPosition->id,
        ]);
    }

    #[Test]
    public function it_revokes_permissions_only_for_the_selected_category(): void
    {
        $actor = Account::factory()->create();
        $mentor = $this->createAccountWithMember();

        $selectedCategory = 'C1 Training';
        $otherCategory = 'Heathrow AIR';

        $selectedTrainingPosition = $this->createTrainingPosition($selectedCategory, ['EGKK_CTR']);
        $otherTrainingPosition = $this->createTrainingPosition($otherCategory, ['EGLL_APP']);

        $this->service->assignToMentorable($mentor, $selectedTrainingPosition, $actor, $selectedCategory);
        $this->service->assignToMentorable($mentor, $otherTrainingPosition, $actor, $otherCategory);

        $this->assertTrue($mentor->fresh()->hasRole('ATC Mentor (ENR)'));
        $this->assertTrue($mentor->fresh()->hasRole('ATC Mentor (Heathrow)'));

        $this->service->revokeFromCategory($mentor, $selectedCategory);

        $this->assertDatabaseMissing('mentor_training_positions', [
            'account_id' => $mentor->id,
            'mentorable_id' => $selectedTrainingPosition->id,
        ]);

        $this->assertDatabaseHas('mentor_training_positions', [
            'account_id' => $mentor->id,
            'mentorable_id' => $otherTrainingPosition->id,
        ]);

        $this->assertFalse($mentor->fresh()->hasRole('ATC Mentor (ENR)'));
        $this->assertTrue($mentor->fresh()->hasRole('ATC Mentor (Heathrow)'));
    }

    #[Test]
    public function it_removes_cts_validations_when_atc_permissions_are_revoked(): void
    {
        $actor = Account::factory()->create();
        $mentor = $this->createAccountWithMember();
        $category = 'S2 Training';
        $callsign = 'EGCC_TWR';

        $trainingPosition = $this->createTrainingPosition($category, [$callsign]);
        $this->service->assignToMentorable($mentor, $trainingPosition, $actor, $category);

        $ctsPosition = CtsPosition::where('callsign', $callsign)->firstOrFail();
        $this->assertDatabaseHas('position_validations', [
            'member_id' => $mentor->member->id,
            'position_id' => $ctsPosition->id,
            'status' => PositionValidationStatusEnum::Mentor->value,
        ], 'cts');

        $this->service->revokeFromCategory($mentor, $category);

        $this->assertDatabaseMissing('mentor_training_positions', [
            'account_id' => $mentor->id,
            'mentorable_id' => $trainingPosition->id,
        ]);

        $this->assertDatabaseMissing('position_validations', [
            'member_id' => $mentor->member->id,
            'position_id' => $ctsPosition->id,
        ], 'cts');
    }

    #[Test]
    public function it_assigns_the_expected_role_for_each_atc_and_pilot_category(): void
    {
        $actor = Account::factory()->create();

        foreach (MentorPermissionService::ATC_CATEGORY_ROLE_MAP as $category => $expectedRole) {
            $mentor = $this->createAccountWithMember();
            $trainingPosition = $this->createTrainingPosition($category, ['EGXX_APP']);

            $this->service->assignToMentorable($mentor, $trainingPosition, $actor, $category);

            $this->assertTrue($mentor->fresh()->hasRole($expectedRole), $category);
        }

        foreach (MentorPermissionService::PILOT_CATEGORY_ROLE_MAP as $category => $expectedRole) {
            $code = MentorPermissionService::PILOT_CATEGORY_QUALIFICATION_MAP[$category];
            $ctsCallsign = MentorPermissionService::QUALIFICATION_CTS_MENTOR_POSITION_MAP[$code]
                ?? MentorPermissionService::QUALIFICATION_CTS_POSITION_MAP[$code];

            $mentor = $this->createAccountWithMember();
            CtsPosition::firstOrCreate(['callsign' => $ctsCallsign]);
            $qualification = $this->getOrCreateQualification($code);

            $this->service->assignToMentorable($mentor, $qualification, $actor, $category);

            $this->assertTrue($mentor->fresh()->hasRole($expectedRole), $category);
        }
    }

    #[Test]
    public function it_keeps_a_shared_role_if_another_category_with_the_same_role_still_has_permissions(): void
    {
        $actor = Account::factory()->create();
        $mentor = $this->createAccountWithMember();
        $categoryOne = 'Heathrow GMC';
        $categoryTwo = 'Heathrow AIR';
        $sharedRole = MentorPermissionService::ATC_CATEGORY_ROLE_MAP[$categoryOne];

        $positionOne = $this->createTrainingPosition($categoryOne, ['EGLL_GMC']);
        $positionTwo = $this->createTrainingPosition($categoryTwo, ['EGLL_APP']);

        $this->service->assignToMentorable($mentor, $positionOne, $actor, $categoryOne);
        $this->service->assignToMentorable($mentor, $positionTwo, $actor, $categoryTwo);

        $this->assertTrue($mentor->fresh()->hasRole($sharedRole));

        $this->service->revokeFromCategory($mentor, $categoryOne);

        $this->assertTrue($mentor->fresh()->hasRole($sharedRole));
    }

    #[Test]
    public function it_queries_accounts_with_atc_and_pilot_mentoring_only_in_the_given_category(): void
    {
        $actor = Account::factory()->create();
        $mentorInCategory = Account::factory()->create();
        $otherCategoryMentor = Account::factory()->create();

        $category = 'S2 Training';
        $otherCategory = 'S3 Training';

        $positionHere = $this->createTrainingPosition($category, ['LBLTEST_S2_A']);
        $positionElsewhere = $this->createTrainingPosition($otherCategory, ['LBLTEST_S3_A']);

        $this->createMentorAssignment($mentorInCategory, $positionHere, $actor);
        $this->createMentorAssignment($otherCategoryMentor, $positionElsewhere, $actor);

        $ids = $this->service->accountsWithMentoringInCategoryQuery($category)->pluck('id')->all();

        $this->assertContains($mentorInCategory->id, $ids);
        $this->assertNotContains($otherCategoryMentor->id, $ids);

        // Pilot mentoring is matched via the qualification mapped to the category.
        $pilotMentor = Account::factory()->create();

        CtsPosition::firstOrCreate(['callsign' => 'P2_SEIR(A)']);
        $qualification = $this->getOrCreateQualification('IR');

        $this->createMentorAssignment($pilotMentor, $qualification, $actor);

        $p2Ids = $this->service->accountsWithMentoringInCategoryQuery('P2 Training')->pluck('id')->all();
        $p1Ids = $this->service->accountsWithMentoringInCategoryQuery('P1 Training')->pluck('id')->all();

        $this->assertContains($pilotMentor->id, $p2Ids);
        $this->assertNotContains($pilotMentor->id, $p1Ids);
    }

    #[Test]
    public function it_resolves_students_from_training_places_on_the_given_callsigns(): void
    {
        $inScopeStudent = $this->createStudentOnTrainingPlace(
            $this->createTrainingPosition('S3 Training', ['EGLL_APP'])
        );
        $outOfScopeStudent = $this->createStudentOnTrainingPlace(
            $this->createTrainingPosition('C1 Training', ['EGTT_CTR'])
        );

        // Scoped to the positions matched rather than the whole category.
        $studentElsewhereInCategory = $this->createStudentOnTrainingPlace(
            $this->createTrainingPosition('S3 Training', ['EGKK_APP'])
        );
        $studentWithoutCallsigns = $this->createStudentOnTrainingPlace($this->createTrainingPosition('S3 Training', []));

        $accountIds = $this->service->studentAccountIdsForCallsigns(['EGLL_APP']);

        $this->assertContains($inScopeStudent->id, $accountIds);
        $this->assertNotContains($outOfScopeStudent->id, $accountIds);
        $this->assertNotContains($studentElsewhereInCategory->id, $accountIds);
        $this->assertNotContains($studentWithoutCallsigns->id, $accountIds);

        $this->assertSame([], $this->service->studentAccountIdsForCallsigns([]));
        $this->assertTrue($this->service->trainingPlacesForCallsigns([])->isEmpty());
    }

    private function createStudentOnTrainingPlace(TrainingPosition $trainingPosition): Account
    {
        $student = $this->createAccountWithMember();

        TrainingPlace::withoutEvents(function () use ($student, $trainingPosition): void {
            TrainingPlace::factory()->forTrainingPosition($trainingPosition)->create([
                'account_id' => $student->id,
            ]);
        });

        return $student;
    }

    private function createMentorAssignment(Account $account, TrainingPosition|Qualification $mentorable, Account $actor): void
    {
        MentorTrainingPosition::query()->create([
            'account_id' => $account->id,
            'mentorable_type' => $mentorable::class,
            'mentorable_id' => $mentorable->id,
            'created_by' => $actor->id,
        ]);
    }

    private function createAccountWithMember(): Account
    {
        $account = Account::factory()->create();
        Member::factory()->create(['cid' => $account->id]);

        return $account->fresh();
    }

    private function createTrainingPosition(string $category, array $ctsCallsigns): TrainingPosition
    {
        foreach ($ctsCallsigns as $callsign) {
            CtsPosition::firstOrCreate(['callsign' => $callsign]);
        }

        return TrainingPosition::factory()->create([
            'category' => $category,
            'cts_positions' => $ctsCallsigns,
        ]);
    }

    private function getOrCreateQualification(string $code): Qualification
    {
        return Qualification::firstWhere('code', $code) ?? Qualification::factory()->create([
            'code' => $code,
            'type' => $code === 'TFP' ? 'pilot_virtual' : 'pilot',
            'vatsim' => 0,
        ]);
    }
}
