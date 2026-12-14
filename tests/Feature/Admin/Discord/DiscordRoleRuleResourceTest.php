<?php

declare(strict_types=1);

namespace Tests\Feature\Admin\Discord;

use App\Filament\Admin\Resources\Discord\DiscordRoleRuleResource;
use App\Filament\Admin\Resources\Discord\Pages\CreateDiscordRoleRule;
use App\Filament\Admin\Resources\Discord\Pages\EditDiscordRoleRule;
use App\Filament\Admin\Resources\Discord\Pages\ListDiscordRoleRules;
use App\Jobs\Discord\SyncDiscordRoleRuleMembers;
use App\Jobs\Mship\SyncToDiscord;
use App\Models\Discord\DiscordRoleRule;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Livewire\Livewire;
use PHPUnit\Framework\Attributes\Test;
use Tests\Feature\Admin\BaseAdminTestCase;

class DiscordRoleRuleResourceTest extends BaseAdminTestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        Cache::flush();
        Queue::fake();

        config([
            'services.discord.token' => 'test-token',
            'services.discord.guild_id' => '12345',
            'services.discord.base_discord_uri' => 'https://discord.com/api/v10',
        ]);

        Http::fake([
            'discord.com/api/v10/guilds/*/roles' => Http::response([
                ['id' => '111', 'name' => 'Tower Student', 'color' => 16711680],
            ]),
        ]);
    }

    #[Test]
    public function list_and_create_pages_require_the_matching_permissions(): void
    {
        $this->actingAsAdminUser();

        $this->get(DiscordRoleRuleResource::getUrl('index'))->assertForbidden();

        $this->actingAsAdminUser(['discord.role-rule.view']);

        $this->get(DiscordRoleRuleResource::getUrl('index'))->assertSuccessful();
        // View-only users cannot create a rule.
        $this->get(DiscordRoleRuleResource::getUrl('create'))->assertForbidden();
    }

    #[Test]
    public function an_editor_can_create_a_rule_without_dispatching_any_discord_sync(): void
    {
        $this->actingAsAdminUser(['discord.role-rule.view', 'discord.role-rule.edit']);

        // A real snowflake must be stored without loss of precision.
        Livewire::test(CreateDiscordRoleRule::class)
            ->fillForm([
                'name' => 'Tower Student',
                'discord_id' => '1032739175948099594',
            ])
            ->call('create')
            ->assertHasNoFormErrors();

        $this->assertDatabaseHas('discord_role_rules', [
            'name' => 'Tower Student',
            'discord_id' => '1032739175948099594',
        ]);
        $this->assertSame(
            '1032739175948099594',
            DiscordRoleRule::where('name', 'Tower Student')->first()->discord_id,
        );

        Queue::assertNotPushed(SyncDiscordRoleRuleMembers::class);
        Queue::assertNotPushed(SyncToDiscord::class);
    }

    #[Test]
    public function an_editor_can_edit_without_dispatching_any_discord_sync_and_delete_a_rule(): void
    {
        $this->actingAsAdminUser(['discord.role-rule.view', 'discord.role-rule.edit']);

        $rule = DiscordRoleRule::factory()->create(['name' => 'Before']);

        Livewire::test(EditDiscordRoleRule::class, ['record' => $rule->getKey()])
            ->fillForm(['name' => 'After'])
            ->call('save')
            ->assertHasNoFormErrors();

        $this->assertDatabaseHas('discord_role_rules', ['id' => $rule->id, 'name' => 'After']);
        Queue::assertNotPushed(SyncDiscordRoleRuleMembers::class);
        Queue::assertNotPushed(SyncToDiscord::class);

        Livewire::test(EditDiscordRoleRule::class, ['record' => $rule->getKey()])
            ->callAction('delete');

        $this->assertDatabaseMissing('discord_role_rules', ['id' => $rule->id]);
    }

    #[Test]
    public function the_resync_action_queues_the_re_sync_job(): void
    {
        $this->actingAsAdminUser(['discord.role-rule.view', 'discord.role-rule.edit']);

        $rule = DiscordRoleRule::factory()->create();

        Livewire::test(ListDiscordRoleRules::class)
            ->callTableAction('resync', $rule);

        Queue::assertPushed(SyncDiscordRoleRuleMembers::class, fn (SyncDiscordRoleRuleMembers $job) => $job->getRuleId() === $rule->id);
    }

    #[Test]
    public function a_view_only_user_cannot_use_any_editing_action_on_the_list(): void
    {
        $this->actingAsAdminUser(['discord.role-rule.view']);

        $rule = DiscordRoleRule::factory()->create();

        Livewire::test(ListDiscordRoleRules::class)
            ->assertTableActionHidden('resync', $rule)
            ->assertActionHidden('refreshDiscordRoles')
            ->assertTableActionHidden('delete', $rule)
            ->assertTableActionHidden('edit', $rule)
            ->assertActionHidden('create');
    }

    #[Test]
    public function the_refresh_action_busts_the_cache_and_refetches(): void
    {
        $this->actingAsAdminUser(['discord.role-rule.view', 'discord.role-rule.edit']);

        // Rendering the list warms the cache (one request).
        Livewire::test(ListDiscordRoleRules::class);

        Http::assertSentCount(1);

        Livewire::test(ListDiscordRoleRules::class)
            ->assertActionVisible('refreshDiscordRoles')
            ->callAction('refreshDiscordRoles');

        Http::assertSentCount(2);
    }

    #[Test]
    public function the_list_renders_known_and_unknown_discord_roles(): void
    {
        $this->actingAsAdminUser(['discord.role-rule.view']);

        DiscordRoleRule::factory()->create(['discord_id' => '111']);
        DiscordRoleRule::factory()->create(['discord_id' => '1111111111111111111']);

        Livewire::test(ListDiscordRoleRules::class)
            // Known role: name and colour swatch.
            ->assertSee('Tower Student')
            ->assertSee('111')
            ->assertSee('background-color: #ff0000', escape: false)
            // The cell must render as markup, not escaped text.
            ->assertDontSee('class=&quot;inline-block', escape: false)
            // Unknown role: warning marked as danger.
            ->assertSee('Not found on Discord')
            ->assertSee('1111111111111111111')
            ->assertSee('font-semibold text-danger-600 dark:text-danger-400', escape: false);
    }
}
