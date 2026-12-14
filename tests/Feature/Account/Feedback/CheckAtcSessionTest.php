<?php

namespace Tests\Feature\Account\Feedback;

use App\Models\Mship\Account;
use App\Models\NetworkData\Atc;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

class CheckAtcSessionTest extends TestCase
{
    #[Test]
    public function test_it_validates_the_cid_and_datetime()
    {
        $validCid = Account::factory()->createQuietly()->id;

        $cases = [
            [['cid' => 99999999, 'datetime' => now()->subMinutes(10)->format('Y-m-d H:i')], 'Please enter a valid CID.'],
            [['cid' => $validCid, 'datetime' => 'not-a-date'], 'Please enter a valid date and time.'],
            [['cid' => $validCid, 'datetime' => now()->addHour()->format('Y-m-d H:i')], 'The date and time cannot be in the future.'],
            [['cid' => 'not-a-cid', 'datetime' => 'not-a-date'], 'Please enter a valid CID. Please enter a valid date and time.'],
        ];

        foreach ($cases as [$payload, $message]) {
            $this->actingAs($this->user, 'web')
                ->postJson(route('mship.feedback.check-atc-session'), $payload)
                ->assertStatus(422)
                ->assertJson(['valid' => false])
                ->assertJsonPath('message', $message);
        }
    }

    #[Test]
    public function test_it_reports_no_session_found_and_rejects_feedback_about_yourself()
    {
        $response = $this->actingAs($this->user, 'web')
            ->postJson(route('mship.feedback.check-atc-session'), [
                'cid' => Account::factory()->createQuietly()->id,
                'datetime' => now()->subMinutes(10)->format('Y-m-d H:i'),
            ]);

        $response->assertSuccessful()
            ->assertJson(['valid' => false]);

        $this->assertStringContainsString('could not find a controlling session', $response->json('message'));

        $this->actingAs($this->user, 'web')
            ->postJson(route('mship.feedback.check-atc-session'), [
                'cid' => $this->user->id,
                'datetime' => now()->subMinutes(10)->format('Y-m-d H:i'),
            ])
            ->assertSuccessful()
            ->assertJsonPath('valid', false)
            ->assertJsonPath('message', 'You cannot leave feedback about yourself.');
    }

    #[Test]
    public function test_it_passes_when_a_session_exists_around_the_given_time()
    {
        $account = Account::factory()->createQuietly();
        $eventTime = now()->subMinutes(10);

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

        $response = $this->actingAs($this->user, 'web')
            ->postJson(route('mship.feedback.check-atc-session'), [
                'cid' => $account->id,
                'datetime' => $eventTime->format('Y-m-d H:i'),
            ]);

        $response->assertSuccessful()
            ->assertJson(['valid' => true, 'message' => null]);
    }
}
