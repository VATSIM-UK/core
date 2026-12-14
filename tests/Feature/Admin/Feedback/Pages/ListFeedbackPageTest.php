<?php

namespace Tests\Feature\Admin\Feedback\Pages;

use App\Filament\Admin\Resources\Feedback\FeedbackResource;
use App\Filament\Admin\Resources\Feedback\Pages\ListFeedback;
use App\Models\Mship\Account;
use App\Models\Mship\Feedback\Answer;
use App\Models\Mship\Feedback\Feedback;
use App\Models\Mship\Feedback\Form;
use App\Models\Mship\Feedback\Question;
use Filament\Actions\Testing\TestAction;
use Livewire\Livewire;
use Tests\Feature\Admin\BaseAdminTestCase;

class ListFeedbackPageTest extends BaseAdminTestCase
{
    public function test_bulk_action_feedback_hidden_without_permission()
    {
        $form = factory(Form::class)->create(['slug' => 'atc']);
        factory(Feedback::class)->create(['form_id' => $form->id]);

        $this->adminUser->givePermissionTo('feedback.access');
        $this->adminUser->givePermissionTo("feedback.view-type.{$form->slug}");

        Livewire::actingAs($this->adminUser);
        Livewire::test(ListFeedback::class)
            ->assertActionHidden(TestAction::make('action_feedback')->table()->bulk())
            ->assertActionHidden(TestAction::make('send_feedback')->table()->bulk());
    }

    public function test_only_lists_feedback_of_permitted_types()
    {
        $atcForm = factory(Form::class)->create(['slug' => 'atc']);
        $pilotForm = factory(Form::class)->create(['slug' => 'pilot']);
        $atcFeedback = factory(Feedback::class)->create(['form_id' => $atcForm->id]);
        $pilotFeedback = factory(Feedback::class)->create(['form_id' => $pilotForm->id]);

        $this->adminUser->givePermissionTo('feedback.access');
        $this->adminUser->givePermissionTo('feedback.view-type.pilot');

        Livewire::actingAs($this->adminUser);
        Livewire::test(ListFeedback::class)
            ->assertCanSeeTableRecords([$pilotFeedback])
            ->assertCanNotSeeTableRecords([$atcFeedback]);

        // The wildcard type permission lists all feedback types.
        $this->adminUser->givePermissionTo('feedback.view-type.*');
        Livewire::actingAs($this->adminUser->fresh());

        Livewire::test(ListFeedback::class)
            ->assertCanSeeTableRecords([$atcFeedback, $pilotFeedback]);
    }

    public function test_does_not_list_own_feedback_without_view_own_permission()
    {
        $form = factory(Form::class)->create(['slug' => 'atc']);
        $ownFeedback = factory(Feedback::class)->create(['form_id' => $form->id, 'account_id' => $this->adminUser->id]);
        $otherFeedback = factory(Feedback::class)->create(['form_id' => $form->id]);

        $this->adminUser->givePermissionTo('feedback.access');
        $this->adminUser->givePermissionTo('feedback.view-type.atc');

        Livewire::actingAs($this->adminUser);
        Livewire::test(ListFeedback::class)
            ->assertCanSeeTableRecords([$otherFeedback])
            ->assertCanNotSeeTableRecords([$ownFeedback]);
    }

    public function test_view_action_only_exposes_submitter_account_id_with_permission()
    {
        $this->adminUser->givePermissionTo('feedback.access');
        $this->adminUser->givePermissionTo('feedback.view-type.atc');

        $this->actingAs($this->adminUser);

        $data = FeedbackResource::withoutSubmitterData([
            'submitter_account_id' => '1234567',
            'comment' => 'some feedback',
        ]);

        $this->assertArrayNotHasKey('submitter_account_id', $data);
        $this->assertSame('some feedback', $data['comment']);

        $this->adminUser->givePermissionTo('feedback.view-submitter');
        $this->actingAs($this->adminUser->fresh());

        $data = FeedbackResource::withoutSubmitterData([
            'submitter_account_id' => '1234567',
        ]);

        $this->assertSame('1234567', $data['submitter_account_id']);
    }

    public function test_bulk_action_skips_feedback_of_unpermitted_types()
    {
        $atcForm = factory(Form::class)->create(['slug' => 'atc']);
        $pilotForm = factory(Form::class)->create(['slug' => 'pilot']);
        $atcFeedback = factory(Feedback::class)->create(['form_id' => $atcForm->id]);
        $pilotFeedback = factory(Feedback::class)->create(['form_id' => $pilotForm->id]);

        $this->adminUser->givePermissionTo('feedback.access');
        $this->adminUser->givePermissionTo('feedback.view-type.pilot');
        $this->adminUser->givePermissionTo('feedback.action');

        Livewire::actingAs($this->adminUser);
        Livewire::test(ListFeedback::class)
            ->selectTableRecords([$atcFeedback->id, $pilotFeedback->id])
            ->callAction(TestAction::make('action_feedback')->table()->bulk(), data: [
                'comment' => 'Bulk actioned as part of review.',
            ]);

        $this->assertNull($atcFeedback->fresh()->actioned_at);
        $this->assertNotNull($pilotFeedback->fresh()->actioned_at);
    }

    public function test_bulk_action_feedback_marks_records_as_actioned()
    {
        $form = factory(Form::class)->create(['slug' => 'atc']);
        $feedback1 = factory(Feedback::class)->create(['form_id' => $form->id]);
        $feedback2 = factory(Feedback::class)->create(['form_id' => $form->id]);
        $feedback3 = factory(Feedback::class)->create(['form_id' => $form->id]);

        $this->adminUser->givePermissionTo('feedback.access');
        $this->adminUser->givePermissionTo("feedback.view-type.{$form->slug}");
        $this->adminUser->givePermissionTo('feedback.action');

        Livewire::actingAs($this->adminUser);
        Livewire::test(ListFeedback::class)
            ->assertActionVisible(TestAction::make('action_feedback')->table()->bulk())
            ->selectTableRecords([$feedback1->id, $feedback2->id])
            ->callAction(TestAction::make('action_feedback')->table()->bulk(), data: [
                'comment' => 'Bulk actioned as part of review.',
            ]);

        $this->assertNotNull($feedback1->fresh()->actioned_at);
        $this->assertNotNull($feedback2->fresh()->actioned_at);
        $this->assertEquals('Bulk actioned as part of review.', $feedback1->fresh()->actioned_comment);
        $this->assertEquals($this->adminUser->id, $feedback1->fresh()->actioned_by_id);
        // Third feedback was not selected, should remain un-actioned
        $this->assertNull($feedback3->fresh()->actioned_at);
    }

    public function test_bulk_send_feedback_marks_records_as_sent_and_actioned()
    {
        $form = factory(Form::class)->create(['slug' => 'atc']);
        $feedback1 = factory(Feedback::class)->create(['form_id' => $form->id]);
        $feedback2 = factory(Feedback::class)->create(['form_id' => $form->id]);

        $this->adminUser->givePermissionTo('feedback.access');
        $this->adminUser->givePermissionTo("feedback.view-type.{$form->slug}");
        $this->adminUser->givePermissionTo('feedback.action');

        Livewire::actingAs($this->adminUser);
        Livewire::test(ListFeedback::class)
            ->assertActionVisible(TestAction::make('send_feedback')->table()->bulk())
            ->selectTableRecords([$feedback1->id])
            ->callAction(TestAction::make('send_feedback')->table()->bulk(), data: [
                'comment' => 'Bulk sent as part of review.',
            ]);

        $feedback1 = $feedback1->fresh();

        $this->assertNotNull($feedback1->sent_at);
        $this->assertNotNull($feedback1->actioned_at);
        $this->assertEquals('Bulk sent as part of review.', $feedback1->sent_comment);
        // Verify it also auto-actioned
        $this->assertNotNull($feedback1->actioned_at);

        // Second feedback was not selected
        $this->assertNull($feedback2->fresh()->sent_at);
        $this->assertNull($feedback2->fresh()->actioned_at);
    }

    public function test_search_by_submitter_name_only_with_permission()
    {
        $form = factory(Form::class)->create(['slug' => 'atc']);
        $submitter = Account::factory()->create(['name_first' => 'Searchable', 'name_last' => 'Submitter']);
        $feedback = factory(Feedback::class)->create(['form_id' => $form->id, 'submitter_account_id' => $submitter->id]);

        $this->adminUser->givePermissionTo('feedback.access');
        $this->adminUser->givePermissionTo("feedback.view-type.{$form->slug}");

        // Searching by submitter name must not leak who submitted feedback.
        Livewire::actingAs($this->adminUser);
        Livewire::test(ListFeedback::class)
            ->searchTable('Submitter')
            ->assertCanNotSeeTableRecords([$feedback]);

        $this->adminUser->givePermissionTo('feedback.view-submitter');
        Livewire::actingAs($this->adminUser->fresh());

        Livewire::test(ListFeedback::class)
            ->searchTable('Submitter')
            ->assertCanSeeTableRecords([$feedback]);
    }

    public function test_position_filter_matches_starts_with()
    {
        $form = factory(Form::class)->create(['slug' => 'atc']);
        $positionQuestion = factory(Question::class)->create(['slug' => 'callsign3']);

        $egkkFeedback = factory(Feedback::class)->create(['form_id' => $form->id]);
        factory(Answer::class)->create(['feedback_id' => $egkkFeedback->id, 'question_id' => $positionQuestion->id, 'response' => 'EGKK_APP']);

        $egpdFeedback = factory(Feedback::class)->create(['form_id' => $form->id]);
        factory(Answer::class)->create(['feedback_id' => $egpdFeedback->id, 'question_id' => $positionQuestion->id, 'response' => 'EGPD_TWR']);

        $this->adminUser->givePermissionTo('feedback.access');
        $this->adminUser->givePermissionTo("feedback.view-type.{$form->slug}");

        Livewire::actingAs($this->adminUser);
        Livewire::test(ListFeedback::class)
            ->filterTable('position', ['position' => 'EGKK'])
            ->assertCanSeeTableRecords([$egkkFeedback])
            ->assertCanNotSeeTableRecords([$egpdFeedback]);
    }
}
