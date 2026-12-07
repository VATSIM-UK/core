<?php

namespace Tests\Feature\Site;

use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

class ErrorPageTest extends TestCase
{
    #[Test]
    public function the_maintenance_page_has_a_modern_head(): void
    {
        $this->view('errors.503')
            ->assertSee('<meta charset="utf-8">', false)
            ->assertSee('<meta name="viewport" content="width=device-width, initial-scale=1.0">', false);
    }
}
