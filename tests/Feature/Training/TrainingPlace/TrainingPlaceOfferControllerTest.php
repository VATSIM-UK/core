<?php

namespace Tests\Feature\Training\TrainingPlace;

use App\Enums\TrainingPlaceOfferStatus;
use App\Models\Atc\Position;
use App\Models\Cts\Member;
use App\Models\Mship\Account;
use App\Models\Training\TrainingPlace\TrainingPlaceOffer;
use App\Models\Training\TrainingPosition\TrainingPosition;
use App\Models\Training\WaitingList;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

class TrainingPlaceOfferControllerTest extends TestCase
{
    private Account $student;

    private TrainingPlaceOffer $offer;

    protected function setUp(): void
    {
        parent::setUp();

        Event::fake();

        $this->student = Account::factory()->create();
        Member::factory()->create(['cid' => $this->student->id]);

        $waitingList = WaitingList::factory()->create(['department' => 'atc']);
        $waitingListAccount = $waitingList->addToWaitingList($this->student, $this->privacc);

        $position = Position::factory()->create();
        $trainingPosition = TrainingPosition::factory()
            ->withCtsPositions(['EGLL_APP'])
            ->create(['position_id' => $position->id]);

        $this->offer = TrainingPlaceOffer::factory()->create([
            'waiting_list_account_id' => $waitingListAccount->id,
            'training_position_id' => $trainingPosition->id,
            'status' => TrainingPlaceOfferStatus::Pending,
            'token' => Str::random(32),
            'expires_at' => now()->addHours(84),
        ]);
    }

    #[Test]
    public function another_member_cannot_accept_or_decline_someone_elses_offer()
    {
        $otherMember = Account::factory()->create();
        Member::factory()->create(['cid' => $otherMember->id]);

        $this->actingAs($otherMember)
            ->get(route('mship.waiting-lists.training-place-offer.accept', $this->offer->token))
            ->assertForbidden();

        $this->flushSession();

        $this->actingAs($otherMember)
            ->get(route('mship.waiting-lists.training-place-offer.decline', $this->offer->token))
            ->assertForbidden();

        $this->assertEquals(TrainingPlaceOfferStatus::Pending, $this->offer->fresh()->status);
    }
}
