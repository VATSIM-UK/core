<?php

declare(strict_types=1);

namespace Tests\Unit\Training\Seminar;

use App\Models\Cts\GroupSessionStudent;
use App\Models\Cts\Member;
use App\Models\Mship\Account;
use App\Models\Training\Seminar\Seminar;
use App\Models\Training\Seminar\SeminarAttendee;
use App\Models\Training\WaitingList;
use App\Services\Training\SeminarCtsSyncService;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\Event;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

class SeminarCtsSyncServiceTest extends TestCase
{
    use DatabaseTransactions;

    private SeminarCtsSyncService $service;

    protected function setUp(): void
    {
        parent::setUp();

        $this->service = new SeminarCtsSyncService;
        Event::fake();
    }

    #[Test]
    public function sync_seminar_creates_new_cts_group_session_when_no_cts_id_and_stores_its_id(): void
    {
        $waitingList = WaitingList::factory()->create(['department' => 'atc']);
        $seminar = Seminar::factory()->create([
            'waiting_list_id' => $waitingList->id,
            'created_by' => $this->privacc->id,
            'cts_group_session_id' => null,
        ]);

        $member = Member::factory()->create(['cid' => $this->privacc->id]);

        $this->service->syncSeminar($seminar);

        $this->assertDatabaseHas('group_sessions', [
            'name' => $seminar->name,
            'description' => mb_substr($seminar->name, 0, 60),
            'date' => $seminar->date->format('Y-m-d'),
            'from' => $seminar->from,
            'to' => $seminar->to,
            'leader_id' => $member->id,
            'max_students' => $seminar->capacity,
        ], 'cts');

        // The CTS group session id is stored back on the seminar.
        $this->assertNotNull($seminar->refresh()->cts_group_session_id);
    }

    #[Test]
    public function sync_seminar_updates_existing_cts_group_session_when_cts_id_present(): void
    {
        $waitingList = WaitingList::factory()->create(['department' => 'atc']);
        $seminar = Seminar::factory()->withCtsSession()->create([
            'waiting_list_id' => $waitingList->id,
            'created_by' => $this->privacc->id,
            'name' => 'Original Name',
        ]);

        Member::factory()->create(['cid' => $this->privacc->id]);

        $seminar->update(['name' => 'Updated Name']);
        $seminar->refresh();

        $this->service->syncSeminar($seminar);

        $this->assertDatabaseHas('group_sessions', [
            'group_session_id' => $seminar->cts_group_session_id,
            'name' => 'Updated Name',
        ], 'cts');
    }

    #[Test]
    public function sync_attendee_creates_group_session_student_once_and_stores_its_id(): void
    {
        $waitingList = WaitingList::factory()->create(['department' => 'atc']);
        $seminar = Seminar::factory()->withCtsSession()->create([
            'waiting_list_id' => $waitingList->id,
            'created_by' => $this->privacc->id,
        ]);

        $account = Account::factory()->create();
        $member = Member::factory()->create(['cid' => $account->id]);

        $attendee = SeminarAttendee::factory()->create([
            'seminar_id' => $seminar->id,
            'account_id' => $account->id,
        ]);

        $this->service->syncAttendee($attendee);

        $this->assertDatabaseHas('group_sessions_students', [
            'group_session_id' => $seminar->cts_group_session_id,
            'member_id' => $member->id,
        ], 'cts');

        // The CTS student id is stored back on the attendee.
        $this->assertNotNull($attendee->refresh()->cts_group_sessions_student_id);

        // Syncing again does not duplicate the group session student.
        $this->service->syncAttendee($attendee->fresh());

        $this->assertCount(1, GroupSessionStudent::where('group_session_id', $seminar->cts_group_session_id)
            ->where('member_id', $member->id)
            ->get());
    }
}
