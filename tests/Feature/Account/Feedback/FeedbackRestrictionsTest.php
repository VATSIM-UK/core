<?php

namespace Tests\Feature\Account\Feedback;

use App\Enums\Feedback\FormRestrictionSubject;
use App\Enums\Feedback\FormRestrictionType;
use App\Models\Mship\Account;
use App\Models\Mship\Feedback\Form;
use App\Models\Mship\Feedback\FormRestriction;
use App\Models\Mship\Qualification;
use App\Models\NetworkData\Atc;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

class FeedbackRestrictionsTest extends TestCase
{
    #[Test]
    public function test_form_eligible_with_no_restrictions()
    {
        $this->assertTrue($this->form()->isEligibleFor(Account::factory()->createQuietly()));
    }

    #[Test]
    public function test_qualification_restriction()
    {
        $this->restrict(FormRestrictionType::Qualification, 2);

        $this->assertTrue($this->form()->isEligibleFor($this->accountWithQualification(2)));
        $this->assertFalse($this->form()->isEligibleFor(Account::factory()->createQuietly()), 'Account with no ATC qualification');

        $this->clearRestrictions();
        $this->restrict(FormRestrictionType::Qualification, 5); // C1 rating

        $this->assertFalse($this->form()->isEligibleFor($this->accountWithQualification(2)));
    }

    #[Test]
    public function test_hours_restriction()
    {
        $this->restrict(FormRestrictionType::Hours, 10);

        $this->assertTrue($this->form()->isEligibleFor($this->accountWithAtcMinutes(660)));
        $this->assertFalse($this->form()->isEligibleFor($this->accountWithAtcMinutes(300)));
        $this->assertFalse($this->form()->isEligibleFor(Account::factory()->createQuietly()), 'Account with no ATC hours');
    }

    #[Test]
    public function test_account_age_restriction()
    {
        $this->restrict(FormRestrictionType::AccountAge, 90);

        $this->assertTrue($this->form()->isEligibleFor(Account::factory()->createQuietly(['joined_at' => now()->subDays(200)])));
        $this->assertFalse($this->form()->isEligibleFor(Account::factory()->createQuietly(['joined_at' => now()->subDays(10)])));
        $this->assertTrue($this->form()->isEligibleFor(Account::factory()->createQuietly(['joined_at' => now()->subDays(90)])), 'Exactly meets the minimum');
        $this->assertFalse($this->form()->isEligibleFor(Account::factory()->createQuietly(['joined_at' => null])), 'No joined_at');
    }

    #[Test]
    public function test_unmet_restrictions_returns_only_failed_restrictions()
    {
        $this->restrict(FormRestrictionType::Qualification, 2);
        $this->restrict(FormRestrictionType::Hours, 100);

        $account = $this->accountWithQualification(2);

        $unmet = $this->form()->unmetRestrictionGroupsFor($account)->flatten();

        $this->assertCount(1, $unmet);
        $this->assertEquals(FormRestrictionType::Hours, $unmet->first()->type);

        // Two ungrouped restrictions are each independently mandatory.
        $this->assertFalse($this->form()->isEligibleFor($account));
    }

    #[Test]
    public function test_form_selector_shows_eligible_and_ineligible_forms()
    {
        $form = $this->form();

        $this->actingAs($this->user, 'web')
            ->get(route('mship.feedback.new'))
            ->assertSuccessful()
            ->assertSee($form->name);

        $this->restrict(FormRestrictionType::Hours, 100);

        $this->actingAs($this->user, 'web')
            ->get(route('mship.feedback.new'))
            ->assertSuccessful()
            ->assertSee('unavailable')
            ->assertSee('100');
    }

    #[Test]
    public function test_ineligible_user_redirected_from_form_view_and_submission()
    {
        $form = $this->form();

        $this->restrict(FormRestrictionType::Hours, 100);

        $this->actingAs($this->user, 'web')
            ->get(route('mship.feedback.new.form', $form->slug))
            ->assertRedirect(route('mship.feedback.new'))
            ->assertSessionHas('error');

        $this->actingAs($this->user, 'web')
            ->post(route('mship.feedback.new.form.post', $form->slug), [])
            ->assertRedirect(route('mship.feedback.new'))
            ->assertSessionHas('error');
    }

    #[Test]
    public function test_disabled_or_non_public_form_cannot_be_viewed_or_submitted_to()
    {
        $form = $this->form();

        foreach ([['enabled' => false], ['enabled' => true, 'public' => false]] as $attributes) {
            Form::whereKey($form->id)->update($attributes);

            $this->actingAs($this->user, 'web')
                ->get(route('mship.feedback.new.form', $form->slug))
                ->assertRedirect(route('mship.feedback.new'))
                ->assertSessionHas('error');

            $this->actingAs($this->user, 'web')
                ->post(route('mship.feedback.new.form.post', $form->slug), [])
                ->assertRedirect(route('mship.feedback.new'))
                ->assertSessionHas('error');
        }
    }

    /*
     * Group (OR) and cross-group (AND) logic
     */

    #[Test]
    public function test_grouped_restrictions_are_or_ed_together()
    {
        $this->restrict(FormRestrictionType::Qualification, 5, 1);
        $this->restrict(FormRestrictionType::Hours, 10, 1);

        $this->assertTrue($this->form()->isEligibleFor($this->accountWithAtcMinutes(660)), 'Only one alternative satisfied');

        $this->clearRestrictions();
        $this->restrict(FormRestrictionType::Qualification, 5, 1);
        $this->restrict(FormRestrictionType::Hours, 100, 1);

        $this->assertFalse($this->form()->isEligibleFor($this->accountWithAtcMinutes(300)), 'No alternative satisfied');

        $this->clearRestrictions();
        $this->restrict(FormRestrictionType::AccountAge, 365, 1); // not satisfied
        $this->restrict(FormRestrictionType::Hours, 10, 1);

        $this->assertTrue(
            $this->form()->isEligibleFor($this->accountWithAtcMinutes(660, ['joined_at' => now()->subDays(10)])),
            'Account age can be one of several OR alternatives'
        );
    }

    #[Test]
    public function test_different_groups_are_and_ed_together()
    {
        $this->restrict(FormRestrictionType::Qualification, 2, 1);
        $this->restrict(FormRestrictionType::Hours, 10, 2);

        $account = $this->accountWithQualification(2);
        $this->assertFalse($this->form()->isEligibleFor($account), 'Second group not satisfied');

        $this->addAtcMinutes($account, 660);
        $this->assertTrue($this->form()->isEligibleFor($account->fresh()), 'All groups satisfied');
    }

    #[Test]
    public function test_ungrouped_restriction_is_mandatory_alongside_a_satisfied_group()
    {
        $this->restrict(FormRestrictionType::Qualification, 2, 1);
        $this->restrict(FormRestrictionType::Hours, 500, 1);
        $this->restrict(FormRestrictionType::Hours, 50);

        $this->assertFalse($this->form()->isEligibleFor($this->accountWithQualification(2)));
    }

    #[Test]
    public function test_unmet_restriction_groups_returns_only_the_failed_group()
    {
        $this->restrict(FormRestrictionType::Qualification, 2, 1);
        $this->restrict(FormRestrictionType::Hours, 50, 2);
        $this->restrict(FormRestrictionType::Qualification, 5, 2);

        $account = $this->accountWithQualification(2);

        $unmetGroups = $this->form()->unmetRestrictionGroupsFor($account);

        $this->assertCount(1, $unmetGroups);
        $this->assertCount(2, $unmetGroups->first());
        $this->assertFalse($this->form()->isEligibleFor($account));
    }

    #[Test]
    public function test_account_age_reason_message_describes_days_months_and_years()
    {
        $formId = $this->form()->id;

        foreach ([10 => '10 days', 60 => '2 months', 365 => '1 year'] as $days => $expected) {
            $reason = (new FormRestriction([
                'form_id' => $formId,
                'type' => FormRestrictionType::AccountAge,
                'subject' => null,
                'minimum_value' => $days,
            ]))->reason();

            $this->assertIsString($reason);
            $this->assertStringContainsString($expected, $reason);
        }
    }

    #[Test]
    public function test_account_age_and_qualification_restrictions_are_both_mandatory_when_ungrouped()
    {
        $this->restrict(FormRestrictionType::Qualification, 2);
        $this->restrict(FormRestrictionType::AccountAge, 90);

        $account = $this->accountWithQualification(2, ['joined_at' => now()->subDays(10)]);

        $this->assertFalse($this->form()->isEligibleFor($account));
    }

    private function form(): Form
    {
        return Form::whereSlug('atc')->first();
    }

    private function restrict(FormRestrictionType $type, int $minimum, ?int $group = null): FormRestriction
    {
        return FormRestriction::create([
            'form_id' => $this->form()->id,
            'restriction_group' => $group,
            'type' => $type,
            'subject' => $type === FormRestrictionType::AccountAge ? null : FormRestrictionSubject::Atc,
            'minimum_value' => $minimum,
        ]);
    }

    private function clearRestrictions(): void
    {
        FormRestriction::where('form_id', $this->form()->id)->delete();
    }

    private function accountWithQualification(int $networkValue, array $attributes = []): Account
    {
        $account = Account::factory()->createQuietly($attributes);
        $account->qualifications()->attach(Qualification::ofType('atc')->networkValue($networkValue)->first()->id);

        return $account->fresh();
    }

    private function accountWithAtcMinutes(int $minutes, array $attributes = []): Account
    {
        $account = Account::factory()->createQuietly($attributes);
        $this->addAtcMinutes($account, $minutes);

        return $account;
    }

    private function addAtcMinutes(Account $account, int $minutes): void
    {
        $session = new Atc([
            'account_id' => $account->id,
            'qualification_id' => 1,
            'callsign' => 'EGLL_TWR',
            'facility_type' => Atc::TYPE_TWR,
            'connected_at' => now()->subMinutes($minutes + 60),
            'disconnected_at' => now()->subHours(1),
        ]);
        $session->minutes_online = $minutes;
        $session->timestamps = false;
        $session->save();
    }
}
