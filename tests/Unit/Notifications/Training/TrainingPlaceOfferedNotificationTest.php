<?php

declare(strict_types=1);

namespace Tests\Unit\Notifications\Training;

use App\Enums\TrainingPlaceOfferStatus;
use App\Models\Atc\Position;
use App\Models\Cts\Member;
use App\Models\Mship\Account;
use App\Models\Training\TrainingPlace\TrainingPlaceOffer;
use App\Models\Training\TrainingPosition\TrainingPosition;
use App\Models\Training\WaitingList;
use App\Notifications\Training\TrainingPlaceOffered;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

class TrainingPlaceOfferedNotificationTest extends TestCase
{
    use DatabaseTransactions;

    private Account $account;

    private TrainingPlaceOffer $offer;

    protected function setUp(): void
    {
        parent::setUp();

        Event::fake();

        $ctsMember = Member::factory()->create();
        $this->account = Account::factory()->create(['id' => $ctsMember->cid]);

        $waitingList = WaitingList::factory()->create(['department' => 'atc']);
        $waitingListAccount = $waitingList->addToWaitingList($this->account, Account::factory()->create());

        $position = Position::factory()->create(['callsign' => 'EGLL_APP', 'name' => 'Heathrow Approach']);
        $trainingPosition = TrainingPosition::factory()->create([
            'position_id' => $position->id,
            'cts_positions' => ['EGLL_APP'],
        ]);

        $this->offer = TrainingPlaceOffer::factory()->create([
            'waiting_list_account_id' => $waitingListAccount->id,
            'training_position_id' => $trainingPosition->id,
            'status' => TrainingPlaceOfferStatus::Pending,
            'token' => Str::random(32),
            'expires_at' => now()->addHours(84),
        ]);
    }

    #[Test]
    public function it_generates_the_offer_mail_message(): void
    {
        // it sends via mail channel
        $notification = new TrainingPlaceOffered($this->offer);
        $channels = $notification->via($this->account);

        $this->assertContains('mail', $channels);

        // it generates mail message with correct subject
        $notification = new TrainingPlaceOffered($this->offer);
        $mailMessage = $notification->toMail($this->account);

        $this->assertEquals('UK Training Place Offer', $mailMessage->subject);

        // it generates mail message with correct view
        $notification = new TrainingPlaceOffered($this->offer);
        $mailMessage = $notification->toMail($this->account);

        $this->assertEquals('emails.training.training_place_offer', $mailMessage->view);

        // it generates mail message with correct view data keys
        $notification = new TrainingPlaceOffered($this->offer);
        $mailMessage = $notification->toMail($this->account);

        $this->assertArrayHasKey('recipient', $mailMessage->viewData);
        $this->assertArrayHasKey('offer', $mailMessage->viewData);
        $this->assertArrayHasKey('account', $mailMessage->viewData);
        $this->assertArrayHasKey('position', $mailMessage->viewData);
        $this->assertArrayHasKey('accept_url', $mailMessage->viewData);
        $this->assertArrayHasKey('decline_url', $mailMessage->viewData);

        // it includes accept url in view data
        $notification = new TrainingPlaceOffered($this->offer);

        $mailMessage = $notification->toMail($this->account);

        $this->assertStringContainsString($this->offer->token, $mailMessage->viewData['accept_url']);
        $this->assertStringContainsString('accept', $mailMessage->viewData['accept_url']);

        // it includes decline url in view data
        $notification = new TrainingPlaceOffered($this->offer);

        $mailMessage = $notification->toMail($this->account);

        $this->assertStringContainsString($this->offer->token, $mailMessage->viewData['decline_url']);
        $this->assertStringContainsString('decline', $mailMessage->viewData['decline_url']);
    }
}
