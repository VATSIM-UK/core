<?php

namespace Tests;

use Illuminate\Contracts\Console\Kernel;
use Tests\Database\MockCtsDatabase;

trait CreatesApplication
{
    private static bool $ctsDatabaseEnsured = false;

    /**
     * Creates the application.
     *
     * @return \Illuminate\Foundation\Application
     */
    public function createApplication()
    {
        $app = require __DIR__.'/../bootstrap/app.php';
        $app->make(Kernel::class)->bootstrap();

        // The CTS mock schema only needs checking once per test process
        if (! self::$ctsDatabaseEnsured) {
            MockCtsDatabase::ensureCreated();
            self::$ctsDatabaseEnsured = true;
        }

        return $app;
    }
}
