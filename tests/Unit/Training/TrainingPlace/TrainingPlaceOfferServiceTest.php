<?php

namespace Tests\Unit\Training\TrainingPlace;

use App\Enums\TrainingPlaceOfferStatus;
use App\Models\Atc\Position;
use App\Models\Cts\Member;
use App\Models\Mship\Account;
use App\Models\Training\TrainingPlace\TrainingPlaceOffer;
use App\Models\Training\TrainingPosition\TrainingPosition;
use App\Models\Training\WaitingList;
use App\Notifications\Training\TrainingPlaceOfferRescindedAndRemoved;
use App\Services\Training\TrainingPlaceOfferService;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Notification;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

class TrainingPlaceOfferServiceTest extends TestCase
{
    use DatabaseTransactions;

    private TrainingPlaceOfferService $service;

    protected function setUp(): void
    {
        parent::setUp();

        $this->service = new TrainingPlaceOfferService;
        $this->actingAs($this->privacc);

        Event::fake();
    }

    private function createWaitingListAccount(): WaitingList\WaitingListAccount
    {
        $student = Account::factory()->create();
        Member::factory()->create(['cid' => $student->id]);
        $waitingList = WaitingList::factory()->create(['department' => 'atc']);

        return $waitingList->addToWaitingList($student, $this->privacc);
    }

    private function createOffer(array $attributes = []): TrainingPlaceOffer
    {
        $waitingListAccount = $this->createWaitingListAccount();
        $position = Position::factory()->create();
        $trainingPosition = TrainingPosition::factory()
            ->withCtsPositions(['EGLL_APP'])
            ->create(['position_id' => $position->id]);

        return TrainingPlaceOffer::factory()->create(array_merge([
            'waiting_list_account_id' => $waitingListAccount->id,
            'training_position_id' => $trainingPosition->id,
            'status' => TrainingPlaceOfferStatus::Pending,
            'token' => \Illuminate\Support\Str::random(32),
            'expires_at' => now()->addHours(84),
        ], $attributes));
    }

    #[Test]
    public function it_adds_a_note_to_the_account_for_each_offer_response()
    {
        $accepted = $this->createOffer();
        $this->service->acceptOffer($accepted);

        $declined = $this->createOffer();
        $this->service->declineOffer($declined);

        $rescinded = $this->createOffer();
        $this->service->rescindOffer($rescinded, 'Test reason for rescinding.');

        $rescindedAndRemoved = $this->createOffer();
        $this->service->rescindOfferAndRemove($rescindedAndRemoved, 'Test reason.');

        foreach ([$accepted, $declined, $rescinded, $rescindedAndRemoved] as $offer) {
            $this->assertDatabaseHas('mship_account_note', [
                'account_id' => $offer->waitingListAccount->account_id,
            ]);
        }

        // Only rescinding does not send the rescinded and removed notification.
        Notification::assertNotSentTo($rescinded->waitingListAccount->account, TrainingPlaceOfferRescindedAndRemoved::class);
    }
}
