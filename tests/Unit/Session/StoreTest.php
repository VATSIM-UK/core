<?php

declare(strict_types=1);

namespace Tests\Unit\Session;

use App\Session\EncryptedStore;
use App\Session\SessionManager;
use App\Session\Store;
use Illuminate\Session\SessionManager as BaseSessionManager;
use Mockery;
use PHPUnit\Framework\Attributes\Test;
use SessionHandlerInterface;
use Tests\TestCase;

class StoreTest extends TestCase
{
    #[Test]
    public function it_discards_a_session_payload_containing_an_object_that_no_longer_unserializes(): void
    {
        // Passport 12 stored its authorization request (and therefore a Bridge\User) in the
        // session. Passport 13 typed the identifier as a string, so sessions written before the
        // upgrade fail to unserialize. This is the exact payload that produced the TypeError.
        $payload = str_replace(
            's:7:"1234567"',
            'i:1234567',
            serialize(['user' => new \Laravel\Passport\Bridge\User('1234567')])
        );

        $store = $this->store($payload);
        $store->start();

        $this->assertFalse($store->has('user'));
    }

    #[Test]
    public function it_still_reads_a_valid_session_payload(): void
    {
        $store = $this->store(serialize(['foo' => 'bar']));
        $store->start();

        $this->assertSame('bar', $store->get('foo'));
    }

    #[Test]
    public function the_session_manager_builds_the_safe_store(): void
    {
        $this->assertInstanceOf(SessionManager::class, app('session'));
        $this->assertInstanceOf(SessionManager::class, app(BaseSessionManager::class));
        $this->assertInstanceOf(Store::class, app('session')->driver());

        config(['session.encrypt' => true]);
        app('session')->forgetDrivers();

        $this->assertInstanceOf(EncryptedStore::class, app('session')->driver());
    }

    private function store(string $payload): Store
    {
        $handler = Mockery::mock(SessionHandlerInterface::class);
        $handler->shouldReceive('read')->once()->andReturn($payload);

        return new Store('session', $handler, 'test-session', 'php');
    }
}
