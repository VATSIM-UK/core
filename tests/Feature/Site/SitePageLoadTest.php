<?php

namespace Tests\Feature\Site;

use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

class SitePageLoadTest extends TestCase
{
    #[Test]
    public function test_public_pages_load(): void
    {
        $routes = [
            // ATC
            'site.atc.landing',
            'site.atc.newController',
            'site.atc.endorsements',
            'site.atc.mentor',
            // Pilots
            'site.pilots.landing',
            'site.pilots.ratings',
            'site.pilots.mentor',
            'site.pilots.oceanic',
            'site.pilots.stands',
            // Policies
            'site.policy.division',
            'site.policy.visiting-and-transferring',
            'site.policy.community-standards',
            'site.policy.privacy',
            'site.policy.data-protection',
            'site.policy.branding',
            'site.policy.training.s1-syllabus',
            'site.policy.training.s2-syllabus',
            'site.policy.training.s3-syllabus',
            'site.policy.training.c1-syllabus',
            // Operations and community
            'site.operations.landing',
            'site.community.teamspeak',
        ];

        foreach ($routes as $route) {
            $this->get(route($route))->assertOk();
        }
    }

    #[Test]
    public function test_legacy_pages_redirect(): void
    {
        $this->get(route('site.atc.bookings'))
            ->assertRedirect(route('site.policy.division'));

        $this->get(route('site.policy.atc-training'))->assertRedirect(__('atc.policy.url'));

        $this->get(route('site.operations.sectors'))
            ->assertStatus(301)
            ->assertRedirect('https://docs.vatsim.uk/Pilots/General/Who-to-Call/');
    }

    #[Test]
    public function test_it_redirects_guests_from_staff_page()
    {
        $this->get(route('site.staff'))
            ->assertRedirect(route('landing'));
    }
}
