<?php

namespace Tests\Feature\API;

use App\Models\Mship\Account;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Laravel\Passport\Client;
use Laravel\Passport\Passport;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * Covers a one-off migration: CI only runs the `migration` group when a change touches database/.
 */
#[Group('migration')]
class PassportClientMigrationTest extends TestCase
{
    use DatabaseTransactions;

    #[Test]
    public function it_applies_the_passport_13_client_schema(): void
    {
        $this->assertTrue(Schema::hasColumns('oauth_clients', [
            'id',
            'owner_type',
            'owner_id',
            'name',
            'secret',
            'provider',
            'redirect_uris',
            'grant_types',
            'revoked',
            'created_at',
            'updated_at',
        ]));

        $this->assertFalse(Schema::hasColumn('oauth_clients', 'user_id'));
        $this->assertFalse(Schema::hasColumn('oauth_clients', 'redirect'));
        $this->assertFalse(Schema::hasColumn('oauth_clients', 'personal_access_client'));
        $this->assertFalse(Schema::hasColumn('oauth_clients', 'password_client'));
    }

    #[Test]
    public function it_records_the_oauth_clients_migration_as_applied(): void
    {
        $this->assertDatabaseHas('migrations', [
            'migration' => '2026_12_08_153919_upgrade_oauth_clients_for_passport_13',
        ]);
    }

    #[Test]
    public function clients_keep_integer_ids_and_persist_the_new_columns(): void
    {
        $this->assertFalse(Passport::$clientUuids);

        $owner = Account::factory()->create();

        $client = Client::factory()->create([
            'owner_id' => $owner->id,
            'owner_type' => $owner->getMorphClass(),
            'redirect_uris' => ['https://example.test/callback'],
            'grant_types' => ['authorization_code', 'refresh_token'],
        ]);

        $client->refresh();

        $this->assertFalse(Str::isUuid($client->id));
        $this->assertTrue($client->owner->is($owner));
        $this->assertSame(['https://example.test/callback'], $client->redirect_uris);
        $this->assertSame(['authorization_code', 'refresh_token'], $client->grant_types);
    }
}
