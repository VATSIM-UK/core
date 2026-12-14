<?php

namespace Tests\Unit\NetworkData;

use App\Models\Cts\Session as MentoringSession;
use App\Models\Mship\Qualification;
use App\Models\NetworkData\Atc;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\Event;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

class AtcSessionModelTest extends TestCase
{
    use DatabaseTransactions;

    protected function setUp(): void
    {
        parent::setUp();

        Event::fake([
            \App\Events\NetworkData\AtcSessionStarted::class,
            \App\Events\NetworkData\AtcSessionEnded::class,
            \App\Events\NetworkData\AtcSessionDeleted::class,
        ]);
    }

    #[Test]
    public function it_tracks_the_atc_session_lifecycle(): void
    {
        // it can create an atc session
        $qualification = Qualification::inRandomOrder()->first();
        $atcSession = factory(Atc::class)->make();
        $atcSession->qualification_id = $qualification->id;
        $this->user->networkDataAtc()->save($atcSession);

        $this->assertInstanceOf(Atc::class, $atcSession,
            'NetworkData::AtcSession not created.');
        $this->assertEquals(true, $atcSession->exists, "NetworkData::AtcSession doesn't exist.");

        Event::assertDispatched(\App\Events\NetworkData\AtcSessionStarted::class);

        // it can create an atc session and mark as disconnected
        $qualification = Qualification::inRandomOrder()->first();
        $atcSession = factory(Atc::class)->make();
        $atcSession->qualification_id = $qualification->id;
        $this->user->networkDataAtc()->save($atcSession);

        $currentTimestamp = \Carbon\Carbon::now();

        $atcSession->disconnectAt($currentTimestamp);

        $this->assertFalse($atcSession->is_online, 'NetworkData::AtcSession is still online.');
        $this->assertTrue($atcSession->disconnected_at->toDateTimeString() === $currentTimestamp->toDateTimeString(),
            'NetworkData::AtcSession not disconnected at current time.');

        Event::assertDispatched(\App\Events\NetworkData\AtcSessionEnded::class);

        // it updates minutes online when a session is marked as disconnected
        $qualification = Qualification::inRandomOrder()->first();
        $atcSession = factory(Atc::class)->make();
        $atcSession->qualification_id = $qualification->id;
        $account = \App\Models\Mship\Account::factory()->create();
        $account->networkDataAtc()->save($atcSession);

        $atcSession->connected_at = \Carbon\Carbon::now()->subMinutes(2);
        $atcSession->save();

        $atcSession->fresh()->disconnectAt($atcSession->connected_at->addMinutes(2));

        $this->assertEquals(2, $atcSession->fresh()->minutes_online,
            "NetworkData::AtcSession hasn't calculated minutes online.");

        // it triggers an event when an atc session is deleted
        $qualification = Qualification::inRandomOrder()->first();
        $atcSession = factory(Atc::class)->make();
        $atcSession->qualification_id = $qualification->id;
        $account = \App\Models\Mship\Account::factory()->create();
        $account->networkDataAtc()->save($atcSession);

        $atcSession->delete();

        Event::assertDispatched(\App\Events\NetworkData\AtcSessionDeleted::class);
    }

    #[Test]
    public function it_detects_overlapping_completed_mentoring_sessions(): void
    {
        // it detects overlap when atc session overlaps mentoring
        $atc = factory(Atc::class)->make();
        $atc->connected_at = \Carbon\Carbon::parse('2026-03-29 18:30:00');
        $atc->disconnected_at = \Carbon\Carbon::parse('2026-03-29 19:30:00');
        $this->user->networkDataAtc()->save($atc);

        $mentoring = MentoringSession::factory()->create([
            'taken_date' => '2026-03-29',
            'taken_from' => '18:00:00',
            'taken_to' => '20:00:00',
            'session_done' => 1,
            'noShow' => 0,
            'cancelled_datetime' => null,
        ]);

        $this->assertTrue($atc->hasOverlappingCompletedMentoringSession(collect([$mentoring])));

        // it returns false when atc session does not overlap mentoring
        $atc = factory(Atc::class)->make();
        $atc->connected_at = \Carbon\Carbon::parse('2026-03-29 15:00:00');
        $atc->disconnected_at = \Carbon\Carbon::parse('2026-03-29 17:00:00');
        $this->user->networkDataAtc()->save($atc);

        $differentDate = MentoringSession::factory()->create([
            'taken_date' => '2026-05-10',
            'taken_from' => '18:00:00',
            'taken_to' => '20:00:00',
            'session_done' => 1,
            'noShow' => 0,
            'cancelled_datetime' => null,
        ]);

        $this->assertFalse($atc->hasOverlappingCompletedMentoringSession(collect([$differentDate])));

        // it returns false when atc session has no disconnected at
        $atc = factory(Atc::class)->make();
        $atc->connected_at = \Carbon\Carbon::parse('2026-03-29 18:30:00');
        $atc->disconnected_at = null;
        $this->user->networkDataAtc()->save($atc);

        $this->assertFalse($atc->hasOverlappingCompletedMentoringSession(collect()));

        // it matches correct mentoring when multiple exist
        $atc = factory(Atc::class)->make();
        $atc->connected_at = \Carbon\Carbon::parse('2026-04-26 20:00:00');
        $atc->disconnected_at = \Carbon\Carbon::parse('2026-04-26 21:00:00');
        $this->user->networkDataAtc()->save($atc);

        $earlier = MentoringSession::factory()->create([
            'taken_date' => '2026-03-29',
            'taken_from' => '18:00:00',
            'taken_to' => '20:00:00',
            'session_done' => 1,
            'noShow' => 0,
        ]);

        $matching = MentoringSession::factory()->create([
            'taken_date' => '2026-04-26',
            'taken_from' => '19:30:00',
            'taken_to' => '21:30:00',
            'session_done' => 1,
            'noShow' => 0,
        ]);

        $this->assertTrue($atc->hasOverlappingCompletedMentoringSession(collect([$earlier, $matching])));
    }

    // ─── adjacentPositionsForMentoringSession ─────────────────────────────

    private function createSession(string $position, string $from, string $to): MentoringSession
    {
        return MentoringSession::factory()->create([
            'position' => $position,
            'taken_date' => '2026-03-29',
            'taken_from' => $from,
            'taken_to' => $to,
        ]);
    }

    private function clearNetworkData(): void
    {
        Atc::withTrashed()
            ->whereBetween('connected_at', ['2026-03-29 00:00:00', '2026-03-30 00:00:00'])
            ->forceDelete();
    }

    private function createStudentAtc(MentoringSession $session): void
    {
        factory(Atc::class)->states('offline')->create([
            'account_id' => $session->student->cid,
            'callsign' => $session->position,
            'connected_at' => "2026-03-29 {$session->taken_from}",
            'disconnected_at' => "2026-03-29 {$session->taken_to}",
        ]);
    }

    private function createAdjacentAtc(string $callsign, string $connectedAt, ?string $disconnectedAt = null): void
    {
        factory(Atc::class)->states('offline')->create([
            'callsign' => $callsign,
            'connected_at' => "2026-03-29 {$connectedAt}",
            'disconnected_at' => $disconnectedAt ? "2026-03-29 {$disconnectedAt}" : null,
        ]);
    }

    #[Test]
    public function it_returns_adjacent_positions_with_sufficient_overlap(): void
    {
        $session = $this->createSession('EGKK_TWR', '18:00:00', '20:00:00');
        $this->createStudentAtc($session);
        $this->createAdjacentAtc('EGKK_APP', '18:00:00', '20:00:00');
        $this->createAdjacentAtc('EGKK_GND', '19:00:00', '19:45:00');

        $result = Atc::adjacentPositionsForMentoringSession($session);

        $this->assertCount(2, $result);
        $this->assertTrue($result->contains('callsign', 'EGKK_APP'));
        $this->assertTrue($result->contains('callsign', 'EGKK_GND'));

        // Still online adjacent ATC with sufficient overlap
        $this->clearNetworkData();
        $this->createStudentAtc($session);
        $this->createAdjacentAtc('EGKK_APP', '19:00:00', null); // 60 min overlap, still online

        $this->assertCount(1, Atc::adjacentPositionsForMentoringSession($session));

        // Multiple sessions on the same adjacent position are deduplicated
        $this->clearNetworkData();
        $this->createStudentAtc($session);
        $this->createAdjacentAtc('EGKK_APP', '18:00:00', '19:00:00');
        $this->createAdjacentAtc('EGKK_APP', '19:00:00', '20:00:00');

        $result = Atc::adjacentPositionsForMentoringSession($session);

        $this->assertCount(1, $result);
        $this->assertEquals('EGKK_APP', $result->first()->callsign);
    }

    #[Test]
    public function it_excludes_ineligible_adjacent_atc(): void
    {
        $session = $this->createSession('EGKK_TWR', '18:00:00', '20:00:00');
        $this->createStudentAtc($session);

        // Less than 15 minutes overlap
        $this->createAdjacentAtc('EGKK_GND', '19:50:00', '20:00:00');

        // Without frequency
        factory(Atc::class)->states('offline')->create([
            'callsign' => 'EGKK_GND',
            'frequency' => null,
            'connected_at' => '2026-03-29 18:00:00',
            'disconnected_at' => '2026-03-29 20:00:00',
        ]);

        // At a different aerodrome
        $this->createAdjacentAtc('EGLL_APP', '18:30:00', '19:30:00');

        // Outside the session time range
        $this->createAdjacentAtc('EGKK_APP', '16:00:00', '17:00:00'); // before
        $this->createAdjacentAtc('EGKK_GND', '21:00:00', '22:00:00'); // after

        // Same student on a relief position
        factory(Atc::class)->states('offline')->create([
            'account_id' => $session->student->cid,
            'callsign' => 'EGKK__TWR',
            'connected_at' => '2026-03-29 18:30:00',
            'disconnected_at' => '2026-03-29 19:30:00',
        ]);

        $this->assertCount(0, Atc::adjacentPositionsForMentoringSession($session));

        // No valid student session
        $session = $this->createSession('EGKK_TWR', '18:00:00', '20:00:00');

        // No student network session at all
        $this->assertCount(0, Atc::adjacentPositionsForMentoringSession($session));

        // Student session without frequency (e.g. sweatbox)
        factory(Atc::class)->states('offline')->create([
            'account_id' => $session->student->cid,
            'callsign' => 'EGKK_TWR',
            'frequency' => null,
            'connected_at' => '2026-03-29 18:00:00',
            'disconnected_at' => '2026-03-29 20:00:00',
        ]);
        $this->createAdjacentAtc('EGKK_APP', '18:30:00', '19:30:00');

        $this->assertCount(0, Atc::adjacentPositionsForMentoringSession($session));
    }

    #[Test]
    public function it_excludes_adjacent_atc_with_less_than_15_minutes_overlap(): void
    {
        $session = $this->createSession('EGKK_TWR', '18:00:00', '20:00:00');
        $this->createStudentAtc($session);
        $this->createAdjacentAtc('EGKK_GND', '19:50:00', '20:00:00'); // 10 min overlap → excluded

        $result = Atc::adjacentPositionsForMentoringSession($session);
        $this->assertCount(0, $result);
    }
}
