<?php

namespace Tests\Feature\Services;

use App\Events\Discord\DiscordLinked;
use App\Exceptions\Discord\DiscordUserNotFoundException;
use App\Exceptions\Discord\GenericDiscordException;
use App\Libraries\Discord;
use App\Models\Discord\DiscordTag;
use App\Models\Discord\HoneypotStat;
use App\Models\Mship\Account;
use App\Services\Discord\HoneypotService;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use League\OAuth2\Client\Token\AccessToken;
use Mockery;
use Mockery\MockInterface;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;
use Wohali\OAuth2\Client\Provider\DiscordResourceOwner;

class DiscordTest extends TestCase
{
    // ─── OAuth / Registration ───────────────────────────────────────

    #[Test]
    public function test_it_shows_registration_page()
    {
        $this->actingAs($this->user)
            ->get(route('mship.manage.dashboard'))
            ->assertSee('Link Discord account')
            ->assertOk();
    }

    #[Test]
    public function test_it_starts_the_o_auth_flow_with_the_expected_parameters_and_a_fresh_state()
    {
        Config::set('services.discord.redirect_uri', 'https://example.com/store');
        Config::set('services.discord.client_id', 123456789);

        $response = $this->actingAs($this->user)
            ->get(route('discord.create'))
            ->assertRedirect();

        $redirectUrl = explode('?', $response->getTargetUrl());
        $this->assertEquals('https://discord.com/oauth2/authorize', $redirectUrl[0]);

        $parameters = collect(explode('&', $redirectUrl[1]))->mapWithKeys(function ($item) {
            return [explode('=', $item)[0] => explode('=', $item)[1]];
        });

        $this->assertArrayHasKey('scope', $parameters);
        $this->assertArrayHasKey('state', $parameters);
        $this->assertArrayHasKey('response_type', $parameters);
        $this->assertArrayHasKey('approval_prompt', $parameters);
        $this->assertArrayHasKey('redirect_uri', $parameters);
        $this->assertArrayHasKey('client_id', $parameters);

        $expected = [
            'scope' => 'identify%20guilds.join',
            'response_type' => 'code',
            'approval_prompt' => 'auto',
            'redirect_uri' => urlencode(config('services.discord.redirect_uri')),
            'client_id' => (int) config('services.discord.client_id'),
        ];

        $this->assertEquals($parameters->except('state')->toArray(), $expected);

        $state = session('discord_oauth_state');

        $this->assertIsString($state);
        $this->assertNotSame('', $state);
        $this->assertStringContainsString('state='.$state, $response->getTargetUrl());

        $secondResponse = $this->actingAs($this->user)
            ->get(route('discord.create'))
            ->assertRedirect();

        $secondState = session('discord_oauth_state');

        $this->assertNotSame($state, $secondState);
        $this->assertStringContainsString('state='.$secondState, $secondResponse->getTargetUrl());
    }

    #[Test]
    public function test_it_rejects_store_requests_with_a_missing_code_or_invalid_state()
    {
        // No state parameter at all.
        $this->actingAs($this->user)
            ->from(route('mship.manage.dashboard'))
            ->get(route('discord.store', ['code' => '123456789']))
            ->assertRedirect(route('mship.manage.dashboard'))
            ->assertSessionHasErrors('state');

        // Missing, empty or null code.
        foreach ([['code' => ''], [], ['code' => null]] as $parameters) {
            $this->actingAs($this->user)
                ->from(route('mship.manage.dashboard'))
                ->get(route('discord.store', $parameters))
                ->assertRedirect(route('mship.manage.dashboard'))
                ->assertSessionHasErrors('code');
        }

        // No OAuth flow was started, so there is no state to match.
        $this->flushSession();
        $this->actingAs($this->user)
            ->get(route('discord.store', [
                'code' => 'attacker-code',
                'state' => 'attacker-state',
            ]))
            ->assertRedirect(route('mship.manage.dashboard'))
            ->assertSessionHas('error');

        // A started flow whose state does not match.
        $this->flushSession();
        $this->actingAs($this->user)
            ->withSession(['discord_oauth_state' => 'expected-state'])
            ->get(route('discord.store', [
                'code' => 'attacker-code',
                'state' => 'attacker-state',
            ]))
            ->assertRedirect(route('mship.manage.dashboard'))
            ->assertSessionHas('error');

        $this->assertNull($this->user->fresh()->discord_id);
    }

    #[Test]
    public function test_it_links_the_discord_account_when_the_state_matches()
    {
        Event::fake([DiscordLinked::class]);

        $this->instance(\Wohali\OAuth2\Client\Provider\Discord::class, Mockery::mock(\Wohali\OAuth2\Client\Provider\Discord::class, function (MockInterface $mock) {
            $mock->shouldReceive('getAccessToken')->andReturn(new AccessToken(['access_token' => '123456', 'scope' => 'identify guilds.join']));
            $mock->shouldReceive('getResourceOwner')->andReturn(new DiscordResourceOwner([
                'id' => '987654321',
            ]));
        }));

        $this->actingAs($this->user)
            ->withSession(['discord_oauth_state' => 'expected-state'])
            ->get(route('discord.store', [
                'code' => 'valid-code',
                'state' => 'expected-state',
            ]))
            ->assertRedirect(route('mship.manage.dashboard'))
            ->assertSessionHas('success');

        Event::assertDispatched(DiscordLinked::class, function (DiscordLinked $event) {
            return $event->account->is($this->user) && $event->discordId === '987654321';
        });

        $this->assertNull(session('discord_oauth_state'));
    }

    #[Test]
    public function test_it_refuses_to_overwrite_an_existing_discord_link()
    {
        Event::fake([DiscordLinked::class]);

        $this->user->forceFill(['discord_id' => '111222333', 'last_login' => now()])->saveQuietly();

        $this->instance(\Wohali\OAuth2\Client\Provider\Discord::class, Mockery::mock(\Wohali\OAuth2\Client\Provider\Discord::class, function (MockInterface $mock) {
            $mock->shouldNotReceive('getAccessToken');
        }));

        $this->actingAs($this->user)
            ->withSession(['discord_oauth_state' => 'expected-state'])
            ->get(route('discord.store', [
                'code' => 'attacker-code',
                'state' => 'expected-state',
            ]))
            ->assertRedirect(route('mship.manage.dashboard'))
            ->assertSessionHas('error');

        $this->assertSame('111222333', $this->user->fresh()->discord_id);
        Event::assertNotDispatched(DiscordLinked::class);
    }

    #[Test]
    public function test_it_reports_when_user_in_too_many_servers()
    {
        // Saving the link fires AccountAltered, whose subscribers queue work that
        // needs Redis; only this test's Discord error path is under test.
        Event::fake([\App\Events\Mship\AccountAltered::class]);

        $this->instance(\Wohali\OAuth2\Client\Provider\Discord::class, Mockery::mock(\Wohali\OAuth2\Client\Provider\Discord::class, function (MockInterface $mock) {
            $mock->shouldReceive('getAccessToken')->andReturn(new AccessToken(['access_token' => '123456', 'scope' => 'identify guilds.join']));
            $mock->shouldReceive('getResourceOwner')->andReturn(new DiscordResourceOwner([
                'id' => '123456789',
            ]));
        }));

        Http::fake([
            'discord.com/api/v10/guilds/*/members/123456789' => Http::response(['message' => 'You are at the 100 server limit.', 'code' => 30001], 304),
        ]);

        $this->actingAs($this->user)
            ->withSession(['discord_oauth_state' => 'expected-state'])
            ->get(route('discord.store', [
                'code' => '123456789',
                'state' => 'expected-state',
            ]))
            ->assertRedirect(route('mship.manage.dashboard'))
            ->assertSessionHas('error', 'You have reached your Discord server limit! You must leave a server before you can join another one');
    }

    // ─── Discord Library API Methods ────────────────────────────────

    #[Test]
    public function test_grant_and_remove_role_by_id_send_put_and_delete_requests()
    {
        $account = Account::factory()->createQuietly(['discord_id' => 12345]);

        Http::fake([
            'discord.com/api/v10/guilds/*/members/12345/roles/99' => Http::response([], 204),
        ]);

        $discord = new Discord;

        $this->assertTrue($discord->grantRoleById($account, 99));
        $this->assertTrue($discord->removeRoleById($account, 99));

        Http::assertSent(function ($request) {
            return $request->method() === 'PUT'
                && str_contains($request->url(), '/roles/99');
        });
        Http::assertSent(function ($request) {
            return $request->method() === 'DELETE'
                && str_contains($request->url(), '/roles/99');
        });
    }

    #[Test]
    public function test_set_nickname_and_set_roles_send_patch_requests()
    {
        $account = Account::factory()->createQuietly(['discord_id' => 12345]);
        $nickname = 'Test User - 12345';
        $roleIds = [1, 2, 3];

        Http::fake([
            'discord.com/api/v10/guilds/*/members/12345' => Http::response([], 204),
        ]);

        $discord = new Discord;

        $this->assertTrue($discord->setNickname($account, $nickname));
        $this->assertTrue($discord->setRoles($account, $roleIds));

        Http::assertSent(function ($request) use ($nickname) {
            return $request->method() === 'PATCH'
                && $request->data() === ['nick' => $nickname];
        });
        Http::assertSent(function ($request) use ($roleIds) {
            return $request->method() === 'PATCH'
                && $request->data() === ['roles' => $roleIds];
        });
    }

    #[Test]
    public function test_get_user_roles_returns_role_ids_or_empty_on_api_failure()
    {
        $account = Account::factory()->createQuietly(['discord_id' => 12345]);

        Http::fake([
            'discord.com/api/v10/guilds/*/members/12345' => Http::sequence()
                ->push(['roles' => ['111', '222', '333']], 200)
                ->push([], 500),
        ]);

        $discord = new Discord;

        $this->assertEquals(collect(['111', '222', '333']), $discord->getUserRoles($account));
        $this->assertTrue($discord->getUserRoles($account)->isEmpty());
    }

    #[Test]
    public function test_kick_returns_true_when_user_not_found()
    {
        $account = Account::factory()->createQuietly(['discord_id' => 99999]);

        Http::fake([
            'discord.com/api/v10/guilds/*/members/99999' => Http::response(['message' => 'Unknown Member'], 404),
        ]);

        $discord = new Discord;
        $result = $discord->kick($account);

        $this->assertTrue($result);
    }

    // ─── Error Handling ─────────────────────────────────────────────

    #[Test]
    public function test_throws_discord_user_not_found_on_404()
    {
        $this->expectException(DiscordUserNotFoundException::class);

        $account = Account::factory()->createQuietly(['discord_id' => 99999]);

        Http::fake([
            'discord.com/api/v10/guilds/*/members/99999/roles/99' => Http::response(['message' => 'Unknown Member'], 404),
        ]);

        $discord = new Discord;
        $discord->grantRoleById($account, 99);
    }

    #[Test]
    public function test_throws_generic_exception_on_api_error()
    {
        $this->expectException(GenericDiscordException::class);

        $account = Account::factory()->createQuietly(['discord_id' => 12345]);

        Http::fake([
            'discord.com/api/v10/guilds/*/members/12345/roles/99' => Http::response(['message' => 'Bad Request'], 400),
        ]);

        $discord = new Discord;
        $discord->grantRoleById($account, 99);
    }

    // ─── Rate Limiting ──────────────────────────────────────────────

    #[Test]
    public function test_rate_limited_request_fires_events_on_each_attempt()
    {
        Event::fake();

        $account = Account::factory()->createQuietly(['discord_id' => 12345]);

        // Two rate-limits then success — tests exponential backoff path too
        Http::fakeSequence()
            ->push(['retry_after' => 0.001], 429)
            ->push(['retry_after' => 0.001], 429)
            ->push([], 204);

        $discord = new Discord;
        $result = $discord->grantRoleById($account, 99);

        $this->assertTrue($result);
        Event::assertDispatchedTimes('discord.rate_limited', 2);
        Event::assertDispatched('discord.api_succeeded');
    }

    #[Test]
    public function test_rate_limited_request_fails_after_exhausting_retries()
    {
        $this->expectException(GenericDiscordException::class);

        $account = Account::factory()->createQuietly(['discord_id' => 12345]);

        // All 5 attempts return 429
        Http::fakeSequence()
            ->push(['retry_after' => 0.001], 429)
            ->push(['retry_after' => 0.001], 429)
            ->push(['retry_after' => 0.001], 429)
            ->push(['retry_after' => 0.001], 429)
            ->push(['retry_after' => 0.001], 429);

        $discord = new Discord;
        $discord->grantRoleById($account, 99);
    }

    // ─── Threads ────────────────────────────────────────────────────

    #[Test]
    public function test_it_creates_a_thread_from_message_and_throws_on_failure()
    {
        $discord = new Discord;
        $channelId = 12345;
        $messageId = 67890;
        $data = [
            'name' => 'Test Thread',
            'auto_archive_duration' => 60,
        ];

        Http::fake([
            "discord.com/api/v10/channels/{$channelId}/messages/{$messageId}/threads" => Http::sequence()
                ->push(['id' => 'thread123', 'name' => 'Test Thread'], 200)
                ->push(['message' => 'Bad Request'], 400),
        ]);

        $result = $discord->createThreadFromMessage($channelId, $messageId, $data);

        $this->assertEquals('thread123', $result['id']);
        $this->assertEquals('Test Thread', $result['name']);

        $this->assertThrows(
            fn () => $discord->createThreadFromMessage($channelId, $messageId, $data),
            GenericDiscordException::class,
            '{"message":"Bad Request"}',
        );
    }

    #[Test]
    public function test_softban_times_out_the_member_and_purges_recent_messages()
    {
        $account = Account::factory()->createQuietly(['discord_id' => 12345]);

        // pre-populate cache
        Cache::put("discord:user:{$account->discord_id}:messages", [
            '1' => ['channel_id' => '100', 'message_id' => '1', 'cached_at' => now()->timestamp],
            '2' => ['channel_id' => '100', 'message_id' => '2', 'cached_at' => now()->timestamp],
            '3' => ['channel_id' => '200', 'message_id' => '3', 'cached_at' => now()->timestamp],
        ], 600);

        Http::fake([
            'discord.com/api/v10/guilds/*/members/12345' => Http::response([], 204),
            'discord.com/api/v10/channels/*/messages/bulk-delete' => Http::response([], 204),
            'discord.com/api/v10/channels/*/messages/*' => Http::response([], 204),
        ]);

        $expectedExpiry = now()->copy()->addDays(7);

        $discord = new Discord;
        $discord->softBan($account, 7);

        Http::assertSent(function ($request) use ($expectedExpiry) {
            if ($request->method() !== 'PATCH') {
                return false;
            }

            $data = $request->data();
            if (! isset($data['communication_disabled_until'])) {
                return false;
            }

            $actualExpiry = new \DateTime($data['communication_disabled_until']);
            $diff = $expectedExpiry->diffInSeconds($actualExpiry);

            return $diff < 5;
        });
        Http::assertSent(function ($request) {
            return $request->method() === 'POST'
                && str_contains($request->url(), '/channels/100/messages/bulk-delete')
                && $request->data() === ['messages' => ['1', '2']];
        });
        Http::assertSent(function ($request) {
            return $request->method() === 'DELETE'
                && str_contains($request->url(), '/channels/200/messages/3');
        });

        // Cache should be cleared after deletion
        $this->assertNull(Cache::get("discord:user:{$account->discord_id}:messages"));
    }

    #[Test]
    public function test_softban_throws_exception_on_timeout_failure()
    {
        $this->expectException(GenericDiscordException::class);

        $account = Account::factory()->createQuietly(['discord_id' => 12345]);

        Http::fake([
            'discord.com/api/v10/guilds/*/members/12345' => Http::response(['message' => 'Missing Permissions'], 403),
        ]);

        $discord = new Discord;
        $discord->softBan($account, 7);
    }

    #[Test]
    public function test_honeypot_alert_sends_message_to_mods_channel_and_updates_embed()
    {
        $account = Account::factory()->createQuietly(['discord_id' => 12345]);

        Config::set('services.discord.honeypot_channel_id', 'honeypot-123');
        Config::set('services.discord.moderators_chat_channel_id', 'mods-456');

        // Pre-populate the cached bot message so the embed update path runs
        Cache::put('discord:honeypot:bot_message', [
            'channel_id' => 'honeypot-123',
            'message_id' => 'bot-msg-1',
        ], null);

        HoneypotStat::factory()->count(3)->create();
        HoneypotStat::factory()->create(['account_id' => (string) $account->id]);

        $discord = Mockery::mock(Discord::class, function (MockInterface $mock) use ($account) {
            $mock->shouldReceive('softBan')
                ->once()
                ->with(Mockery::on(fn ($a) => $a->is($account)), 7, 'Honeypot');

            $mock->shouldReceive('sendMessageToChannel')
                ->once()
                ->with(
                    'mods-456',
                    Mockery::on(fn (array $message) => $message['content'] === "Honeypot triggered by <@12345> linked to account [{$account->id}](https://www.vatsim.uk/admin/accounts/{$account->id})"
                    )
                );

            $mock->shouldReceive('editMessage')
                ->once()
                ->with(
                    'honeypot-123',
                    'bot-msg-1',
                    Mockery::on(fn (array $content) => isset($content['embeds'][0])
                        && str_starts_with($content['content'], "[\u{2800}](https://"))
                );
        });

        $service = new HoneypotService($discord);
        $service->handleTrigger(
            discordUserId: '12345',
            discordUsername: 'honeypotUser',
            messageId: '67890',
        );
    }

    #[Test]
    public function test_honeypot_alert_skips_embed_update_when_no_bot_message_cached()
    {
        $account = Account::factory()->createQuietly(['discord_id' => 12345]);

        Config::set('services.discord.honeypot_channel_id', 'honeypot-123');
        Config::set('services.discord.moderators_chat_channel_id', 'mods-456');

        $discord = Mockery::mock(Discord::class, function (MockInterface $mock) use ($account) {
            $mock->shouldReceive('softBan')
                ->once()
                ->with(Mockery::on(fn ($a) => $a->is($account)), 7, 'Honeypot');

            $mock->shouldReceive('sendMessageToChannel')
                ->once();

            $mock->shouldNotReceive('editMessage');
        });

        $service = new HoneypotService($discord);
        $service->handleTrigger(
            discordUserId: '12345',
            discordUsername: 'honeypotUser',
            messageId: '67890',
        );
    }

    #[Test]
    public function test_honeypot_refresh_message_updates_the_cached_bot_message()
    {
        Cache::put('discord:honeypot:bot_message', [
            'channel_id' => 'honeypot-123',
            'message_id' => 'bot-msg-1',
        ], null);

        HoneypotStat::factory()->count(2)->create();

        $discord = Mockery::mock(Discord::class, function (MockInterface $mock) {
            $mock->shouldReceive('editMessage')
                ->once()
                ->with(
                    'honeypot-123',
                    'bot-msg-1',
                    Mockery::on(fn (array $content) => str_starts_with($content['content'], "[\u{2800}](https://")
                        && $content['embeds'][0]['footer']['text'] === "So far I've baited 2 people")
                );
        });

        (new HoneypotService($discord))->refreshMessage();
    }

    #[Test]
    public function test_get_channel_messages_returns_messages_or_empty_on_failure()
    {
        Http::fake([
            'discord.com/api/v10/channels/100/messages*' => Http::sequence()
                ->push([
                    ['id' => '1', 'channel_id' => '100', 'content' => 'hello'],
                    ['id' => '2', 'channel_id' => '100', 'content' => 'world'],
                ])
                ->push([], 500),
        ]);

        $messages = (new Discord)->getChannelMessages('100', 100);

        $this->assertCount(2, $messages);
        $this->assertSame('1', $messages[0]['id']);

        $this->assertCount(0, (new Discord)->getChannelMessages('100', 100));
    }

    #[Test]
    public function test_delete_message_sends_delete_request_tolerates_404_and_throws_on_api_error()
    {
        Http::fake([
            'discord.com/api/v10/channels/100/messages/99' => Http::sequence()
                ->push([], 204)
                ->push(['message' => 'Unknown Message'], 404)
                ->push(['message' => 'Missing Permissions'], 403),
        ]);

        $this->assertTrue((new Discord)->deleteMessage('100', '99'));

        Http::assertSent(function ($request) {
            return $request->method() === 'DELETE'
                && str_contains($request->url(), '/channels/100/messages/99');
        });

        $this->assertTrue((new Discord)->deleteMessage('100', '99'));

        $this->assertThrows(fn () => (new Discord)->deleteMessage('100', '99'), GenericDiscordException::class);
    }

    #[Test]
    public function test_edit_message_sends_patch_request_and_throws_on_api_error()
    {
        Http::fake([
            'discord.com/api/v10/channels/100/messages/99' => Http::sequence()
                ->push([], 204)
                ->push(['message' => 'Missing Permissions'], 403),
        ]);

        $newContent = [
            'content' => null,
            'embeds' => [
                [
                    'title' => 'DO NOT SEND MESSAGES HERE',
                    'footer' => ['text' => 'So far I\'ve baited 0 people'],
                ],
            ],
        ];

        $this->assertTrue((new Discord)->editMessage('100', '99', $newContent));

        Http::assertSent(function ($request) use ($newContent) {
            return $request->method() === 'PATCH'
                && str_contains($request->url(), '/channels/100/messages/99')
                && $request->data() === $newContent;
        });

        $this->assertThrows(fn () => (new Discord)->editMessage('100', '99', []), GenericDiscordException::class);
    }

    #[Test]
    public function test_bulk_delete_messages_posts_ids_falls_back_for_one_message_and_throws_on_failure()
    {
        Http::fake([
            'discord.com/api/v10/channels/100/messages/1' => Http::response([], 204),
            'discord.com/api/v10/channels/*/messages/bulk-delete' => Http::sequence()
                ->push([], 204)
                ->push(['message' => 'Missing Permissions'], 403),
        ]);

        $this->assertTrue((new Discord)->bulkDeleteMessages('100', ['1', '2', '3']));

        Http::assertSent(function ($request) {
            return $request->method() === 'POST'
                && $request->data() === ['messages' => ['1', '2', '3']];
        });

        $this->assertTrue((new Discord)->bulkDeleteMessages('100', ['1']));

        Http::assertSent(function ($request) {
            return $request->method() === 'DELETE'
                && str_contains($request->url(), '/channels/100/messages/1');
        });

        $this->assertThrows(fn () => (new Discord)->bulkDeleteMessages('100', ['1', '2', '3']), GenericDiscordException::class);
    }

    // ─── synctagCommands ───────────────────────────────────────────

    private function configureDiscordApi(): void
    {
        Config::set('services.discord.token', 'test-token');
        Config::set('services.discord.guild_id', 'test-guild');
        Config::set('services.discord.client_id', 'test-app');
        Config::set('services.discord.base_discord_uri', 'https://discord.com/api/v10');
    }

    #[Test]
    public function sync_tag_commands_updates_existing_command()
    {
        $this->configureDiscordApi();
        $tag = DiscordTag::factory()->createQuietly(['key' => 'faq', 'value' => 'FAQ content']);

        Http::fake([
            'discord.com/api/v10/applications/test-app/guilds/test-guild/commands' => Http::response([
                ['id' => 'cmd-1', 'name' => 'tag'],
            ], 200),
            'discord.com/api/v10/applications/test-app/guilds/test-guild/commands/cmd-1' => Http::response([], 200),
        ]);

        (new Discord)->syncTagCommands();

        Http::assertSent(function ($request) {
            return $request->method() === 'PATCH'
                && str_contains($request->url(), '/commands/cmd-1');
        });
    }

    #[Test]
    public function sync_tag_commands_deletes_command_when_no_tags_exist()
    {
        $this->configureDiscordApi();

        Http::fake([
            'discord.com/api/v10/applications/test-app/guilds/test-guild/commands' => Http::response([
                ['id' => 'cmd-1', 'name' => 'tag'],
            ], 200),
            'discord.com/api/v10/applications/test-app/guilds/test-guild/commands/cmd-1' => Http::response([], 204),
        ]);

        (new Discord)->syncTagCommands();

        Http::assertSent(function ($request) {
            return $request->method() === 'DELETE'
                && str_contains($request->url(), '/commands/cmd-1');
        });
    }

    #[Test]
    public function sync_commands_log_an_error_when_no_client_id()
    {
        Config::set('services.discord.token', 'test-token');
        Config::set('services.discord.guild_id', 'test-guild');
        Config::set('services.discord.client_id', null);
        Config::set('services.discord.base_discord_uri', 'https://discord.com/api/v10');

        Log::shouldReceive('error')
            ->once()
            ->with('Cannot sync tag commands: no Discord client ID configured');
        Log::shouldReceive('error')
            ->once()
            ->with('Cannot sync lookup command: no Discord client ID configured');

        (new Discord)->syncTagCommands();
        (new Discord)->syncLookupCommand();
    }

    #[Test]
    public function sync_tag_commands_truncates_choices_when_over_25()
    {
        $this->configureDiscordApi();

        // Create 30 tags — more than the 25 choice limit
        DiscordTag::factory()->count(30)->createQuietly();

        Http::fake([
            'discord.com/api/v10/applications/test-app/guilds/test-guild/commands' => Http::sequence()
                ->push([], 200)
                ->push(['id' => 'cmd-1'], 200),
        ]);

        (new Discord)->syncTagCommands();

        Http::assertSent(function ($request) {
            if ($request->method() !== 'POST') {
                return false;
            }

            $data = $request->data();
            $choices = $data['options'][0]['choices'] ?? [];

            return count($choices) === 25;
        });
    }

    #[Test]
    public function sync_tag_commands_builds_choices_from_tag_keys()
    {
        $this->configureDiscordApi();
        DiscordTag::factory()->createQuietly(['key' => 'alpha', 'value' => 'First tag']);
        DiscordTag::factory()->createQuietly(['key' => 'beta', 'value' => 'Second tag']);

        Http::fake([
            'discord.com/api/v10/applications/test-app/guilds/test-guild/commands' => Http::sequence()
                ->push([], 200)
                ->push(['id' => 'cmd-1'], 200),
        ]);

        (new Discord)->syncTagCommands();

        Http::assertSent(function ($request) {
            if ($request->method() !== 'POST') {
                return false;
            }

            $data = $request->data();
            $choices = $data['options'][0]['choices'] ?? [];

            return str_contains($request->url(), '/commands')
                && $data['name'] === 'tag'
                && collect($choices)->pluck('name')->values()->toArray() === ['alpha', 'beta']
                && collect($choices)->pluck('value')->values()->toArray() === ['alpha', 'beta'];
        });
    }

    #[Test]
    public function sync_tag_commands_logs_failure_when_list_fails()
    {
        $this->configureDiscordApi();
        DiscordTag::factory()->createQuietly(['key' => 'test', 'value' => 'Test']);

        Http::fake([
            'discord.com/api/v10/applications/test-app/guilds/test-guild/commands' => Http::response([], 500),
        ]);

        (new Discord)->syncTagCommands();

        Http::assertSent(function ($request) {
            return $request->method() === 'GET';
        });
    }

    #[Test]
    public function sync_lookup_command_creates_new_command_when_none_exists()
    {
        $this->configureDiscordApi();

        Http::fake([
            'discord.com/api/v10/applications/test-app/guilds/test-guild/commands' => Http::sequence()
                ->push([], 200)
                ->push(['id' => 'cmd-1'], 200),
        ]);

        (new Discord)->syncLookupCommand();

        Http::assertSent(function ($request) {
            return $request->method() === 'POST'
                && str_contains($request->url(), '/commands')
                && $request->data()['name'] === 'lookup'
                && $request->data()['options'][0]['name'] === 'cid'
                && $request->data()['options'][0]['type'] === 4
                && $request->data()['options'][0]['required'] === true
                && $request->data()['options'][0]['min_value'] === 1;
        });
    }

    #[Test]
    public function sync_lookup_command_updates_existing_command()
    {
        $this->configureDiscordApi();

        Http::fake([
            'discord.com/api/v10/applications/test-app/guilds/test-guild/commands' => Http::response([
                ['id' => 'cmd-1', 'name' => 'lookup'],
            ], 200),
            'discord.com/api/v10/applications/test-app/guilds/test-guild/commands/cmd-1' => Http::response([], 200),
        ]);

        (new Discord)->syncLookupCommand();

        Http::assertSent(function ($request) {
            return $request->method() === 'PATCH'
                && str_contains($request->url(), '/commands/cmd-1');
        });
    }
}
