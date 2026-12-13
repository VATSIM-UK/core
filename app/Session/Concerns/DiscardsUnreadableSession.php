<?php

namespace App\Session\Concerns;

use Illuminate\Support\Facades\Log;

trait DiscardsUnreadableSession
{
    /**
     * Read the session data from the handler.
     *
     * Payloads that can no longer be unserialized (for example, a serialized
     * object whose property has since been given a stricter type) are dropped
     * so the user starts a fresh session instead of receiving a 500.
     *
     * @return array
     */
    protected function readFromHandler()
    {
        try {
            return parent::readFromHandler();
        } catch (\TypeError $e) {
            Log::info('Discarding unreadable session data', ['exception' => $e]);

            return [];
        }
    }
}
