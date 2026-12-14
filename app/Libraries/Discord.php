<?php

namespace App\Libraries;

use App\Exceptions\Discord\DiscordUserInviteException;
use App\Exceptions\Discord\DiscordUserNotFoundException;
use App\Exceptions\Discord\GenericDiscordException;
use App\Models\Discord\DiscordTag;
use App\Models\Mship\Account;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Redis;
use Illuminate\Support\Sleep;
use Throwable;

class Discord
{
    /** @var string */
    private $token;

    /** @var int */
    private $guild_id;

    /** @var string */
    private $base_url;

    /** @var array */
    private $headers;

    /**
     * Per-route rate limit bucket tracking (keyed by X-RateLimit-Bucket).
     *
     * @var array<string, array{remaining: int, reset_at: float}>
     */
    private array $rateLimitBuckets = [];

    /** @var int Consecutive 429 responses for exponential backoff */
    private int $consecutive429s = 0;

    public function __construct()
    {
        $this->token = config('services.discord.token');
        $this->guild_id = config('services.discord.guild_id');
        $this->base_url = config('services.discord.base_discord_uri');
        $this->headers = ['Authorization' => "Bot {$this->token}"];
    }

    // --- Public API ---

    public function grantRole(Account $account, string $role): bool
    {
        $role_id = $this->findRole($role);

        return $this->grantRoleById($account, $role_id);
    }

    public function grantRoleById(Account $account, int $role): bool
    {
        $endpoint = "{$this->base_url}/guilds/{$this->guild_id}/members/{$account->discord_id}/roles/{$role}";
        $context = [
            'action' => 'grantRoleById',
            'account_id' => $account->id,
            'discord_id' => $account->discord_id,
            'role_id' => $role,
        ];

        $response = $this->rateLimitedRequest(
            fn () => Http::withHeaders($this->headers)->put($endpoint),
            $context
        );

        return $this->result($response, $context);
    }

    public function removeRole(Account $account, string $role): bool
    {
        $role_id = $this->findRole($role);

        return $this->removeRoleById($account, $role_id);
    }

    public function removeRoleById(Account $account, int $role): bool
    {
        $endpoint = "{$this->base_url}/guilds/{$this->guild_id}/members/{$account->discord_id}/roles/{$role}";
        $context = [
            'action' => 'removeRoleById',
            'account_id' => $account->id,
            'discord_id' => $account->discord_id,
            'role_id' => $role,
        ];

        $response = $this->rateLimitedRequest(
            fn () => Http::withHeaders($this->headers)->delete($endpoint),
            $context
        );

        return $this->result($response, $context);
    }

    public function setNickname(Account $account, string $nickname): bool
    {
        $endpoint = "{$this->base_url}/guilds/{$this->guild_id}/members/{$account->discord_id}";
        $context = [
            'action' => 'setNickname',
            'account_id' => $account->id,
            'discord_id' => $account->discord_id,
            'nickname' => $nickname,
        ];

        $response = $this->rateLimitedRequest(
            fn () => Http::withHeaders($this->headers)->patch($endpoint, ['nick' => $nickname]),
            $context
        );

        return $this->result($response, $context);
    }

    public function setRoles(Account $account, array $roleIds): bool
    {
        $endpoint = "{$this->base_url}/guilds/{$this->guild_id}/members/{$account->discord_id}";
        $context = [
            'action' => 'setRoles',
            'account_id' => $account->id,
            'discord_id' => $account->discord_id,
            'role_ids' => $roleIds,
        ];

        $response = $this->rateLimitedRequest(
            fn () => Http::withHeaders($this->headers)->patch($endpoint, ['roles' => $roleIds]),
            $context
        );

        return $this->result($response, $context);
    }

    public function kick(Account $account): bool
    {
        $endpoint = "{$this->base_url}/guilds/{$this->guild_id}/members/{$account->discord_id}";
        $context = [
            'action' => 'kick',
            'account_id' => $account->id,
            'discord_id' => $account->discord_id,
        ];

        $response = $this->rateLimitedRequest(
            fn () => Http::withHeaders($this->headers)->delete($endpoint),
            $context
        );

        if ($response->status() == 404) {
            Log::info('Discord kick: user not found, treating as success', $context);

            return true;
        }

        return $this->result($response, $context);
    }

    public function invite(Account $account): bool
    {
        $endpoint = "{$this->base_url}/guilds/{$this->guild_id}/members/{$account->discord_id}";
        $context = [
            'action' => 'invite',
            'account_id' => $account->id,
            'discord_id' => $account->discord_id,
        ];

        $response = $this->rateLimitedRequest(
            fn () => Http::withHeaders($this->headers)->put($endpoint, [
                'access_token' => $account->discord_access_token,
            ]),
            $context
        );

        if ($response->status() > 300 && $response->json('code') == 30001) {
            Log::warning('Discord invite: server limit reached', $context);
            throw new DiscordUserInviteException($response, 'You have reached your Discord server limit! You must leave a server before you can join another one');
        }

        return $this->result($response, $context);
    }

    public function getUserRoles(Account $account): Collection
    {
        $endpoint = "{$this->base_url}/guilds/{$this->guild_id}/members/{$account->discord_id}";
        $context = [
            'action' => 'getUserRoles',
            'account_id' => $account->id,
            'discord_id' => $account->discord_id,
        ];

        $response = $this->rateLimitedRequest(
            fn () => Http::withHeaders($this->headers)->get($endpoint),
            $context
        );

        if (! $response->successful()) {
            Log::warning('Discord getUserRoles: failed', $context + ['status' => $response->status()]);

            return collect([]);
        }

        return collect($response->json('roles', []));
    }

    public function getUserInformation(Account $account)
    {
        if (! $account->discord_id) {
            return null;
        }

        return Cache::remember($account->id.'.discord.userdata', now()->addHours(12), function () use ($account) {
            $endpoint = "{$this->base_url}/users/{$account->discord_id}";
            $context = [
                'action' => 'getUserInformation',
                'account_id' => $account->id,
                'discord_id' => $account->discord_id,
            ];
            $response = $this->rateLimitedRequest(
                fn () => Http::withHeaders($this->headers)->get($endpoint),
                $context
            );

            return $response->json();
        });
    }

    private function guildRolesCacheKey(): string
    {
        return "discord.guild_roles.{$this->guild_id}";
    }

    /**
     * Fetch the guild's roles, cached for 24 hours.
     */
    public function getGuildRoles(): Collection
    {
        if (! $this->token || ! $this->guild_id) {
            return collect();
        }

        $cached = Cache::get($this->guildRolesCacheKey());
        if ($cached !== null) {
            return collect($cached);
        }

        $endpoint = "{$this->base_url}/guilds/{$this->guild_id}/roles";
        $context = [
            'action' => 'getGuildRoles',
            'guild_id' => $this->guild_id,
        ];

        try {
            $response = $this->rateLimitedRequest(
                fn () => Http::withHeaders($this->headers)->get($endpoint),
                $context
            );
        } catch (Throwable $e) {
            Log::warning('Discord guild roles fetch failed', ['exception' => $e]);

            return collect();
        }

        if (! $response->successful()) {
            return collect();
        }

        $roles = collect($response->json() ?? []);
        Cache::put($this->guildRolesCacheKey(), $roles->all(), now()->addHours(24));

        return $roles;
    }

    /**
     * Forget the cached guild role list.
     */
    public function forgetGuildRolesCache(): void
    {
        Cache::forget($this->guildRolesCacheKey());
    }

    public function sendMessageToChannel(string $channelId, array $messageContents)
    {
        $endpoint = "{$this->base_url}/channels/{$channelId}/messages";
        $context = [
            'action' => 'sendMessageToChannel',
            'channel_id' => $channelId,
        ];

        $response = $this->rateLimitedRequest(
            fn () => Http::withHeaders($this->headers)->post($endpoint, $messageContents),
            $context
        );

        return $response->json();
    }

    public function createThreadFromMessage(string $channelId, string $messageId, array $data)
    {
        $endpoint = "{$this->base_url}/channels/{$channelId}/messages/{$messageId}/threads";
        $context = [
            'action' => 'createThreadFromMessage',
            'channel_id' => $channelId,
            'message_id' => $messageId,
            'data' => $data,
        ];

        $response = $this->rateLimitedRequest(
            fn () => Http::withHeaders($this->headers)->post($endpoint, $data),
            $context
        );

        if ($response->failed()) {
            Log::error('Failed to create Discord thread', $context + ['status' => $response->status(), 'body' => $response->json()]);
            throw new GenericDiscordException($response);
        }

        return $response->json();
    }

    /*
     * Temporarily mutes the user and purges their recent messages
     */
    public function softBan(Account $account, int $muteDurationDays, string $reason = 'Soft ban'): void
    {
        // time out the user
        $endpoint = "{$this->base_url}/guilds/{$this->guild_id}/members/{$account->discord_id}";
        $context = [
            'action' => 'softBan_timeout',
            'account_id' => $account->id,
            'discord_id' => $account->discord_id,
            'mute_duration_days' => $muteDurationDays,
            'reason' => $reason,
        ];

        $expiresAt = now()->addDays($muteDurationDays)->format('Y-m-d\TH:i:s.uP');

        $response = $this->rateLimitedRequest(
            fn () => Http::withHeaders($this->headers)->patch($endpoint, ['communication_disabled_until' => $expiresAt]),
            $context
        );

        if ($response->failed()) {
            Log::error('Failed to timeout Discord user', $context + ['status' => $response->status(), 'body' => $response->json()]);
            throw new GenericDiscordException($response);
        }

        // delete recent cached messages
        $cacheKey = "discord:user:{$account->discord_id}:messages";
        $cachedMessages = Cache::get($cacheKey, []);

        $messagesByChannel = collect($cachedMessages)->groupBy('channel_id');
        foreach ($messagesByChannel as $channelId => $messages) {
            $messageIds = collect($messages)->pluck('message_id')->unique()->values()->toArray();
            $this->bulkDeleteMessages($channelId, $messageIds);
        }

        Cache::forget($cacheKey);
    }

    /**
     * Fetch recent messages from a channel
     *
     * @return array List of message arrays, newest first
     */
    public function getChannelMessages(string $channelId, int $limit = 100): array
    {
        $endpoint = "{$this->base_url}/channels/{$channelId}/messages";
        $context = [
            'action' => 'getChannelMessages',
            'channel_id' => $channelId,
        ];

        $response = $this->rateLimitedRequest(
            fn () => Http::withHeaders($this->headers)->get($endpoint, ['limit' => $limit]),
            $context
        );

        if ($response->failed()) {
            Log::warning('Failed to get channel messages', $context + ['status' => $response->status()]);

            return [];
        }

        return $response->json() ?? [];
    }

    public function deleteMessage(string $channelId, string $messageId): bool
    {
        $endpoint = "{$this->base_url}/channels/{$channelId}/messages/{$messageId}";
        $context = [
            'action' => 'deleteMessage',
            'channel_id' => $channelId,
            'message_id' => $messageId,
        ];

        $response = $this->rateLimitedRequest(
            fn () => Http::withHeaders($this->headers)->delete($endpoint),
            $context
        );

        if ($response->status() === 404) {
            return true;
        }

        return $this->result($response, $context);
    }

    public function bulkDeleteMessages(string $channelId, array $messageIds): bool
    {
        $count = count($messageIds);

        if ($count === 1) {
            return $this->deleteMessage($channelId, $messageIds[0]);
        }

        if ($count > 100) {
            foreach (array_chunk($messageIds, 100) as $chunk) {
                $this->bulkDeleteMessages($channelId, $chunk);
            }

            return true;
        }

        $endpoint = "{$this->base_url}/channels/{$channelId}/messages/bulk-delete";
        $context = [
            'action' => 'bulkDeleteMessages',
            'channel_id' => $channelId,
            'message_ids' => $messageIds,
        ];

        $response = $this->rateLimitedRequest(
            fn () => Http::withHeaders($this->headers)->post($endpoint, ['messages' => $messageIds]),
            $context
        );

        if ($response->failed()) {
            Log::error('Failed to bulk delete Discord messages', $context + ['status' => $response->status(), 'body' => $response->json()]);
            throw new GenericDiscordException($response);
        }

        return true;
    }

    public function editMessage(string $channelId, string $messageId, array $newContent): bool
    {
        $endpoint = "{$this->base_url}/channels/{$channelId}/messages/{$messageId}";
        $context = [
            'action' => 'editMessage',
            'channel_id' => $channelId,
            'message_id' => $messageId,
            'new_content' => $newContent,
        ];

        $response = $this->rateLimitedRequest(
            fn () => Http::withHeaders($this->headers)->patch($endpoint, $newContent),
            $context
        );

        return $this->result($response, $context);
    }

    public function syncTagCommands(): void
    {
        $applicationId = config('services.discord.client_id');

        if (! $applicationId) {
            Log::error('Cannot sync tag commands: no Discord client ID configured');

            return;
        }

        $tags = DiscordTag::all();

        if ($tags->isEmpty()) {
            $this->deleteGuildCommand('tag', $applicationId);

            return;
        }

        $choices = $tags->map(fn (DiscordTag $tag) => [
            'name' => $tag->key,
            'value' => $tag->key,
        ])->values()->toArray();

        if (count($choices) > 25) {
            Log::warning('Too many tags for slash command choices, truncating to the first 25');
            $choices = array_slice($choices, 0, 25);
        }

        $commandPayload = [
            'name' => 'tag',
            'description' => 'Display a tag',
            'options' => [
                [
                    'type' => 3, // STRING
                    'name' => 'key',
                    'description' => 'The tag to display',
                    'required' => true,
                    'choices' => $choices,
                ],
            ],
        ];

        $this->upsertGuildCommand($commandPayload, $applicationId);
    }

    public function syncLookupCommand(): void
    {
        $applicationId = config('services.discord.client_id');

        if (! $applicationId) {
            Log::error('Cannot sync lookup command: no Discord client ID configured');

            return;
        }

        $commandPayload = [
            'name' => 'lookup',
            'description' => 'Look up the Discord account linked to a VATSIM CID.',
            'options' => [
                [
                    'type' => 4, // INTEGER
                    'name' => 'cid',
                    'description' => 'The VATSIM CID to look up.',
                    'required' => true,
                    'min_value' => 1,
                ],
            ],
        ];

        $this->upsertGuildCommand($commandPayload, $applicationId);
    }

    /**
     * Create or update a guild slash command.
     */
    private function upsertGuildCommand(array $commandPayload, string $applicationId): void
    {
        $listEndpoint = "{$this->base_url}/applications/{$applicationId}/guilds/{$this->guild_id}/commands";
        $context = ['action' => 'listGuildCommands'];

        $response = $this->rateLimitedRequest(
            fn () => Http::withHeaders($this->headers)->get($listEndpoint),
            $context
        );

        if ($response->failed()) {
            Log::error('Failed to list guild commands', $context + ['status' => $response->status()]);

            return;
        }

        $existingCommands = $response->json() ?? [];
        $existing = collect($existingCommands)->firstWhere('name', $commandPayload['name']);

        if ($existing) {
            $endpoint = "{$listEndpoint}/{$existing['id']}";
            $context = ['action' => 'updateGuildCommand', 'command' => $commandPayload['name']];

            $response = $this->rateLimitedRequest(
                fn () => Http::withHeaders($this->headers)->patch($endpoint, $commandPayload),
                $context
            );
        } else {
            $context = ['action' => 'createGuildCommand', 'command' => $commandPayload['name']];

            $response = $this->rateLimitedRequest(
                fn () => Http::withHeaders($this->headers)->post($listEndpoint, $commandPayload),
                $context
            );
        }

        if ($response->failed()) {
            Log::error('Failed to sync guild command', $context + ['status' => $response->status(), 'body' => $response->json()]);

            return;
        }

        $choicesCount = count($commandPayload['options'][0]['choices'] ?? []);
        Log::info('Synced slash command with choices', [
            'command' => $commandPayload['name'],
            'choices_count' => $choicesCount,
        ]);
    }

    /**
     * Delete a guild slash command by name.
     */
    private function deleteGuildCommand(string $commandName, string $applicationId): void
    {
        $listEndpoint = "{$this->base_url}/applications/{$applicationId}/guilds/{$this->guild_id}/commands";
        $context = ['action' => 'listGuildCommands'];

        $response = $this->rateLimitedRequest(
            fn () => Http::withHeaders($this->headers)->get($listEndpoint),
            $context
        );

        if ($response->failed()) {
            return;
        }

        $existingCommands = $response->json() ?? [];
        $existing = collect($existingCommands)->firstWhere('name', $commandName);

        if (! $existing) {
            return;
        }

        $endpoint = "{$listEndpoint}/{$existing['id']}";
        $context = ['action' => 'deleteGuildCommand', 'command' => $commandName];

        $this->rateLimitedRequest(
            fn () => Http::withHeaders($this->headers)->delete($endpoint),
            $context
        );
    }

    // --- Internal helpers ---

    /**
     * Handles Discord rate limits with proactive header-based pacing,
     * jittered retry backoff, and global rate limit protection.
     *
     * Per Discord docs:
     * - Parse X-RateLimit-* headers from every response to avoid hitting limits
     * - Use retry_after + jitter
     * - Use exponential backoff for repeated 429s
     * - Track global rate limit (50 req/sec) via Redis
     */
    protected function rateLimitedRequest(callable $requestCallback, array $context = [], int $maxAttempts = 5): Response
    {
        $attempt = 0;
        $this->consecutive429s = 0;

        do {
            $this->proactivePreRequestDelay();
            $this->checkGlobalRateLimit();

            $response = $requestCallback();
            $retry_after = $response->json('retry_after');

            if ($retry_after) {
                $this->consecutive429s++;

                $context['retry_after'] = $retry_after;
                $context['attempt'] = $attempt + 1;
                $context['ratelimit_global'] = $response->header('X-RateLimit-Global') === 'true';
                $context['ratelimit_scope'] = $response->header('X-RateLimit-Scope');

                Log::warning('Discord rate limit hit', $context);
                Event::dispatch('discord.rate_limited', [$context, $response]);

                $waitTime = (float) $retry_after;

                // Exponential backoff
                if ($this->consecutive429s > 1) {
                    $backoffMultiplier = min(1.5 ** ($this->consecutive429s - 1), 5.0);
                    $waitTime *= $backoffMultiplier;
                }

                // Jitter to prevent starting at once
                $jitter = mt_rand(0, 1000) / 1000; // 0–1 seconds
                $waitTime += $jitter;

                $waitTime = min($waitTime, 30.0);

                Sleep::usleep((int) ($waitTime * 1_000_000));
            } else {
                $this->consecutive429s = 0;
                $this->updateBucketTracking($response);
            }

            $attempt++;
        } while ($retry_after && $attempt < $maxAttempts);

        $context['attempts'] = $attempt;
        $context['status'] = $response->status();

        if ($response->failed()) {
            Log::error('Discord API call failed', $context + ['body' => $response->json()]);
            Event::dispatch('discord.api_failed', [$context, $response]);
        } else {
            Log::info('Discord API call succeeded', $context);
            Event::dispatch('discord.api_succeeded', [$context, $response]);
        }

        return $response;
    }

    /**
     * Wait before a request if we're close to exhausting a known rate limit bucket.
     */
    protected function proactivePreRequestDelay(): void
    {
        $now = microtime(true);

        foreach ($this->rateLimitBuckets as $bucket => $info) {
            $timeUntilReset = $info['reset_at'] - $now;

            // If we have ≤ 2 requests remaining and the bucket hasn't reset yet
            if ($info['remaining'] <= 2 && $timeUntilReset > 0) {
                $delay = $timeUntilReset + 0.05; // 50ms buffer
                Sleep::usleep((int) ($delay * 1_000_000));

                return;
            }
        }
    }

    /**
     * Track global rate limit (50 req/sec per bot) across all workers via Redis.
     */
    protected function checkGlobalRateLimit(): void
    {
        try {
            $redis = Redis::connection();
            $currentSecond = time();
            $key = "discord:global_rps:{$currentSecond}";

            $count = $redis->incr($key);
            $redis->expire($key, 2);

            if ($count > 45) {
                // Approaching 50 req/sec — wait until the next second window
                $waitTime = ($currentSecond + 1) - microtime(true) + 0.05;
                if ($waitTime > 0) {
                    Sleep::usleep((int) ($waitTime * 1_000_000));
                }
            }
        } catch (\Exception $e) {
            Log::notice('Discord global rate limit check unavailable', [
                'exception' => $e::class,
                'message' => $e->getMessage(),
            ]);
        }
    }

    /**
     * Parse X-RateLimit-* headers from a successful response and store per-bucket state
     * for proactive pacing on subsequent requests within this sync session.
     */
    protected function updateBucketTracking(Response $response): void
    {
        $bucket = $response->header('X-RateLimit-Bucket');
        if (! $bucket) {
            return;
        }

        $remaining = (int) $response->header('X-RateLimit-Remaining', 0);
        $resetAfter = (float) $response->header('X-RateLimit-Reset-After', 0);

        $this->rateLimitBuckets[$bucket] = [
            'remaining' => $remaining,
            'reset_at' => microtime(true) + $resetAfter,
        ];
    }

    private function findRole(string $roleName)
    {
        $endpoint = "{$this->base_url}/guilds/{$this->guild_id}/roles";
        $context = [
            'action' => 'findRole',
            'role_name' => $roleName,
        ];

        $response = $this->rateLimitedRequest(
            fn () => Http::withHeaders($this->headers)->get($endpoint),
            $context
        )->json();

        $role_id = collect($response)
            ->where('name', $roleName)
            ->pluck('id')
            ->first();

        return $role_id;
    }

    /**
     * Handles Discord API response, throws exceptions, and logs as needed.
     */
    protected function result(Response $response, array $context = [])
    {
        if ($response->status() == 404 && $response->json('message') == 'Unknown Member') {
            Log::notice('Discord user not found', $context);
            Event::dispatch('discord.user_not_found', [$context, $response]);
            throw new DiscordUserNotFoundException($response);
        }

        if ($response->status() > 300) {
            Log::error('Discord API error', $context + ['body' => $response->json()]);
            Event::dispatch('discord.api_error', [$context, $response]);
            throw new GenericDiscordException($response);
        }

        return true;
    }
}
