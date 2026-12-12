<?php

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;
use Laravel\Passport\Passport;

return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        $hasOwner = Schema::hasColumn('oauth_clients', 'owner_id');
        $hasProvider = Schema::hasColumn('oauth_clients', 'provider');
        $hasRedirectUris = Schema::hasColumn('oauth_clients', 'redirect_uris');

        Schema::table('oauth_clients', function (Blueprint $table) use ($hasOwner, $hasProvider, $hasRedirectUris) {
            // Passport queries this column (e.g. personalAccessClient()), so restore it where the schema drifted
            if (! $hasProvider) {
                $table->string('provider')->nullable();
            }

            if (! $hasOwner) {
                $table->nullableMorphs('owner');
            }

            if (! $hasRedirectUris) {
                $table->text('redirect_uris')->nullable();
                $table->text('grant_types')->nullable();
            }
        });

        foreach (Passport::client()->cursor() as $client) {
            Model::withoutTimestamps(fn () => $client->forceFill([
                'owner_id' => $client->user_id,
                'owner_type' => $client->user_id
                    ? config('auth.providers.'.($client->provider ?: config('auth.guards.api.provider')).'.model')
                    : null,
                'redirect_uris' => $client->redirect_uris,
                'grant_types' => $client->grant_types,
            ])->save());
        }

        Schema::table('oauth_clients', function (Blueprint $table) {
            $table->dropColumn(['user_id', 'redirect', 'personal_access_client', 'password_client']);

            $table->text('redirect_uris')->nullable(false)->change();
            $table->text('grant_types')->nullable(false)->change();
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('oauth_clients', function (Blueprint $table) {
            $table->unsignedBigInteger('user_id')->nullable()->index();
            $table->text('redirect')->nullable();
            $table->boolean('personal_access_client')->default(false);
            $table->boolean('password_client')->default(false);
        });

        foreach (Passport::client()->cursor() as $client) {
            Model::withoutTimestamps(fn () => $client->forceFill([
                'user_id' => $client->owner_id,
                'redirect' => implode(',', $client->redirect_uris),
                'personal_access_client' => $client->hasGrantType('personal_access'),
                'password_client' => $client->hasGrantType('password'),
            ])->save());
        }

        Schema::table('oauth_clients', function (Blueprint $table) {
            $table->dropMorphs('owner');
            $table->dropColumn(['redirect_uris', 'grant_types']);
        });
    }
};
