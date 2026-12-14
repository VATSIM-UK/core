<?php

namespace Tests\Feature\VisitTransfer\Facility;

use App\Enums\QualificationTypeEnum;
use App\Filament\Admin\Resources\VisitTransfer\Facilities\Pages\CreateFacility;
use App\Filament\Admin\Resources\VisitTransfer\Facilities\Pages\EditFacility;
use App\Filament\Admin\Resources\VisitTransfer\Facilities\Pages\ListFacilities;
use App\Models\Mship\Account;
use App\Models\Mship\Qualification;
use App\Models\VisitTransfer\Application;
use App\Models\VisitTransfer\Facility;
use Livewire\Livewire;
use PHPUnit\Framework\Attributes\Test;
use Tests\Feature\Admin\BaseAdminTestCase;

class FacilityTest extends BaseAdminTestCase
{
    protected array $applications = [];

    private $internationalUser;

    protected function setUp(): void
    {
        parent::setUp();

        $this->facility = Facility::factory()->create();
    }

    private function internationalUser(): Account
    {
        if (! $this->internationalUser) {
            $this->internationalUser = Account::factory()->create();
            $this->internationalUser->addState(\App\Models\Mship\State::findByCode('INTERNATIONAL'), 'USA', 'USA-N');
            $this->internationalUser = $this->internationalUser->fresh();
        }

        return $this->internationalUser;
    }

    private function insertFacilities()
    {
        Facility::factory()->visit('atc')->create();
        Facility::factory()->transfer('atc')->create();
        Facility::factory()->visit('pilot')->create();
    }

    #[Test]
    public function it_loads_if_user_has_basic_access()
    {
        $this->adminUser->givePermissionTo('vt.facility.view.*');

        Livewire::actingAs($this->adminUser)
            ->test(ListFacilities::class)
            ->assertSuccessful()
            ->assertSee($this->facility->name)
            ->assertSee($this->facility->open ? 'Yes' : 'No');
    }

    #[Test]
    public function it_does_not_load_if_user_lacks_basic_access()
    {
        Livewire::actingAs($this->adminUser)
            ->test(ListFacilities::class)
            ->assertForbidden();
    }

    #[Test]
    public function it_allows_creating_if_user_has_create_access()
    {
        $this->adminUser->givePermissionTo(['vt.facility.view.*', 'vt.facility.create']);

        Livewire::actingAs($this->adminUser)
            ->test(CreateFacility::class)
            ->assertSuccessful()
            ->fillForm([
                'name' => 'New Facility',
                'training_team' => 'atc',
                'open' => true,
                'public' => true,
                'can_visit' => true,
                'can_transfer' => false,
                'training_required' => false,
                'training_spaces' => null,
                'stage_statement_enabled' => true,
                'stage_checks' => true,
                'auto_acceptance' => false,
                'description' => 'This is a new facility for testing purposes.',
            ])
            ->call('create')
            ->assertHasNoFormErrors();

        $this->assertDatabaseHas('vt_facility', [
            'name' => 'New Facility',
            'training_team' => 'atc',
            'open' => true,
            'description' => 'This is a new facility for testing purposes.',
        ]);
    }

    #[Test]
    public function it_prevents_creating_if_user_does_not_have_create_access()
    {
        $this->adminUser->givePermissionTo(['vt.facility.view.*']);

        Livewire::actingAs($this->adminUser)
            ->test(CreateFacility::class)
            ->assertForbidden();
    }

    #[Test]
    public function it_allows_updating_and_linking_a_waiting_list_if_user_has_update_access()
    {
        $this->adminUser->givePermissionTo(['vt.facility.view.*', 'vt.facility.update.*']);

        Livewire::actingAs($this->adminUser)
            ->test(EditFacility::class, ['record' => $this->facility->id])
            ->assertSuccessful()
            ->fillForm([
                'name' => 'Updated Facility',
                'training_team' => 'atc',
                'open' => false,
                'public' => true,
                'can_visit' => true,
                'can_transfer' => false,
                'training_required' => false,
                'training_spaces' => null,
                'stage_statement_enabled' => true,
                'stage_checks' => true,
                'auto_acceptance' => false,
                'description' => 'This is a new facility for testing purposes.',
            ])
            ->call('save')
            ->assertHasNoFormErrors();

        $this->assertDatabaseHas('vt_facility', [
            'name' => 'Updated Facility',
            'training_team' => 'atc',
            'open' => false,
            'description' => 'This is a new facility for testing purposes.',
        ]);

        $waitingList = \App\Models\Training\WaitingList::factory()->create(['name' => 'Test Waiting List']);
        $facility = Facility::factory()->create();

        Livewire::actingAs($this->adminUser)
            ->test(EditFacility::class, ['record' => $facility->id])
            ->assertSuccessful()
            ->fillForm([
                'waiting_list_id' => $waitingList->id,
            ])
            ->call('save')
            ->assertHasNoFormErrors();

        $this->assertDatabaseHas('vt_facility', [
            'id' => $facility->id,
            'waiting_list_id' => $waitingList->id,
        ]);
    }

    #[Test]
    public function it_prevents_updating_if_user_does_not_have_update_access()
    {
        $this->adminUser->givePermissionTo(['vt.facility.view.*']);

        Livewire::actingAs($this->adminUser)
            ->test(EditFacility::class, ['record' => $this->facility->id])
            ->assertForbidden();
    }

    // public tests

    #[Test]
    public function test_no_option_to_apply_with_no_open_facilities()
    {
        Facility::factory()->visit('atc')->create(['open' => false]);

        $this->actingAs($this->internationalUser())
            ->get(route('visiting.landing'))
            ->assertSee(trans('application.dashboard.apply.atc.visit.no_places'))
            ->assertSee(trans('application.dashboard.apply.pilot.visit.no_places'))
            ->assertSee(trans('application.dashboard.apply.atc.transfer.no_places'));
    }

    #[Test]
    public function test_option_to_apply_with_hidden_facilities()
    {
        Facility::factory()->visit('atc')->create(['public' => false]);

        $this->actingAs($this->internationalUser())
            ->get(route('visiting.landing'))
            ->assertSee(trans('application.dashboard.apply.atc.visit.start'))
            ->assertSee(trans('application.dashboard.apply.pilot.visit.no_places'))
            ->assertSee(trans('application.dashboard.apply.atc.transfer.no_places'));
    }

    #[Test]
    public function test_option_to_apply_with_facilities()
    {
        $this->insertFacilities();

        $this->actingAs($this->internationalUser())
            ->get(route('visiting.landing'))
            ->assertSee(trans('application.dashboard.apply.atc.visit.start'))
            ->assertSee(trans('application.dashboard.apply.pilot.visit.start'))
            ->assertSee(trans('application.dashboard.apply.atc.transfer.start'));
    }

    #[Test]
    public function test_no_option_to_apply_when_division_member()
    {
        $this->insertFacilities();

        $divisionUser = $this->user;
        $divisionUser->addState(\App\Models\Mship\State::findByCode('DIVISION'), 'EUR', 'GBR');

        $this->actingAs($divisionUser->fresh())
            ->get(route('visiting.landing'))
            ->assertSee(trans('application.dashboard.apply.atc.visit.unable'))
            ->assertSee(trans('application.dashboard.apply.pilot.visit.unable'))
            ->assertSee(trans('application.dashboard.apply.atc.transfer.unable'));
    }

    #[Test]
    public function test_no_option_to_apply_when_has_open_application()
    {
        $this->insertFacilities();
        $this->internationalUser()->createVisitingTransferApplication([
            'type' => Application::TYPE_VISIT,
        ]);

        $this->actingAs($this->internationalUser())
            ->get(route('visiting.landing'))
            ->assertSee(trans('application.dashboard.apply.atc.visit.unable'))
            ->assertSee(trans('application.dashboard.apply.pilot.visit.unable'))
            ->assertSee(trans('application.dashboard.apply.visit_open'));
    }

    #[Test]
    public function test_has_option_to_continue_when_has_open_application()
    {
        $this->insertFacilities();
        $this->internationalUser()->createVisitingTransferApplication([
            'type' => Application::TYPE_VISIT,
            'training_team' => 'pilot',

        ]);

        $this->actingAs($this->internationalUser())
            ->get(route('visiting.landing'))
            ->assertSee(trans('application.dashboard.apply.atc.visit.unable'))
            ->assertSee(trans('application.continue'))
            ->assertSee(trans('application.dashboard.apply.visit_open'));
    }

    #[Test]
    public function atc_facility_accepts_only_users_within_its_qualification_range()
    {
        $minQual = Qualification::ofType(QualificationTypeEnum::ATC->value)
            ->where('vatsim', 3)
            ->first();

        $maxQual = Qualification::ofType(QualificationTypeEnum::ATC->value)
            ->where('vatsim', 4)
            ->first();

        $facility = Facility::factory()->create([
            'training_team' => 'atc',
            'minimum_atc_qualification_id' => $minQual->id,
            'maximum_atc_qualification_id' => $maxQual->id,
        ])->fresh();

        $expectations = [
            2 => false, // S1: below the minimum
            3 => true,  // S2: at the minimum
            5 => false, // C1: above the maximum
        ];

        foreach ($expectations as $vatsim => $meetsRequirements) {
            $account = Account::factory()->createQuietly();
            $account->addQualification(Qualification::ofType(QualificationTypeEnum::ATC->value)->where('vatsim', $vatsim)->first());

            $application = new Application(['account_id' => $account->id]);

            $this->assertSame($meetsRequirements, $application->meetsRatingRequirements($facility), "vatsim rating {$vatsim}");
        }
    }

    #[Test]
    public function pilot_facility_accepts_only_qualified_users()
    {
        $pilotRating = Qualification::ofType(QualificationTypeEnum::Pilot->value)
            ->where('vatsim', 1)
            ->first();

        $facility = Facility::factory()->create([
            'training_team' => 'pilot',
            'minimum_pilot_qualification_id' => $pilotRating->id,
        ]);

        $unqualified = new Application(['account_id' => $this->internationalUser()->id]);

        $this->assertFalse($unqualified->meetsRatingRequirements($facility));

        $qualifiedAccount = Account::factory()->createQuietly();
        $qualifiedAccount->addQualification($pilotRating);
        $qualified = new Application(['account_id' => $qualifiedAccount->id]);

        $this->assertTrue($qualified->meetsRatingRequirements($facility->fresh()));
    }

    #[Test]
    public function atc_facility_accepts_instructor_rated_user_only_when_s3_or_c1_falls_in_range()
    {
        $qualification = fn (int $vatsim) => Qualification::ofType(QualificationTypeEnum::ATC->value)
            ->where('vatsim', $vatsim)
            ->first();

        $i1 = Qualification::ofType(QualificationTypeEnum::ATCTraining->value)
            ->where('code', 'I1')
            ->first();

        $this->internationalUser()->addQualification($i1);

        $application = new Application(['account_id' => $this->internationalUser()->id]);

        $s3InRange = Facility::factory()->create([
            'training_team' => 'atc',
            'minimum_atc_qualification_id' => $qualification(3)->id,
            'maximum_atc_qualification_id' => $qualification(4)->id,
        ]);

        $c1InRange = Facility::factory()->create([
            'training_team' => 'atc',
            'minimum_atc_qualification_id' => $qualification(5)->id,
            'maximum_atc_qualification_id' => null,
        ]);

        $neitherInRange = Facility::factory()->create([
            'training_team' => 'atc',
            'minimum_atc_qualification_id' => null,
            'maximum_atc_qualification_id' => $qualification(2)->id,
        ]);

        $this->assertTrue($application->meetsRatingRequirements($s3InRange->fresh()));
        $this->assertTrue($application->meetsRatingRequirements($c1InRange->fresh()));
        $this->assertFalse($application->meetsRatingRequirements($neitherInRange->fresh()));
    }
}
