<?php

namespace Tests\Feature\TrainingPanel\Mentor;

use App\Enums\FieldScore;
use App\Filament\Training\Pages\Mentor\ViewMentoringReport;
use App\Livewire\Training\CriteriaCategoryTable;
use App\Livewire\Training\SessionCriteriaTable;
use App\Models\Cts\CancelReason;
use App\Models\Cts\Member;
use App\Models\Cts\ProgSheet;
use App\Models\Cts\ProgSheetCategory;
use App\Models\Cts\ProgSheetField;
use App\Models\Cts\ReportSheet;
use App\Models\Cts\Session;
use App\Models\Mship\Account;
use App\Models\Training\Mentoring\MentorTrainingPosition;
use App\Models\Training\TrainingPlace\TrainingPlace;
use App\Models\Training\TrainingPosition\TrainingPosition;
use App\Services\Training\MentoringReportAccessService;
use App\Services\Training\MentorPermissionService;
use Illuminate\Support\Carbon;
use Livewire\Features\SupportLockedProperties\CannotUpdateLockedPropertyException;
use Livewire\Livewire;
use PHPUnit\Framework\Attributes\Test;
use Spatie\Permission\Models\Role;
use Tests\Feature\TrainingPanel\BaseTrainingPanelTestCase;

class ViewMentoringReportTest extends BaseTrainingPanelTestCase
{
    protected Account $student;

    protected Member $studentMember;

    protected Account $mentor;

    protected Member $mentorMember;

    protected Session $mentoringSession;

    protected ProgSheet $progSheet;

    protected ProgSheetCategory $category;

    protected ProgSheetField $field;

    protected ReportSheet $reportSheet;

    protected function setUp(): void
    {
        parent::setUp();

        $this->student = Account::factory()->create();
        $this->studentMember = Member::factory()->forAccount($this->student)->create();

        $this->mentor = Account::factory()->create();
        $this->mentorMember = Member::factory()->forAccount($this->mentor)->create();

        $this->mentoringSession = Session::factory()->create([
            'student_id' => $this->studentMember->id,
            'mentor_id' => $this->mentorMember->id,
            'position' => 'EGLL_APP',
            'progress_sheet_id' => 0,
            'taken_date' => '2025-03-15',
            'taken_from' => '18:00',
            'taken_to' => '20:00',
            'filed' => now(),
        ]);

        $this->giveStudentAnActiveTrainingPlace('S3 Training');

        $this->progSheet = ProgSheet::factory()->create();

        $this->category = ProgSheetCategory::factory()
            ->forProgSheet($this->progSheet->prog_sheet_id)
            ->create(['catName' => 'General Control']);

        $this->field = ProgSheetField::factory()
            ->forProgSheet($this->progSheet->prog_sheet_id)
            ->forCategory($this->category->catId)
            ->create(['field' => 'Radio Telephony']);

        $this->reportSheet = ReportSheet::factory()
            ->forSession($this->mentoringSession->id)
            ->forStudent($this->studentMember->id)
            ->forField($this->field->field_id)
            ->create([
                'prog_sheet_id' => $this->progSheet->prog_sheet_id,
                'field_score' => FieldScore::TEST_STANDARD->value,
                'notes' => 'Excellent RT throughout the session.',
            ]);

        $this->mentoringSession->update(['progress_sheet_id' => $this->progSheet->prog_sheet_id]);
    }

    #[Test]
    public function student_sees_full_report(): void
    {
        $component = Livewire::actingAs($this->student)
            ->test(ViewMentoringReport::class, ['sessionId' => $this->mentoringSession->id])
            ->assertSuccessful()
            ->assertSee($this->student->name)
            ->assertSee((string) $this->student->id)
            ->assertSee($this->mentor->name)
            ->assertSee((string) $this->mentor->id)
            ->assertSee('EGLL_APP')
            ->assertDontSee('Additional Comments')
            ->assertSee('General Control')
            ->assertSee('Radio Telephony')
            ->assertSee('Excellent RT throughout the session.')
            // ATC sessions do not show the pilot Best / Previous / Current labels.
            ->assertDontSee('Best')
            ->assertDontSee('Previous')
            ->assertDontSee('Current')
            // A normal session shows neither the cancelled nor the no-show callout.
            ->assertDontSee('Session Cancelled by')
            ->assertDontSee('This session has been marked as a student no-show.');

        $this->assertTrue(
            $component->instance()->allSessions->contains('id', $this->mentoringSession->id)
        );

        $this->assertNotEmpty($component->instance()->getSessionsByCriteriaTab());

        $component->callAction('viewSessionsOverview')
            ->assertSuccessful();
    }

    #[Test]
    public function authorised_viewers_can_load(): void
    {
        // The mentor who conducted the session.
        Livewire::actingAs($this->mentor)
            ->test(ViewMentoringReport::class, ['sessionId' => $this->mentoringSession->id])
            ->assertSuccessful();

        // Holders of the reports view-all permission.
        $staff = Account::factory()->create();
        $staff->givePermissionTo(MentoringReportAccessService::VIEW_ALL_PERMISSION);

        Livewire::actingAs($staff)
            ->test(ViewMentoringReport::class, ['sessionId' => $this->mentoringSession->id])
            ->assertSuccessful();

        // A user with a mentor training position for the session position.
        $authorisedMentor = Account::factory()->create();
        Member::factory()->forAccount($authorisedMentor)->create();

        $trainingPosition = TrainingPosition::factory()->create([
            'category' => 'S3 Training',
            'cts_positions' => ['EGLL_APP'],
        ]);

        MentorTrainingPosition::create([
            'account_id' => $authorisedMentor->id,
            'mentorable_type' => TrainingPosition::class,
            'mentorable_id' => $trainingPosition->id,
            'created_by' => $authorisedMentor->id,
        ]);

        Livewire::actingAs($authorisedMentor)
            ->test(ViewMentoringReport::class, ['sessionId' => $this->mentoringSession->id])
            ->assertSuccessful();

        // A TGI for the training group, even once the student has no training place (runs last: deletes the place).
        Role::firstOrCreate(['name' => 'ATC APP Instructor', 'guard_name' => 'web']);

        $tgi = Account::factory()->create();
        $tgi->assignRole('ATC APP Instructor');

        TrainingPlace::query()->where('account_id', $this->student->id)->get()->each(fn ($place) => $place->delete());

        Livewire::actingAs($tgi)
            ->test(ViewMentoringReport::class, ['sessionId' => $this->mentoringSession->id])
            ->assertSuccessful();
    }

    #[Test]
    public function it_denies_the_mentor_who_conducted_the_session_once_the_student_loses_their_training_place(): void
    {
        TrainingPlace::query()->where('account_id', $this->student->id)->get()->each(fn ($place) => $place->delete());

        Livewire::actingAs($this->mentor)
            ->test(ViewMentoringReport::class, ['sessionId' => $this->mentoringSession->id])
            ->assertForbidden();
    }

    #[Test]
    public function it_denies_an_assigned_mentor_once_the_student_loses_their_training_place(): void
    {
        $authorisedMentor = Account::factory()->create();
        Member::factory()->forAccount($authorisedMentor)->create();

        $trainingPosition = TrainingPosition::factory()->create([
            'category' => 'S3 Training',
            'cts_positions' => ['EGLL_APP'],
        ]);

        MentorTrainingPosition::create([
            'account_id' => $authorisedMentor->id,
            'mentorable_type' => TrainingPosition::class,
            'mentorable_id' => $trainingPosition->id,
            'created_by' => $authorisedMentor->id,
        ]);

        TrainingPlace::query()->where('account_id', $this->student->id)->get()->each(fn ($place) => $place->delete());

        Livewire::actingAs($authorisedMentor)
            ->test(ViewMentoringReport::class, ['sessionId' => $this->mentoringSession->id])
            ->assertForbidden();
    }

    #[Test]
    public function it_denies_viewing_an_unfiled_report(): void
    {
        $unfiledSession = Session::factory()->create([
            'student_id' => $this->studentMember->id,
            'mentor_id' => $this->mentorMember->id,
            'position' => 'EGLL_APP',
            'progress_sheet_id' => $this->progSheet->prog_sheet_id,
            'taken_date' => '2025-03-10',
            'taken_from' => '18:00',
            'taken_to' => '20:00',
            'filed' => null,
        ]);

        Livewire::actingAs($this->student)
            ->test(ViewMentoringReport::class, ['sessionId' => $unfiledSession->id])
            ->assertForbidden();

        Livewire::actingAs($this->mentor)
            ->test(ViewMentoringReport::class, ['sessionId' => $unfiledSession->id])
            ->assertForbidden();
    }

    #[Test]
    public function it_denies_an_unrelated_user_and_a_different_student(): void
    {
        $unrelatedUser = Account::factory()->create();

        $otherStudent = Account::factory()->create();
        Member::factory()->forAccount($otherStudent)->create();

        $this->mock(MentorPermissionService::class, fn ($mock) => $mock
            ->shouldReceive('getCtsCallsignsForMentorable')->andReturn([])
            ->shouldReceive('getAssignedCtsCallsigns')->andReturn([])
            ->shouldReceive('resolveCategoryForCtsCallsign')->andReturn(null)
        );

        Livewire::actingAs($unrelatedUser)
            ->test(ViewMentoringReport::class, ['sessionId' => $this->mentoringSession->id])
            ->assertForbidden();

        Livewire::actingAs($otherStudent)
            ->test(ViewMentoringReport::class, ['sessionId' => $this->mentoringSession->id])
            ->assertForbidden();
    }

    private function giveStudentAnActiveTrainingPlace(string $category): TrainingPlace
    {
        return TrainingPlace::factory()
            ->forTrainingPosition(TrainingPosition::factory()->create([
                'category' => $category,
                'cts_positions' => ['EGLL_APP'],
            ]))
            ->createQuietly(['account_id' => $this->student->id]);
    }

    #[Test]
    public function test_additional_comments_section_is_visible_and_renders_html_when_comments_field_exists(): void
    {
        ReportSheet::factory()
            ->forSession($this->mentoringSession->id)
            ->forStudent($this->studentMember->id)
            ->create([
                'field_id' => 0,
                'prog_sheet_id' => $this->progSheet->prog_sheet_id,
                'notes' => '<p>Well done on <strong>vectors</strong> today.</p>',
            ]);

        Livewire::actingAs($this->student)
            ->test(ViewMentoringReport::class, ['sessionId' => $this->mentoringSession->id])
            ->assertSee('Additional Comments')
            ->assertSee('vectors', false);
    }

    #[Test]
    public function test_hides_field_notes_entry_when_notes_are_blank(): void
    {
        $this->reportSheet->update(['notes' => '']);

        Livewire::actingAs($this->student)
            ->test(ViewMentoringReport::class, ['sessionId' => $this->mentoringSession->id])
            ->assertSuccessful()
            ->assertDontSee('Excellent RT throughout the session.');
    }

    #[Test]
    public function test_displays_multiple_categories_and_multiple_fields_within_a_category(): void
    {
        $category2 = ProgSheetCategory::factory()
            ->forProgSheet($this->progSheet->prog_sheet_id)
            ->create(['catName' => 'Separation Standards']);

        $field2 = ProgSheetField::factory()
            ->forProgSheet($this->progSheet->prog_sheet_id)
            ->forCategory($category2->catId)
            ->create(['field' => 'Horizontal Separation']);

        ReportSheet::factory()
            ->forSession($this->mentoringSession->id)
            ->forStudent($this->studentMember->id)
            ->forField($field2->field_id)
            ->create([
                'prog_sheet_id' => $this->progSheet->prog_sheet_id,
                'field_score' => FieldScore::GOOD->value,
                'notes' => '',
            ]);

        $field3 = ProgSheetField::factory()
            ->forProgSheet($this->progSheet->prog_sheet_id)
            ->forCategory($this->category->catId)
            ->create(['field' => 'Phraseology']);

        ReportSheet::factory()
            ->forSession($this->mentoringSession->id)
            ->forStudent($this->studentMember->id)
            ->forField($field3->field_id)
            ->create([
                'prog_sheet_id' => $this->progSheet->prog_sheet_id,
                'field_score' => FieldScore::DEVELOPING->value,
                'notes' => 'Needs improvement on phraseology.',
            ]);

        Livewire::actingAs($this->student)
            ->test(ViewMentoringReport::class, ['sessionId' => $this->mentoringSession->id])
            ->assertSee('General Control')
            ->assertSee('Separation Standards')
            ->assertSee('Horizontal Separation')
            ->assertSee('Radio Telephony')
            ->assertSee('Phraseology')
            ->assertSee('Needs improvement on phraseology.');
    }

    public static function fieldScoreProvider(): array
    {
        return [
            'not applicable' => [FieldScore::NOT_APPLICABLE],
            'covered' => [FieldScore::COVERED],
            'developing' => [FieldScore::DEVELOPING],
            'good' => [FieldScore::GOOD],
            'test standard' => [FieldScore::TEST_STANDARD],
        ];
    }

    #[Test]
    public function other_sessions_scoping(): void
    {
        $sameSheetSession = fn (string $takenDate) => Session::factory()->create([
            'student_id' => $this->studentMember->id,
            'mentor_id' => $this->mentorMember->id,
            'position' => 'EGLL_APP',
            'progress_sheet_id' => $this->progSheet->prog_sheet_id,
            'taken_date' => $takenDate,
            'filed' => now(),
        ]);

        $older = $sameSheetSession('2024-11-01');
        $previousSession = $sameSheetSession('2025-01-10');
        $newer = $sameSheetSession('2025-02-01');

        $differentPositionSession = Session::factory()->create([
            'student_id' => $this->studentMember->id,
            'mentor_id' => $this->mentorMember->id,
            'position' => 'EGLL_TWR',
            'taken_date' => '2025-01-05',
            'filed' => now(),
        ]);

        $otherStudentSession = Session::factory()->create([
            'student_id' => Member::factory()->create()->id,
            'mentor_id' => $this->mentorMember->id,
            'position' => 'EGLL_APP',
            'taken_date' => '2025-01-08',
            'filed' => now(),
        ]);

        $oldSheetSession = Session::factory()->create([
            'student_id' => $this->studentMember->id,
            'mentor_id' => $this->mentorMember->id,
            'position' => 'EGLL_APP',
            'taken_date' => '2024-06-01',
            'progress_sheet_id' => ProgSheet::factory()->create()->prog_sheet_id,
            'filed' => now(),
        ]);

        $component = Livewire::actingAs($this->student)
            ->test(ViewMentoringReport::class, ['sessionId' => $this->mentoringSession->id])
            ->assertSee('Other Sessions');

        $otherSessionIds = $component->instance()->otherSessions->pluck('id');

        $this->assertTrue($otherSessionIds->contains($previousSession->id));
        $this->assertFalse($otherSessionIds->contains($differentPositionSession->id));
        $this->assertFalse($otherSessionIds->contains($otherStudentSession->id));

        // Most recent first.
        $this->assertSame(
            [$newer->id, $previousSession->id, $older->id],
            $otherSessionIds->intersect([$older->id, $previousSession->id, $newer->id])->values()->all(),
        );

        $this->assertFalse($component->instance()->allSessions->contains('id', $oldSheetSession->id));

        $headings = array_map(fn ($s) => $s->getHeading(), $component->instance()->getSessionsBySessionTab());

        $this->assertContains(Carbon::parse('2025-03-15')->toPanelDate(), $headings);
        $this->assertContains(Carbon::parse('2025-01-10')->toPanelDate(), $headings);
    }

    #[Test]
    public function test_it_displays_session_cancelled_callout_with_correct_details(): void
    {
        $cancellingMember = Member::factory()->create(['name' => 'John Doe']);

        CancelReason::factory()->create([
            'sesh_id' => $this->mentoringSession->id,
            'sesh_type' => 'ME',
            'reason' => 'Family emergency.',
            'reason_by' => $cancellingMember->id,
        ]);

        $this->mentoringSession->update([
            'cancelled_datetime' => '2025-03-15 16:00:00',
        ]);

        Livewire::actingAs($this->student)
            ->test(ViewMentoringReport::class, ['sessionId' => $this->mentoringSession->id])
            ->assertSee('Session Cancelled by John Doe')
            ->assertSee('Family emergency.')
            ->assertSee('2 hours notice given');
    }

    #[Test]
    public function test_it_displays_student_no_show_callout_with_correct_historical_counter(): void
    {
        Session::factory()->create([
            'student_id' => $this->studentMember->id,
            'noShow' => true,
        ]);

        $this->mentoringSession->update([
            'noShow' => true,
        ]);

        Livewire::actingAs($this->student)
            ->test(ViewMentoringReport::class, ['sessionId' => $this->mentoringSession->id])
            ->assertSee('This session has been marked as a student no-show.')
            ->assertSee('Total student no-shows recorded: 2');
    }

    #[Test]
    public function test_pilot_session_shows_best_previous_current_labels_and_best_excludes_later_sessions(): void
    {
        $this->mentoringSession->update(['position' => 'P1_PPL(A)']);
        $this->reportSheet->update(['field_score' => FieldScore::DEVELOPING->value]);

        $laterSession = Session::factory()->create([
            'student_id' => $this->studentMember->id,
            'mentor_id' => $this->mentorMember->id,
            'position' => 'P1_PPL(A)',
            'progress_sheet_id' => $this->progSheet->prog_sheet_id,
            'taken_date' => '2025-03-20',
            'filed' => now(),
        ]);

        ReportSheet::factory()
            ->forSession($laterSession->id)
            ->forStudent($this->studentMember->id)
            ->forField($this->field->field_id)
            ->create([
                'prog_sheet_id' => $this->progSheet->prog_sheet_id,
                'field_score' => FieldScore::TEST_STANDARD->value,
            ]);

        Livewire::actingAs($this->student)
            ->test(ViewMentoringReport::class, ['sessionId' => $this->mentoringSession->id])
            ->assertSee('Best')
            ->assertSee('Previous')
            ->assertSee('Current')
            ->assertDontSee('Test Standard');
    }

    #[Test]
    public function session_criteria_table_prevents_switching_to_another_session(): void
    {
        $otherSession = Session::factory()->create([
            'student_id' => $this->studentMember->id,
            'mentor_id' => $this->mentorMember->id,
            'position' => 'EGLL_APP',
            'progress_sheet_id' => $this->progSheet->prog_sheet_id,
            'taken_date' => '2025-03-20',
            'filed' => now(),
        ]);

        $this->expectException(CannotUpdateLockedPropertyException::class);

        Livewire::actingAs($this->student)
            ->test(SessionCriteriaTable::class, ['sessionId' => $this->mentoringSession->id])
            ->set('sessionId', $otherSession->id);
    }

    #[Test]
    public function criteria_category_table_prevents_switching_to_other_sessions(): void
    {
        $this->expectException(CannotUpdateLockedPropertyException::class);

        Livewire::actingAs($this->student)
            ->test(CriteriaCategoryTable::class, [
                'currentSessionId' => $this->mentoringSession->id,
                'sessionIds' => [$this->mentoringSession->id],
                'categoryName' => $this->category->catName,
            ])
            ->set('sessionIds', [999999]);
    }
}
