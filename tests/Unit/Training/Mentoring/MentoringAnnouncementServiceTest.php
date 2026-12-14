<?php

namespace Tests\Unit\Services\Training\Mentoring;

use App\Libraries\Discord;
use App\Models\Cts\Session;
use App\Services\Training\MentoringAnnouncementService;
use App\Services\Training\MentorPermissionService;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

class MentoringAnnouncementServiceTest extends TestCase
{
    use DatabaseTransactions;

    private function makeService(?MentorPermissionService $permissionService = null): MentoringAnnouncementService
    {
        return new MentoringAnnouncementService(new Discord, $permissionService ?? $this->createStub(MentorPermissionService::class));
    }

    private function makeSession(array $attributes = []): Session
    {
        return Session::factory()->make(array_merge([
            'mentor_id' => 100,
            'position' => 'EGLL_TWR',
            'taken_date' => now()->addDay()->format('Y-m-d'),
            'taken_from' => '12:00:00',
            'filed' => null,
            'cancelled_datetime' => null,
        ], $attributes));
    }

    private function makeAtcPermissionService(string $category = 'S2 Training'): MentorPermissionService
    {
        $stub = $this->createStub(MentorPermissionService::class);
        $stub->method('resolveCategoryForCtsCallsign')->willReturn($category);

        return $stub;
    }

    #[Test]
    public function it_only_allows_the_assigned_mentor_to_post_for_upcoming_open_sessions(): void
    {
        $service = $this->makeService();

        $this->assertFalse($service->canPostAnnouncement($this->makeSession(['filed' => now()]), 100));
        $this->assertFalse($service->canPostAnnouncement($this->makeSession(['cancelled_datetime' => now()]), 100));
        $this->assertFalse($service->canPostAnnouncement($this->makeSession([
            'taken_date' => now()->subDay()->format('Y-m-d'),
            'taken_from' => '12:00:00',
        ]), 100));
        $this->assertFalse($service->canPostAnnouncement($this->makeSession(['mentor_id' => 100]), 999));
        $this->assertTrue($service->canPostAnnouncement($this->makeSession(['mentor_id' => 100]), 100));
    }

    #[Test]
    public function it_builds_atc_message_with_selected_mentions_notes_and_timestamps(): void
    {
        config()->set('training.discord.mentoring_pilot_role_id', '111');
        config()->set('training.discord.mentoring_controller_role_id', '222');

        $service = $this->makeService($this->makeAtcPermissionService());
        $session = $this->makeSession(['position' => 'EGPH_TWR', 'taken_date' => '2026-01-11', 'taken_from' => '12:00:00']);

        $message = $service->buildMessage($session, ['ping_pilot' => false, 'ping_controller' => false, 'notes' => '']);

        $this->assertStringContainsString('ATC Mentoring Session', $message);
        $this->assertStringContainsString('EGPH_TWR', $message);
        $this->assertStringNotContainsString('<@&111>', $message);
        $this->assertStringNotContainsString('<@&222>', $message);
        $this->assertStringNotContainsString('**Notes:**', $message);

        $unix = CarbonImmutable::parse('2026-01-11 12:00:00')->utc()->getTimestamp();
        $this->assertStringContainsString("<t:{$unix}:F>", $message);
        $this->assertStringContainsString("<t:{$unix}:R>", $message);

        $message = $service->buildMessage($session, ['ping_pilot' => true, 'ping_controller' => true, 'notes' => '  Some notes here  ']);

        $this->assertStringContainsString('<@&111>', $message);
        $this->assertStringContainsString('<@&222>', $message);
        $this->assertStringContainsString("**Notes:**\nSome notes here", $message);

        $message = $service->buildMessage($this->makeSession(), ['ping_pilot' => true, 'ping_controller' => false, 'notes' => '']);

        $this->assertStringContainsString('<@&111>', $message);
        $this->assertStringNotContainsString('<@&222>', $message);

        $message = $service->buildMessage($this->makeSession(), ['ping_pilot' => false, 'ping_controller' => true, 'notes' => '']);

        $this->assertStringNotContainsString('<@&111>', $message);
        $this->assertStringContainsString('<@&222>', $message);
    }

    #[Test]
    public function it_builds_pilot_message_for_pilot_category_sessions(): void
    {
        $stub = $this->createStub(MentorPermissionService::class);
        $stub->method('resolveCategoryForCtsCallsign')->willReturn('P1 Training');

        $session = $this->makeSession(['position' => 'P1_PPL(A)', 'taken_date' => '2026-01-11', 'taken_from' => '12:00:00']);

        $message = $this->makeService($stub)->buildMessage($session, ['ping_pilot' => false, 'ping_controller' => false, 'notes' => '']);

        $this->assertStringContainsString('Pilot Mentoring Session', $message);
        $this->assertStringNotContainsString('ATC Mentoring Session', $message);
    }

    #[Test]
    public function it_restricts_mentions_to_the_injected_roles(): void
    {
        config()->set('training.discord.mentoring_announce_channel_id', '123456789');
        config()->set('training.discord.mentoring_pilot_role_id', '111');
        config()->set('training.discord.mentoring_controller_role_id', '222');

        $discord = $this->mock(Discord::class);
        $discord->shouldReceive('sendMessageToChannel')
            ->once()
            ->withArgs(fn (string $channelId, array $payload) => $channelId === '123456789'
                && $payload['allowed_mentions'] === ['parse' => [], 'roles' => ['111']]
                && str_contains($payload['content'], '<@&111>'));

        (new MentoringAnnouncementService($discord, $this->makeAtcPermissionService()))
            ->postAnnouncement($this->makeSession(), ['ping_pilot' => true, 'notes' => '@everyone <@&999>']);
    }

    #[Test]
    public function it_allows_no_mentions_when_no_role_is_pinged(): void
    {
        config()->set('training.discord.mentoring_announce_channel_id', '123456789');
        config()->set('training.discord.mentoring_pilot_role_id', '111');
        config()->set('training.discord.mentoring_controller_role_id', '222');

        $discord = $this->mock(Discord::class);
        $discord->shouldReceive('sendMessageToChannel')
            ->once()
            ->withArgs(fn (string $channelId, array $payload) => $channelId === '123456789'
                && $payload['allowed_mentions'] === ['parse' => [], 'roles' => []]);

        (new MentoringAnnouncementService($discord, $this->makeAtcPermissionService()))
            ->postAnnouncement($this->makeSession(), ['notes' => '@everyone <@&999>']);
    }
}
