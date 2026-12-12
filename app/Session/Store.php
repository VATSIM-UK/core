<?php

namespace App\Session;

use App\Session\Concerns\DiscardsUnreadableSession;
use Illuminate\Session\Store as BaseStore;

class Store extends BaseStore
{
    use DiscardsUnreadableSession;
}
