<?php

namespace Tests\Feature\VisitTransfer;

use App\Enums\VTCheckStatus;
use App\Models\Mship\Account;
use App\Models\Mship\Qualification;
use App\Models\NetworkData\Atc;
use App\Models\VisitTransfer\Application;
use App\Models\VisitTransfer\Facility;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Mail;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

class ApplicationCleanUpTest extends TestCase
{
    use DatabaseTransactions;

    public $application;

    protected function setUp(): void
    {
        parent::setUp();
        Mail::fake();

        // Make user an S2
        $this->user = Account::factory()->create();
        $qualification = Qualification::code('S2')->first();
        $this->user->addQualification($qualification);
        $this->user->qualifications()->updateExistingPivot($qualification->id, ['created_at' => new Carbon('100 days ago')]);
        $this->user->save();

        // Create facility & application
        $facility = Facility::factory()->transfer('atc')->create();
        $this->application = Application::factory()->transfer('atc')->create([
            'account_id' => $this->user->id,
            'status' => Application::STATUS_SUBMITTED,
            'should_perform_checks' => 1,
            'facility_id' => $facility->id,
            'submitted_at' => now(),
        ]);

        // Add 60 hours of ATC
        $start = new Carbon('80 hours ago');
        $end = new Carbon('20 hours ago');
        factory(Atc::class)->states('offline')->create([
            'account_id' => $this->user->id,
            'qualification_id' => $qualification->id,
            'connected_at' => $start,
            'disconnected_at' => $end,
            'minutes_online' => $start->diffInMinutes($end),
        ]);
    }

    #[Test]
    public function test_it_will_auto_reject_applications_when_the_50_hour_or_90_day_check_fails()
    {
        // Fails the 50 hour check: an S2 for 100 days without ATC hours.
        $hoursUser = Account::factory()->create();
        $qualification = Qualification::code('S2')->first();
        $hoursUser->addQualification($qualification)->save();
        $hoursUser->qualifications()->updateExistingPivot($qualification->id, ['created_at' => new Carbon('100 days ago')]);
        $hoursUser->save();

        $hoursApplication = Application::factory()->transfer('atc')->create([
            'account_id' => $hoursUser->id,
            'status' => Application::STATUS_SUBMITTED,
            'should_perform_checks' => 1,
            'facility_id' => Facility::factory()->transfer('atc')->create()->id,
            'submitted_at' => now(),
        ]);

        // Fails the 90 day check: a new S2 with 60 hours of ATC.
        $daysUser = Account::factory()->create();
        $daysUser->addQualification($qualification)->save();

        $start = new Carbon('80 hours ago');
        $end = new Carbon('20 hours ago');
        factory(Atc::class)->states('offline')->create([
            'account_id' => $daysUser->id,
            'qualification_id' => $qualification->id,
            'connected_at' => $start,
            'disconnected_at' => $end,
            'minutes_online' => $start->diffInMinutes($end),
        ]);

        $daysApplication = Application::factory()->transfer('atc')->create([
            'account_id' => $daysUser->id,
            'status' => Application::STATUS_SUBMITTED,
            'should_perform_checks' => 1,
            'facility_id' => Facility::factory()->transfer('atc')->create()->id,
            'submitted_at' => now(),
        ]);

        Artisan::call('visit-transfer:cleanup');

        $hoursApplication = $hoursApplication->fresh();
        $this->assertTrue($hoursApplication->is_rejected);
        $this->assertEquals(VTCheckStatus::Passed, $hoursApplication->check_outcome_90_day);
        $this->assertEquals(VTCheckStatus::Failed, $hoursApplication->check_outcome_50_hours);
        $this->assertStringContainsString('automatically rejected', $hoursApplication->status_note);
        $this->assertStringContainsString('automatically rejected', $hoursUser->fresh()->notes->first()->content);

        $daysApplication = $daysApplication->fresh();
        $this->assertTrue($daysApplication->is_rejected);
        $this->assertEquals(VTCheckStatus::Failed, $daysApplication->check_outcome_90_day);
        $this->assertEquals(VTCheckStatus::Passed, $daysApplication->check_outcome_50_hours);
    }

    #[Test]
    public function test_it_will_not_reject_application_when_all_checks_pass()
    {
        $this->assertEquals(VTCheckStatus::Pending, $this->application->check_outcome_50_hours);
        $this->assertEquals(VTCheckStatus::Pending, $this->application->check_outcome_90_day);

        Artisan::call('visit-transfer:cleanup');

        $application = $this->application->fresh();
        $this->assertTrue($application->is_under_review);
        $this->assertEquals(VTCheckStatus::Passed, $application->check_outcome_90_day);
        $this->assertEquals(VTCheckStatus::Passed, $application->check_outcome_50_hours);
    }
}
