<?php

namespace Tests\Feature\Site;

use Illuminate\Foundation\Testing\DatabaseTransactions;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

class HomePageTest extends TestCase
{
    use DatabaseTransactions;

    #[Test]
    public function test_it_loads_the_homepage()
    {
        $this->get(route('site.home'))->assertOk();
    }

    #[Test]
    public function it_emits_open_graph_metadata(): void
    {
        $this->get(route('site.home'))
            ->assertOk()
            ->assertSee('<meta charset="utf-8">', false)
            ->assertSee('<meta property="og:title" content="VATSIM United Kingdom Division">', false)
            ->assertSee('<meta property="og:description" content="The United Kingdom division of VATSIM, the virtual air traffic simulation network.">', false)
            ->assertSee('<meta property="og:image" content="'.asset('images/social/vatsimuk-og.png').'">', false)
            ->assertSee('<meta property="og:image:width" content="1200">', false)
            ->assertSee('<meta property="og:image:height" content="630">', false)
            ->assertSee('<meta name="twitter:card" content="summary_large_image">', false)
            ->assertSee('<link rel="canonical" href="'.route('site.home').'">', false);
    }

    #[Test]
    public function the_default_social_image_is_1200_by_630(): void
    {
        $path = public_path('images/social/vatsimuk-og.png');

        $this->assertFileExists($path);
        $this->assertSame([1200, 630], array_slice(getimagesize($path), 0, 2));
    }
}
