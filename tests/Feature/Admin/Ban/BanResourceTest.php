<?php

namespace Tests\Feature\Admin\Account;

use App\Filament\Admin\Resources\Bans\BanResource;
use Tests\Feature\Admin\BaseAdminResourceTestCase;

class BanResourceTest extends BaseAdminResourceTestCase
{
    protected static ?string $resourceClass = BanResource::class;

    // view is covered by ViewBanPageTest.
    protected static ?array $renderPages = ['index'];
}
