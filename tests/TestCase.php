<?php

namespace Tests;

use App\Http\Middleware\PreventRequestForgery;
use App\Models\Mship\Account;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Foundation\Testing\TestCase as BaseTestCase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Sleep;
use Spatie\Permission\Models\Role;

abstract class TestCase extends BaseTestCase
{
    use CreatesApplication;
    use DatabaseTransactions;

    protected $knownDate;

    private $privacc;

    private $user;

    protected $connectionsToTransact = [null, 'cts']; // Default and CTS database connections

    /**
     * Whether the baseline seed data has been committed for this test process.
     */
    private static bool $seeded = false;

    protected function setUp(): void
    {
        parent::setUp();

        // Exclude Middleware Across All Tests
        $this->withoutMiddleware(PreventRequestForgery::class);

        // Add HTTP protocol
        $parsed = parse_url(config('app.url'));
        if (empty($parsed['scheme'])) {
            config(['app.url' => 'http://'.config('app.url')]);
        }

        $now = now()->setMicro(0);
        Carbon::setTestNow($now);
        $this->knownDate = $now;

        // Force regeneration of permissions cache
        $this->app->make(\Spatie\Permission\PermissionRegistrar::class)->forgetCachedPermissions();

        \Illuminate\Support\Facades\Notification::fake();

        // Never really sleep in tests (e.g. Discord rate-limit backoff)
        Sleep::fake();
    }

    /**
     * Seed once per process, before the per-test transaction opens, so the roles and
     * permissions are committed and shared by every test instead of re-seeded each time.
     * In parallel runs the process database has already been selected by this point.
     */
    protected function setUpTraits()
    {
        if (! self::$seeded) {
            $this->seed();
            self::$seeded = true;
        }

        return parent::setUpTraits();
    }

    public function __get($name)
    {
        if ($name === 'privacc') {
            return $this->getOrMakePrivaccUser();
        }
        if ($name === 'user') {
            return $this->getOrMakeUser();
        }
    }

    public function __set($name, $value)
    {
        $this->$name = $value;
    }

    protected function getOrMakeUser(): Account
    {
        if ($this->user) {
            return $this->user;
        }

        $this->user = Account::factory()->withQualification()->createQuietly();
        DB::table('mship_account_role')->insert(['model_type' => Account::class, 'model_id' => $this->user->id, 'role_id' => Role::findByName('member')->id]); // Done manually to avoid firing events

        return $this->user;
    }

    protected function getOrMakePrivaccUser(): Account
    {
        if ($this->privacc) {
            return $this->privacc;
        }

        $user = Account::factory()->withQualification()->createQuietly();
        $role = Role::findByName('privacc');
        $role->givePermissionTo('*');
        DB::table('mship_account_role')->insert(['model_type' => Account::class, 'model_id' => $user->id, 'role_id' => $role->id]); // Done manually to avoid firing events

        return $this->privacc = $user->fresh();
    }
}
