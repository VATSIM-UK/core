<?php

namespace Tests\Feature\Account\Feedback;

use App\Models\Atc\Position;
use App\Models\Mship\Account;
use App\Models\Mship\Feedback\Form;
use App\Models\NetworkData\Atc;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

class FeedbackTest extends TestCase
{
    private $form;

    protected function setUp(): void
    {
        parent::setUp();

        $this->form = Form::find(1);
    }

    #[Test]
    public function test_it_redirects_guests_from_the_feedback_pages()
    {
        $this->get(route('mship.feedback.new'))
            ->assertRedirect(route('landing'));

        $this->get(route('mship.feedback.new.form', $this->form->slug))
            ->assertRedirect(route('landing'));
    }

    #[Test]
    public function test_it_renders_the_feedback_form()
    {
        $atcForm = Form::whereSlug('atc')->firstOrFail();

        $response = $this->actingAs($this->user, 'web')
            ->get(route('mship.feedback.new.form', $this->form->slug));

        $response->assertSuccessful()
            ->assertSee('feedbackStep')
            ->assertSee('feedbackPrev')
            ->assertSee('feedbackNext')
            ->assertSee('feedbackSubmit')
            ->assertSee('Step')
            ->assertSee('of')
            ->assertSee('feedback-page', false)
            ->assertSee('btn-default', false)
            ->assertSee('btn-primary', false)
            ->assertSee('btn-success', false);

        $questions = $this->form->questions()->orderBy('page')->orderBy('sequence')->get();

        if ($questions->contains('required', true)) {
            $response->assertSee('data-required="true"', false);
        }
        if ($questions->contains('required', false)) {
            $response->assertSee('data-required="false"', false);
        }

        $pages = $questions->groupBy('page');
        $response->assertSee('of '.$pages->count());

        $html = $response->getContent();
        foreach ($pages as $pageNum => $pageQuestions) {
            foreach ($pageQuestions as $question) {
                $this->assertStringContainsString(
                    $question->question,
                    $html,
                    "Question '{$question->slug}' (page {$pageNum}) not found in response"
                );
            }
        }

        $atcResponse = $this->form->is($atcForm)
            ? $response
            : $this->actingAs($this->user, 'web')->get(route('mship.feedback.new.form', $atcForm->slug))->assertSuccessful();

        $atcResponse->assertSee('getTimezoneOffset', false)
            ->assertSee('value: zulu', false);
    }

    #[Test]
    public function test_it_fills_only_an_integer_cid_in_the_atc_form()
    {
        $form = Form::whereSlug('atc')->firstOrFail();

        $this->actingAs($this->user, 'web')
            ->call('GET', route('mship.feedback.new.form', $form->slug), ['cid' => '1234567'])
            ->assertSuccessful()
            ->assertSee('value="1234567"', false);

        $payload = '"><script>alert(document.domain)</script>';

        $this->actingAs($this->user, 'web')
            ->call('GET', route('mship.feedback.new.form', $form->slug), ['cid' => $payload])
            ->assertSuccessful()
            ->assertDontSee($payload, false)
            ->assertDontSee('alert(document.domain)', false);
    }

    #[Test]
    public function test_it_safely_redisplays_previously_submitted_input()
    {
        $form = Form::whereSlug('atc')->firstOrFail();

        $payload = '"><script>alert(document.domain)</script>';

        $this->actingAs($this->user, 'web')
            ->post(route('mship.feedback.new.form.post', $form->slug), [
                'usercid' => $payload,
                'datetime' => $payload,
                'position_callsign' => $payload,
                'comments' => $payload,
            ])
            ->assertRedirect();

        $this->actingAs($this->user, 'web')
            ->get(route('mship.feedback.new.form', $form->slug))
            ->assertSuccessful()
            ->assertDontSee($payload, false)
            ->assertSee(e($payload), false);

        // Array input must not break the redisplay.
        $this->actingAs($this->user, 'web')
            ->post(route('mship.feedback.new.form.post', $form->slug), [
                'usercid' => ['not', 'a', 'cid'],
                'datetime' => ['not', 'a', 'date'],
                'comments' => ['not', 'a', 'comment'],
            ])
            ->assertRedirect();

        $this->actingAs($this->user, 'web')
            ->get(route('mship.feedback.new.form', $form->slug))
            ->assertSuccessful();
    }

    #[Test]
    public function test_it_redirects_to_atc_feedback_keeping_only_an_integer_cid()
    {
        $form = Form::whereSlug('atc')->firstOrFail();

        $this->actingAs($this->user, 'web')
            ->call('GET', route('mship.feedback.redirect.atc'), ['cid' => '1234567'])
            ->assertRedirect(route('mship.feedback.new.form', [$form->slug, 'cid' => '1234567']));

        $this->actingAs($this->user, 'web')
            ->call('GET', route('mship.feedback.redirect.atc'), ['cid' => '"><script>alert(document.domain)</script>'])
            ->assertRedirect(route('mship.feedback.new.form', $form->slug));
    }

    #[Test]
    public function test_it_stores_the_atc_qualification_id_on_submission()
    {
        $form = Form::whereSlug('atc')->firstOrFail();

        $qualification = \App\Models\Mship\Qualification::factory()->create(['type' => 'atc']);

        $account = Account::factory()->createQuietly();
        $account->qualifications()->attach($qualification->id);

        $eventTime = now()->subMinutes(10);

        // Create an ATC session within the +-30 minute window (around event time)
        $session = new Atc([
            'account_id' => $account->id,
            'qualification_id' => 1,
            'callsign' => 'EGLL_TWR',
            'frequency' => 118.500,
            'facility_type' => Atc::TYPE_TWR,
            'connected_at' => $eventTime,
            'disconnected_at' => $eventTime->copy()->addMinutes(10),
        ]);
        $session->timestamps = false;
        $session->save();

        $formData = $this->buildFormData($form, $account, $eventTime);

        $this->actingAs($this->user, 'web')
            ->post(route('mship.feedback.new.form.post', $form->slug), $formData)
            ->assertRedirect(route('mship.manage.dashboard'))
            ->assertSessionHas('success');

        $this->assertDatabaseHas('mship_feedback', [
            'account_id' => $account->id,
            'account_atc_qualification_id' => $qualification?->id,
        ]);
    }

    #[Test]
    public function test_it_rejects_feedback_submission_without_active_session()
    {
        $form = Form::whereSlug('atc')->firstOrFail();

        $targetAccount = Account::factory()->createQuietly();
        $eventTime = now()->subMinutes(10);

        $formData = $this->buildFormData($form, $targetAccount, $eventTime);

        $this->actingAs($this->user, 'web')
            ->post(route('mship.feedback.new.form.post', $form->slug), $formData)
            ->assertRedirect(route('mship.manage.dashboard'))
            ->assertSessionHas('error');
    }

    #[Test]
    public function test_it_accepts_feedback_submission_with_active_session()
    {
        $form = Form::whereSlug('atc')->firstOrFail();

        $targetAccount = Account::factory()->createQuietly();
        $eventTime = now()->subMinutes(10);

        // Create an active ATC session (no disconnected_at) that started before the event time
        $session = new Atc([
            'account_id' => $targetAccount->id,
            'qualification_id' => 1,
            'callsign' => 'EGLL_TWR',
            'frequency' => 118.500,
            'facility_type' => Atc::TYPE_TWR,
            'connected_at' => $eventTime,
            'disconnected_at' => null,
        ]);
        $session->timestamps = false;
        $session->save();

        $formData = $this->buildFormData($form, $targetAccount, $eventTime);

        $this->actingAs($this->user, 'web')
            ->post(route('mship.feedback.new.form.post', $form->slug), $formData)
            ->assertRedirect(route('mship.manage.dashboard'))
            ->assertSessionHas('success');
    }

    #[Test]
    public function test_it_rejects_feedback_when_session_is_outside_30_minute_window()
    {
        $form = Form::whereSlug('atc')->firstOrFail();

        $targetAccount = Account::factory()->createQuietly();
        $eventTime = now();

        // Create an ATC session entirely before the 30-minute window (connected at -65min, disconnected at -35min)
        $sessionTime = $eventTime->copy()->subMinutes(65);
        $session = new Atc([
            'account_id' => $targetAccount->id,
            'qualification_id' => 1,
            'callsign' => 'EGLL_TWR',
            'frequency' => 118.500,
            'facility_type' => Atc::TYPE_TWR,
            'connected_at' => $sessionTime,
            'disconnected_at' => $sessionTime->copy()->addMinutes(30),
        ]);
        $session->timestamps = false;
        $session->save();

        $formData = $this->buildFormData($form, $targetAccount, $eventTime);

        $this->actingAs($this->user, 'web')
            ->post(route('mship.feedback.new.form.post', $form->slug), $formData)
            ->assertRedirect(route('mship.manage.dashboard'))
            ->assertSessionHas('error');
    }

    #[Test]
    public function test_it_accepts_non_atc_feedback_without_active_session()
    {
        $form = Form::where('slug', '!=', 'atc')->firstOrFail();

        $targetAccount = Account::factory()->createQuietly();
        $eventTime = now();

        $formData = $this->buildFormData($form, $targetAccount, $eventTime);

        $this->actingAs($this->user, 'web')
            ->post(route('mship.feedback.new.form.post', $form->slug), $formData)
            ->assertRedirect(route('mship.manage.dashboard'))
            ->assertSessionHas('success');
    }

    #[Test]
    public function test_it_rejects_a_datetime_without_a_time_component()
    {
        $form = Form::whereSlug('atc')->firstOrFail();

        $datetimeSlug = $form->questions->first(fn ($question) => $question->type->name == 'datetime')->slug;

        $formData = $this->buildFormData($form, Account::factory()->createQuietly(), now()->subMinutes(10));
        $formData[$datetimeSlug] = now()->format('Y/m/d');

        $this->actingAs($this->user, 'web')
            ->post(route('mship.feedback.new.form.post', $form->slug), $formData)
            ->assertSessionHasErrors($datetimeSlug);
    }

    /**
     * Build form data with answers to all questions.
     */
    private function buildFormData(Form $form, Account $targetAccount, $eventTime = null): array
    {
        $formData = [];
        $eventTime = $eventTime ?? now();

        foreach ($form->questions as $question) {
            if ($question->type->name == 'userlookup') {
                $formData[$question->slug] = $targetAccount->id;
            } elseif ($question->type->name == 'datetime') {
                $formData[$question->slug] = $eventTime->format('Y/m/d H:i');
            } elseif ($question->type->name == 'position_selector') {
                $position = Position::query()->first() ?? Position::factory()->create(['callsign' => 'EGLL_TWR']);
                $formData[$question->slug] = $position->callsign;
            } elseif ($question->type->requires_value) {
                if (isset($question->options['values']) && ! empty($question->options['values'])) {
                    $formData[$question->slug] = $question->options['values'][0];
                }
            } else {
                $formData[$question->slug] = 'Test answer for '.$question->slug;
            }
        }

        return $formData;
    }
}
