<?php

namespace Tests\Feature\TrainingPanel\Exams;

use App\Livewire\Training\ExamRequestsTable;
use App\Models\Cts\ExamBooking;
use App\Models\Cts\ExamSetup;
use App\Models\Cts\Member;
use App\Models\Cts\PracticalExaminers;
use App\Models\Mship\Account;
use App\Models\Mship\Qualification;
use App\Models\Training\Availability;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;
use Livewire\Livewire;
use PHPUnit\Framework\Attributes\Test;
use Spatie\Permission\Models\Role;
use Tests\Feature\TrainingPanel\BaseTrainingPanelTestCase;

class ExamRequestsTableTest extends BaseTrainingPanelTestCase
{
    protected Account $studentAccount;

    protected Member $studentMember;

    protected ExamBooking $examBooking;

    protected Availability $availability;

    protected function setUp(): void
    {
        parent::setUp();

        // Give the panel user exam access permissions and TWR conduct permission
        $this->panelUser->givePermissionTo('training.exams.access');
        $this->panelUser->givePermissionTo('training.exams.conduct.twr');

        // Create a student account and member
        $this->studentAccount = Account::factory()->createQuietly();
        $this->studentMember = Member::factory()->forAccount($this->studentAccount)->create();

        // Attach an ATC qualification (vatsim rating 3) to the panel user (as examiner)
        $atcQualification = Qualification::code('S2')->firstOrFail();
        $this->panelUser->qualifications()->attach($atcQualification->id);

        // Create an unaccepted exam booking
        $this->examBooking = ExamBooking::factory()->create([
            'student_id' => $this->studentMember->id,
            'taken' => 0, // Not yet accepted
            'finished' => ExamBooking::NOT_FINISHED_FLAG,
            'exam' => 'TWR',
            'position_1' => 'EGKK_TWR',
            'student_rating' => 1,
        ]);

        // Create student availability
        $this->availability = Availability::factory()
            ->forAccount($this->studentAccount->id)
            ->future()
            ->timeRange('14:00:00', '18:00:00')
            ->create();
    }

    /**
     * Create a CTS member whose Core account has the examiner role matching
     * the exam scope used by the selector (S1=TWR, S2=APP, S3=CTR).
     */
    protected function createExaminerMemberForScope(string $scopeColumn): Member
    {
        $examinerAccount = Account::factory()->createQuietly();
        $examinerMember = Member::factory()->forAccount($examinerAccount)->create(['examiner' => true]);

        $roleName = [
            'OBS' => 'ATC Examiner (OBS)',
            'S1' => 'ATC Examiner (TWR)',
            'S2' => 'ATC Examiner (APP)',
            'S3' => 'ATC Examiner (CTR)',
            'P1' => 'Pilot Examiner (P1)',
            'P2' => 'Pilot Examiner (P2)',
            'P3' => 'Pilot Examiner (P3)',
        ][$scopeColumn] ?? throw new \InvalidArgumentException("Unknown test scope '{$scopeColumn}'.");

        // Insert directly to avoid firing the RoleAssigned listeners.
        DB::table('mship_account_role')->insert([
            'role_id' => Role::findByName($roleName)->id,
            'model_type' => $examinerAccount->getMorphClass(),
            'model_id' => $examinerAccount->id,
        ]);

        return $examinerMember;
    }

    protected function createPendingExam(string $level, string $position): ExamBooking
    {
        return ExamBooking::factory()->create([
            'student_id' => $this->studentMember->id,
            'taken' => 0,
            'finished' => ExamBooking::NOT_FINISHED_FLAG,
            'exam' => $level,
            'position_1' => $position,
        ]);
    }

    protected function createTrainingPanelUser(string ...$permissions): Account
    {
        $user = Account::factory()->createQuietly();
        Member::factory()->forAccount($user)->create();
        $user->givePermissionTo('training.access', ...$permissions);

        return $user;
    }

    #[Test]
    public function it_lists_only_pending_exams_in_scope()
    {
        // Give user permission for both TWR and APP
        $this->panelUser->givePermissionTo('training.exams.conduct.app');

        $appExam = $this->createPendingExam('APP', 'EGKK_APP');

        // Lowercase exam level should still match the TWR permission
        $lowerCaseExam = $this->createPendingExam('twr', 'EGLL_TWR');

        // Already accepted exam
        $acceptedExam = ExamBooking::factory()->create([
            'student_id' => $this->studentMember->id,
            'taken' => 1,
            'finished' => ExamBooking::NOT_FINISHED_FLAG,
        ]);
        PracticalExaminers::create([
            'examid' => $acceptedExam->id,
            'senior' => $this->panelUser->member->id,
        ]);

        // Finished exam
        $finishedExam = ExamBooking::factory()->create([
            'student_id' => $this->studentMember->id,
            'taken' => 0,
            'finished' => ExamBooking::FINISHED_FLAG,
            'exam' => 'TWR',
            'position_1' => 'EGKK_TWR',
        ]);

        Livewire::actingAs($this->panelUser)
            ->test(ExamRequestsTable::class)
            ->assertSuccessful()
            ->assertSee((string) $this->studentAccount->id) // CID
            ->assertSee('TWR') // Exam level
            ->assertSee('EGKK_TWR') // Position
            ->assertSee('APP')
            ->assertSee('EGKK_APP')
            ->assertSee('EGLL_TWR')
            ->assertCanNotSeeTableRecords([$acceptedExam, $finishedExam])
            ->assertTableActionVisible('Accept', $this->examBooking)
            ->assertTableActionVisible('Accept', $appExam)
            ->assertTableActionVisible('Accept', $lowerCaseExam);
    }

    #[Test]
    public function it_populates_availability_slots_in_accept_form()
    {
        $component = Livewire::actingAs($this->panelUser)
            ->test(ExamRequestsTable::class)
            ->assertSuccessful();

        $component->mountTableAction('Accept', $this->examBooking);

        $this->assertNotEmpty($component->instance()->mountedActions);
        $this->assertSame('Accept', $component->instance()->mountedActions[0]['name'] ?? null);
    }

    #[Test]
    public function it_successfully_accepts_exam_and_creates_database_records()
    {
        $startHour = 15;
        $startMinute = 0;
        $endHour = 16;
        $endMinute = 30;

        $component = Livewire::actingAs($this->panelUser)
            ->test(ExamRequestsTable::class)
            ->callTableAction('Accept', $this->examBooking, [
                'availability_slot' => $this->availability->id,
                'start_hour' => $startHour,
                'start_minute' => $startMinute,
                'end_hour' => $endHour,
                'end_minute' => $endMinute,
                'secondary_examiner' => null,
            ]);

        // Verify the exam booking was updated
        $this->examBooking->refresh();

        $expectedStartTime = Carbon::parse($this->availability->starts_at->format('Y-m-d').' '.sprintf('%02d:%02d:00', $startHour, $startMinute));
        $expectedEndTime = Carbon::parse($this->availability->starts_at->format('Y-m-d').' '.sprintf('%02d:%02d:00', $endHour, $endMinute));

        $this->assertEquals(1, $this->examBooking->taken);
        $this->assertEquals($expectedStartTime->format('Y-m-d'), $this->examBooking->taken_date);
        $this->assertEquals($expectedStartTime->format('H:i:s'), $this->examBooking->taken_from);
        $this->assertEquals($expectedEndTime->format('H:i:s'), $this->examBooking->taken_to);
        $this->assertEquals($this->panelUser->member->id, $this->examBooking->exmr_id);
        $this->assertEquals(3, $this->examBooking->exmr_rating); // ATC qualification vatsim rating
        $this->assertEquals(0, $this->examBooking->second_examiner_req);
        $this->assertNotNull($this->examBooking->time_book);

        // Verify the practical examiner record was created
        $practicalExaminer = PracticalExaminers::where('examid', $this->examBooking->id)->first();
        $this->assertNotNull($practicalExaminer);
        $this->assertEquals($this->panelUser->member->id, $practicalExaminer->senior);
        $this->assertNull($practicalExaminer->other);

        // Verify success notification and refresh event
        $component->assertNotified('Exam Accepted');
        $component->assertDispatched('exam-accepted');
    }

    #[Test]
    public function it_rejects_invalid_accept_data()
    {
        // Availability slot longer than 2 hours
        $longAvailability = Availability::factory()
            ->forAccount($this->studentAccount->id)
            ->future()
            ->timeRange('09:00:00', '15:00:00')
            ->create();

        $cases = [
            'shorter than 60 minutes' => [
                'availability_slot' => $this->availability->id,
                'start_hour' => 15,
                'start_minute' => 0,
                'end_hour' => 15,
                'end_minute' => 45,
            ],
            'longer than 2 hours' => [
                'availability_slot' => $longAvailability->id,
                'start_hour' => 9,
                'start_minute' => 0,
                'end_hour' => 12,
                'end_minute' => 0,
            ],
            'non-existent availability slot' => [
                'availability_slot' => 99999,
                'start_hour' => 15,
                'start_minute' => 0,
                'end_hour' => 16,
                'end_minute' => 30,
            ],
        ];

        foreach ($cases as $case => $data) {
            Livewire::actingAs($this->panelUser)
                ->test(ExamRequestsTable::class)
                ->callTableAction('Accept', $this->examBooking, $data);

            $this->examBooking->refresh();
            $this->assertSame(0, (int) $this->examBooking->taken, "Exam was accepted when {$case}.");
        }
    }

    #[Test]
    public function it_scopes_requests_to_conduct_permissions()
    {
        $appExam = $this->createPendingExam('APP', 'EGKK_APP');
        $this->createPendingExam('CTR', 'LON_SC_CTR');

        // User with only TWR permission should only see TWR exam
        Livewire::actingAs($this->createTrainingPanelUser('training.exams.conduct.twr'))
            ->test(ExamRequestsTable::class)
            ->assertSuccessful()
            ->assertSee('TWR')
            ->assertSee('EGKK_TWR')
            ->assertDontSee('APP')
            ->assertDontSee('EGKK_APP')
            ->assertDontSee('CTR')
            ->assertDontSee('LON_SC_CTR');

        // User with only APP permission sees Accept for APP and no TWR exam
        Livewire::actingAs($this->createTrainingPanelUser('training.exams.conduct.app'))
            ->test(ExamRequestsTable::class)
            ->assertSuccessful()
            ->assertTableActionVisible('Accept', $appExam)
            ->assertDontSee('TWR');

        // User with no conduct permissions sees nothing
        Livewire::actingAs($this->createTrainingPanelUser())
            ->test(ExamRequestsTable::class)
            ->assertSuccessful()
            ->assertDontSee('TWR')
            ->assertDontSee('EGKK_TWR');
    }

    #[Test]
    public function it_requires_secondary_examiner_for_app_and_ctr_exams()
    {
        $this->panelUser->givePermissionTo('training.exams.conduct.app', 'training.exams.conduct.ctr');

        $exams = [
            $this->createPendingExam('APP', 'EGKK_APP'),
            $this->createPendingExam('CTR', 'LON_SC_CTR'),
            $this->createPendingExam('app', 'EGKK_APP'), // lowercase
        ];

        foreach ($exams as $exam) {
            Livewire::actingAs($this->panelUser)
                ->test(ExamRequestsTable::class)
                ->callTableAction('Accept', $exam, [
                    'availability_slot' => $this->availability->id,
                    'start_hour' => 15,
                    'start_minute' => 0,
                    'end_hour' => 16,
                    'end_minute' => 30,
                ])
                ->assertHasTableActionErrors(['secondary_examiner']);

            $exam->refresh();
            $this->assertEquals(0, $exam->taken, "{$exam->exam} exam was accepted without a secondary examiner.");
        }
    }

    #[Test]
    public function it_allows_exactly_2_hour_exam_duration()
    {
        // Create an availability slot that covers exactly 2 hours
        $twoHourAvailability = Availability::factory()
            ->forAccount($this->studentAccount->id)
            ->future()
            ->timeRange('14:00:00', '16:00:00') // Exactly 2 hours
            ->create();

        // This should succeed - exactly 2 hours
        Livewire::actingAs($this->panelUser)
            ->test(ExamRequestsTable::class)
            ->callTableAction('Accept', $this->examBooking, [
                'availability_slot' => $twoHourAvailability->id,
                'start_hour' => 14,
                'start_minute' => 0,
                'end_hour' => 16,
                'end_minute' => 0,
            ]);

        // Verify the exam was accepted
        $this->examBooking->refresh();
        $this->assertEquals(1, $this->examBooking->taken);
        $this->assertEquals('14:00:00', $this->examBooking->taken_from);
        $this->assertEquals('16:00:00', $this->examBooking->taken_to);
    }

    #[Test]
    public function it_allows_obs_exams_without_secondary_examiner()
    {
        // Create an OBS exam
        $obsExam = $this->createPendingExam('OBS', 'OBS_GRP_01');

        // Give user OBS permission
        $this->panelUser->givePermissionTo('training.exams.conduct.obs');

        // OBS exam should not require secondary examiner
        Livewire::actingAs($this->panelUser)
            ->test(ExamRequestsTable::class)
            ->callTableAction('Accept', $obsExam, [
                'availability_slot' => $this->availability->id,
                'start_hour' => 15,
                'start_minute' => 0,
                'end_hour' => 16,
                'end_minute' => 30,
                // No secondary_examiner specified - should be fine for OBS
            ]);

        // Verify the exam was accepted
        $obsExam->refresh();
        $this->assertEquals(1, $obsExam->taken);
        $this->assertEquals(0, $obsExam->second_examiner_req);
    }

    #[Test]
    public function it_accepts_app_and_ctr_exams_with_secondary_examiner()
    {
        $this->panelUser->givePermissionTo('training.exams.conduct.app', 'training.exams.conduct.ctr');

        $cases = [
            ['APP', 'EGKK_APP', 'S2'],
            ['CTR', 'LON_SC_CTR', 'S3'],
        ];

        foreach ($cases as [$level, $position, $scope]) {
            $exam = $this->createPendingExam($level, $position);
            $secondaryExaminerMember = $this->createExaminerMemberForScope($scope);

            Livewire::actingAs($this->panelUser)
                ->test(ExamRequestsTable::class)
                ->callTableAction('Accept', $exam, [
                    'availability_slot' => $this->availability->id,
                    'start_hour' => 15,
                    'start_minute' => 0,
                    'end_hour' => 16,
                    'end_minute' => 30,
                    'secondary_examiner' => $secondaryExaminerMember->id,
                ]);

            // Verify the exam was accepted with secondary examiner requirement
            $exam->refresh();
            $this->assertEquals(1, $exam->taken, "{$level} exam was not accepted.");
            $this->assertEquals(1, $exam->second_examiner_req);

            // Verify the practical examiner record includes secondary examiner
            $practicalExaminer = PracticalExaminers::where('examid', $exam->id)->first();
            $this->assertNotNull($practicalExaminer);
            $this->assertEquals($this->panelUser->member->id, $practicalExaminer->senior);
            $this->assertEquals($secondaryExaminerMember->id, $practicalExaminer->other);
        }
    }

    #[Test]
    public function it_sets_second_examiner_req_flag_correctly_for_optional_secondary_examiner()
    {
        $secondaryExaminerMember = $this->createExaminerMemberForScope('S1');

        // Accept TWR exam with optional secondary examiner
        Livewire::actingAs($this->panelUser)
            ->test(ExamRequestsTable::class)
            ->callTableAction('Accept', $this->examBooking, [
                'availability_slot' => $this->availability->id,
                'start_hour' => 15,
                'start_minute' => 0,
                'end_hour' => 16,
                'end_minute' => 30,
                'secondary_examiner' => $secondaryExaminerMember->id,
            ]);

        // Verify the exam was accepted with secondary examiner flag set
        $this->examBooking->refresh();
        $this->assertEquals(1, $this->examBooking->taken);
        $this->assertEquals(1, $this->examBooking->second_examiner_req);

        // Verify the practical examiner record includes secondary examiner
        $practicalExaminer = PracticalExaminers::where('examid', $this->examBooking->id)->first();
        $this->assertNotNull($practicalExaminer);
        $this->assertEquals($this->panelUser->member->id, $practicalExaminer->senior);
        $this->assertEquals($secondaryExaminerMember->id, $practicalExaminer->other);
    }

    #[Test]
    public function it_removes_exam_request_with_setup_and_adds_training_note()
    {
        $this->panelUser->givePermissionTo('training.exams.request.remove');

        $examSetup = ExamSetup::create([
            'rts_id' => 1,
            'student_id' => $this->studentMember->id,
            'position_1' => 'EGKK_TWR',
            'exam' => 'TWR',
            'bookid' => $this->examBooking->id,
        ]);

        Livewire::actingAs($this->panelUser)
            ->test(ExamRequestsTable::class)
            ->assertTableActionVisible('removeRequest', $this->examBooking)
            ->callTableAction('removeRequest', $this->examBooking, [
                'reason' => 'Duplicate booking.',
            ]);

        $this->assertDatabaseMissing('exam_book', ['id' => $this->examBooking->id], 'cts');
        $this->assertDatabaseMissing('exam_setup', ['id' => $examSetup->id], 'cts');

        $note = $this->studentAccount->notes()
            ->whereHas('type', fn ($q) => $q->where('short_code', 'training'))
            ->latest()
            ->first();

        $this->assertNotNull($note);
        $this->assertStringContainsString('TWR', $note->content);
        $this->assertStringContainsString('Duplicate booking', $note->content);
    }

    #[Test]
    public function it_hides_remove_request_action_when_user_lacks_permission()
    {
        Livewire::actingAs($this->panelUser)
            ->test(ExamRequestsTable::class)
            ->assertTableActionHidden('removeRequest', $this->examBooking);
    }
}
