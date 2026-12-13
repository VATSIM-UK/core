<?php

namespace App\Session;

use App\Session\Concerns\DiscardsUnreadableSession;
use Illuminate\Session\EncryptedStore as BaseEncryptedStore;

class EncryptedStore extends BaseEncryptedStore
{
    use DiscardsUnreadableSession;
}
