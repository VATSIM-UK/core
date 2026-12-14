<?php

declare(strict_types=1);

namespace Tests\Unit\Notifications\Training;

use App\Models\Atc\Position;
use App\Models\Cts\Member;
use App\Models\Mship\Account;
use App\Models\Training\TrainingPlace\AvailabilityCheck;
use App\Models\Training\TrainingPlace\AvailabilityWarning;
use App\Models\Training\TrainingPlace\TrainingPlace;
use App\Models\Training\TrainingPosition\TrainingPosition;
use App\Models\Training\WaitingList;
use App\Notifications\DiscordNotificationChannel;
use App\Notifications\Training\TrainingPlaceRemovedDueToFourthAvailabilityFailure;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

class TrainingPlaceRemovedDueToFourthAvailabilityFailureNotificationTest extends TestCase
{
    use DatabaseTransactions;

    private Account $account;

    private AvailabilityWarning $availabilityWarning;

    protected function setUp(): void
    {
        parent::setUp();

        $ctsMember = Member::factory()->create();
        $this->account = Account::factory()->create(['id' => $ctsMember->cid]);

        $waitingList = WaitingList::factory()->create(['name' => 'Test Waiting List']);
        $waitingListAccount = $waitingList->addToWaitingList($this->account, Account::factory()->create());

        $position = Position::factory()->create(['name' => 'EGLL Tower']);
        $trainingPosition = TrainingPosition::factory()->create([
            'position_id' => $position->id,
            'cts_positions' => [],
            'training_team_discord_channel_id' => null, // Default state
        ]);

        $trainingPlace = TrainingPlace::factory()->create([
            'waiting_list_account_id' => $waitingListAccount->id,
            'training_position_id' => $trainingPosition->id,
        ]);

        $availabilityCheck = AvailabilityCheck::factory()->failed()->create([
            'training_place_id' => $trainingPlace->id,
        ]);

        $this->availabilityWarning = AvailabilityWarning::factory()->pending()->create([
            'training_place_id' => $trainingPlace->id,
            'availability_check_id' => $availabilityCheck->id,
            'expires_at' => now()->subDay(),
        ]);
    }

    #[Test]
    public function it_generates_mail_and_discord_messages(): void
    {
        // it sends via mail channel
        $notification = new TrainingPlaceRemovedDueToFourthAvailabilityFailure($this->availabilityWarning);

        $channels = $notification->via($this->account);

        $this->assertContains('mail', $channels);

        // it generates mail message with correct subject
        $notification = new TrainingPlaceRemovedDueToFourthAvailabilityFailure($this->availabilityWarning);

        $mailMessage = $notification->toMail($this->account);

        $this->assertEquals('Attention: Your Training Place Has Been Removed - Repeated Availability Check Failures', $mailMessage->subject);

        // it generates mail message with correct view data
        $notification = new TrainingPlaceRemovedDueToFourthAvailabilityFailure($this->availabilityWarning);

        $mailMessage = $notification->toMail($this->account);

        $this->assertEquals('emails.training.training_place_removed_fourth_availability_failure', $mailMessage->view);
        $this->assertArrayHasKey('recipient', $mailMessage->viewData);
        $this->assertArrayHasKey('training_place_position_name', $mailMessage->viewData);
        $this->assertArrayHasKey('removal_date', $mailMessage->viewData);

        // it includes position name in view data
        $notification = new TrainingPlaceRemovedDueToFourthAvailabilityFailure($this->availabilityWarning);

        $mailMessage = $notification->toMail($this->account);

        $this->assertEquals('EGLL Tower', $mailMessage->viewData['training_place_position_name']);

        // it includes removal date in view data
        $notification = new TrainingPlaceRemovedDueToFourthAvailabilityFailure($this->availabilityWarning);

        $mailMessage = $notification->toMail($this->account);

        $this->assertEquals(now()->format('d M Y'), $mailMessage->viewData['removal_date']);

        // it includes correct recipient in view data
        $notification = new TrainingPlaceRemovedDueToFourthAvailabilityFailure($this->availabilityWarning);

        $mailMessage = $notification->toMail($this->account);

        $this->assertEquals($this->account->id, $mailMessage->viewData['recipient']->id);

        // it includes discord channel in via if channel id is set
        $this->availabilityWarning->trainingPlace->trainingPosition->update([
            'training_team_discord_channel_id' => '123456789',
        ]);

        $notification = new TrainingPlaceRemovedDueToFourthAvailabilityFailure($this->availabilityWarning);

        $channels = $notification->via($this->account);
        $this->assertContains(DiscordNotificationChannel::class, $channels);

        // it omits discord channel in via if channel id is null or empty
        $this->availabilityWarning->trainingPlace->trainingPosition->update([
            'training_team_discord_channel_id' => null,
        ]);

        $notification = new TrainingPlaceRemovedDueToFourthAvailabilityFailure($this->availabilityWarning);

        $channels = $notification->via($this->account);
        $this->assertNotContains(DiscordNotificationChannel::class, $channels);

        // it generates valid discord message payload
        $notification = new TrainingPlaceRemovedDueToFourthAvailabilityFailure($this->availabilityWarning);

        $discordData = $notification->toDiscord($this->account);

        $this->assertNull($discordData['content']);
        $this->assertCount(1, $discordData['embeds']);

        $embed = $discordData['embeds'][0];

        $this->assertEquals('Training Place Automatically Removed', $embed['title']);
        $this->assertStringContainsString('EGLL Tower', $embed['description']);
    }
}
