<?php

namespace Tests\Unit\Services\Training;

use App\Libraries\Discord;
use App\Models\Cts\ExamBooking;
use App\Services\Training\ExamAnnouncementService;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

class ExamAnnouncementServiceTest extends TestCase
{
    use DatabaseTransactions;

    private function setExaminers(ExamBooking $examBooking, int $senior, int $other, int $trainee): void
    {
        $examBooking->setRelation('examiners', (object) [
            'senior' => $senior,
            'other' => $other,
            'trainee' => $trainee,
        ]);
    }

    #[Test]
    public function it_only_allows_examiners_to_post_announcements_for_unfinished_exams()
    {
        $service = new ExamAnnouncementService(new Discord);

        $finishedBooking = ExamBooking::factory()->make([
            'finished' => ExamBooking::FINISHED_FLAG,
        ]);
        $this->setExaminers($finishedBooking, 10, 20, 30);

        $this->assertFalse($service->canPostAnnouncement($finishedBooking, 10));
        $this->assertFalse($service->canPostAnnouncement($finishedBooking, 20));
        $this->assertFalse($service->canPostAnnouncement($finishedBooking, 30));

        $examBooking = ExamBooking::factory()->make([
            'finished' => 0,
        ]);
        $this->setExaminers($examBooking, 123, 456, 789);

        $this->assertTrue($service->canPostAnnouncement($examBooking, 123));
        $this->assertTrue($service->canPostAnnouncement($examBooking, 456));
        $this->assertTrue($service->canPostAnnouncement($examBooking, 789));
        $this->assertFalse($service->canPostAnnouncement($examBooking, 999));
    }

    #[Test]
    public function it_builds_message_with_mentions_and_notes_only_when_selected()
    {
        config()->set('training.discord.exam_pilot_role_id', '111');
        config()->set('training.discord.exam_controller_role_id', '222');

        $service = new ExamAnnouncementService(new Discord);

        $message = $service->buildMessage(ExamBooking::factory()->make([
            'exam' => 'S2',
            'position_1' => 'EGPH_TWR',
            'start_date' => '2026-01-11T12:00:00Z',
        ]), [
            'ping_exam_pilot' => false,
            'ping_exam_controller' => false,
            'notes' => '',
        ]);

        $this->assertStringNotContainsString('<@&111>', $message);
        $this->assertStringNotContainsString('<@&222>', $message);
        $this->assertStringNotContainsString('**Notes:**', $message);

        $message = $service->buildMessage(ExamBooking::factory()->make([
            'exam' => 'C1',
            'position_1' => 'LON_S_CTR',
            'start_date' => '2026-01-11T12:00:00Z',
        ]), [
            'ping_exam_pilot' => true,
            'ping_exam_controller' => true,
            'notes' => "  NOTES GO HERE  \n",
        ]);

        $this->assertStringContainsString('<@&111>', $message);
        $this->assertStringContainsString('<@&222>', $message);
        $this->assertStringContainsString("**Notes:**\nNOTES GO HERE", $message);
    }

    #[Test]
    public function it_restricts_mentions_to_the_injected_roles()
    {
        config()->set('training.discord.exam_announce_channel_id', '987654321');
        config()->set('training.discord.exam_pilot_role_id', '333');
        config()->set('training.discord.exam_controller_role_id', '444');

        $examBooking = ExamBooking::factory()->make([
            'exam' => 'S2',
            'position_1' => 'EGPH_TWR',
            'start_date' => '2026-01-11T12:00:00Z',
        ]);

        $discord = $this->mock(Discord::class);
        $discord->shouldReceive('sendMessageToChannel')
            ->once()
            ->withArgs(fn (string $channelId, array $payload) => $channelId === '987654321'
                && $payload['allowed_mentions'] === ['parse' => [], 'roles' => ['333']]
                && str_contains($payload['content'], '<@&333>'));

        (new ExamAnnouncementService($discord))->postAnnouncement($examBooking, ['ping_exam_pilot' => true, 'notes' => '@everyone <@&999>']);
    }

    #[Test]
    public function it_allows_no_mentions_when_no_role_is_pinged()
    {
        config()->set('training.discord.exam_announce_channel_id', '987654321');
        config()->set('training.discord.exam_pilot_role_id', '333');
        config()->set('training.discord.exam_controller_role_id', '444');

        $examBooking = ExamBooking::factory()->make([
            'exam' => 'S2',
            'position_1' => 'EGPH_TWR',
            'start_date' => '2026-01-11T12:00:00Z',
        ]);

        $discord = $this->mock(Discord::class);
        $discord->shouldReceive('sendMessageToChannel')
            ->once()
            ->withArgs(fn (string $channelId, array $payload) => $channelId === '987654321'
                && $payload['allowed_mentions'] === ['parse' => [], 'roles' => []]);

        (new ExamAnnouncementService($discord))->postAnnouncement($examBooking, ['notes' => '@everyone <@&999>']);
    }
}
