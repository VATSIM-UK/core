<?php

namespace Tests\Feature\VisitTransfer\Application;

use App\Enums\VTCheckStatus;
use App\Filament\Admin\Resources\VisitTransfer\VisitTransferApplications\Pages\ViewVisitTransferApplication;
use App\Models\Mship\Account;
use App\Models\Mship\Note\Type;
use App\Models\VisitTransfer\Application;
use App\Models\VisitTransfer\Facility;
use Filament\Actions\Testing\TestAction;
use Livewire\Livewire;
use PHPUnit\Framework\Attributes\Test;
use Tests\Feature\Admin\BaseAdminTestCase;

class ViewApplicationPageTest extends BaseAdminTestCase
{
    protected array $applications = [];

    protected function setUp(): void
    {
        parent::setUp();

        $this->adminUser->givePermissionTo('vt.application.view.*');

        $this->application = Application::factory()->transfer()->create();

    }

    #[Test]
    public function it_does_not_load_if_user_lacks_basic_access()
    {
        Livewire::actingAs(Account::factory()->create())
            ->test(ViewVisitTransferApplication::class, ['record' => $this->application->id])
            ->assertForbidden();
    }

    #[Test]
    public function it_displays_transfer_and_visiting_application_details()
    {
        foreach ([$this->application, Application::factory()->visit()->create()] as $application) {
            $component = Livewire::actingAs($this->adminUser)
                ->test(ViewVisitTransferApplication::class, ['record' => $application->id])
                ->assertSuccessful();

            $component->assertSee($application->public_id);
            $component->assertSee($application->account->full_name);
            $component->assertSee($application->type_string);
            $component->assertSee($application->facility->name);
            $component->assertSee($application->status_string);
        }
    }

    #[Test]
    public function it_shows_the_accept_action_only_with_permission_passed_checks_and_an_acceptable_status()
    {
        $this->updateApplication(['check_outcome_90_day' => VTCheckStatus::Passed, 'check_outcome_50_hours' => VTCheckStatus::Passed]);
        $this->mountPage()->assertActionHidden('accept');

        $this->adminUser->givePermissionTo('vt.application.accept.*');
        $this->mountPage()->assertActionVisible('accept');

        $this->updateApplication(['check_outcome_90_day' => VTCheckStatus::Failed]);
        $this->mountPage()->assertActionHidden('accept');

        $this->updateApplication(['check_outcome_90_day' => VTCheckStatus::Passed, 'status' => Application::STATUS_IN_PROGRESS]);
        $this->mountPage()->assertActionHidden('accept');
    }

    #[Test]
    public function it_shows_the_reject_action_only_with_permission_and_a_rejectable_status()
    {
        $this->mountPage()->assertActionHidden('reject');

        $this->adminUser->givePermissionTo('vt.application.reject.*');
        $this->updateApplication(['check_outcome_90_day' => VTCheckStatus::Failed, 'check_outcome_50_hours' => VTCheckStatus::Failed]);
        $this->mountPage()->assertActionVisible('reject');

        $this->updateApplication(['status' => Application::STATUS_WITHDRAWN]);
        $this->mountPage()->assertActionHidden('reject');
    }

    #[Test]
    public function it_shows_the_complete_action_only_with_permission_for_accepted_applications()
    {
        $this->updateApplication(['status' => Application::STATUS_ACCEPTED]);
        $this->mountPage()->assertActionHidden('complete');

        $this->adminUser->givePermissionTo('vt.application.complete.*');
        $this->mountPage()->assertActionVisible('complete');

        $this->updateApplication(['status' => Application::STATUS_SUBMITTED]);
        $this->mountPage()->assertActionHidden('complete');
    }

    #[Test]
    public function it_shows_the_cancel_action_only_with_permission_for_accepted_applications()
    {
        $this->updateApplication(['status' => Application::STATUS_ACCEPTED]);
        $this->mountPage()->assertActionHidden('cancel');

        $this->adminUser->givePermissionTo('vt.application.cancel.*');
        $this->mountPage()->assertActionVisible('cancel');

        $this->updateApplication(['status' => Application::STATUS_SUBMITTED]);
        $this->mountPage()->assertActionHidden('cancel');
    }

    #[Test]
    public function it_shows_the_override_checks_action_only_with_accept_permission_and_failed_checks()
    {
        $this->updateApplication(['check_outcome_90_day' => VTCheckStatus::Failed, 'check_outcome_50_hours' => VTCheckStatus::Failed]);
        $this->mountPage()->assertActionHidden('override_checks');

        $this->adminUser->givePermissionTo('vt.application.accept.*');
        $this->mountPage()->assertActionVisible('override_checks');

        $this->updateApplication(['check_outcome_90_day' => VTCheckStatus::Passed, 'check_outcome_50_hours' => VTCheckStatus::Passed]);
        $this->mountPage()->assertActionHidden('override_checks');
    }

    #[Test]
    public function it_can_add_applicant_to_waiting_list_on_accept()
    {
        $this->adminUser->givePermissionTo('vt.application.accept.*');

        $waitingList = \App\Models\Training\WaitingList::factory()->create(['name' => 'Test Waiting List', 'department' => 'atc']);
        $facility = Facility::factory()->transfer('atc')->create(['waiting_list_id' => $waitingList->id]);

        $application = Application::factory()->create([
            'check_outcome_90_day' => VTCheckStatus::Passed,
            'check_outcome_50_hours' => VTCheckStatus::Passed,
            'status' => Application::STATUS_SUBMITTED,
            'facility_id' => $facility->id,
        ]);

        Livewire::actingAs($this->adminUser)
            ->test(ViewVisitTransferApplication::class, ['record' => $application->id])
            ->assertActionVisible('accept');

        $application = $application->fresh()->load('facility.waitingList');

        $application->accept(
            staffComment: 'Test note',
            actor: $this->adminUser,
            addToWaitingList: true,
        );

        $waitingList = $waitingList->fresh();
        $this->assertTrue($waitingList->includesAccount($application->account));

        $this->assertTrue($application->fresh()->is_accepted);
    }

    #[Test]
    public function it_removes_applicant_from_waiting_list_on_cancel()
    {
        $this->adminUser->givePermissionTo('vt.application.cancel.*');

        $waitingList = \App\Models\Training\WaitingList::factory()->create(['name' => 'Test Waiting List', 'department' => 'atc']);
        $facility = Facility::factory()->transfer('atc')->create(['waiting_list_id' => $waitingList->id]);

        $application = Application::factory()->create([
            'check_outcome_90_day' => VTCheckStatus::Passed,
            'check_outcome_50_hours' => VTCheckStatus::Passed,
            'status' => Application::STATUS_ACCEPTED,
            'facility_id' => $facility->id,
        ]);

        $application = $application->fresh()->load('facility.waitingList');

        // Manually add to waiting list
        $waitingList->addToWaitingList($application->account, $this->adminUser);
        $this->assertTrue($waitingList->includesAccount($application->account));

        Livewire::actingAs($this->adminUser)
            ->test(ViewVisitTransferApplication::class, ['record' => $application->id])
            ->assertActionVisible('cancel');

        $application->cancel('Test cancel note', $this->adminUser);

        $waitingList = $waitingList->fresh();
        $this->assertFalse($waitingList->includesAccount($application->account));

        $this->assertTrue($application->fresh()->is_cancelled);
    }

    #[Test]
    public function it_hides_the_reopen_for_review_action_without_permission_or_when_not_rejected()
    {
        $this->updateApplication(['status' => Application::STATUS_REJECTED]);
        $this->mountPage()->assertActionHidden('reopen_for_review');

        $this->adminUser->givePermissionTo('vt.application.accept.*');
        $this->updateApplication(['status' => Application::STATUS_SUBMITTED]);
        $this->mountPage()->assertActionHidden('reopen_for_review');
    }

    #[Test]
    public function it_can_reopen_a_rejected_application_for_manual_review()
    {
        $this->adminUser->givePermissionTo('vt.application.accept.*');

        $this->application->status = Application::STATUS_REJECTED;
        $this->application->save();

        Livewire::actingAs($this->adminUser)
            ->test(ViewVisitTransferApplication::class, ['record' => $this->application->id])
            ->callAction('reopen_for_review', data: ['staff_note' => 'Reopened for manual review after contacting the member.'])
            ->assertHasNoFormErrors();

        $this->application->refresh();

        $this->assertTrue($this->application->is_under_review);
    }

    #[Test]
    public function it_hides_internal_notes_without_sensitive_permission()
    {
        $account = $this->application->account;
        $account->addNote(Type::where('name', 'General')->first(), 'a public applicant note', $this->adminUser);
        $account->addNote('discipline', 'an internal ban note', $this->adminUser);
        $account->addNote('security', 'an internal two-factor reset reason', $this->adminUser);

        Livewire::actingAs($this->adminUser)
            ->test(ViewVisitTransferApplication::class, ['record' => $this->application->id])
            ->assertSuccessful()
            ->assertSee('a public applicant note')
            ->assertDontSee('an internal ban note')
            ->assertDontSee('an internal two-factor reset reason');

        $this->adminUser->givePermissionTo('account.view-sensitive.*');

        Livewire::actingAs($this->adminUser)
            ->test(ViewVisitTransferApplication::class, ['record' => $this->application->id])
            ->assertSuccessful()
            ->assertSee('an internal ban note')
            ->assertSee('an internal two-factor reset reason');
    }

    #[Test]
    public function it_can_change_facility_with_permission()
    {
        $this->adminUser->givePermissionTo('vt.application.modify.*');

        $oldFacility = Facility::factory()->transfer('atc')->create();
        $newFacility = Facility::factory()->transfer('atc')->create();

        $this->application->update([
            'facility_id' => $oldFacility->id,
            'status' => Application::STATUS_UNDER_REVIEW,
        ]);

        $action = TestAction::make('change_facility')
            ->schemaComponent('facility.name');

        Livewire::actingAs($this->adminUser)
            ->test(ViewVisitTransferApplication::class, [
                'record' => $this->application->id,
            ])
            ->assertActionVisible($action)
            ->callAction($action, data: [
                'facility_id' => $newFacility->id,
                'staff_note' => 'Changed facility during testing.',
            ])
            ->assertHasNoFormErrors();

        $this->application->refresh();

        $this->assertSame(
            $newFacility->id,
            $this->application->facility_id,
        );

        $this->assertSame(
            $newFacility->training_team,
            $this->application->getRawOriginal('training_team'),
        );

        $this->assertSame(
            Application::TYPE_TRANSFER,
            $this->application->type,
        );
    }

    #[Test]
    public function it_cannot_change_facility_without_permission()
    {
        $oldFacility = Facility::factory()
            ->transfer('atc')
            ->create();

        $newFacility = Facility::factory()
            ->transfer('atc')
            ->create();

        $this->application->update([
            'facility_id' => $oldFacility->id,
            'status' => Application::STATUS_UNDER_REVIEW,
        ]);

        $action = TestAction::make('change_facility')
            ->schemaComponent('facility.name');

        Livewire::actingAs($this->adminUser)
            ->test(ViewVisitTransferApplication::class, [
                'record' => $this->application->id,
            ])
            ->assertActionDoesNotExist($action);

        $this->application->refresh();

        $this->assertSame(
            $oldFacility->id,
            $this->application->facility_id,
        );

        $this->assertNotSame(
            $newFacility->id,
            $this->application->facility_id,
        );
    }

    private function updateApplication(array $attributes): void
    {
        $this->application->forceFill($attributes)->save();
    }

    private function mountPage()
    {
        return Livewire::actingAs($this->adminUser)
            ->test(ViewVisitTransferApplication::class, ['record' => $this->application->id])
            ->assertSuccessful();
    }
}
